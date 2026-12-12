#!/usr/bin/env bash
set -euo pipefail

# Generated hex credentials permit literal interpolation into CQL.
for password in "$FLOWER_CASSANDRA_ADMIN_PASSWORD" "$FLOWER_CASSANDRA_APP_PASSWORD"; do
    if [[ ! "$password" =~ ^[[:xdigit:]]{32,128}$ ]]; then
        echo "Cassandra local credentials must be 32-128 hex characters." >&2
        exit 1
    fi
done

sed -i -e 's/^authenticator:.*/authenticator: PasswordAuthenticator/' \
    -e 's/^authorizer:.*/authorizer: CassandraAuthorizer/' "$CASSANDRA_CONF/cassandra.yaml"
rm -f /tmp/flower-cassandra-ready

bootstrap() (
    umask 077
    credentials=$(mktemp)
    trap 'rm -f "$credentials"' EXIT
    use_credentials() {
        printf '[PlainTextAuthProvider]\nusername = %s\npassword = %s\n' "$1" "$2" > "$credentials"
    }
    cql() {
        cqlsh --disable-history --credentials "$credentials" --connect-timeout=2 "$@"
    }
    probe() {
        cql -e 'SELECT release_version FROM system.local' >/dev/null 2>&1
    }

    for ((attempt = 0; attempt < 75; attempt++)); do
        use_credentials flower_operator "$FLOWER_CASSANDRA_ADMIN_PASSWORD"
        if probe; then
            break
        fi
        use_credentials cassandra cassandra
        if probe; then
            if ! printf "CREATE ROLE IF NOT EXISTS flower_operator WITH PASSWORD = '%s' AND LOGIN = true AND SUPERUSER = true;\n" "$FLOWER_CASSANDRA_ADMIN_PASSWORD" | cql >/dev/null 2>&1; then
                echo "Cassandra operator bootstrap failed." >&2
                return 1
            fi
        fi
        sleep 2
    done

    use_credentials flower_operator "$FLOWER_CASSANDRA_ADMIN_PASSWORD"
    if ! probe; then
        echo "Cassandra operator authentication failed." >&2
        return 1
    fi
    cql -f /flower-schema.cql || return 1
    if ! {
        printf "CREATE ROLE IF NOT EXISTS flower_app WITH PASSWORD = '%s' AND LOGIN = true AND SUPERUSER = false;\n" "$FLOWER_CASSANDRA_APP_PASSWORD"
        printf '%s\n' 'GRANT SELECT ON KEYSPACE flower_analytics TO flower_app;' \
            'GRANT MODIFY ON KEYSPACE flower_analytics TO flower_app;' \
            'ALTER ROLE cassandra WITH LOGIN = false AND SUPERUSER = false;'
    } | cql >/dev/null 2>&1; then
        echo "Cassandra application role bootstrap failed." >&2
        return 1
    fi
    bash /flower/cqlsh-app.sh -e 'SELECT release_version FROM system.local' >/dev/null || return 1
    touch /tmp/flower-cassandra-ready
)
bootstrap &
exec /usr/local/bin/docker-entrypoint.sh cassandra -f

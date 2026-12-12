#!/usr/bin/env bash
set -eu
umask 077
credentials=$(mktemp)
trap 'rm -f "$credentials"' EXIT
printf '[PlainTextAuthProvider]\nusername = flower_app\npassword = %s\n' "$FLOWER_CASSANDRA_APP_PASSWORD" > "$credentials"
cqlsh --disable-history --credentials "$credentials" "$@"

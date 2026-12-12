param(
    [Parameter(Mandatory)]
    [ValidatePattern('^flower-(restore|import)-redis-[a-z0-9-]+$')]
    [string] $Container
)
$ErrorActionPreference = 'Stop'
$removed = docker exec $Container sh -ec '
    for pattern in "*:sessions:user:*" "*:otp:reset:*" "*:lock:checkout:*" "*:voucher:reservations:*" "*-cache-*"; do
        redis-cli --scan --pattern "$pattern" | while IFS= read -r key; do
            redis-cli --raw UNLINK "$key"
        done
    done
'
if ($LASTEXITCODE -ne 0) { throw 'Could not discard restored transient Redis state.' }
return [int](($removed | Measure-Object -Sum).Sum)

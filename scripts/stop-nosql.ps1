param([ValidatePattern('^flower-nosql(?:-[a-z0-9]+)*$')][string] $ProjectName = 'flower-nosql')
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path $PSScriptRoot -Parent)
docker compose --project-name $ProjectName --env-file .env.nosql.local -f compose.nosql.yml stop
if ($LASTEXITCODE -ne 0) { throw "Compose stop failed with exit code $LASTEXITCODE." }

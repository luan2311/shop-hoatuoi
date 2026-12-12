param(
    [Parameter(Mandatory)]
    [ValidatePattern('^flower-nosql(?:-[a-z0-9]+)*$')][string] $ProjectName
)
$ErrorActionPreference='Stop'
& "$PSScriptRoot/stop-nosql.ps1" -ProjectName $ProjectName

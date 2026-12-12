param([Parameter(Mandatory)][string] $Output)

$ErrorActionPreference = 'Stop'
Set-Location (Split-Path $PSScriptRoot -Parent)
$root = (Get-Location).Path
$outputPath = $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($Output)
$sourceRoots = @('app','bootstrap','config','database','public','resources','routes','scripts','storage','tests')
$rootFiles = @('.editorconfig','.env.example','.env.nosql.example','.gitattributes','.gitignore','README.md','artisan',
    'composer.json','composer.lock','package.json','package-lock.json','phpunit.xml','phpunit.products.xml',
    'vite.config.js','postcss.config.js','tailwind.config.js','compose.nosql.yml','compose.nosql.academic.yml',
    'docs/nosql/NOSQL_07_RUNBOOK.md')
$files = @(git -c core.quotePath=false ls-files -z -- @sourceRoots @rootFiles | ForEach-Object { $_ -split "\0" } |
    Where-Object { $_ -and $_ -notmatch '(^|/)(\.env($|\.(?!example$|nosql\.example$))|vendor|node_modules|\.git|[^/]+\.(sql|rdb|dump|zip|gz))(/|$)' } |
    Sort-Object -Unique)
if ($LASTEXITCODE -ne 0 -or $files.Count -lt 100) { throw 'Could not enumerate tracked source files.' }
New-Item -ItemType Directory -Path (Split-Path $outputPath -Parent) -Force | Out-Null
$archive = [IO.Compression.ZipArchive]::new([IO.File]::Open($outputPath, [IO.FileMode]::Create), [IO.Compression.ZipArchiveMode]::Create)
try {
    foreach ($file in $files) {
        $path = Join-Path $root $file
        if ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint) {
            throw "Unexpected source link: $file"
        }
        [IO.Compression.ZipFileExtensions]::CreateEntryFromFile($archive, $path, $file,
            [IO.Compression.CompressionLevel]::Optimal) | Out-Null
    }
} finally {
    $archive.Dispose()
}
[ordered]@{files=$files.Count; bytes=(Get-Item -LiteralPath $outputPath).Length
    sha256=(Get-FileHash -LiteralPath $outputPath -Algorithm SHA256).Hash.ToLowerInvariant()
} | ConvertTo-Json

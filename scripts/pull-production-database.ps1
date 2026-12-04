# Daily pull of the whole production database onto this PC.
# Railway cannot place the file here. This starts the pull.
# The dump lands in C:\Users\<you>\PractisBase\database-backups\

$ErrorActionPreference = 'Stop'
$script = Join-Path $PSScriptRoot 'pull-production-database.sh'
$candidates = @(
    "$env:ProgramFiles\Git\bin\bash.exe",
    "$(${env:ProgramFiles(x86)})\Git\bin\bash.exe",
    "$env:LocalAppData\Programs\Git\bin\bash.exe"
)
$bash = $candidates | Where-Object { $_ -and (Test-Path $_) } | Select-Object -First 1
if (-not $bash) {
    Write-Error "Install Git for Windows. Railway cannot place the database file on this PC; this script pulls it."
    exit 1
}
if (-not (Test-Path $script)) {
    Write-Error "The pull script is missing next to this file."
    exit 1
}
& $bash --login $script
exit $LASTEXITCODE

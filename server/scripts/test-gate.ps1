# Windows wrapper for the disposable-database test gate (uses Git Bash).
$ErrorActionPreference = 'Stop'
$bash = (Get-Command bash -ErrorAction Stop).Source
& $bash (Join-Path $PSScriptRoot 'test-gate.sh')
exit $LASTEXITCODE

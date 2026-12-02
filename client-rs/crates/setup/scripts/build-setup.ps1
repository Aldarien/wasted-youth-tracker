# Build the setup launcher: a single .exe that asks for administrator rights and runs the MSI it
# carries. Run from client-rs/ after build-msi.ps1 (the MSI must exist, and is already signed if a
# certificate is configured). The launcher is signed the same way.
#
#   -Msi PATH     the MSI to embed (default target\wix\wasted-youth-tracker.msi)
#   -Output PATH  where the launcher goes (default target\wix\wasted-youth-tracker-setup.exe)
param(
    [string] $Msi = 'target\wix\wasted-youth-tracker.msi',
    [string] $Output = 'target\wix\wasted-youth-tracker-setup.exe'
)
$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot

if (-not (Test-Path -LiteralPath $Msi)) { throw "MSI not found: $Msi (run build-msi.ps1 first)" }
$env:WYT_SETUP_MSI = (Resolve-Path -LiteralPath $Msi).Path
try {
    cargo build --release --locked -p wyt-setup
    if ($LASTEXITCODE -ne 0) { throw 'cargo build failed' }
} finally {
    Remove-Item Env:\WYT_SETUP_MSI -ErrorAction SilentlyContinue
}

$exe = Join-Path (Resolve-Path 'target\release').Path 'wyt-setup.exe'
if (-not (Test-Path -LiteralPath $exe)) { throw "build output missing: $exe" }
$outFull = [IO.Path]::GetFullPath((Join-Path (Get-Location) $Output))
New-Item -ItemType Directory -Force (Split-Path -Parent $outFull) | Out-Null
Copy-Item -LiteralPath $exe -Destination $outFull -Force

# The embedded MSI must be inside: the file is at least as big as the MSI.
if ((Get-Item -LiteralPath $outFull).Length -le (Get-Item -LiteralPath $Msi).Length) {
    throw 'the launcher is not larger than the MSI: the MSI was not embedded'
}
& (Join-Path $here '..\..\installer\scripts\sign.ps1') $outFull
Write-Host "Built $Output"

# Build the client MSI: release binaries, sign them, candle + light (WiX 3), sign the MSI.
# Run from client-rs/ on Windows with the WiX Toolset 3.x installed (preinstalled on GitHub's
# windows-latest, which sets %WIX%). candle.exe and light.exe are called directly: no cargo-wix,
# so there is exactly one place that decides which extensions and flags are used.
# CI does the same in .github/workflows/client-msi.yml.
#
#   -InstallVersion x.y.z   MSI version instead of the one in Cargo.toml. Used by CI to build
#                           newer packages for the upgrade/downgrade checks (client-rs/ci);
#                           never for a release.
#   -Output PATH            where the MSI goes (default target\wix\wasted-youth-tracker.msi)
#   -SkipIce                pass -sval to light (skips the ICE validation). Only to tell a
#                           validation failure from a compile failure while debugging; the CI
#                           build never uses it.
param(
    [string] $InstallVersion = '',
    [string] $Output = 'target\wix\wasted-youth-tracker.msi',
    [switch] $SkipIce
)
$ErrorActionPreference = 'Stop'

$here = $PSScriptRoot
$wxs = (Resolve-Path (Join-Path $here '..\wix\main.wxs')).Path
$package = 'wyt-installer'

# Runs a native tool, shows its complete output (stdout and stderr, nothing filtered) and fails
# with the command line and the exit code. $ErrorActionPreference is relaxed meanwhile: Windows
# PowerShell 5.1 would turn the first stderr line into a terminating error and hide the rest.
function Invoke-Wix([string] $Exe, [string[]] $Arguments) {
    Write-Host "> $Exe $($Arguments -join ' ')"
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        & $Exe @Arguments 2>&1 | ForEach-Object { Write-Host "$_" }
        $code = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previous
    }
    if ($code -ne 0) { throw "$([IO.Path]::GetFileName($Exe)) failed with exit code $code (output above)" }
}

# ---- WiX Toolset: fail early and say what is missing -----------------------------------------
$wixRoot = $env:WIX
if (-not $wixRoot) {
    $onPath = Get-Command candle.exe -ErrorAction SilentlyContinue
    if ($onPath) { $wixRoot = Split-Path -Parent (Split-Path -Parent $onPath.Source) }
}
if (-not $wixRoot) {
    throw 'WiX Toolset 3.x not found: the WIX environment variable is not set and candle.exe is not on PATH. Install WiX 3 (e.g. "choco install wixtoolset") or use windows-latest, where it is preinstalled.'
}
$wixBin = Join-Path $wixRoot 'bin'
$candle = Join-Path $wixBin 'candle.exe'
$light = Join-Path $wixBin 'light.exe'
$extensions = 'WixUtilExtension.dll', 'WixUIExtension.dll' | ForEach-Object { Join-Path $wixBin $_ }
foreach ($f in @($candle, $light) + $extensions) {
    if (-not (Test-Path -LiteralPath $f)) { throw "WiX file missing: $f (WIX=$env:WIX). Is this a WiX 3 installation?" }
}
Write-Host "WiX: $wixBin"

# The source must at least be well-formed XML (a bad character or an undeclared prefix would
# otherwise surface as a one-line candle error). Honors the encoding of the XML declaration.
$doc = New-Object System.Xml.XmlDocument
try { $doc.Load($wxs) } catch { throw "main.wxs is not well-formed XML: $($_.Exception.Message)" }

# ---- Version -----------------------------------------------------------------------------------
if ($InstallVersion) {
    $version = $InstallVersion
} else {
    $meta = cargo metadata --no-deps --format-version 1 --locked | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0) { throw 'cargo metadata failed' }
    $version = ($meta.packages | Where-Object name -eq $package).version
}
$version = $version -replace '[-+].*$', ''
if ($version -notmatch '^\d+\.\d+\.\d+$') { throw "MSI version must look like x.y.z, got '$version'" }

# ---- Binaries ------------------------------------------------------------------------------------
cargo build --release --locked -p wyt-service -p wyt-helper -p wyt-installer
if ($LASTEXITCODE -ne 0) { throw 'cargo build failed' }

$bin = (Resolve-Path 'target\release').Path
$parts = 'wyt-service.exe', 'wyt-helper.exe', 'wyt_installer.dll' | ForEach-Object { Join-Path $bin $_ }
foreach ($p in $parts) { if (-not (Test-Path -LiteralPath $p)) { throw "build output missing: $p" } }
& "$here\sign.ps1" @parts

# ---- candle (compile) and light (link, ICE validation) ---------------------------------------------
$outFull = [IO.Path]::GetFullPath((Join-Path (Get-Location) $Output))
New-Item -ItemType Directory -Force (Split-Path -Parent $outFull) | Out-Null
$obj = Join-Path (Split-Path -Parent $outFull) 'main.wixobj'
Remove-Item -ErrorAction SilentlyContinue $obj, $outFull

$branding = (Resolve-Path (Join-Path $here '..\..\..\..\branding')).Path
$candleArgs = @('-nologo', '-arch', 'x64', "-dVersion=$version", "-dBin=$bin", "-dBranding=$branding")
foreach ($e in $extensions) { $candleArgs += @('-ext', $e) }
$candleArgs += @('-out', $obj, $wxs)
Invoke-Wix $candle $candleArgs

$lightArgs = @('-nologo', '-cultures:en-us')
if ($SkipIce) { $lightArgs += '-sval' }
foreach ($e in $extensions) { $lightArgs += @('-ext', $e) }
$lightArgs += @('-out', $outFull, $obj)
Invoke-Wix $light $lightArgs
if (-not (Test-Path -LiteralPath $outFull)) { throw "light reported success but $outFull does not exist" }

& "$here\sign.ps1" $outFull
Write-Host "Built $Output (version $version)"

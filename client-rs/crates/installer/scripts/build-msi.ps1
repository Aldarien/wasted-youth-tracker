# Build the client MSI: release binaries, sign them, cargo-wix, sign the MSI.
# Run from client-rs/ on Windows with the WiX Toolset 3.x and cargo-wix installed
# (`cargo install cargo-wix --locked`). CI does the same in .github/workflows/client-msi.yml.
#
#   -InstallVersion x.y.z   MSI version instead of the one in Cargo.toml (cargo-wix
#                           --install-version). Used by CI to build newer packages for the
#                           upgrade/downgrade checks (client-rs/ci); never for a release.
#   -Output PATH            where the MSI goes (default target\wix\wasted-youth-tracker.msi)
param(
    [string] $InstallVersion = '',
    [string] $Output = 'target\wix\wasted-youth-tracker.msi'
)
$ErrorActionPreference = 'Stop'

cargo build --release --locked -p wyt-service -p wyt-helper -p wyt-installer
if ($LASTEXITCODE -ne 0) { throw 'cargo build failed' }

$bin = (Resolve-Path 'target\release').Path
$parts = 'wyt-service.exe', 'wyt-helper.exe', 'wyt_installer.dll' | ForEach-Object { Join-Path $bin $_ }
& "$PSScriptRoot\sign.ps1" @parts

New-Item -ItemType Directory -Force (Split-Path -Parent $Output) | Out-Null
$wixArgs = @(
    'wix', '--package', 'wyt-installer', '--no-build', '--nocapture',
    '--output', $Output,
    '-C', '-ext', '-C', 'WixUtilExtension', '-C', '-ext', '-C', 'WixUIExtension', '-C', "-dBin=$bin",
    '-L', '-ext', '-L', 'WixUtilExtension', '-L', '-ext', '-L', 'WixUIExtension'
)
if ($InstallVersion) { $wixArgs += @('--install-version', $InstallVersion) }
cargo @wixArgs
if ($LASTEXITCODE -ne 0) { throw 'cargo wix failed' }

& "$PSScriptRoot\sign.ps1" (Resolve-Path $Output).Path
Write-Host "Built $Output"

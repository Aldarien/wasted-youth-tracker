# Build the client MSI: release binaries, sign them, cargo-wix, sign the MSI.
# Run from client-rs/ on Windows with the WiX Toolset 3.x and cargo-wix installed
# (`cargo install cargo-wix --locked`). CI does the same in .github/workflows/client-msi.yml.
$ErrorActionPreference = 'Stop'

cargo build --release --locked -p wyt-service -p wyt-helper -p wyt-installer
if ($LASTEXITCODE -ne 0) { throw 'cargo build failed' }

$bin = (Resolve-Path 'target\release').Path
$parts = 'wyt-service.exe', 'wyt-helper.exe', 'wyt_installer.dll' | ForEach-Object { Join-Path $bin $_ }
& "$PSScriptRoot\sign.ps1" @parts

New-Item -ItemType Directory -Force 'target\wix' | Out-Null
cargo wix --package wyt-installer --no-build --nocapture `
    --output 'target\wix\wasted-youth-tracker.msi' `
    -C '-ext' -C 'WixUtilExtension' -C '-ext' -C 'WixUIExtension' -C "-dBin=$bin" `
    -L '-ext' -L 'WixUtilExtension' -L '-ext' -L 'WixUIExtension'
if ($LASTEXITCODE -ne 0) { throw 'cargo wix failed' }

& "$PSScriptRoot\sign.ps1" (Resolve-Path 'target\wix\wasted-youth-tracker.msi').Path
Write-Host 'Built target\wix\wasted-youth-tracker.msi'

# Authenticode-sign the given files with the code signing certificate from the CI secret store.
#
#   WINDOWS_SIGN_PFX_BASE64    base64 of the .pfx (CI secret; the server never holds it)
#   WINDOWS_SIGN_PFX_PASSWORD  its password (CI secret)
#
# Without the certificate (pull requests from forks, local builds) the script does nothing and
# says so: the result is an UNSIGNED installer and must not be handed out.
param(
    [Parameter(Mandatory = $true, ValueFromRemainingArguments = $true)]
    [string[]] $Files
)
$ErrorActionPreference = 'Stop'

if (-not $env:WINDOWS_SIGN_PFX_BASE64) {
    Write-Warning 'No signing certificate configured: files are NOT signed.'
    exit 0
}

$signtool = Get-ChildItem 'C:\Program Files (x86)\Windows Kits\10\bin\*\x64\signtool.exe' |
    Sort-Object FullName -Descending | Select-Object -First 1
if (-not $signtool) { throw 'signtool.exe not found (Windows SDK missing)' }

$pfx = Join-Path $env:RUNNER_TEMP ([IO.Path]::GetRandomFileName() + '.pfx')
try {
    [IO.File]::WriteAllBytes($pfx, [Convert]::FromBase64String($env:WINDOWS_SIGN_PFX_BASE64))
    foreach ($f in $Files) {
        & $signtool.FullName sign /fd sha256 /f $pfx /p $env:WINDOWS_SIGN_PFX_PASSWORD `
            /tr http://timestamp.digicert.com /td sha256 /d 'Wasted Youth Tracker' $f
        if ($LASTEXITCODE -ne 0) { throw "signing failed: $f" }
        & $signtool.FullName verify /pa $f
        if ($LASTEXITCODE -ne 0) { throw "signature does not verify: $f" }
    }
}
finally {
    if (Test-Path $pfx) { Remove-Item $pfx -Force }
}

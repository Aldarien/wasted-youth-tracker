# Shared helpers of the Windows checks (client-rs/ci/*.ps1). Dot-source it:  . "$PSScriptRoot\lib.ps1"
#
# Result format, one line per row id of docs/client-parity.md (stable, parsed by merge-results.ps1):
#     MI-4 PASS
#     MI-4 FAIL <reason>
#     MI-4 SKIP <reason>            (SKIP "partial: ..." = the automated part passed, the rest is manual)
# Each line is printed and appended to $env:WYT_RESULTS (default ci-results\results.txt).
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

$script:ResultsFile = if ($env:WYT_RESULTS) { $env:WYT_RESULTS } else { Join-Path (Get-Location) 'ci-results\results.txt' }
New-Item -ItemType Directory -Force (Split-Path -Parent $script:ResultsFile) | Out-Null

function Add-Result {
    param([string] $Id, [ValidateSet('PASS', 'FAIL', 'SKIP')] [string] $Status, [string] $Note = '')
    $line = "$Id $Status"
    if ($Note) { $line += ' ' + ($Note -replace '\s+', ' ').Trim() }
    Write-Host $line
    Add-Content -Path $script:ResultsFile -Value $line -Encoding utf8
}

# Rows that cannot run on a hosted runner, with the reason.
function Skip-Rows {
    param([string[]] $Ids, [string] $Reason)
    foreach ($id in $Ids) { Add-Result $id SKIP $Reason }
}

# Run one row. The block throws to fail, throws "SKIP: reason" to skip, and may output a string
# "NOTE: text" that is appended to PASS (anything else it outputs is ignored). Throw "PARTIAL: what is left" when the automated part
# passed but the row has a manual remainder.
function Invoke-Row {
    param([string] $Id, [scriptblock] $Body)
    try {
        $out = @(& $Body)
        $note = (@($out | Where-Object { $_ -is [string] -and $_ -like 'NOTE:*' }) | Select-Object -Last 1)
        Add-Result $Id PASS ($(if ($note) { $note.Substring(5) } else { '' }))
    } catch {
        $m = $_.Exception.Message
        if ($m -like 'SKIP:*') { Add-Result $Id SKIP $m.Substring(5).Trim() }
        elseif ($m -like 'PARTIAL:*') { Add-Result $Id SKIP ('partial: ' + $m.Substring(8).Trim()) }
        else { Add-Result $Id FAIL $m }
    }
}

function Assert-That {
    param([bool] $Condition, [string] $Message)
    if (-not $Condition) { throw $Message }
}

# ---- tokens and secrets --------------------------------------------------------------------

# 43 characters of base64url like a real enrollment token (the installer wants letters, digits, - _).
function New-TestToken {
    $b = New-Object byte[] 32
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b)
    [Convert]::ToBase64String($b).TrimEnd('=').Replace('+', '-').Replace('/', '_')
}

# ---- the mock server -----------------------------------------------------------------------

$script:MockProc = $null
$script:MockUrl = $null

function Start-Mock {
    param([int] $Port = 18099, [string] $Exe = $env:WYT_MOCK_EXE)
    if (-not $Exe) { $Exe = Join-Path (Get-Location) 'target\release\wyt-mockserver.exe' }
    Assert-That (Test-Path $Exe) "mock server binary not found: $Exe"
    $script:MockUrl = "http://127.0.0.1:$Port"
    $out = Join-Path (Split-Path -Parent $script:ResultsFile) 'mock.log'
    $script:MockProc = Start-Process -FilePath $Exe -ArgumentList '--bind', "127.0.0.1:$Port" `
        -PassThru -WindowStyle Hidden -RedirectStandardOutput $out -RedirectStandardError "$out.err"
    for ($i = 0; $i -lt 50; $i++) {
        try { if ((Invoke-RestMethod "$($script:MockUrl)/health" -TimeoutSec 2).status -eq 'ok') { return $script:MockUrl } } catch { Start-Sleep -Milliseconds 200 }
    }
    throw 'mock server did not start'
}

function Stop-Mock { if ($script:MockProc -and -not $script:MockProc.HasExited) { $script:MockProc.Kill() } }

function Invoke-Mock {
    param([string] $Method = 'POST', [string] $Path, $Body = $null)
    $args2 = @{ Uri = "$($script:MockUrl)$Path"; Method = $Method; TimeoutSec = 10 }
    if ($null -ne $Body) { $args2.Body = ($Body | ConvertTo-Json -Compress); $args2.ContentType = 'application/json' }
    Invoke-RestMethod @args2
}

function New-MockToken { param([int] $ExpiresIn = 86400)
    $t = New-TestToken
    $null = Invoke-Mock -Path '/_mock/token' -Body @{ token = $t; expires_in = $ExpiresIn }
    $t
}

function Get-MockState { Invoke-Mock -Method GET -Path '/_mock/state' }

# Requests the mock logged since request number $After (a count taken earlier).
function Get-MockRequests { param([int] $After = 0) @((Get-MockState).requests | Where-Object { $_.n -gt $After }) }
function Get-MockCount { @((Get-MockState).requests).Count }

# ---- Windows helpers -----------------------------------------------------------------------

$script:DataDir = Join-Path $(if ($env:ProgramData) { $env:ProgramData } else { [IO.Path]::GetTempPath() }) 'WYT'
$script:Svc = 'WytService'
$script:ProgramFiles = Join-Path $(if ($env:ProgramFiles) { $env:ProgramFiles } else { [IO.Path]::GetTempPath() }) 'Wasted Youth Tracker'

function Get-WytService { Get-CimInstance Win32_Service -Filter "Name='WytService'" -ErrorAction SilentlyContinue }

function Wait-ServiceState {
    param([string] $State, [int] $Seconds = 30)
    for ($i = 0; $i -lt $Seconds * 2; $i++) {
        $s = Get-WytService
        if ($State -eq 'Gone' -and -not $s) { return $true }
        if ($s -and $s.State -eq $State) { return $true }
        Start-Sleep -Milliseconds 500
    }
    $false
}

# msiexec with a verbose log. Returns the exit code. Extra arguments are passed as given
# (properties such as ENROLL_TOKEN=... end up on the msiexec command line: test values only).
function Invoke-Msi {
    param([string] $Verb, [string] $Msi, [string] $Log, [string[]] $Props = @(), [switch] $Wow64Shell)
    $argList = @($Verb, "`"$Msi`"", '/qn', '/norestart', '/l*v', "`"$Log`"") + $Props
    if ($Wow64Shell) {
        $cmd = "$env:SystemRoot\SysWOW64\cmd.exe"
        $p = Start-Process $cmd -ArgumentList (@('/c', 'msiexec') + $argList) -Wait -PassThru -WindowStyle Hidden
    } else {
        $p = Start-Process msiexec.exe -ArgumentList $argList -Wait -PassThru -WindowStyle Hidden
    }
    $p.ExitCode
}

# Wipe everything a previous step may have left, so every group of rows starts on a clean PC.
function Reset-Machine {
    param([string] $Msi)
    if (Get-WytService) {
        # Unenrolled or enrolled: the mock accepts any code we issue for the known device.
        Stop-Service $script:Svc -Force -ErrorAction SilentlyContinue
        & sc.exe delete $script:Svc | Out-Null
    }
    Get-Process wyt-service, wyt-helper -ErrorAction SilentlyContinue | Stop-Process -Force
    Remove-Item -Recurse -Force $script:DataDir, $script:ProgramFiles -ErrorAction SilentlyContinue
    # Forget the MSI registration (the product may still be installed in Windows Installer's eyes).
    if ($Msi) { $null = Invoke-Msi '/x' $Msi (Join-Path $env:TEMP 'reset.log') @('REMOVE=ALL') }
}

function Get-MsiProperty {
    param([string] $Msi, [string] $Name)
    $wi = New-Object -ComObject WindowsInstaller.Installer
    $db = $wi.GetType().InvokeMember('OpenDatabase', 'InvokeMethod', $null, $wi, @((Resolve-Path $Msi).Path, 0))
    $v = $db.GetType().InvokeMember('OpenView', 'InvokeMethod', $null, $db, @("SELECT Value FROM Property WHERE Property='$Name'"))
    $v.GetType().InvokeMember('Execute', 'InvokeMethod', $null, $v, $null)
    $r = $v.GetType().InvokeMember('Fetch', 'InvokeMethod', $null, $v, $null)
    if ($r) { $r.GetType().InvokeMember('StringData', 'GetProperty', $null, $r, 1) }
}

# DACL facts of a path: who has any access, and whether inheritance is blocked.
function Get-AclFacts {
    param([string] $Path)
    $acl = Get-Acl -LiteralPath $Path
    [pscustomobject]@{
        Protected = $acl.AreAccessRulesProtected
        Who       = @($acl.Access | Where-Object { $_.AccessControlType -eq 'Allow' } |
                ForEach-Object { $_.IdentityReference.Value } | Sort-Object -Unique)
        Full      = @($acl.Access | Where-Object { $_.AccessControlType -eq 'Allow' -and ($_.FileSystemRights -band 0x1F01FF) -eq 0x1F01FF } |
                ForEach-Object { $_.IdentityReference.Value } | Sort-Object -Unique)
    }
}

function Assert-AdminsAndSystemOnly {
    param([string] $Path)
    $f = Get-AclFacts $Path
    $ok = @('NT AUTHORITY\SYSTEM', 'BUILTIN\Administrators')
    $extra = @($f.Who | Where-Object { $_ -notin $ok })
    Assert-That ($extra.Count -eq 0) "$Path is accessible to: $($extra -join ', ')"
    Assert-That ($f.Who.Count -ge 1) "$Path has no ACL entries"
    if ((Get-Item -LiteralPath $Path).PSIsContainer) {
        Assert-That $f.Protected "$Path still inherits permissions from its parent"
    }
    Assert-That (($ok | Where-Object { $_ -notin $f.Full }).Count -eq 0) "${Path}: SYSTEM and Administrators must both have full control (have: $($f.Full -join ', '))"
}

# A throwaway local standard user, for the "standard user is denied" rows.
function New-StandardUser {
    $name = 'wytci' + (Get-Random -Maximum 99999)
    $pw = New-TestToken
    $sec = ConvertTo-SecureString $pw -AsPlainText -Force
    $null = New-LocalUser -Name $name -Password $sec -AccountNeverExpires -PasswordNeverExpires
    Add-LocalGroupMember -Group 'Users' -Member $name -ErrorAction SilentlyContinue
    [pscustomobject]@{ Name = $name; Credential = (New-Object Management.Automation.PSCredential ("$env:COMPUTERNAME\$name", $sec)) }
}

# Can the standard user read this file? Returns 'denied', 'read' or throws 'SKIP:' when the
# runner does not let us start a process as another user.
function Test-UserCanRead {
    param($User, [string] $Path)
    $out = Join-Path $env:TEMP ("probe-" + (Get-Random) + '.txt')
    $cmd = "try { [IO.File]::ReadAllBytes('$Path') | Out-Null; 'read' } catch { 'denied' }"
    try {
        $p = Start-Process powershell.exe -Credential $User.Credential -LoadUserProfile -WindowStyle Hidden -Wait -PassThru `
            -ArgumentList '-NoProfile', '-Command', "$cmd | Set-Content -Path '$out'" -WorkingDirectory $env:SystemRoot
    } catch { throw "SKIP: cannot start a process as a standard user on this runner ($($_.Exception.Message))" }
    if (-not (Test-Path $out)) { throw 'SKIP: the probe as a standard user wrote no result' }
    $r = (Get-Content $out -Raw).Trim()
    Remove-Item $out -Force -ErrorAction SilentlyContinue
    $r
}

# Search files for a secret (case-insensitive, raw bytes as Latin-1 so binary files work too).
function Find-Secret {
    param([string] $Secret, [string[]] $Paths)
    foreach ($p in $Paths) {
        foreach ($f in @(Get-ChildItem -Path $p -File -Recurse -ErrorAction SilentlyContinue | Where-Object Length -lt 20MB)) {
            try {
                $b = [IO.File]::ReadAllBytes($f.FullName)
                if ([Text.Encoding]::Latin1.GetString($b).IndexOf($Secret, [StringComparison]::OrdinalIgnoreCase) -ge 0) { $f.FullName }
                # UTF-16 logs (msiexec writes some of them that way)
                elseif ([Text.Encoding]::Unicode.GetString($b).IndexOf($Secret, [StringComparison]::OrdinalIgnoreCase) -ge 0) { $f.FullName }
            } catch { }
        }
    }
}

# DPAPI machine-scope unprotect (the service's Protector); $null when it is not a DPAPI blob.
function Unprotect-Machine {
    param([byte[]] $Bytes)
    Add-Type -AssemblyName System.Security
    try { [Security.Cryptography.ProtectedData]::Unprotect($Bytes, $null, [Security.Cryptography.DataProtectionScope]::LocalMachine) } catch { $null }
}

# Run wyt-service --console for N seconds against $env:WYT_DATA_DIR, return its output files.
function Invoke-Console {
    param([string] $Exe, [string] $DataDir, [int] $Seconds)
    $env:WYT_DATA_DIR = $DataDir
    try {
        $o = Join-Path $DataDir 'console.out'
        $p = Start-Process $Exe -ArgumentList '--console' -PassThru -WindowStyle Hidden -RedirectStandardOutput $o -RedirectStandardError "$o.err"
        Start-Sleep -Seconds $Seconds
        $alive = -not $p.HasExited
        if ($alive) { $p.Kill(); $p.WaitForExit(5000) | Out-Null }
        [pscustomobject]@{ Alive = $alive; Log = (Join-Path $DataDir 'wyt-service.log'); Out = $o }
    } finally { Remove-Item Env:\WYT_DATA_DIR -ErrorAction SilentlyContinue }
}

function Read-Text { param([string] $Path) if (Test-Path $Path) { Get-Content -LiteralPath $Path -Raw } else { '' } }

# Job summary table (GitHub renders $GITHUB_STEP_SUMMARY).
function Write-Summary {
    param([string] $Title)
    $rows = Get-Content $script:ResultsFile | Where-Object { $_ -match '^\S+ (PASS|FAIL|SKIP)' }
    $md = @("### $Title", '', '| Row | Result | Note |', '|---|---|---|')
    foreach ($r in $rows) {
        $p = $r -split ' ', 3
        $md += "| $($p[0]) | $($p[1]) | $(if ($p.Count -gt 2) { $p[2] -replace '\|', '/' }) |"
    }
    $text = ($md -join "`n") + "`n"
    if ($env:GITHUB_STEP_SUMMARY) { Add-Content -Path $env:GITHUB_STEP_SUMMARY -Value $text } else { Write-Host $text }
}

# Product code of the installed package (the MSI's ProductCode changes with every build, so a
# removal of an older/newer build goes by the code).
function Get-InstalledProductCode {
    $keys = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*', 'HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall\*'
    $k = Get-ItemProperty $keys -ErrorAction SilentlyContinue | Where-Object { $_.PSObject.Properties['DisplayName'] -and $_.DisplayName -eq 'Wasted Youth Tracker' } | Select-Object -First 1
    if ($k) { $k.PSChildName }
}

function Get-InstalledVersion {
    $keys = 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\*'
    $k = Get-ItemProperty $keys -ErrorAction SilentlyContinue | Where-Object { $_.PSObject.Properties['DisplayName'] -and $_.DisplayName -eq 'Wasted Youth Tracker' } | Select-Object -First 1
    if ($k) { $k.DisplayVersion }
}

# Hash of a file, or $null.
function Get-Sha { param([string] $Path) if (Test-Path $Path) { (Get-FileHash -Algorithm SHA256 -LiteralPath $Path).Hash } }

# device_id from service.toml, or $null.
function Get-DeviceId {
    $t = Read-Text (Join-Path $script:DataDir 'service.toml')
    if ($t -match '(?m)^\s*device_id\s*=\s*(\d+)') { [int] $Matches[1] }
}

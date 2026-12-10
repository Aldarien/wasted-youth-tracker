# MI-*, SV-13/14 and HI-1/3 on a hosted Windows runner (no desktop, one logon session).
# Drives the real MSI with msiexec against the mock server (crates/mockserver).
#
#   ./ci/msi-checks.ps1 -Msi <0.x.y.msi> -Newer1 <0.x.(y+1).msi> -Newer2 <0.x.(y+2).msi> -MockExe <wyt-mockserver.exe>
#
# Needs an elevated shell on a PC without Wasted Youth Tracker (it installs, repairs, upgrades and
# removes it, and deletes %ProgramData%\WYT). Never run it on a PC you use. Results: lib.ps1.
param(
    [Parameter(Mandatory)] [string] $Msi,
    [Parameter(Mandatory)] [string] $Newer1,
    [Parameter(Mandatory)] [string] $Newer2,
    [string] $MockExe = $env:WYT_MOCK_EXE
)
. "$PSScriptRoot\lib.ps1"
$Msi = (Resolve-Path $Msi).Path; $Newer1 = (Resolve-Path $Newer1).Path; $Newer2 = (Resolve-Path $Newer2).Path
$logs = Join-Path (Split-Path -Parent $script:ResultsFile) 'msi-logs'
New-Item -ItemType Directory -Force $logs | Out-Null
$global:n = 0
function Log { $global:n++; Join-Path $logs ("{0:00}-{1}.log" -f $global:n, $args[0]) }

$null = Start-Mock -Exe $MockExe
$server = $script:MockUrl
$dataToml = Join-Path $script:DataDir 'service.toml'
$dataKey = Join-Path $script:DataDir 'device.key'
$serviceExe = Join-Path $script:ProgramFiles 'wyt-service.exe'

function Remove-Product {
    # Uninstall whatever is installed, with a fresh valid code when it is enrolled.
    $code = Get-InstalledProductCode
    if (-not $code) { return 0 }
    $id = Get-DeviceId
    $props = @()
    if ($id) {
        $c = 'ZZZZZ-' + (Get-Random -Minimum 10000 -Maximum 99999)
        $null = Invoke-Mock -Path '/_mock/uninstall-code' -Body @{ device_id = $id; code = $c; expires_in = 600 }
        $props = @("UNINSTALL_CODE=$c")
    }
    Invoke-Msi '/x' $code (Log 'remove') $props
}

# ---- build output -----------------------------------------------------------------------------
$version0 = Get-MsiProperty $Msi 'ProductVersion'
Invoke-Row 'MI-1' {
    Assert-That ($version0 -match '^\d+\.\d+\.\d+') "the MSI has no ProductVersion ($version0)"
    Assert-That ((Get-Item $Msi).Length -gt 100KB) 'the MSI is suspiciously small'
    "NOTE: built by this pipeline (client-msi.yml), ProductVersion $version0"
}
Invoke-Row 'MI-25' {
    # light.exe resolved every UI reference or there would be no MSI; check-wix.py is the static twin.
    $py = Get-Command python -ErrorAction SilentlyContinue
    if (-not $py) { throw 'SKIP: python not found for check-wix.py' }
    $out = & python (Join-Path $PSScriptRoot '..\crates\installer\scripts\check-wix.py') 2>&1
    Assert-That ($LASTEXITCODE -eq 0) "check-wix.py: $out"
    "NOTE: MSI built with WixUIExtension; $out"
}

# ---- unenrolled install, uninstall, 32-bit shell ------------------------------------------------
Reset-Machine
Invoke-Row 'MI-2' {
    $rc = Invoke-Msi '/i' $Msi (Log 'mi2-install')
    Assert-That ($rc -eq 0) "msiexec /i exited with $rc (1920 = service failed to start)"
    Assert-That (Test-Path $serviceExe) 'wyt-service.exe is not in Program Files\Wasted Youth Tracker'
    Assert-That (Test-Path (Join-Path $script:ProgramFiles 'wyt-helper.exe')) 'wyt-helper.exe is missing'
    $s = Get-WytService
    Assert-That ($null -ne $s) 'service WytService does not exist'
    Assert-That ($s.StartName -eq 'LocalSystem') "service runs as $($s.StartName)"
    Assert-That ($s.StartMode -eq 'Auto') "start type is $($s.StartMode)"
    Assert-That ($s.State -ne 'Running') 'the service is running without an enrollment'
}
Invoke-Row 'MI-18' {
    $rc = Remove-Product
    Assert-That ($rc -eq 0) "uninstall of an unenrolled PC without a code exited with $rc"
    Assert-That (Wait-ServiceState 'Gone' 20) 'the service is still registered'
    Assert-That (-not (Test-Path $script:ProgramFiles)) 'Program Files folder was left behind'
}
Invoke-Row 'MI-23' {
    $rc = Invoke-Msi '/i' $Msi (Log 'mi23-install') -Wow64Shell
    Assert-That ($rc -eq 0) "install from a 32-bit cmd exited with $rc"
    Assert-That (Test-Path $serviceExe) 'not installed in %ProgramFiles%'
    $x86 = "${env:ProgramFiles(x86)}\Wasted Youth Tracker"
    Assert-That (-not (Test-Path $x86)) "installed into $x86"
    $null = Remove-Product
}

# ---- enrollment failures (rolled back) ----------------------------------------------------------
Reset-Machine
function Test-FailedInstall {
    param([string] $Name, [string[]] $Props, [string[]] $Texts, [string[]] $Secrets = @())
    $log = Log $Name
    try {
        $rc = Invoke-Msi '/i' $Msi $log $Props
        $digest = Get-MsiLogDigest $log $Secrets
        Assert-That ($rc -eq 1603) "$Name`: exit code $rc, expected 1603. $digest"
        Assert-That (-not (Get-WytService)) "$Name`: the service was left installed"
        Assert-That (-not (Test-Path $script:ProgramFiles)) "$Name`: files were left in Program Files"
        if (Test-Path $dataKey) { throw "$Name`: a device.key was written (files in the data dir: $(@(Get-ChildItem $script:DataDir -Name) -join ', ')). $digest" }
        $t = Read-Text $log
        $found = @($Texts | Where-Object { $t -like "*$_*" })
        Assert-That ($found.Count -gt 0) "$Name`: the log has none of the plain-language texts ($($Texts -join ' / ')). $digest"
    } finally {
        # Every case starts on a clean data folder, so one failure cannot taint the next.
        Remove-Item -Recurse -Force $script:DataDir -ErrorAction SilentlyContinue
    }
}
Invoke-Row 'MI-4' {
    $unknown = New-TestToken        # never issued: the mock says token_invalid
    Test-FailedInstall 'mi4-unknown-token' @("SERVER=$server", "ENROLL_TOKEN=$unknown") @('wrong or was already used') @($unknown)
    $tok = New-MockToken
    Test-FailedInstall 'mi4-bad-server' @('SERVER=http://127.0.0.1:9', "ENROLL_TOKEN=$tok") @('cannot reach the server', 'does not look') @($tok)
    Test-FailedInstall 'mi4-no-server' @("ENROLL_TOKEN=$tok") @('server address is missing') @($tok)
    $st = Get-MockState
    Assert-That (@($st.devices).Count -eq 0) 'a rejected install still created a device'
}

# ---- enrolled install ---------------------------------------------------------------------------
Reset-Machine
$tok1 = New-MockToken
$installLog = Log 'mi3-install'
$rc3 = Invoke-Msi '/i' $Msi $installLog @("SERVER=$server", "ENROLL_TOKEN=$tok1")
Invoke-Row 'MI-3' {
    Assert-That ($rc3 -eq 0) "msiexec /i SERVER=.. ENROLL_TOKEN=.. exited with $rc3"
    Assert-That ((Get-DeviceId) -gt 0) 'service.toml has no device_id'
    Assert-That (Test-Path $dataKey) 'device.key is missing'
    $blob = [IO.File]::ReadAllBytes($dataKey)
    Assert-That ($blob.Length -gt 32) "device.key is $($blob.Length) bytes, not a DPAPI blob"
    Assert-That (Wait-ServiceState 'Running' 30) 'the service is not Running after an enrolled install'
    $d = @((Get-MockState).devices)
    Assert-That ($d.Count -eq 1 -and $d[0].enrolled) 'the mock server does not list one enrolled device'
    Assert-That ($d[0].name -eq $env:COMPUTERNAME) "device name is '$($d[0].name)', expected $env:COMPUTERNAME"
    throw 'PARTIAL: install, service.toml, DPAPI key, Running and the device listing verified; signed /v1/config calls of the SYSTEM service are not checked because it has no helper and so no account in this session (SV-8 covers signing through --console)'
}
Invoke-Row 'MI-34' {
    Assert-That ($rc3 -eq 0) 'the silent install with properties failed'
    $log = Read-Text $installLog
    Assert-That ($log -notmatch 'Error 1603') 'the successful /qn install logged error 1603'
    "NOTE: /qn with SERVER and ENROLL_TOKEN installs and enrolls without dialogs; the failure side (1603 and the friendly text) is MI-4"
}
Invoke-Row 'MI-6' {
    # Proof of what candle/light really produced: the Property table row behind Hidden='yes'.
    $hiddenList = Get-MsiProperty $Msi 'MsiHiddenProperties'
    $listed = @(($hiddenList -split ';') | Where-Object { $_ })
    $absent = @('ENROLL_TOKEN', 'UNINSTALL_CODE' | Where-Object { $_ -notin $listed })
    Assert-That ($absent.Count -eq 0) "the MSI's MsiHiddenProperties is [$hiddenList]; missing: $($absent -join ', ')"
    # On failure the message names file, line number, kind of line (Property(S), PROPERTY CHANGE,
    # CustomActionData, ...) and the line with the token replaced by <SECRET>; all hits go to
    # ci-results\secret-hits.txt in the artifact.
    Assert-NoSecret 'the enrollment token' @($tok1) @($installLog, $script:DataDir, "$env:TEMP\*.log", "$env:SystemRoot\Temp\*.log", $logs)
    $masked = [regex]::Matches((Read-Text $installLog), 'ENROLL_TOKEN\s*=\s*\(\*+\)').Count
    "NOTE: the token is in no msiexec log, no temp log and not in %ProgramData%\WYT; $masked masked ENROLL_TOKEN line(s) in the verbose log"
}
Invoke-Row 'MI-5' {
    Assert-AdminsAndSystemOnly $script:DataDir
    Assert-AdminsAndSystemOnly $dataKey
    $u = New-StandardUser
    try {
        $r1 = Test-UserCanRead $u $dataKey
        $r2 = Test-UserCanRead $u $dataToml
        Assert-That ($r1 -eq 'denied') "a standard user could read device.key ($r1)"
        Assert-That ($r2 -eq 'denied') "a standard user could read service.toml ($r2)"
    } finally { Remove-LocalUser -Name $u.Name -ErrorAction SilentlyContinue }
    "NOTE: ACL checked right after install; 'after the service restarted' is checked in SV-14's restart"
}
Invoke-Row 'SV-13' {
    Assert-That (Wait-ServiceState 'Running' 10) 'the service is not Running'
    $s = Get-WytService
    Assert-That ($s.StartName -eq 'LocalSystem') "runs as $($s.StartName)"
    $log = Join-Path $script:DataDir 'wyt-service.log'
    Start-Sleep -Seconds 3
    Assert-That (Test-Path $log) 'wyt-service.log does not exist'
    throw 'PARTIAL: Running as LocalSystem and wyt-service.log created; log rotation with a tiny limit is not run here (unit tested in logging.rs)'
}
Invoke-Row 'SV-14' {
    $t0 = Get-Date
    Stop-Service $script:Svc -ErrorAction Stop
    $returned = ((Get-Date) - $t0).TotalSeconds
    $stopped = Wait-ServiceState 'Stopped' 10
    $secs = ((Get-Date) - $t0).TotalSeconds
    $log = Read-Text (Join-Path $script:DataDir 'wyt-service.log')
    # Later rows wipe the data folder, so keep this log now.
    $keep = Join-Path (Split-Path -Parent $script:ResultsFile) 'service-logs'
    New-Item -ItemType Directory -Force $keep | Out-Null
    Set-Content -Path (Join-Path $keep 'sv14-wyt-service.log') -Value $log
    # Start it again before judging: a slow stop must not fail the rows that need a running service.
    try { Start-Service $script:Svc -ErrorAction Stop } catch { }
    $running = Wait-ServiceState 'Running' 20
    $tail = @($log -split "`r?`n" | Where-Object { $_ } | Select-Object -Last 8) -join ' | '
    $timing = "stop asked at $($t0.ToUniversalTime().ToString('HH:mm:ss'))Z, Stop-Service returned after $([int]$returned) s"
    Assert-That $stopped "the service did not stop within 10 s ($timing; log ends: $tail)"
    Assert-That ($secs -le 5) "stopping took $([int]$secs) s, expected a couple of seconds ($timing; log ends: $tail)"
    Assert-That ($log -match '(?i)stopped') 'the log does not say "stopped"'
    Assert-That $running 'the service did not start again'
    Assert-AdminsAndSystemOnly $script:DataDir
    "NOTE: stopped in $([int]$secs) s; ACL unchanged after the restart"
}
Invoke-Row 'HI-1' {
    # The service logs the DACL the kernel holds for the pipe, read from its own server handle
    # ("helper pipe DACL: D:(A;;FA;;;SY)(A;;0x12019b;;;IU)"). Opening the pipe as a client to read it
    # (Get-Acl) takes a pipe instance and answered ERROR_PIPE_BUSY (231) on the runner, so the check
    # no longer connects at all; HI-23 covers connecting.
    $logFile = Join-Path $script:DataDir 'wyt-service.log'
    $lines = @((Read-Text $logFile) -split "`r?`n" | Where-Object { $_ -match 'helper pipe DACL:' })
    $pipeLog = @((Read-Text $logFile) -split "`r?`n" | Where-Object { $_ -match 'helper pipe' } | Select-Object -Last 6) -join ' | '
    Assert-That ($lines.Count -ge 1) "the service log has no 'helper pipe DACL:' line (pipe lines: $pipeLog)"
    $line = $lines[-1]
    $sddl = ($line -replace '^.*helper pipe DACL:\s*', '').Trim()
    $aces = @([regex]::Matches($sddl, '\((?<type>[A-Z]+);(?<flags>[A-Z]*);(?<rights>[^;]*);;;(?<who>[^)]+)\)'))
    Assert-That ($aces.Count -ge 1) "cannot parse the pipe DACL: $sddl"
    $notAllow = @($aces | Where-Object { $_.Groups['type'].Value -ne 'A' })
    Assert-That ($notAllow.Count -eq 0) "the pipe DACL has entries other than allow: $sddl"
    $who = @($aces | ForEach-Object { $_.Groups['who'].Value } | Sort-Object -Unique)
    $extra = @($who | Where-Object { $_ -notin 'SY', 'IU' })
    Assert-That ($extra.Count -eq 0) "unexpected pipe DACL trustees ($($extra -join ', ')): $sddl"
    Assert-That ($who -contains 'SY') "SYSTEM is not in the pipe DACL: $sddl"
    Assert-That ($who -contains 'IU') "INTERACTIVE is not in the pipe DACL: $sddl"
    foreach ($a in @($aces | Where-Object { $_.Groups['who'].Value -eq 'IU' })) {
        $r = $a.Groups['rights'].Value
        if ($r -match '^0x([0-9a-fA-F]+)$') {
            Assert-That (([Convert]::ToUInt32($Matches[1], 16) -band 4) -eq 0) "INTERACTIVE may create pipe instances: $sddl"
        } elseif ($r -match 'GA|FA|GW|GR') {
            throw "INTERACTIVE has generic or full rights ($r) on the pipe: $sddl"
        } else {
            throw "PARTIAL: INTERACTIVE rights are written symbolically ($r), whether FILE_CREATE_PIPE_INSTANCE is excluded must be read by hand: $sddl"
        }
    }
    "NOTE: DACL from the service's own handle: $sddl (only SYSTEM and INTERACTIVE; INTERACTIVE cannot create pipe instances)"
}
Invoke-Row 'HI-23' {
    # Two clients at once, then connect-and-close five times (the case that used to wedge the
    # pipe with ERROR_NO_DATA and answer every later client with 231), then one more client.
    Add-Type -AssemblyName System.Core
    function Connect-Helper {
        $c = New-Object System.IO.Pipes.NamedPipeClientStream('.', 'wyt-helper-v1', [System.IO.Pipes.PipeDirection]::InOut)
        try { $c.Connect(10000) } catch {
            $c.Dispose()
            if ($_.Exception.Message -match '(?i)unauthorized|denied|access') { throw "SKIP: this runner account may not open the helper pipe ($($_.Exception.Message))" }
            throw "no free pipe instance within 10 s: $($_.Exception.Message)"
        }
        $c
    }
    $a = $null; $b = $null; $d = $null
    try {
        $a = Connect-Helper
        $b = Connect-Helper
        $a.Dispose(); $b.Dispose(); $a = $null; $b = $null
        for ($i = 1; $i -le 5; $i++) { (Connect-Helper).Dispose() }
        $d = Connect-Helper
    } finally { foreach ($x in $a, $b, $d) { if ($x) { $x.Dispose() } } }
    Start-Sleep -Seconds 2
    $log = Read-Text (Join-Path $script:DataDir 'wyt-service.log')
    Assert-That ($log -notmatch 'pipe accept failed') 'the service log shows "pipe accept failed"'
    "NOTE: 2 simultaneous clients, 5 connect-and-close, then another client all connected"
}
Invoke-Row 'HI-3' {
    Stop-Service $script:Svc -ErrorAction Stop
    Assert-That (Wait-ServiceState 'Stopped' 10) 'the service did not stop'
    Add-Type -AssemblyName System.Core
    $squat = New-Object System.IO.Pipes.NamedPipeServerStream('wyt-helper-v1', 'InOut', 4)
    try {
        try { Start-Service $script:Svc -ErrorAction Stop } catch { }
        $stopped = Wait-ServiceState 'Stopped' 20
    } finally { $squat.Dispose() }
    $log = Read-Text (Join-Path $script:DataDir 'wyt-service.log')
    Start-Service $script:Svc -ErrorAction SilentlyContinue
    Assert-That $stopped 'the service kept running although somebody else owned the pipe name'
    Assert-That ($log -match 'CreateNamedPipe') 'the log does not mention the CreateNamedPipeW failure'
    Assert-That (Wait-ServiceState 'Running' 30) 'the service did not start again once the pipe was free'
}
Invoke-Row 'MI-8' {
    $s = & sc.exe qfailure $script:Svc | Out-String
    Assert-That ($s -match 'RESTART -- Delay = 30000') "sc qfailure does not show a 30 s restart: $s"
    $p = Get-Process wyt-service -ErrorAction Stop | Select-Object -First 1
    $oldPid = $p.Id
    Stop-Process -Id $oldPid -Force
    $t0 = Get-Date
    $back = $false
    for ($i = 0; $i -lt 90; $i++) {
        Start-Sleep -Seconds 1
        $np = Get-Process wyt-service -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($np -and $np.Id -ne $oldPid) { $back = $true; break }
    }
    Assert-That $back 'the service was not restarted within 90 s of its process being killed'
    $secs = [int]((Get-Date) - $t0).TotalSeconds
    Assert-That ($secs -ge 20 -and $secs -le 60) "restart after $secs s, expected about 30 s"
    "NOTE: killed, restarted after $secs s (failure actions: restart, 30 s)"
}

# ---- refused removals ---------------------------------------------------------------------------
$id1 = Get-DeviceId
Invoke-Row 'MI-14' {
    $product = Get-InstalledProductCode
    $rc = Invoke-Msi '/x' $product (Log 'mi14') @()
    Assert-That ($rc -ne 0) 'removal without a code succeeded'
    Assert-That ($null -ne (Get-WytService)) 'the service was removed'
    Assert-That (Wait-ServiceState 'Running' 20) 'the service is not Running after the refused removal'
    Assert-That (Test-Path $dataKey) 'device.key was removed'
    $t = (Get-ChildItem $logs -Filter '*mi14*.log' | ForEach-Object { Read-Text $_.FullName }) -join ''
    Assert-That ($t -like '*Only a parent can remove*') 'the log does not carry the "Only a parent can remove ..." text'
    "NOTE: /qn only; the Apps and features / full UI variant is MI-37"
}
Invoke-Row 'MI-16' {
    $product = Get-InstalledProductCode
    $null = Invoke-Mock -Path '/_mock/uninstall-code' -Body @{ device_id = $id1; code = 'RIGHT-23456'; expires_in = 600 }
    $rc = Invoke-Msi '/x' $product (Log 'mi16-wrong') @('UNINSTALL_CODE=WRONG-98765')
    Assert-That ($rc -ne 0) 'a wrong code removed the program'
    Assert-That ($null -ne (Get-WytService) -and (Wait-ServiceState 'Running' 20)) 'wrong code: the service was affected'
    $null = Invoke-Mock -Path '/_mock/uninstall-code' -Body @{ device_id = $id1; code = 'LATE2-34567'; expires_in = -10 }
    $rc = Invoke-Msi '/x' $product (Log 'mi16-expired') @('UNINSTALL_CODE=LATE2-34567')
    Assert-That ($rc -ne 0) 'an expired code removed the program'
    Assert-That ($null -ne (Get-WytService) -and (Wait-ServiceState 'Running' 20)) 'expired code: the service was affected'
    Assert-That (-not (@((Get-MockState).devices)[0].revoked)) 'the device was revoked by a refused code'
    Assert-NoSecret 'a typed uninstall code' @('WRONG-98765', 'LATE2-34567') @($logs)
    "NOTE: wrong and expired code refused, rolled back; codes absent from the logs"
}

# ---- repair, upgrade, downgrade ------------------------------------------------------------------
$sha0 = Get-Sha $dataKey
Invoke-Row 'MI-22' {
    Stop-Service $script:Svc -Force; $null = Wait-ServiceState 'Stopped' 10
    Remove-Item (Join-Path $script:ProgramFiles 'wyt-helper.exe') -Force
    $rc = Invoke-Msi '/fa' $Msi (Log 'mi22')
    Assert-That ($rc -eq 0) "repair exited with $rc"
    Assert-That (Test-Path (Join-Path $script:ProgramFiles 'wyt-helper.exe')) 'the deleted file was not restored'
    Assert-That ((Get-DeviceId) -eq $id1) 'the device id changed'
    Assert-That ((Get-Sha $dataKey) -eq $sha0) 'device.key changed'
    Assert-That (@((Get-MockState).devices).Count -eq 1) 'the repair enrolled a second device'
    if (-not (Wait-ServiceState 'Running' 20)) { Start-Service $script:Svc }
}
Invoke-Row 'MI-10' {
    $rc = Invoke-Msi '/i' $Newer1 (Log 'mi10')
    Assert-That ($rc -eq 0) "upgrade exited with $rc"
    $v1 = Get-MsiProperty $Newer1 'ProductVersion'
    Assert-That (Test-SameVersion (Get-InstalledVersion) $v1) "installed version is [$(Get-InstalledVersion)], expected [$v1]"
    Assert-That ((Get-DeviceId) -eq $id1) 'the device id changed'
    Assert-That ((Get-Sha $dataKey) -eq $sha0) 'device.key changed'
    Assert-That (@((Get-MockState).devices).Count -eq 1) 'the server shows more than one device'
    Assert-That (Wait-ServiceState 'Running' 30) 'the service is not Running after the upgrade'
    "NOTE: $version0 -> $v1, same device id and key hash"
}
Invoke-Row 'MI-11' {
    $used0 = @((Get-MockState).tokens | Where-Object used).Count
    $fresh = New-MockToken
    $rc = Invoke-Msi '/i' $Newer2 (Log 'mi11') @("SERVER=$server", "ENROLL_TOKEN=$fresh")
    Assert-That ($rc -eq 0) "upgrade with a token exited with $rc"
    $st = Get-MockState
    Assert-That (@($st.tokens | Where-Object used).Count -eq $used0) 'the fresh token was consumed'
    Assert-That (@($st.devices).Count -eq 1) 'a second device was enrolled'
    Assert-That ((Get-Sha $dataKey) -eq $sha0 -and (Get-DeviceId) -eq $id1) 'identity changed'
    Assert-NoSecret 'the token of the upgrade' @($fresh) @($logs, $script:DataDir)
}
Invoke-Row 'MI-12' {
    $rc = Invoke-Msi '/i' $Msi (Log 'mi12-old')
    Assert-That ($rc -ne 0) 'installing the oldest version over a newer one succeeded'
    $rc = Invoke-Msi '/i' $Newer1 (Log 'mi12-mid')
    Assert-That ($rc -ne 0) 'installing the middle version over a newer one succeeded'
    $t = (Get-ChildItem $logs -Filter '*mi12*.log' | ForEach-Object { Read-Text $_.FullName }) -join ''
    Assert-That ($t -like '*A newer version of Wasted Youth Tracker is already installed*') 'the downgrade message is not in the log'
    Assert-That (Test-SameVersion (Get-InstalledVersion) (Get-MsiProperty $Newer2 'ProductVersion')) "the installed version changed: [$(Get-InstalledVersion)], expected [$(Get-MsiProperty $Newer2 'ProductVersion')]"
}

# ---- offline removal, then the real removal ------------------------------------------------------
$product2 = Get-InstalledProductCode
$null = Invoke-Mock -Path '/_mock/uninstall-code' -Body @{ device_id = $id1; code = 'GOOD2-45678'; expires_in = 600 }
Invoke-Row 'MI-17' {
    $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'drop' }
    try { $rc = Invoke-Msi '/x' $product2 (Log 'mi17') @('UNINSTALL_CODE=GOOD2-45678') } finally { $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'ok' } }
    Assert-That ($rc -ne 0) 'the removal succeeded with the server unreachable (a bypass)'
    Assert-That ($null -ne (Get-WytService)) 'the service was removed while offline'
    $t = (Get-ChildItem $logs -Filter '*mi17*.log' | ForEach-Object { Read-Text $_.FullName }) -join ''
    Assert-That ($t -like '*cannot reach the server*') 'the log does not say the PC needs the server'
    "NOTE: offline refused; the second half (works again online) is MI-15"
}
Invoke-Row 'MI-15' {
    $rc = Invoke-Msi '/x' $product2 (Log 'mi15') @('UNINSTALL_CODE=GOOD2-45678')
    Assert-That ($rc -eq 0) "removal with a valid code exited with $rc"
    Assert-That (Wait-ServiceState 'Gone' 30) 'the service is still registered'
    Assert-That (-not (Test-Path $script:ProgramFiles)) 'files were left in Program Files'
    Assert-That (-not (Test-Path $dataKey) -and -not (Test-Path $dataToml)) 'device.key or service.toml were left'
    $d = @((Get-MockState).devices)[0]
    Assert-That ($d.uninstalled -and $d.revoked) 'the server did not mark the device uninstalled/revoked'
    Assert-NoSecret 'the uninstall code' @('GOOD2-45678') @($logs)
    "NOTE: removed with a code; device uninstalled and revoked on the server. Reuse of the code is covered by the mock and server tests, not re-run here"
}

# ---- start condition with an existing enrollment -------------------------------------------------
Reset-Machine
Invoke-Row 'MI-9' {
    $tok = New-MockToken
    $rc = Invoke-Msi '/i' $Msi (Log 'mi9-first') @("SERVER=$server", "ENROLL_TOKEN=$tok")
    Assert-That ($rc -eq 0) "first install exited with $rc"
    $saveDir = Join-Path $env:TEMP 'wyt-saved'
    New-Item -ItemType Directory -Force $saveDir | Out-Null
    Stop-Service $script:Svc -Force; $null = Wait-ServiceState 'Stopped' 10
    Copy-Item $dataToml, $dataKey $saveDir
    $id = Get-DeviceId
    $null = Invoke-Mock -Path '/_mock/uninstall-code' -Body @{ device_id = $id; code = 'NINE9-56789'; expires_in = 600 }
    $rc = Invoke-Msi '/x' (Get-InstalledProductCode) (Log 'mi9-remove') @('UNINSTALL_CODE=NINE9-56789')
    Assert-That ($rc -eq 0) "removal exited with $rc"
    # The manual row keeps service.toml on a PC that "still has" it; the removal deletes it, so put it back.
    New-Item -ItemType Directory -Force $script:DataDir | Out-Null
    Copy-Item (Join-Path $saveDir '*') $script:DataDir
    $rc = Invoke-Msi '/i' $Msi (Log 'mi9-second')
    Assert-That ($rc -eq 0) "second install (no token) exited with $rc"
    Assert-That (Wait-ServiceState 'Running' 30) 'the service was not started on a PC that already has service.toml'
    Remove-Item -Recurse -Force $saveDir
    "NOTE: service.toml restored by the script after the removal (see the row text); confirms the WYT_ENROLLED search"
}
Invoke-Row 'MI-24' {
    Stop-Service $script:Svc -Force; $null = Wait-ServiceState 'Stopped' 10
    Remove-Item -Recurse -Force $script:DataDir
    $rc = Invoke-Msi '/fa' $Msi (Log 'mi24')
    Assert-That ($rc -eq 0) "repair exited with $rc"
    Assert-That (Test-Path $script:DataDir) 'the data directory was not recreated'
    Assert-AdminsAndSystemOnly $script:DataDir
}

# ---- final clean-up, signing, rows that cannot run here ------------------------------------------
$null = Remove-Product
Invoke-Row 'MI-20' {
    $sig = Get-AuthenticodeSignature $Msi
    if ($sig.Status -eq 'NotSigned') { throw 'SKIP: the CI build is UNSIGNED (no signing secrets); sign and re-run to check' }
    Assert-That ($sig.Status -eq 'Valid') "signature status $($sig.Status)"
    Assert-That ($null -ne $sig.TimeStamperCertificate) 'the signature has no timestamp'
    "NOTE: MSI only; the exes and the DLL are signed by the same script"
}
Skip-Rows @('MI-7') 'needs a reboot without a logged-on user'
Skip-Rows @('MI-13') 'needs a helper dialog open in an interactive session'
Skip-Rows @('MI-19') 'needs a standard-user logon and a UAC prompt'
Skip-Rows @('MI-21') 'Defender on a fresh VM with the signed MSI; the runner is not that machine'
Skip-Rows @('MI-26', 'MI-27', 'MI-28', 'MI-29', 'MI-30', 'MI-31', 'MI-32', 'MI-33', 'MI-35', 'MI-36', 'MI-37', 'MI-38', 'MI-39', 'MI-40') 'wizard and dialog rows need an interactive desktop'
Stop-Mock
Write-Summary 'MSI checks'

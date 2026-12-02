# SV-1..9, SV-12, SV-10 (part), OF-1/2/3/7 and the skip list of rows that need a desktop.
# Runs wyt-service.exe (enroll and --console) against the mock server on a hosted runner.
#
#   ./ci/service-checks.ps1 -Service <wyt-service.exe> -MockExe <wyt-mockserver.exe>
#
# Needs an elevated shell on a PC without Wasted Youth Tracker: it enrolls into the real
# %ProgramData%\WYT (SV-1) and deletes it again at the end. Run it BEFORE msi-checks.ps1.
param(
    [Parameter(Mandatory)] [string] $Service,
    [string] $MockExe = $env:WYT_MOCK_EXE
)
. "$PSScriptRoot\lib.ps1"
$Service = (Resolve-Path $Service).Path
$null = Start-Mock -Exe $MockExe
$server = $script:MockUrl
$work = Join-Path (Split-Path -Parent $script:ResultsFile) 'svc-work'
New-Item -ItemType Directory -Force $work | Out-Null
$keyFile = Join-Path $script:DataDir 'device.key'
$tomlFile = Join-Path $script:DataDir 'service.toml'
Remove-Item -Recurse -Force $script:DataDir -ErrorAction SilentlyContinue
Remove-Item Env:\WYT_DATA_DIR -ErrorAction SilentlyContinue

# wyt-service enroll; returns exit code and combined output. $DataDir $null = the real %ProgramData%\WYT.
function Invoke-Enroll {
    param([string] $Token, [string] $DataDir = $null, [string] $TokenFile)
    if ($DataDir) { $env:WYT_DATA_DIR = $DataDir } else { Remove-Item Env:\WYT_DATA_DIR -ErrorAction SilentlyContinue }
    try {
        Set-Content -Path $TokenFile -Value $Token -NoNewline
        $o = Join-Path $work ('enroll-' + (Get-Random) + '.txt')
        $p = Start-Process $Service -ArgumentList 'enroll', '--server', $server, '--token-file', "`"$TokenFile`"" `
            -Wait -PassThru -WindowStyle Hidden -RedirectStandardOutput $o -RedirectStandardError "$o.err"
        [pscustomobject]@{ Code = $p.ExitCode; Output = ((Read-Text $o) + (Read-Text "$o.err")) }
    } finally { Remove-Item Env:\WYT_DATA_DIR -ErrorAction SilentlyContinue }
}

$tokFile = Join-Path $work 'token.txt'
$tok1 = New-MockToken
$e1 = Invoke-Enroll $tok1 -TokenFile $tokFile

Invoke-Row 'SV-1' {
    Assert-That ($e1.Code -eq 0) "enroll exited with $($e1.Code): $($e1.Output)"
    Assert-That (Test-Path $keyFile) "$keyFile was not created"
}
Invoke-Row 'SV-2' {
    Assert-AdminsAndSystemOnly $script:DataDir
    Assert-AdminsAndSystemOnly $keyFile
    "NOTE: Get-Acl on the folder and the key (SYSTEM and Administrators full control, inheritance blocked on the folder)"
}
$user = $null
try { $user = New-StandardUser } catch { $userErr = $_.Exception.Message }
Invoke-Row 'SV-3' {
    if (-not $user) { throw "SKIP: cannot create a local user: $userErr" }
    $r1 = Test-UserCanRead $user $keyFile
    $r2 = Test-UserCanRead $user $tomlFile
    Assert-That ($r1 -eq 'denied') "a standard user could read device.key ($r1)"
    Assert-That ($r2 -eq 'denied') "a standard user could read service.toml ($r2)"
}
Invoke-Row 'SV-4' {
    $blob = [IO.File]::ReadAllBytes($keyFile)
    Assert-That ($blob.Length -ge 100) "device.key is $($blob.Length) bytes, a DPAPI blob has 100+"
    $plain = Unprotect-Machine $blob
    Assert-That ($null -ne $plain) 'device.key is not a DPAPI blob that LocalMachine scope can open'
    Assert-That ($plain.Length -eq 32) "the decrypted key is $($plain.Length) bytes, expected the 32-byte seed"
    $s = [Text.Encoding]::Latin1.GetString($blob)
    Assert-That ($s.IndexOf([Text.Encoding]::Latin1.GetString($plain), [StringComparison]::Ordinal) -lt 0) 'the raw seed appears in the file'
    throw "PARTIAL: $($blob.Length)-byte DPAPI blob, opens with machine scope here and holds a 32-byte seed that is not in the file in clear; 'does not decrypt on another machine' needs a second PC"
}
Invoke-Row 'SV-5' {
    Assert-That (-not (Test-Path $tokFile)) 'the token file was not deleted after the successful enroll'
    $before = @((Get-MockState).tokens | Where-Object used).Count
    $t2 = New-MockToken
    $r = Invoke-Enroll $t2 -TokenFile $tokFile
    Assert-That ($r.Code -ne 0) 'a second enroll succeeded'
    Assert-That ($r.Output -match 'already enrolled') "no 'already enrolled' message: $($r.Output)"
    Assert-That (@((Get-MockState).tokens | Where-Object used).Count -eq $before) 'the second enroll used up a token'
    Assert-That (@((Get-MockState).devices).Count -eq 1) 'a second device was created'
}
Invoke-Row 'SV-6' {
    $d = @((Get-MockState).devices)
    Assert-That ($d.Count -eq 1 -and $d[0].enrolled) 'the server does not list exactly one enrolled device'
    Assert-That ($d[0].name -eq $env:COMPUTERNAME) "device name '$($d[0].name)', expected $env:COMPUTERNAME"
    Assert-That ((Get-DeviceId) -eq $d[0].id) 'service.toml device_id differs from the server'
    $hits = @(Find-Secret $tok1 @($script:DataDir, $work, "$env:TEMP\*.log"))
    Assert-That ($hits.Count -eq 0) "the token is on disk in: $($hits -join ', ')"
}
Invoke-Row 'SV-7' {
    $d = Join-Path $work 'bad'; New-Item -ItemType Directory -Force $d | Out-Null
    $reuse = Invoke-Enroll $tok1 -DataDir $d -TokenFile $tokFile
    Assert-That ($reuse.Code -ne 0 -and $reuse.Output -match 'token_invalid') "reused token: $($reuse.Output)"
    $old = New-MockToken -ExpiresIn -60
    Remove-Item -Recurse -Force $d; New-Item -ItemType Directory -Force $d | Out-Null
    $exp = Invoke-Enroll $old -DataDir $d -TokenFile $tokFile
    Assert-That ($exp.Code -ne 0 -and $exp.Output -match 'token_expired') "expired token: $($exp.Output)"
    Assert-That (-not (Test-Path (Join-Path $d 'device.key'))) 'a device.key was written for a rejected token'
}

# ---- signed requests through --console (the real account SID of this process) -------------------
$devId = Get-DeviceId
function Test-Console {
    param([int] $Seconds, [int] $From)
    $r = Invoke-Console $Service $script:DataDir $Seconds
    $r | Add-Member -NotePropertyName Requests -NotePropertyValue (Get-MockRequests $From) -PassThru
}
Invoke-Row 'SV-8' {
    $from = Get-MockCount
    $r = Test-Console 40 $from
    $cfg = @($r.Requests | Where-Object { $_.path -eq '/v1/config' -and $_.status -eq 200 -and $_.device -eq $devId })
    $rx = @($r.Requests | Where-Object { $_.path -eq '/v1/rx' -and $_.status -eq 200 -and $_.device -eq $devId })
    Assert-That $r.Alive 'the console run ended by itself'
    Assert-That ($cfg.Count -ge 1) "no signed /v1/config answered 200 ($(@($r.Requests).Count) requests seen)"
    Assert-That ($rx.Count -ge 1) 'no signed /v1/rx answered 200'
    $bad = @($r.Requests | Where-Object { $_.error -in 'bad_signature', 'nonce_replayed', 'timestamp_out_of_window', 'signature_malformed' })
    Assert-That ($bad.Count -eq 0) "the server rejected requests: $(($bad | ForEach-Object { $_.error }) -join ', ')"
    "NOTE: $($cfg.Count) config and $($rx.Count) rx requests accepted in 40 s"
}
Invoke-Row 'SV-9' {
    $null = Invoke-Mock -Path '/_mock/clock' -Body @{ offset = 600 }
    try { $from = Get-MockCount; $r = Test-Console 45 $from } finally { $null = Invoke-Mock -Path '/_mock/clock' -Body @{ offset = 0 } }
    $reqs = @($r.Requests)
    $first = $reqs | Select-Object -First 1
    Assert-That ($first -and $first.error -eq 'timestamp_out_of_window') "the first request was not rejected as out of window ($($first.error))"
    $later = @($reqs | Select-Object -Skip 1 | Where-Object { $_.status -eq 200 })
    Assert-That ($later.Count -ge 1) 'the client did not correct its clock and carry on'
    "NOTE: the server clock was set 10 minutes ahead instead of changing this runner's clock (same protocol effect)"
}
Invoke-Row 'SV-12' {
    $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'hang' }
    try { $r = Invoke-Console $Service $script:DataDir 50 } finally { $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'ok' } }
    Assert-That $r.Alive 'the loop stopped while the server was hanging'
    $log = Read-Text $r.Log
    Assert-That ($log -match '(?i)(config fetch|rx) for .* failed') 'no request failure was logged within 50 s'
    throw 'PARTIAL: the 20 s request timeout and the running loop are verified; "nothing is closed during the first 60 s" needs a real window to close'
}

# ---- offline queue and limit cache (own enrollment in a temp data dir) --------------------------
# The real, locked-down %ProgramData%\WYT: a folder under WYT_DATA_DIR is the developer's own
# and is deliberately not locked down, so OF-2 (ACL of the queue file) needs the real one.
$of = $script:DataDir
$queue = Join-Path $of 'queue.bin'
$limits = Join-Path $of 'limits.bin'
Remove-Item $queue, $limits -Force -ErrorAction SilentlyContinue
$ofReady = (Test-Path $keyFile) -and ($null -ne (Get-DeviceId))
$eo = [pscustomobject]@{ Output = 'the enrollment of SV-1 is missing' }
# A window with a known title, to be sampled by the console run (needs a desktop; see OF-1's SKIP).
$title = 'SecretTitle123'
$formScript = "Add-Type -AssemblyName System.Windows.Forms; `$f = New-Object Windows.Forms.Form; `$f.Text = '$title'; `$f.Width = 300; `$f.Height = 120; `$f.Show(); [Windows.Forms.Application]::Run(`$f)"
$form = $null
try { $form = Start-Process pwsh -ArgumentList '-NoProfile', '-Command', $formScript -PassThru -WindowStyle Minimized } catch { }
Start-Sleep -Seconds 3
if ($ofReady) {
    $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'drop' }   # the server is down
    $null = Invoke-Console $Service $of 40
}
$queueVisible = $false
if ($ofReady -and (Test-Path $queue)) {
    $plain = Unprotect-Machine ([IO.File]::ReadAllBytes($queue))
    if ($plain) { $queueVisible = [Text.Encoding]::Latin1.GetString($plain).Contains($title) -or [Text.Encoding]::Unicode.GetString($plain).Contains($title) }
}
Invoke-Row 'OF-1' {
    Assert-That $ofReady "could not enroll for the offline rows: $($eo.Output)"
    if (-not (Test-Path $queue)) { throw 'SKIP: no queue.bin was written while the server was down (no samples were queued: no window visible to this session?)' }
    if (-not $queueVisible) { throw "SKIP: the test window '$title' was not sampled on this runner (no interactive desktop?), so there is no positive control; queue.bin exists ($((Get-Item $queue).Length) bytes)" }
    foreach ($f in $queue, $limits) {
        if (-not (Test-Path $f)) { continue }
        $b = [IO.File]::ReadAllBytes($f)
        foreach ($enc in [Text.Encoding]::Latin1, [Text.Encoding]::Unicode, [Text.Encoding]::UTF8) {
            Assert-That (-not $enc.GetString($b).Contains($title)) "$(Split-Path -Leaf $f) contains the title in clear"
        }
    }
    "NOTE: the title is in the decrypted queue (positive control) and in neither file as stored"
}
Invoke-Row 'OF-2' {
    if (-not (Test-Path $queue)) { throw 'SKIP: no queue.bin was written (no samples queued)' }
    Assert-AdminsAndSystemOnly $queue
    if (Test-Path $limits) { Assert-AdminsAndSystemOnly $limits }
    if (-not $user) { throw 'PARTIAL: ACL verified; no standard user could be created to try opening the file' }
    $r = Test-UserCanRead $user $queue
    Assert-That ($r -eq 'denied') "a standard user could read queue.bin ($r)"
}
Invoke-Row 'OF-3' {
    if (-not (Test-Path $queue)) { throw 'SKIP: nothing was queued during the outage' }
    $size0 = (Get-Item $queue).Length
    $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'ok' }
    $from = Get-MockCount
    $r = Invoke-Console $Service $of 40
    $reqs = @(Get-MockRequests $from)
    $log = Read-Text $r.Log
    Assert-That ($log -match 'sent \d+ queued sample') 'the log does not say "sent N queued sample(s)"'
    Assert-That (@($reqs | Where-Object { $_.path -eq '/v1/rx' -and $_.status -eq 200 }).Count -ge 1) 'no /v1/rx was accepted after the outage'
    throw "PARTIAL: queue ($size0 bytes) flushed after a 40 s outage, accepted by the server, log line present; the 5-minute outage, the dashboard times and the empty queue state are not checked"
}
Invoke-Row 'OF-7' {
    Assert-That $ofReady 'no enrollment for this row'
    $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'drop' }
    try {
        foreach ($f in $queue, $limits) {
            $b = New-Object byte[] 400
            [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b)
            [IO.File]::WriteAllBytes($f, $b)
        }
        $r = Invoke-Console $Service $of 25
    } finally { $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'ok' } }
    $log = Read-Text $r.Log
    Assert-That $r.Alive 'the service stopped on files that are not DPAPI blobs'
    # Random bytes are not a DPAPI blob at all, so the file is "unreadable"; "corrupt" is the
    # wording for a valid DPAPI blob whose content is not a queue (second half).
    Assert-That ($log -match 'offline queue unreadable, starting empty') "the log does not say the queue is unreadable (log tail: $((($log -split "`n") | Select-Object -Last 5) -join ' | '))"
    Assert-That ($log -match 'limit cache unreadable, ignoring it') 'the log does not say the limit cache is unreadable'
    $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'drop' }
    try {
        Add-Type -AssemblyName System.Security
        foreach ($f in $queue, $limits) {
            $junk = [Text.Encoding]::UTF8.GetBytes('this is not json')
            [IO.File]::WriteAllBytes($f, [Security.Cryptography.ProtectedData]::Protect($junk, $null, [Security.Cryptography.DataProtectionScope]::LocalMachine))
        }
        $r = Invoke-Console $Service $of 25
    } finally { $null = Invoke-Mock -Path '/_mock/net' -Body @{ mode = 'ok' } }
    $log = Read-Text $r.Log
    Assert-That $r.Alive 'the service stopped on a DPAPI blob that is not a queue'
    Assert-That ($log -match 'offline queue is corrupt, starting empty') 'the log does not say the queue is corrupt'
    Assert-That ($log -match 'limit cache is corrupt, ignoring it') 'the log does not say the limit cache is corrupt'
}
if ($form -and -not $form.HasExited) { $form.Kill() }

# ---- revoked device (last: the device is dead afterwards) ----------------------------------------
Invoke-Row 'SV-10' {
    $null = Invoke-Mock -Path '/_mock/revoke' -Body @{ device_id = $devId }
    $from = Get-MockCount
    $r = Test-Console 40 $from
    $rev = @($r.Requests | Where-Object { $_.error -eq 'device_revoked' })
    Assert-That $r.Alive 'the client stopped after being revoked'
    Assert-That ($rev.Count -ge 2) "the client did not keep retrying ($($rev.Count) revoked answers)"
    throw "PARTIAL: $($rev.Count) rejected requests, the client kept retrying and logged; 'closes windows once two failures and 60 s have passed' needs a window (core unit tests cover the rule)"
}

# ---- clean up and the rows that cannot run here --------------------------------------------------
if ($user) { Remove-LocalUser -Name $user.Name -ErrorAction SilentlyContinue }
Stop-Mock
Remove-Item -Recurse -Force $script:DataDir -ErrorAction SilentlyContinue

$desktop = 'needs an interactive desktop (windows, input, dialogs) that a hosted runner does not have'
Skip-Rows @('WE-1', 'WE-2', 'WE-3', 'WE-4', 'WE-5', 'FG-1', 'FG-2', 'CL-1', 'CL-2', 'CL-3', 'CL-4', 'CL-5', 'PK-1', 'PK-2', 'PK-3', 'PK-4', 'PK-5', 'WP-1', 'WP-2', 'WP-3', 'WP-4', 'WP-5', 'HN-1', 'HN-2') $desktop
Skip-Rows @('UI-1', 'UI-2', 'UI-3', 'UI-4', 'UI-5', 'UI-6', 'UI-7', 'UI-8', 'UI-9', 'UI-10', 'UI-11', 'UI-12') $desktop
Skip-Rows @('SV-11') 'the mock speaks plain HTTP; Windows root-store trust of a private CA is not exercised'
Skip-Rows @('SV-15') 'needs a reboot'
Skip-Rows @('SV-16', 'SV-17', 'SV-18', 'SV-20', 'SV-21') 'needs a logged-on interactive user session (helper) with windows'
Skip-Rows @('SV-19') 'needs the helper account in the service loop; a console run could, but the interval change is not asserted yet'
Skip-Rows @('SV-22', 'SV-23', 'SV-24') 'needs standby or hibernate'
Skip-Rows @('HI-2') 'needs a second PC on the network'
Skip-Rows @('HI-4', 'HI-5', 'HI-6', 'HI-7', 'HI-8', 'HI-9', 'HI-10', 'HI-11', 'HI-12', 'HI-13', 'HI-14', 'HI-15', 'HI-16', 'HI-17', 'HI-18', 'HI-19', 'HI-20', 'HI-21', 'HI-22') 'needs one or more interactive logon sessions (console, RDP, fast user switching)'
Skip-Rows @('OF-4') 'needs a reboot'
Skip-Rows @('OF-5', 'OF-6') 'needs a real window of a child session to be closed from the cache'
Skip-Rows @('OF-8') 'needs two MSI versions with a queue in between; the upgrade path itself is MI-10'
Skip-Rows @('OF-9') 'needs standby'
Write-Summary 'Service, enrollment and offline checks'

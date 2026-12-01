# Merge result files (lines "MI-4 PASS|FAIL|SKIP reason", see lib.ps1) into the Result column of
# docs/client-parity.md.
#
#   ./ci/merge-results.ps1 -Results ci-results/*.txt -Label "CI run 123 (windows-2025)"
#   ./ci/merge-results.ps1 -Results results.txt -Checklist docs/client-parity.md -WhatIf   # preview
#
# Rules:
#   PASS            -> "PASS (CI <label>) - note"
#   FAIL            -> "FAIL (CI <label>): reason"
#   SKIP partial: x -> "CI partial (<label>): x"   (the row is NOT signed off, a human finishes it)
#   other SKIP      -> the cell is left alone
# A Result cell that already holds a human entry (anything not starting with "PASS (CI", "FAIL (CI"
# or "CI partial") is never overwritten, unless -Force. The file is edited in place (UTF-8, LF kept).
[CmdletBinding(SupportsShouldProcess)]
param(
    [Parameter(Mandatory)] [string[]] $Results,
    [string] $Checklist = (Join-Path $PSScriptRoot '..\..\docs\client-parity.md'),
    [string] $Label = ('CI ' + (Get-Date -Format 'yyyy-MM-dd')),
    [switch] $Force
)
$ErrorActionPreference = 'Stop'

$map = @{}
foreach ($f in $Results) {
    foreach ($file in @(Get-ChildItem -Path $f -File)) {
        foreach ($l in Get-Content -LiteralPath $file.FullName) {
            if ($l -match '^(?<id>[A-Z]{2}-\d+) (?<st>PASS|FAIL|SKIP)(?: (?<note>.*))?$') {
                $map[$Matches.id] = [pscustomobject]@{ Status = $Matches.st; Note = $Matches['note'] }
            }
        }
    }
}
if ($map.Count -eq 0) { throw 'no result lines found' }

$path = (Resolve-Path $Checklist).Path
$raw = [IO.File]::ReadAllText($path)
$eol = if ($raw.Contains("`r`n")) { "`r`n" } else { "`n" }
$lines = $raw -split "`r?`n"
$seen = @{}
$written = 0; $kept = 0
$rowRe = '^(?<head>\|\s*(?<id>[A-Z]{2}-\d+)\s*\|.*\|)(?<cell>[^|]*)\|\s*$'
for ($i = 0; $i -lt $lines.Count; $i++) {
    if ($lines[$i] -notmatch $rowRe) { continue }
    $id = $Matches['id']; $head = $Matches['head']; $cell = $Matches['cell'].Trim()
    if (-not $map.ContainsKey($id)) { continue }
    $seen[$id] = $true
    $r = $map[$id]
    $new = switch ($r.Status) {
        'PASS' { "PASS ($Label)" + $(if ($r.Note) { " - $($r.Note)" }) }
        'FAIL' { "FAIL ($Label): $($r.Note)" }
        'SKIP' { if ($r.Note -like 'partial:*') { "CI partial ($Label): " + $r.Note.Substring(8).Trim() } }
    }
    if (-not $new) { continue }
    $new = $new -replace '\|', '/'
    $isCi = $cell -eq '' -or $cell -match '^(PASS \(CI|FAIL \(CI|CI partial)'
    if (-not $isCi -and -not $Force) { $kept++; Write-Host "kept the human entry of $id"; continue }
    $lines[$i] = $head + ' ' + $new + ' |'
    $written++
}
$unknown = @($map.Keys | Where-Object { -not $seen.ContainsKey($_) } | Sort-Object)
if ($unknown.Count) { Write-Warning "ids in the results but not in the checklist: $($unknown -join ', ')" }
if ($PSCmdlet.ShouldProcess($path, "write $written results")) {
    [IO.File]::WriteAllText($path, ($lines -join $eol), (New-Object Text.UTF8Encoding($false)))
}
$c = @{ PASS = 0; FAIL = 0; SKIP = 0 }
foreach ($v in $map.Values) { $c[$v.Status]++ }
Write-Host "merged: $written row(s) written, $kept human entr$(if ($kept -eq 1) {'y'} else {'ies'}) kept; results: $($c.PASS) PASS, $($c.FAIL) FAIL, $($c.SKIP) SKIP"

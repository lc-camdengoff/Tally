# Tally desktop sync for Windows: keeps a folder with every session saved to
# your filmmaking account, as Resolve EDL, CSV and text list. Started at
# sign-in by a shortcut in your Startup folder (see install-win.ps1); checks
# once a minute and fetches only sessions that changed.
#
# Each session gets a folder of its own, inside a folder per Tally folder.
# Never deletes your files: a session deleted in Tally keeps its files here. A
# renamed session or folder moves the files this made for it.
#
# Settings are in config.json beside it (server, key, folder); what it has
# fetched is in state, a line per session: id TAB rev TAB path. The log is
# sync.log.

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'   # Windows PowerShell's progress bar slows every download
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$log = Join-Path $here 'sync.log'
$statePath = Join-Path $here 'state'
$exts = @('edl', 'csv', 'txt')
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

function Write-Log([string] $message) {
    try {
        if ((Test-Path $log) -and (Get-Item $log).Length -gt 200KB) {
            Get-Content $log -Tail 1000 | Set-Content "$log.tmp"; Move-Item -Force "$log.tmp" $log
        }
        Add-Content -Path $log -Value ('{0} {1}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $message)
    } catch { }
}

$cfg = Get-Content (Join-Path $here 'config.json') -Raw | ConvertFrom-Json
$headers = @{ Authorization = "Bearer $($cfg.key)" }

# Fetch sync.php?QUERY into OUTFILE. Returns the HTTP status, or 0 with no connection.
function Get-Tally([string] $query, [string] $outFile) {
    try {
        Invoke-WebRequest -UseBasicParsing -Uri ($cfg.server + 'sync.php?' + $query) -Headers $headers `
            -UserAgent 'TallySync/1 (Windows)' -TimeoutSec 60 -OutFile $outFile
        return 200
    } catch {
        $r = $_.Exception.Response
        if ($r -ne $null -and $r.StatusCode -ne $null) { return [int] $r.StatusCode }
        return 0
    }
}

function Sync-Once {
    $work = Join-Path $here 'work'
    if (Test-Path $work) { Remove-Item -Recurse -Force $work }
    New-Item -ItemType Directory -Force -Path $work | Out-Null
    try {
        $listFile = Join-Path $work 'list'
        $code = Get-Tally 'action=list' $listFile
        if ($code -eq 401) { Write-Log 'This computer was disconnected from Tally. Set it up again on Desktop sync.'; return 'stop' }
        if ($code -eq 403) { Write-Log 'Your account no longer has access to Tally.'; return 'stop' }
        if ($code -eq 0) { return 'offline' }
        if ($code -ne 200) { Write-Log "The server answered $code. Trying again next minute."; return 'error' }
        $lines = [IO.File]::ReadAllLines($listFile)
        if ($lines.Count -eq 0 -or $lines[0] -ne 'tally-sync 1') { Write-Log "The server's answer wasn't a session list."; return 'error' }

        New-Item -ItemType Directory -Force -Path $cfg.folder | Out-Null
        # Ids differ by case alone, so not @{}, which doesn't tell those apart.
        $state = New-Object System.Collections.Hashtable ([StringComparer]::Ordinal)
        if (Test-Path -LiteralPath $statePath) {
            foreach ($line in [IO.File]::ReadAllLines($statePath)) {
                $f = $line -split "`t"
                if ($f.Count -eq 3) { $state[$f[0]] = [pscustomobject] @{ rev = $f[1]; path = $f[2] } }
            }
        }
        $rows = @($lines | Select-Object -Skip 1 | Where-Object { $_ -ne '' } | ForEach-Object { , ($_ -split "`t") })
        $paths = @{}
        foreach ($row in $rows) { if ($row.Count -eq 3) { $paths[$row[2].ToLowerInvariant()] = $true } }
        $next = New-Object System.Collections.Generic.List[string]
        $added = 0

        foreach ($row in $rows) {
            if ($row.Count -ne 3) { continue }
            $rev = $row[0]; $id = $row[1]; $path = $row[2]
            # Only ids and paths the server makes: letters, digits, _ and -, one folder deep.
            if ($id -notmatch '^[A-Za-z0-9_-]+$' -or $rev -notmatch '^[0-9]+$' -or $path -notmatch '^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)?$') { continue }
            $old = $state[$id]
            # Each session has a folder of its own, named like its files, inside its Tally folder's:
            # path "Easter/Interview_A" is Easter\Interview_A\Interview_A.edl.
            $dir = Join-Path $cfg.folder ($path -replace '/', '\')
            $base = Join-Path $dir ($path -replace '^.*/', '')
            if ($old -ne $null -and "$($old.rev)" -eq $rev -and $old.path -eq $path) {
                $have = $true
                foreach ($ext in $exts) { if (-not (Test-Path -LiteralPath "$base.$ext")) { $have = $false } }
                if ($have) { $next.Add("$id`t$($old.rev)`t$($old.path)"); continue }
            }
            $ok = $true
            foreach ($ext in $exts) {
                if ((Get-Tally "action=file&id=$id&fmt=$ext" (Join-Path $work "$id.$ext")) -ne 200) { $ok = $false; break }
            }
            if (-not $ok) {
                if ($old -ne $null) { $next.Add("$id`t$($old.rev)`t$($old.path)") }   # keep what we had; try again next minute
                continue
            }
            New-Item -ItemType Directory -Force -Path $dir | Out-Null
            foreach ($ext in $exts) { Move-Item -Force -LiteralPath (Join-Path $work "$id.$ext") -Destination "$base.$ext" }
            # Renamed: take away the files this made under the old name, unless another session has it now.
            if ($old -ne $null -and $old.path -and $old.path -ne $path -and -not $paths.ContainsKey($old.path.ToLowerInvariant())) {
                $oldDir = Join-Path $cfg.folder ($old.path -replace '/', '\')
                $oldBase = Join-Path $oldDir ($old.path -replace '^.*/', '')
                foreach ($ext in $exts) { Remove-Item -Force -ErrorAction SilentlyContinue -LiteralPath "$oldBase.$ext" }
                # Its folder too, and its Tally folder's, once they're empty; never anything else.
                foreach ($d in @($oldDir, (Split-Path -Parent $oldDir))) {
                    if ($d.TrimEnd('\') -eq $cfg.folder.TrimEnd('\')) { break }
                    if ((Test-Path -LiteralPath $d) -and -not (Get-ChildItem -LiteralPath $d -Force)) {
                        Remove-Item -Force -ErrorAction SilentlyContinue -LiteralPath $d
                    } else { break }
                }
            }
            $next.Add("$id`t$rev`t$path")
            if ($old -eq $null) { $added++ }
        }

        [IO.File]::WriteAllLines("$statePath.tmp", $next.ToArray())
        Move-Item -Force -LiteralPath "$statePath.tmp" -Destination $statePath
        if ($added -gt 0) { Write-Log "$added new session(s)." }
        return 'ok'
    } finally {
        Remove-Item -Recurse -Force -ErrorAction SilentlyContinue $work
    }
}

if ($args -contains '-Once') { Sync-Once | Out-Null; return }
while ($true) {
    $result = 'error'
    try { $result = Sync-Once } catch { Write-Log ("Error: " + $_.Exception.Message) }
    if ($result -eq 'stop') { return }
    Start-Sleep -Seconds 60
}

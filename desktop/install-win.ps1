# Tally desktop sync - installer for Windows. install.php sends this with the
# server's address, this computer's key and tally-sync.ps1 filled in; it's run
# in PowerShell by the command on Desktop sync, in Tally:
#
#   irm '<install.php address>' | iex
#
# Files go to a Tally folder on the Desktop (or $env:TALLY_FOLDER). No admin
# rights needed: it starts from a shortcut in your own Startup folder.
#
# All in one block, so a dropped connection mid-download runs nothing, and
# "return", not "exit", so it never closes the window it was pasted into.

& {
    $ErrorActionPreference = 'Stop'
    $server = '__TALLY_SERVER__'
    $key = '__TALLY_KEY__'
    $app = Join-Path $env:LOCALAPPDATA 'Tally Sync'
    $folder = if ($env:TALLY_FOLDER) { $env:TALLY_FOLDER } else { Join-Path ([Environment]::GetFolderPath('Desktop')) 'Tally' }
    $startup = Join-Path ([Environment]::GetFolderPath('Startup')) 'Tally Sync.lnk'
    $script = Join-Path $app 'tally-sync.ps1'
    $ps = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    $runArgs = "-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$script`""
    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

    Write-Host 'Setting up Tally desktop sync...'
    New-Item -ItemType Directory -Force -Path $app, $folder | Out-Null

    # Set up here before: stop it, and disconnect its old key.
    Get-CimInstance Win32_Process -Filter "Name = 'powershell.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.CommandLine -like '*Tally Sync\tally-sync.ps1*' } |
        ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
    $configPath = Join-Path $app 'config.json'
    if (Test-Path -LiteralPath $configPath) {
        try {
            $old = Get-Content -LiteralPath $configPath -Raw | ConvertFrom-Json
            if ($old.key -and $old.key -ne $key) {
                Invoke-WebRequest -UseBasicParsing -Method Post -TimeoutSec 20 -Uri ($server + 'sync.php?action=disconnect') `
                    -Headers @{ Authorization = "Bearer $($old.key)" } | Out-Null
            }
        } catch { }
    }

    Set-Content -LiteralPath $script -Encoding UTF8 -Value @'
__TALLY_SYNC_SCRIPT__
'@
    @{ server = $server; key = $key; folder = $folder } | ConvertTo-Json | Set-Content -LiteralPath $configPath -Encoding UTF8
    Remove-Item -Force -ErrorAction SilentlyContinue -LiteralPath (Join-Path $app 'state'), (Join-Path $app 'sync.log')

    Set-Content -LiteralPath (Join-Path $app 'uninstall.ps1') -Encoding UTF8 -Value @'
# Stops Tally desktop sync on this PC and disconnects it. Your Tally folder is kept.
# Run: powershell -ExecutionPolicy Bypass -File "$env:LOCALAPPDATA\Tally Sync\uninstall.ps1"
$app = Join-Path $env:LOCALAPPDATA 'Tally Sync'
Get-CimInstance Win32_Process -Filter "Name = 'powershell.exe'" -ErrorAction SilentlyContinue |
    Where-Object { $_.CommandLine -like '*Tally Sync\tally-sync.ps1*' } |
    ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
Remove-Item -Force -ErrorAction SilentlyContinue -LiteralPath (Join-Path ([Environment]::GetFolderPath('Startup')) 'Tally Sync.lnk')
try {
    $cfg = Get-Content -LiteralPath (Join-Path $app 'config.json') -Raw | ConvertFrom-Json
    Invoke-WebRequest -UseBasicParsing -Method Post -TimeoutSec 20 -Uri ($cfg.server + 'sync.php?action=disconnect') `
        -Headers @{ Authorization = "Bearer $($cfg.key)" } | Out-Null
} catch { }
Remove-Item -Recurse -Force -ErrorAction SilentlyContinue -LiteralPath $app
Write-Host 'Tally desktop sync is off, and this PC is disconnected. Your Tally folder is still there.'
'@

    # Starts with Windows, hidden, as you: no admin rights, nothing system-wide.
    $shell = New-Object -ComObject WScript.Shell
    $lnk = $shell.CreateShortcut($startup)
    $lnk.TargetPath = $ps
    $lnk.Arguments = $runArgs
    $lnk.WorkingDirectory = $app
    $lnk.WindowStyle = 7
    $lnk.Description = 'Tally desktop sync'
    $lnk.Save()

    # So Desktop sync lists this PC by its own name.
    try {
        Invoke-WebRequest -UseBasicParsing -Method Post -TimeoutSec 20 -Uri ($server + 'sync.php?action=hello') `
            -Headers @{ Authorization = "Bearer $key" } -Body @{ name = $env:COMPUTERNAME } | Out-Null
    } catch { }

    Write-Host 'Fetching your saved sessions...'
    & $ps -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $script -Once
    $log = Join-Path $app 'sync.log'
    if ((Test-Path -LiteralPath $log) -and (Select-String -LiteralPath $log -Pattern 'disconnected|access' -Quiet)) {
        Get-Content -LiteralPath $log -Tail 1 | Write-Host -ForegroundColor Yellow
    }
    Start-Process -FilePath $ps -ArgumentList $runArgs -WindowStyle Hidden -WorkingDirectory $app

    $state = Join-Path $app 'state'
    $n = if (Test-Path -LiteralPath $state) { @(Get-Content -LiteralPath $state).Count } else { 0 }
    Write-Host ''
    Write-Host "Done. $n session(s) are in $folder."
    Write-Host 'New and changed sessions arrive there within a minute, whenever this PC is on and you are signed in.'
    Write-Host "To stop: powershell -ExecutionPolicy Bypass -File `"$app\uninstall.ps1`""
    Start-Process explorer.exe -ArgumentList "`"$folder`""
}

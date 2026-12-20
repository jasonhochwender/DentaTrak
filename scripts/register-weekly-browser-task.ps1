# Registers the weekly isolated browser regression run as a Windows scheduled task.
# Run once per machine: powershell -File scripts/register-weekly-browser-task.ps1
# Remove: schtasks /delete /tn "DentaTrakBrowserRegressionWeekly" /f
#
# Schedule: Sundays 03:00 local. Runs whether or not a user is logged on would
# require stored credentials; instead this registers an interactive-token task
# (runs when the registering user is logged on - appropriate for a dev
# workstation scheduler; for unattended guarantees move execution to CI).
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent (Split-Path -Parent $PSCommandPath)
$bash = (Get-Command bash.exe -ErrorAction SilentlyContinue).Source
if (-not $bash) { $bash = 'C:\Program Files\Git\bin\bash.exe' }
if (-not (Test-Path $bash)) { throw "bash.exe not found - install Git for Windows or adjust" }

$taskName = 'DentaTrakBrowserRegressionWeekly'
$script = Join-Path $repo 'scripts\run-browser-lane-isolated.sh'
$action = New-ScheduledTaskAction -Execute $bash -Argument "-lc `"cd '$($repo -replace '\\','/')' && bash scripts/run-browser-lane-isolated.sh`""
$trigger = New-ScheduledTaskTrigger -Weekly -DaysOfWeek Sunday -At 03:00
$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Hours 4)

Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Settings $settings -Description 'Weekly isolated browser regression lane for DentaTrak (scratch DB, php -S, synthetic fixtures). Results in tests/.results/browser-weekly/.' -Force | Out-Null
Write-Output "registered: $taskName (Sundays 03:00, interactive token)"
Write-Output "verify:     schtasks /query /tn $taskName"
Write-Output "run now:    schtasks /run /tn $taskName"

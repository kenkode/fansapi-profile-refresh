# Runs every check from the brief and saves the output in .\evidence\
#
#   .\scripts\verify.ps1                 # everything (needs Redis running)
#   .\scripts\verify.ps1 -SkipWorkload   # tests and incident cases only (no Redis needed)
#
# Run from the project root. Start Redis first. The script starts and stops its own two workers.

param([switch]$SkipWorkload)

$ErrorActionPreference = 'Continue'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root
New-Item -ItemType Directory -Force -Path evidence | Out-Null

function Step($title) {
    Write-Host ''
    Write-Host ('=' * 70) -ForegroundColor Cyan
    Write-Host " $title" -ForegroundColor Cyan
    Write-Host ('=' * 70) -ForegroundColor Cyan
}

Step '0. Environment'
php artisan --version --no-ansi | Tee-Object evidence\0-environment.txt
php -r "echo 'PHP ' . PHP_VERSION . PHP_EOL;" | Tee-Object -Append evidence\0-environment.txt
php artisan config:clear --no-ansi | Out-Null

Step '1. Full test suite (fixed handler): should all pass'
php artisan test --colors=never 2>&1 | Tee-Object evidence\1-tests-fixed.txt
$fixedExit = $LASTEXITCODE

Step '2. Incident tests against the BROKEN handler: 7 should fail (the failing test before the fix)'
$env:REFRESH_HANDLER = 'legacy'
php artisan test --group=incident --colors=never 2>&1 | Tee-Object evidence\2-tests-legacy.txt
$legacyExit = $LASTEXITCODE
Remove-Item Env:REFRESH_HANDLER

Step '3. Incident cases, broken vs fixed side by side'
php artisan incident:reproduce --no-ansi 2>&1 | Tee-Object evidence\3-incident-reproduce.txt
$incidentExit = $LASTEXITCODE

if (-not $SkipWorkload) {
    Step '4. Workload: legacy, then fixed (two workers)'

    $ping = php artisan tinker --execute="echo Illuminate\Support\Facades\Redis::ping() ? 'ok' : 'no';" 2>&1
    if ("$ping" -notmatch 'ok|PONG|1') {
        Write-Host "Redis is not reachable. Start redis-server.exe and run again (or use -SkipWorkload)." -ForegroundColor Red
        exit 1
    }

    $workers = @()
    foreach ($n in 1, 2) {
        $workers += Start-Process php -ArgumentList 'artisan', 'queue:work', 'redis', '--queue=profiles', '--no-ansi' `
            -RedirectStandardOutput "evidence\worker-$n.log" -RedirectStandardError "evidence\worker-$n.err.log" `
            -WindowStyle Hidden -PassThru
    }
    Start-Sleep -Seconds 3

    try {
        php artisan profiles:workload --handler=legacy --no-ansi | Tee-Object evidence\4a-workload-legacy.txt
        php artisan profiles:wait --no-ansi
        php artisan profiles:report --no-ansi | Tee-Object -Append evidence\4a-workload-legacy.txt

        php artisan profiles:workload --handler=fixed --no-ansi | Tee-Object evidence\4b-workload-fixed.txt
        php artisan profiles:wait --no-ansi
        php artisan profiles:report --no-ansi | Tee-Object -Append evidence\4b-workload-fixed.txt
    }
    finally {
        $workers | ForEach-Object { Stop-Process -Id $_.Id -Force -ErrorAction SilentlyContinue }
    }

    $fails = (Select-String -Path evidence\worker-*.log -Pattern '\bFAIL\b' -ErrorAction SilentlyContinue | Measure-Object).Count
    "Worker jobs that ended in FAIL (exception): $fails" | Tee-Object evidence\4c-worker-failures.txt
}

Step 'Summary'
$summary = @(
    "Full suite (fixed):              " + ($(if ($fixedExit -eq 0) { 'PASS' } else { 'FAIL' })),
    "Incident tests on broken handler: " + ($(if ($legacyExit -ne 0) { 'FAILS as expected' } else { 'unexpectedly passed' })),
    "incident:reproduce (fixed 9/9):  " + ($(if ($incidentExit -eq 0) { 'PASS' } else { 'FAIL' }))
)
$summary | Tee-Object evidence\summary.txt
Write-Host ''
Write-Host 'Evidence saved in .\evidence\ - paste it into README section 5.' -ForegroundColor Green

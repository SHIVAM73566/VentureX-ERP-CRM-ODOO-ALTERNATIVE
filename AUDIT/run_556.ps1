# Run the targeted Phase 5 suite N times with truthful failure reporting.
# Usage:
#   powershell -NoProfile -ExecutionPolicy Bypass -File AUDIT\run_556.ps1
#   powershell -NoProfile -ExecutionPolicy Bypass -File AUDIT\run_556.ps1 -Runs 20
param(
    [int]$Runs = 556
)

$ErrorActionPreference = 'Continue'
Set-Location (Resolve-Path (Join-Path $PSScriptRoot '..')).Path

$log = "AUDIT\evidence\repeat_${Runs}_manual.log"
$outDir = 'AUDIT\evidence\run_logs'
New-Item -ItemType Directory -Force -Path $outDir | Out-Null
Set-Content -Path $log -Value "START runs=$Runs free_ram_gb=$([math]::Round((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory / 1MB, 2)) $(Get-Date -Format o)"

$fails = 0

for ($i = 1; $i -le $Runs; $i++) {
    $output = & php artisan test --filter="Phase5(Hardening|Verification)Test" --colors=never 2>&1
    $exit = $LASTEXITCODE

    if ($exit -ne 0) {
        $fails++
        Add-Content -Path $log -Value "FAIL iteration=$i exit=$exit $(Get-Date -Format o)"
        Add-Content -Path $log -Value "----- output for iteration $i -----"
        $output | Add-Content -Path $log
    }

    if ($i % 10 -eq 0) {
        Add-Content -Path $log -Value "PROGRESS iteration=$i failures=$fails"
    }
}

Add-Content -Path $log -Value "FINAL runs=$Runs failures=$fails $(Get-Date -Format o)"
Get-Content -Path $log

if ($fails -eq 0) {
    Write-Output "ALL $Runs PASSED"
    exit 0
}

Write-Output "$Runs RUNS COMPLETED WITH $fails FAILURE(S) - see $log"
exit 1

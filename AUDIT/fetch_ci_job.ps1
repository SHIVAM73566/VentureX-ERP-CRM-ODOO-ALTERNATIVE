param(
    [Parameter(Mandatory = $true)][string]$JobId,
    [int]$Tail = 250
)

$ErrorActionPreference = 'Stop'
$env:GIT_TERMINAL_PROMPT = '0'

$credInput = "protocol=https`nhost=github.com`n`n"
$cred = ($credInput | git credential fill 2>$null)
$token = ($cred | Select-String '^password=' | ForEach-Object { $_.Line.Substring(9) })
if ([string]::IsNullOrWhiteSpace($token)) { throw 'No stored GitHub credential found.' }

$out = Join-Path $env:TEMP "ci_job_$JobId.log"
$headers = @{
    Authorization          = "token $token"
    Accept                 = 'application/vnd.github+json'
    'X-GitHub-Api-Version' = '2022-11-28'
    'User-Agent'           = 'venturex-ci-reader'
}

Invoke-WebRequest -Uri "https://api.github.com/repos/SHIVAM73566/VentureX-ERP-CRM-ODOO-ALTERNATIVE/actions/jobs/$JobId/logs" -Headers $headers -OutFile $out -MaximumRedirection 5
"LOG_BYTES=$((Get-Item $out).Length)"

$lines = Get-Content $out
"LOG_LINES=$($lines.Count)"

# Find the MySQL step boundary and print from there to the end.
$start = ($lines | Select-String -Pattern 'MySQL 8 migration and tenant-isolation smoke test' | Select-Object -Last 1).LineNumber
if ($null -ne $start) {
    $from = [Math]::Max(0, $start - 1)
    "MYSQL_STEP_START_LINE=$start"
    $lines[$from..([Math]::Min($lines.Count - 1, $from + $Tail))] | ForEach-Object { $_ }
} else {
    "MYSQL_STEP_MARKER_NOT_FOUND"
    $lines | Select-Object -Last $Tail | ForEach-Object { $_ }
}

$ErrorActionPreference = 'Stop'
$env:GIT_TERMINAL_PROMPT = '0'
$credInput = "protocol=https`nhost=github.com`n`n"
$cred = ($credInput | git credential fill 2>$null)
$token = ($cred | Select-String '^password=' | ForEach-Object { $_.Line.Substring(9) })
if ([string]::IsNullOrWhiteSpace($token)) { throw 'No stored credential.' }
$out = Join-Path $env:TEMP 'ci_job_log.txt'
$headers = @{ Authorization = "token $token"; Accept = 'application/vnd.github+json'; 'User-Agent' = 'venturex-ci-reader' }
Invoke-WebRequest -Uri 'https://api.github.com/repos/SHIVAM73566/VentureX-ERP-CRM-ODOO-ALTERNATIVE/actions/jobs/145641958296/logs' -Headers $headers -OutFile $out -MaximumRedirection 5
"LOG_BYTES=$((Get-Item $out).Length)"
$matches = Select-String -Path $out -Pattern 'FAIL|FAILED|⨯|✗|Tests:\s|Failed asserting|There w|SQLSTATE|Fatal|Killed|PHPUnit|Assertion' | Select-Object -Last 80
"MATCH_LINES=$($matches.Count)"
$matches | ForEach-Object { $_.Line }

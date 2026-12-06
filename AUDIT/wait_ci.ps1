param(
    [Parameter(Mandatory = $true)][string]$RunId,
    [int]$TimeoutMinutes = 60
)

$ErrorActionPreference = 'Stop'
$env:GIT_TERMINAL_PROMPT = '0'

$repo = 'SHIVAM73566/VentureX-ERP-CRM-ODOO-ALTERNATIVE'
$out = 'C:\MY_ERP\AUDIT\evidence\ci_final_watch.txt'

$credInput = "protocol=https`nhost=github.com`n`n"
$cred = ($credInput | git credential fill 2>$null)
$token = ($cred | Select-String '^password=' | ForEach-Object { $_.Line.Substring(9) })
if ([string]::IsNullOrWhiteSpace($token)) { throw 'No stored GitHub credential found.' }

$headers = @{
    Authorization          = "token $token"
    Accept                 = 'application/vnd.github+json'
    'X-GitHub-Api-Version' = '2022-11-28'
    'User-Agent'           = 'venturex-ci-watch'
}

"CI_WATCH_STARTED=$([DateTime]::UtcNow.ToString('o')) RUN_ID=$RunId" | Out-File -FilePath $out -Encoding utf8
$deadline = (Get-Date).AddMinutes($TimeoutMinutes)

while ((Get-Date) -lt $deadline) {
    try {
        $run = Invoke-RestMethod -Uri "https://api.github.com/repos/$repo/actions/runs/$RunId" -Headers $headers
    } catch {
        Start-Sleep -Seconds 15
        continue
    }

    $status = $run.status
    $conclusion = $run.conclusion
    "POLL $([DateTime]::UtcNow.ToString('o')) status=$status conclusion=$conclusion" | Out-File -Append -FilePath $out -Encoding utf8

    if ($status -eq 'completed') {
        "RUN_COMPLETED conclusion=$conclusion head_sha=$($run.head_sha) html=$($run.html_url)" | Out-File -Append -FilePath $out -Encoding utf8
        $jobsResp = Invoke-RestMethod -Uri "https://api.github.com/repos/$repo/actions/runs/$RunId/jobs?per_page=50" -Headers $headers
        $anyFailed = $false
        foreach ($job in $jobsResp.jobs) {
            "JOB name='$($job.name)' conclusion=$($job.conclusion) id=$($job.id)" | Out-File -Append -FilePath $out -Encoding utf8
            foreach ($step in $job.steps) {
                if ($step.conclusion -eq 'failure') {
                    $anyFailed = $true
                    "  FAILED_STEP '$($step.name)' number=$($step.number)" | Out-File -Append -FilePath $out -Encoding utf8
                }
            }
        }
        if ($anyFailed) { "RESULT=FAILURE" | Out-File -Append -FilePath $out -Encoding utf8 }
        else { "RESULT=SUCCESS" | Out-File -Append -FilePath $out -Encoding utf8 }
        break
    }

    Start-Sleep -Seconds 20
}

if ((Get-Date) -ge $deadline) {
    "RESULT=TIMEOUT" | Out-File -Append -FilePath $out -Encoding utf8
}
"CI_WATCH_FINISHED=$([DateTime]::UtcNow.ToString('o'))" | Out-File -Append -FilePath $out -Encoding utf8

$ErrorActionPreference = 'Stop'
$env:GIT_TERMINAL_PROMPT = '0'

$credInput = "protocol=https`nhost=github.com`n`n"
$cred = ($credInput | git credential fill 2>$null)
$token = ($cred | Select-String '^password=' | ForEach-Object { $_.Line.Substring(9) })
if ([string]::IsNullOrWhiteSpace($token)) { throw 'No stored GitHub credential password found.' }

$headers = @{
    Authorization          = "token $token"
    Accept                 = 'application/vnd.github+json'
    'X-GitHub-Api-Version' = '2022-11-28'
    'User-Agent'           = 'venturex-release-bot'
}

$body = @{
    tag_name         = 'v1.3.2'
    name             = 'VentureX ERP & CRM Deploy v1.3.2'
    draft            = $false
    prerelease       = $false
    make_latest      = 'true'
    generate_release_notes = $true
} | ConvertTo-Json

try {
    $resp = Invoke-RestMethod -Method Post -Uri 'https://api.github.com/repos/SHIVAM73566/venturex-deploy-action/releases' -Headers $headers -Body $body -ContentType 'application/json'
    "RELEASE_CREATED=true"
    "RELEASE_ID=$($resp.id)"
    "RELEASE_TAG=$($resp.tag_name)"
    "RELEASE_URL=$($resp.html_url)"
} catch {
    $status = $null
    try { $status = $_.Exception.Response.StatusCode.value__ } catch {}
    "RELEASE_CREATED=false"
    "HTTP_STATUS=$status"
    "ERROR_MESSAGE=$($_.Exception.Message)"
}

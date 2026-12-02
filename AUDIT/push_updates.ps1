# Stage and push the audited VentureX updates safely.
# Run from anywhere; paths are derived from this script's location.
# This script deliberately excludes:
#   - real-looking AppSumo code CSVs (never publish redemption codes)
#   - AUDIT/backups (large backup ZIP)
#   - Python bytecode and transient 556 run logs
#   - release/venturex-deploy-action (pushed separately, it is its own repo)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
Set-Location $root

$excluded = @(
    '^appsumo_venturex_codes\.csv$',
    '^release/appsumo_venturex_codes\.csv$',
    '^AUDIT/backups/',
    '^AUDIT/__pycache__/',
    '^release/__pycache__/',
    '\.pyc$',
    '^AUDIT/evidence/run_logs/',
    '^AUDIT/evidence/repeat_556_partial_stopped\.log$',
    '^release/venturex-deploy-action(/|$)'
)

function Test-Excluded([string]$path) {
    foreach ($pattern in $excluded) {
        if ($path -match $pattern) { return $true }
    }
    return $false
}

# 1. Tracked modifications/deletions, excluding the nested Action repo.
git add -u -- . ':(exclude)release/venturex-deploy-action'

# 2. Untracked files, filtered explicitly.
$untracked = @(git ls-files --others --exclude-standard)
$added = 0
foreach ($path in $untracked) {
    if (Test-Excluded $path) {
        Write-Host "SKIP  $path"
        continue
    }
    git add -- $path
    $added++
}

$staged = @(git diff --cached --name-only)
Write-Host "STAGED_FILES=$($staged.Count) NEWLY_ADDED=$added"

# 3. Refuse to continue if any forbidden path or code CSV was staged.
$bad = @($staged | Where-Object { Test-Excluded $_ -or $_ -match '(?i)appsumo.*\.csv$' })
if ($bad.Count -gt 0) {
    Write-Error "Refusing to commit: forbidden staged paths: $($bad -join ', ')"
    exit 1
}

# 4. Commit only the reviewed set.
git commit -m 'fix(appsumo): expose dashboard redemption field and publish verified updates'

# 5. Push the application repository.
$env:GIT_TERMINAL_PROMPT = '0'
git push origin main
if ($LASTEXITCODE -ne 0) { Write-Error 'Application push failed'; exit $LASTEXITCODE }

# 6. Push the separate Marketplace Action repository.
Push-Location (Join-Path $root 'release/venturex-deploy-action')
try {
    git add -- README.md RELEASE_NOTES_v1.3.0_CORRECTED.md
    git commit -m 'docs: replace stale test claim with verified suite result'
    git push origin main
    if ($LASTEXITCODE -ne 0) { Write-Error 'Action push failed'; exit $LASTEXITCODE }
}
finally {
    Pop-Location
}

Write-Host 'PUSH_COMPLETE'

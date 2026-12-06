$ErrorActionPreference = 'Stop'

$root = 'C:\MY_ERP'
$actionRepo = Join-Path $root 'release\venturex-deploy-action'
$log = Join-Path $root 'AUDIT\evidence\phase5_6_finalize.txt'
$env:GIT_TERMINAL_PROMPT = '0'

function Step([string]$name) {
    "=== $name ===" | Out-File -Append -FilePath $log -Encoding utf8
}

function Run([string]$exe, [string[]]$arguments, [string]$workDir = $root) {
    Push-Location $workDir
    try {
        & $exe @arguments 2>&1 | Out-File -Append -FilePath $log -Encoding utf8
        $code = $LASTEXITCODE
        "exit=$code" | Out-File -Append -FilePath $log -Encoding utf8
        if ($code -ne 0) {
            throw "$exe exited with $code"
        }
    } finally {
        Pop-Location
    }
}

try {
    Step 'Resume: stage main repository changes'
    Run 'git' @('-C', $root, 'add', '-A')
    Run 'git' @('-C', $root, 'diff', '--cached', '--check')

    Step 'Resume: scan staged tracked files for secrets'
    Run 'python' @('AUDIT\scan_secrets.py')

    Step 'Resume: commit and push main repository'
    Run 'git' @('-C', $root, 'commit', '-m', 'feat: harden security, add Rust engine, and simplify first-run setup')
    Run 'git' @('-C', $root, 'push', 'origin', 'HEAD:main')

    Step 'Resume: commit and push GitHub Marketplace action repository'
    Run 'git' @('-C', $actionRepo, 'add', '-A')
    Run 'git' @('-C', $actionRepo, 'diff', '--cached', '--check')
    Run 'git' @('-C', $actionRepo, 'commit', '-m', 'fix: repair Marketplace metadata and CI validation')
    Run 'git' @('-C', $actionRepo, 'push', 'origin', 'HEAD:main')

    'FINALIZE_AND_PUSH_OK' | Out-File -Append -FilePath $log -Encoding utf8
} catch {
    "FINALIZE_FAILED=$($_.Exception.Message)" | Out-File -Append -FilePath $log -Encoding utf8
    throw
}

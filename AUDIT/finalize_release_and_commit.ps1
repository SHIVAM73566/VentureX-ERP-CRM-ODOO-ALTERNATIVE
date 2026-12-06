$ErrorActionPreference = 'Stop'

$root = 'C:\MY_ERP'
$actionRepo = Join-Path $root 'release\venturex-deploy-action'
$evidence = Join-Path $root 'AUDIT\evidence'
$log = Join-Path $evidence 'phase5_6_finalize.txt'
Remove-Item $log -ErrorAction SilentlyContinue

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
    Step 'Clean temporary probe files'
    $temporary = @(
        (Join-Path $root 'AUDIT\_exit_probe.php'),
        (Join-Path $root 'venturex-composer')
    )
    foreach ($item in $temporary) {
        if (Test-Path $item) {
            Remove-Item $item -Force
            "REMOVED=$item" | Out-File -Append -FilePath $log -Encoding utf8
        }
    }
    Get-ChildItem -Path $evidence -Filter '_*' -File -ErrorAction SilentlyContinue | ForEach-Object {
        Remove-Item $_.FullName -Force
        "REMOVED=$($_.FullName)" | Out-File -Append -FilePath $log -Encoding utf8
    }

    Step 'Laravel config clear'
    Run 'php' @('artisan', 'config:clear')

    Step 'Rust bridge end-to-end verification'
    Run 'php' @('artisan', 'security:verify')

    Step 'Laravel code style'
    Run 'php' @('-d', 'memory_limit=512M', 'vendor\bin\pint', '--test', '--no-interaction', 'app', 'config', 'database', 'routes', 'tests')

    Step 'Rebuild release ZIPs with backups and SHA256SUMS'
    Run 'python' @('AUDIT\rebuild_release_zips.py')

    Step 'Stage main repository changes'
    Run 'git' @('-C', $root, 'add', '-A')
    Run 'git' @('-C', $root, 'diff', '--cached', '--check')

    Step 'Scan staged tracked files for secrets'
    Run 'python' @('AUDIT\scan_secrets.py')

    Step 'Commit and push main repository'
    Run 'git' @('-C', $root, 'commit', '-m', 'feat: harden security, add Rust engine, and simplify first-run setup')
    Run 'git' @('-C', $root, 'push', 'origin', 'HEAD:main')

    Step 'Commit and push GitHub Marketplace action repository'
    Run 'git' @('-C', $actionRepo, 'add', '-A')
    Run 'git' @('-C', $actionRepo, 'diff', '--cached', '--check')
    Run 'git' @('-C', $actionRepo, 'commit', '-m', 'fix: repair Marketplace metadata and CI validation')
    Run 'git' @('-C', $actionRepo, 'push', 'origin', 'HEAD:main')

    'FINALIZE_AND_PUSH_OK' | Out-File -Append -FilePath $log -Encoding utf8
} catch {
    "FINALIZE_FAILED=$($_.Exception.Message)" | Out-File -Append -FilePath $log -Encoding utf8
    throw
}

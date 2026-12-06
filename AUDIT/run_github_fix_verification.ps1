$ErrorActionPreference = 'Continue'

$root = 'C:\MY_ERP'
$evidence = Join-Path $root 'AUDIT\evidence'
$gnu = Join-Path $env:USERPROFILE '.rustup\toolchains\stable-x86_64-pc-windows-gnu\bin'
$winlibs = 'C:\Users\chatu\AppData\Local\WinLibsFull\mingw64\bin'
$env:PATH = "$winlibs;$gnu;$env:PATH"
$env:RUSTUP_TOOLCHAIN = 'stable-x86_64-pc-windows-gnu'
$env:CARGO_BUILD_JOBS = '2'
$cargo = Join-Path $gnu 'cargo.exe'
$manifest = Join-Path $root 'rust-core\Cargo.toml'

function Write-Step([string]$message, [string]$log) {
    "=== $message ===" | Out-File -Append -FilePath $log -Encoding utf8
}

function Run-Logged([string]$exe, [string[]]$arguments, [string]$log) {
    & $exe @arguments 2>&1 | Out-File -Append -FilePath $log -Encoding utf8
    "exit=$LASTEXITCODE" | Out-File -Append -FilePath $log -Encoding utf8
}

# --- Rust verification -----------------------------------------------------
$fmtLog = Join-Path $evidence 'phase2_cargo_fmt.txt'
$clippyLog = Join-Path $evidence 'phase2_cargo_clippy.txt'
$testLog = Join-Path $evidence 'phase2_cargo_test.txt'
Remove-Item $fmtLog, $clippyLog, $testLog -ErrorAction SilentlyContinue

Write-Step 'cargo fmt --check' $fmtLog
Run-Logged $cargo @('fmt', '--manifest-path', $manifest, '--check') $fmtLog

Write-Step 'cargo clippy --all-targets -- -D warnings' $clippyLog
Run-Logged $cargo @('clippy', '--manifest-path', $manifest, '--all-targets', '--', '-D', 'warnings') $clippyLog

Write-Step 'cargo test' $testLog
Run-Logged $cargo @('test', '--manifest-path', $manifest) $testLog

Write-Step 'cargo build --release' $testLog
Run-Logged $cargo @('build', '--manifest-path', $manifest, '--release') $testLog

# --- GitHub workflow validation -------------------------------------------
$ghLog = Join-Path $evidence 'github_fix_verification.txt'
Remove-Item $ghLog -ErrorAction SilentlyContinue

Write-Step 'npm audit --omit=dev --audit-level=high' $ghLog
Push-Location $root
$npmJson = Join-Path $evidence 'phase4_npm_audit_current.json'
Remove-Item $npmJson -ErrorAction SilentlyContinue
$npmExit = 1
for ($attempt = 1; $attempt -le 4; $attempt++) {
    & npm audit --omit=dev --audit-level=high --json *> $npmJson
    $npmExit = $LASTEXITCODE
    $parsed = $false
    try {
        $audit = Get-Content $npmJson -Raw | ConvertFrom-Json
        $parsed = ($null -ne $audit.metadata)
    } catch { $parsed = $false }
    if ($npmExit -eq 0 -and $parsed) { break }
    Start-Sleep -Seconds 3
}
"npm_audit_exit=$npmExit" | Out-File -Append -FilePath $ghLog -Encoding utf8
Pop-Location

Write-Step 'python AUDIT/validate_workflows.py' $ghLog
& python (Join-Path $root 'AUDIT\validate_workflows.py') 2>&1 | Out-File -Append -FilePath $ghLog -Encoding utf8
"validate_workflows_exit=$LASTEXITCODE" | Out-File -Append -FilePath $ghLog -Encoding utf8

Write-Step 'python AUDIT/validate_github.py' $ghLog
& python (Join-Path $root 'AUDIT\validate_github.py') 2>&1 | Out-File -Append -FilePath $ghLog -Encoding utf8
"validate_github_exit=$LASTEXITCODE" | Out-File -Append -FilePath $ghLog -Encoding utf8

# --- actionlint (official binary) ------------------------------------------
$actionlintDir = Join-Path $env:TEMP 'venturex-actionlint-1.7.12'
$actionlintExe = Join-Path $actionlintDir 'actionlint.exe'
if (-not (Test-Path $actionlintExe)) {
    New-Item -ItemType Directory -Force -Path $actionlintDir | Out-Null
    $zip = Join-Path $actionlintDir 'actionlint.zip'
    Invoke-WebRequest -Uri 'https://github.com/rhysd/actionlint/releases/download/v1.7.12/actionlint_1.7.12_windows_amd64.zip' -OutFile $zip -UseBasicParsing
    Expand-Archive -Path $zip -DestinationPath $actionlintDir -Force
}

Write-Step 'actionlint v1.7.12 (main + action repo workflows)' $ghLog
$workflows = @(
    (Join-Path $root '.github\workflows\*.yml'),
    (Join-Path $root 'release\venturex-deploy-action\.github\workflows\*.yml')
)
$files = @()
foreach ($pattern in $workflows) {
    $files += Get-ChildItem $pattern -ErrorAction SilentlyContinue | ForEach-Object { $_.FullName }
}
if ($files.Count -gt 0 -and (Test-Path $actionlintExe)) {
    Push-Location $root
    $actionlintArgs = @('-shellcheck=', '-pyflakes=') + $files
    & $actionlintExe @actionlintArgs 2>&1 | Out-File -Append -FilePath $ghLog -Encoding utf8
    "actionlint_exit=$LASTEXITCODE" | Out-File -Append -FilePath $ghLog -Encoding utf8
    Pop-Location
} else {
    'actionlint skipped: binary or workflow files unavailable' | Out-File -Append -FilePath $ghLog -Encoding utf8
}

# --- Git status evidence (no secret values) --------------------------------
$statusLog = Join-Path $evidence 'phase6_git_status_before.txt'
Remove-Item $statusLog -ErrorAction SilentlyContinue
'=== MAIN REPO ===' | Out-File -Append -FilePath $statusLog -Encoding utf8
& git -C $root status --porcelain=v1 --untracked-files=all 2>&1 | Out-File -Append -FilePath $statusLog -Encoding utf8
& git -C $root diff --stat 2>&1 | Out-File -Append -FilePath $statusLog -Encoding utf8
& git -C $root log -1 --oneline 2>&1 | Out-File -Append -FilePath $statusLog -Encoding utf8
'=== ACTION REPO ===' | Out-File -Append -FilePath $statusLog -Encoding utf8
$actionRepo = Join-Path $root 'release\venturex-deploy-action'
& git -C $actionRepo status --porcelain=v1 --untracked-files=all 2>&1 | Out-File -Append -FilePath $statusLog -Encoding utf8
& git -C $actionRepo diff --stat 2>&1 | Out-File -Append -FilePath $statusLog -Encoding utf8
& git -C $actionRepo log -1 --oneline 2>&1 | Out-File -Append -FilePath $statusLog -Encoding utf8

'GITHUB_FIX_VERIFICATION_JOB_DONE' | Out-File -Append -FilePath $ghLog -Encoding utf8

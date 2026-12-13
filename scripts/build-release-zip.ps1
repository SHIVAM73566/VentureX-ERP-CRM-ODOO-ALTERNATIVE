#Requires -Version 5.1
<#
.SYNOPSIS
  Build a buyer-ready Acquire/Gumroad/SellAnyCode/Payhip release ZIP for VentureX ERP & CRM.

.OUTPUTS
  dist/VentureX-ERP-CRM-Release-v1.0.0.zip
#>
$ErrorActionPreference = "Stop"
. (Join-Path $PSScriptRoot 'release-safety.ps1')
Set-Location $PSScriptRoot\..

$repoRoot = (Get-Location).Path
$distDir = Join-Path $repoRoot "dist"
$zipPath = Join-Path $distDir "VentureX-ERP-CRM-Release-v1.0.0.zip"
$stagingRoot = Join-Path $env:TEMP ("vx_release_staging_" + [guid]::NewGuid().ToString("N"))
$innerDir = Join-Path $stagingRoot "VentureX-ERP-CRM"

Write-Host "==> Repo: $repoRoot"
Write-Host "==> Output: $zipPath"

# 1) Build production frontend assets
if (Test-Path (Join-Path $repoRoot "package.json")) {
    Write-Host "==> Installing JS deps (npm ci if lock exists, else npm install)..."
    if (Test-Path (Join-Path $repoRoot "package-lock.json")) {
        cmd /c "npm ci"
    } else {
        cmd /c "npm install"
    }
    Write-Host "==> Building frontend (npm run build)..."
    cmd /c "npm run build"
} else {
    Write-Warning "package.json not found; skipping frontend build."
}

if (-not (Test-Path (Join-Path $repoRoot "public\build\manifest.json"))) {
    throw "public/build/manifest.json not found. Run 'npm run build' successfully before packaging."
}

New-Item -ItemType Directory -Force -Path $distDir | Out-Null
if (Test-Path $zipPath) {
    Remove-Item -Force $zipPath
}
New-Item -ItemType Directory -Force -Path $innerDir | Out-Null

Write-Host "==> Staging files to temp..."

function Test-ShouldSkip {
    param([string]$FullPath, [string]$Root)

    $rel = $FullPath.Substring($Root.Length).TrimStart('\', '/')
    return (Test-VentureXReleasePath -RelativePath $rel)
}

Get-ChildItem -LiteralPath $repoRoot -Force | ForEach-Object {
    $name = $_.Name
    if (Test-VentureXReleasePath -RelativePath $name) { return }

    $dest = Join-Path $innerDir $name
    if ($_.PSIsContainer) {
        Copy-Item -LiteralPath $_.FullName -Destination $dest -Recurse -Force
    } else {
        Copy-Item -LiteralPath $_.FullName -Destination $dest -Force
    }
}

# Walk staged tree and remove skipped items using the shared safety rules.
Get-ChildItem -LiteralPath $innerDir -Recurse -Force | ForEach-Object {
    $full = $_.FullName
    $rel = $full.Substring($innerDir.Length).TrimStart('\', '/')
    if (Test-VentureXReleasePath -RelativePath $rel) {
        Remove-Item -LiteralPath $full -Recurse -Force -ErrorAction SilentlyContinue
    }
}

# Fail closed before compression: no secret-like or development-only file may ship.
Assert-VentureXStagedTree -Root $innerDir

Write-Host "==> Creating ZIP..."
Compress-Archive -Path (Join-Path $stagingRoot "VentureX-ERP-CRM") -DestinationPath $zipPath -Force

Remove-Item -Recurse -Force $stagingRoot -ErrorAction SilentlyContinue

$sizeMb = [math]::Round((Get-Item $zipPath).Length / 1MB, 2)
Write-Host "==> Done: $zipPath ($sizeMb MB)"
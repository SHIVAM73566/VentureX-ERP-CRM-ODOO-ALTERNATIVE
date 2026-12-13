#Requires -Version 5.1
<#
.SYNOPSIS
  Offline regression test for release packaging safety rules.
  Creates a temporary fixture tree only; never reads real .env or code CSVs.
#>
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '..\scripts\release-safety.ps1')

function Assert-Skip {
    param([string] $Path, [bool] $Expected)
    $actual = Test-VentureXReleasePath -RelativePath $Path
    if ($actual -ne $Expected) {
        throw "Unexpected rule result for '$Path': expected skip=$Expected, got $actual"
    }
}

# Paths that must be included in a buyer ZIP.
Assert-Skip 'app/Http/Controllers/Controller.php' $false
Assert-Skip 'resources/js/app.js' $false
Assert-Skip '.env.example' $false
Assert-Skip 'docker/.env.docker' $true

# Paths that must never be included (including live AppSumo code CSVs).
Assert-Skip '.env' $true
Assert-Skip '.env.production' $true
Assert-Skip 'appsumo_venturex_codes.csv' $true
Assert-Skip 'appsumo_codes_upload_ready.csv' $true
Assert-Skip 'AUDIT/evidence/report.txt' $true
Assert-Skip 'release/old-release.zip' $true
Assert-Skip 'screenshots/dashboard.png' $true
Assert-Skip 'videos/demo.mp4' $true
Assert-Skip 'storage/ai_training/verified_knowledge.json' $true
Assert-Skip 'storage/logs/laravel.log' $true
Assert-Skip 'storage/framework/cache/data/abc' $true
Assert-Skip 'bootstrap/cache/config.php' $true
Assert-Skip 'node_modules/vite/package.json' $true
Assert-Skip 'dist/assets/app.js' $true
Assert-Skip '.opencode/skills/venturex-sentinel-brain/SKILL.md' $true
Assert-Skip '.claude/skills/venturex-sentinel-brain/SKILL.md' $true
Assert-Skip 'backup.sql' $true
Assert-Skip 'database.sqlite' $true
Assert-Skip 'local-build.zip' $true
Assert-Skip '.phpunit.result.cache' $true

$tmp = Join-Path $env:TEMP ('vx_release_safety_' + [guid]::NewGuid().ToString('N'))
$inner = Join-Path $tmp 'VentureX-ERP-CRM'
New-Item -ItemType Directory -Force -Path (Join-Path $inner 'app\Http\Controllers') | Out-Null
Set-Content -LiteralPath (Join-Path $inner 'app\Http\Controllers\Controller.php') -Value '<?php'
Set-Content -LiteralPath (Join-Path $inner '.env') -Value 'APP_ENV=fixture'

$guardFailed = $false
try {
    Assert-VentureXStagedTree -Root $inner
} catch {
    $guardFailed = ($_.Exception.Message -match 'forbidden files')
}
if (-not $guardFailed) {
    throw 'Fail-closed guard did not reject a staged .env fixture.'
}

Remove-Item -LiteralPath (Join-Path $inner '.env') -Force
Assert-VentureXStagedTree -Root $inner
Remove-Item -Recurse -Force $tmp -ErrorAction SilentlyContinue

'RELEASE_SAFETY_TEST=PASS'

#Requires -Version 5.1
<#
.SYNOPSIS
  Shared release-safety rules for VentureX ERP & CRM packaging.

  Test-VentureXReleasePath returns $true when a relative path must be excluded
  from a buyer ZIP. Assert-VentureXStagedTree fails closed if any excluded file
  is still present in the staging tree before compression.
#>
Set-StrictMode -Version Latest

$script:VentureXExcludedDirectories = @(
    '.git', '.idea', '.vscode', 'node_modules', 'dist',
    'AUDIT', 'release', 'screenshots', 'videos', '__pycache__',
    'ai_training', '.opencode', '.claude'
)

$script:VentureXSensitiveLeafPatterns = @(
    '(?i)appsumo.*codes?.*\.csv$',
    '(?i)^appsumo_codes_upload_ready\.csv$',
    '(?i)(^|\.)env$',
    '(?i)^\.env\..+$',
    '(?i)\.sqlite(-journal)?$',
    '(?i)\.sql(\.gz)?$',
    '(?i)\.zip$',
    '(?i)\.log$',
    '(?i)^\.phpunit\.result\.cache$',
    '(?i)^phpunit\.xml\.bak$',
    '(?i)^build_v131_zips.*\.py$'
)

function Test-VentureXReleasePath {
    param([Parameter(Mandatory = $true)][string] $RelativePath)

    $rel = $RelativePath -replace '\\', '/' -replace '^/+', ''
    if ([string]::IsNullOrWhiteSpace($rel)) { return $true }

    $parts = $rel -split '/'
    $leaf = $parts[-1]

    foreach ($part in $parts) {
        if ($script:VentureXExcludedDirectories -contains $part) { return $true }
    }

    # .env.example is the only env-style file allowed in a release.
    if ($leaf -eq '.env.example') { return $false }
    if ($leaf -eq '.env') { return $true }
    if ($leaf -like '.env.*') { return $true }

    foreach ($pattern in $script:VentureXSensitiveLeafPatterns) {
        if ($leaf -match $pattern) { return $true }
    }

    # Runtime state and generated caches must never ship.
    if ($rel -match '(?i)^storage/ai_training/') { return $true }
    if ($rel -match '(?i)^storage/logs/') { return $true }
    if ($rel -match '(?i)^storage/framework/(cache|sessions|views)/' -and $leaf -ne '.gitignore') {
        return $true
    }
    if ($rel -match '(?i)^bootstrap/cache/' -and $leaf -ne '.gitignore') {
        return $true
    }

    return $false
}

function Assert-VentureXStagedTree {
    param([Parameter(Mandatory = $true)][string] $Root)

    if (-not (Test-Path -LiteralPath $Root)) {
        throw "Release staging root does not exist: $Root"
    }

    $forbidden = @()
    Get-ChildItem -LiteralPath $Root -Recurse -File -Force | ForEach-Object {
        $rel = $_.FullName.Substring($Root.Length).TrimStart('\', '/')
        if (Test-VentureXReleasePath -RelativePath $rel) {
            $forbidden += $rel
        }
    }

    if ($forbidden.Count -gt 0) {
        throw "Release staging contains forbidden files: $($forbidden -join ', ')"
    }
}

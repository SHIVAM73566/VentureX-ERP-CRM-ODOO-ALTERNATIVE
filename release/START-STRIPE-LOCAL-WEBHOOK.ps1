<#
.SYNOPSIS
Starts a safe Stripe CLI sandbox webhook forwarder for VentureX local development.

.DESCRIPTION
This script never prints, stores, or forwards STRIPE_SECRET,
STRIPE_WEBHOOK_SECRET, or STRIPE_PRICE_* values. It only reports configured
modes (LIVE / TEST / UNKNOWN).

Run from any directory (from the project root):
  powershell -NoProfile -ExecutionPolicy Bypass -File .\release\START-STRIPE-LOCAL-WEBHOOK.ps1

If Stripe CLI login fails with "401 invalid_token", rerun with -ResetCli:
  powershell -NoProfile -ExecutionPolicy Bypass -File .\release\START-STRIPE-LOCAL-WEBHOOK.ps1 -ResetCli
#>
[CmdletBinding()]
param(
    [switch] $ResetCli,
    [switch] $SkipLogin,
    [switch] $SkipServerCheck
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
Set-Location $root

function Write-Step {
    param([string] $Text)
    Write-Host "`n== $Text ==`n" -ForegroundColor Cyan
}

function Assert-StripeCli {
    if (-not (Get-Command stripe -ErrorAction SilentlyContinue)) {
        throw 'Stripe CLI was not found on PATH. Install/upgrade it with: winget upgrade Stripe.StripeCLI'
    }
}

Assert-StripeCli

Write-Step '1. Clear stale Stripe CLI credentials if needed'
if ($ResetCli) {
    # Fixes expired/revoked local CLI tokens ("401 invalid_token").
    stripe logout --all
    Write-Host 'Stale Stripe CLI credentials were cleared.'
} else {
    Write-Host 'Skipped reset. If login fails with 401 invalid_token, rerun this script with -ResetCli.'
}

if (-not $SkipLogin) {
    Write-Step '2. Log in with Stripe CLI (browser window will open)'
    Write-Host 'If the browser shows an expired session, close it and rerun with -ResetCli.'
    stripe login
}

Write-Step '3. Select a SANDBOX / TEST account'
Write-Host 'The listener below intentionally does NOT pass --live.'
Write-Host 'In the picker, choose a sandbox/test account, not the live account.'
stripe switch

Write-Step '4. Check the local Laravel server'
if ($SkipServerCheck) {
    Write-Host 'Skipped server check.'
} else {
    $connected = $false
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $client.Connect('127.0.0.1', 8000)
        $connected = $true
    } catch {
        $connected = $false
    } finally {
        $client.Close()
    }

    if ($connected) {
        Write-Host 'Local server is already listening on 127.0.0.1:8000.'
    } else {
        Write-Host 'Starting php artisan serve in a new window...'
        Start-Process powershell -ArgumentList @(
            '-NoProfile',
            '-ExecutionPolicy', 'Bypass',
            '-WorkingDirectory', $root,
            '-Command', 'php artisan serve --host=127.0.0.1 --port=8000'
        )
        Start-Sleep -Seconds 3
    }
}

Write-Step '5. Check app Stripe mode without printing any value'
if (Test-Path -LiteralPath (Join-Path $root '.env')) {
    $envText = Get-Content -LiteralPath (Join-Path $root '.env') -Raw
    if ($envText -match '(?m)^\s*STRIPE_SECRET\s*=\s*"?((sk|rk)_live_)') {
        Write-Host 'APP_MODE=LIVE'
        Write-Host 'WARNING: this sandbox listener is for test events only. For a real local end-to-end test, switch .env to a TEST-mode STRIPE_SECRET and TEST-mode Price IDs (owner action, done outside chat).'
    } elseif ($envText -match '(?m)^\s*STRIPE_SECRET\s*=\s*"?((sk|rk)_test_)') {
        Write-Host 'APP_MODE=TEST'
    } else {
        Write-Host 'APP_MODE=UNKNOWN'
    }
} else {
    Write-Host 'APP_MODE=UNKNOWN (.env not found)'
}

Write-Step '6. Start webhook forwarding'
Write-Host 'Stripe will print a signing secret beginning with whsec_ in this terminal.'
Write-Host 'Copy that value directly into STRIPE_WEBHOOK_SECRET= inside the project .env.'
Write-Host 'Never paste it into chat, Git, docs, screenshots, or support tickets.'
Write-Host 'After saving .env, run this in another terminal: php artisan config:clear'
Write-Host ''

stripe listen `
    --events checkout.session.completed,checkout.session.async_payment_succeeded,invoice.paid,invoice.payment_failed,customer.subscription.updated,customer.subscription.deleted `
    --forward-to http://127.0.0.1:8000/billing/stripe/webhook

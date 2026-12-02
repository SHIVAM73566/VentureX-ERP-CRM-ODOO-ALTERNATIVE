@echo off
setlocal
cd /d "%~dp0.."
echo Save Stripe webhook secret
echo.
echo Paste the whsec_ value shown by Stripe CLI or Stripe Workbench.
echo It will be hidden while you type and saved only in the project .env.
echo.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0set-stripe-webhook-secret.ps1"
echo.
pause

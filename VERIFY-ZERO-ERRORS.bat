@echo off
REM Double-click this file to check GitHub, GitHub Marketplace and security status.
cd /d "%~dp0"
python "AUDIT\verify_all_checks.py"
echo.
echo Keep this window open to read the result, then press any key to close.
pause >nul

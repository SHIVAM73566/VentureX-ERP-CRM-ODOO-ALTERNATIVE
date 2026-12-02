@echo off
setlocal EnableExtensions EnableDelayedExpansion
cd /d "%~dp0.."

set RUNS=%~1
if "%RUNS%"=="" set RUNS=556

set LOG=AUDIT\evidence\repeat_%RUNS%_manual.log
set OUTDIR=AUDIT\evidence\run_logs
if not exist "%OUTDIR%" mkdir "%OUTDIR%"
type nul>"%LOG%"

for /f "usebackq delims=" %%m in (`powershell -NoProfile -Command "[math]::Round((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory/1MB,2)"`) do set FREERAM=%%m

echo START runs=%RUNS% free_ram_gb=%FREERAM% %DATE% %TIME%>>"%LOG%"
echo START runs=%RUNS% free_ram_gb=%FREERAM%
set FAILS=0

for /L %%i in (1,1,%RUNS%) do (
    php artisan test --filter="Phase5(Hardening|Verification)Test" --colors=never > "%OUTDIR%\run_%%i.out" 2>&1
    if errorlevel 1 (
        set /a FAILS+=1
        echo FAIL iteration=%%i>>"%LOG%"
        echo ----- output for iteration %%i ----->>"%LOG%"
        type "%OUTDIR%\run_%%i.out">>"%LOG%"
    ) else (
        if exist "%OUTDIR%\run_%%i.out" del /q "%OUTDIR%\run_%%i.out" >nul 2>&1
    )
    set /a MOD=%%i %% 10
    if !MOD!==0 echo PROGRESS iteration=%%i failures=!FAILS!>>"%LOG%"
)

echo FINAL runs=%RUNS% failures=!FAILS!>>"%LOG%"
echo.
type "%LOG%"

if !FAILS!==0 (
    echo ALL %RUNS% PASSED
    exit /b 0
)

echo %RUNS% RUNS COMPLETED WITH !FAILS! FAILURE^(S^) - see %LOG%
exit /b 1

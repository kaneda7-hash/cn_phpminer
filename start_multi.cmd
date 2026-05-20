@echo off
setlocal enabledelayedexpansion

REM PHP 8 Optimized phpminer — Multi-process launcher (Windows)
REM Spawns one miner per CPU core.
REM
REM Usage:
REM   start_multi.cmd                                             Stratum mode (auto cores)
REM   start_multi.cmd 4 pool.hashvault.pro:3333 WALLET x rig1    Stratum mode
REM   start_multi.cmd --bridge                                    Legacy bridge mode
REM
REM Environment variables:
REM   POOL_URL    - Stratum pool (default: pool.monero.hashvault.pro:3333)
REM   WALLET      - Monero wallet address (REQUIRED)
REM   PASS        - Pool password (default: x)
REM   WORKER      - Worker name prefix (default: phpminer)

cd /d "%~dp0"

REM ─── Parse mode ──────────────────────────────────────────
set BRIDGE_MODE=0
if "%~1"=="--bridge" (
    set BRIDGE_MODE=1
    shift
)

REM ─── Parse args ──────────────────────────────────────────
set NUM_WORKERS=%~1
if "%NUM_WORKERS%"=="" (
    REM Detect logical processors
    for /f "tokens=2 delims==" %%I in ('wmic cpu get NumberOfLogicalProcessors /value 2^>nul') do set NUM_WORKERS=%%I
)
if "%NUM_WORKERS%"=="" set NUM_WORKERS=1

set POOL_URL=%~2
if "%POOL_URL%"=="" set POOL_URL=%POOL_URL%
if "%POOL_URL%"=="" set POOL_URL=pool.monero.hashvault.pro:3333

set WALLET=%~3
if "%WALLET%"=="" set WALLET=%WALLET%

set POOL_PASS=%~4
if "%POOL_PASS%"=="" set POOL_PASS=%PASS%
if "%POOL_PASS%"=="" set POOL_PASS=x

set WORKER_NAME=%~5
if "%WORKER_NAME%"=="" set WORKER_NAME=%WORKER%
if "%WORKER_NAME%"=="" set WORKER_NAME=phpminer

REM ─── Find PHP ────────────────────────────────────────────
where php8 >nul 2>&1
if %errorlevel% equ 0 (
    set PHP_CMD=php8
) else (
    where php >nul 2>&1
    if %errorlevel% equ 0 (
        set PHP_CMD=php
    ) else (
        echo ERROR: No PHP found. Install PHP 8.0+ and add to PATH.
        pause
        exit /b 1
    )
)

echo ============================================
echo   phpminer PHP 8 - Multi-Process Mode
echo ============================================
echo   PHP:     %PHP_CMD%
echo   Workers: %NUM_WORKERS%

if %BRIDGE_MODE%==1 (
    echo   Mode:    Bridge (legacy)
) else (
    echo   Mode:    Stratum (native)
    echo   Pool:    %POOL_URL%
    echo   Wallet:  %WALLET%
    echo   Worker:  %WORKER_NAME%
)
echo ============================================
echo.

REM ─── Stratum mode ────────────────────────────────────────
if %BRIDGE_MODE%==0 (
    if "%WALLET%"=="" (
        echo ERROR: No wallet address set.
        echo.
        echo   Usage:
        echo     start_multi.cmd 4 pool.hashvault.pro:3333 YOUR_WALLET_ADDRESS
        echo     set WALLET=46YOUR...ADDR ^& start_multi.cmd
        echo.
        pause
        exit /b 1
    )

    if not exist logs mkdir logs

    echo Launching %NUM_WORKERS% Stratum workers...
    echo.

    for /l %%i in (1, 1, %NUM_WORKERS%) do (
        if %%i lss 10 (
            set WID=W0%%i
        ) else (
            set WID=W%%i
        )
        set WTAG=%WORKER_NAME%_!WID!
        echo   [!WID!] Starting...
        start "phpminer-!WID!" /b cmd /c "%PHP_CMD% -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.jit=1255 -d opcache.jit_buffer_size=256M -d memory_limit=512M stratum_miner.php %POOL_URL% %WALLET% %POOL_PASS% !WTAG! > logs\stratum_!WID!.log 2>&1"
    )

    echo.
    echo All %NUM_WORKERS% workers running.
    echo Logs:  logs\stratum_W*.log
    echo.
    echo Press any key to stop all workers...
    pause >nul
    goto :stop
)

REM ─── Legacy bridge mode ──────────────────────────────────
echo WARNING: Bridge mode requires Node.js. Consider Stratum mode instead.
echo.

echo Starting pool bridge...
start /b node phpminerBridge.js
timeout /t 2 /nobreak >nul

if not exist logs mkdir logs

echo Launching %NUM_WORKERS% bridge workers...
echo.

for /l %%i in (1, 1, %NUM_WORKERS%) do (
    if %%i lss 10 (
        set WID=W0%%i
    ) else (
        set WID=W%%i
    )
    echo   [!WID!] Starting...
    start "phpminer-!WID!" /b cmd /c "%PHP_CMD% -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.jit=1255 -d opcache.jit_buffer_size=256M -d memory_limit=512M phpminer.php > logs\miner_!WID!.log 2>&1"
)

echo.
echo All %NUM_WORKERS% workers running.
echo Logs:  logs\miner_W*.log
echo.
echo Press any key to stop all workers...
pause >nul

:stop
echo Stopping workers...
taskkill /f /im node.exe >nul 2>&1
echo Done.

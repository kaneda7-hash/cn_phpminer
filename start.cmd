@echo off
echo Starting PHP 8 Optimized phpminer...
echo.

REM Check for PHP 8
where php8 >nul 2>&1
if %errorlevel% neq 0 (
    echo ERROR: php8 not found in PATH
    echo Please install PHP 8.0+ and ensure 'php8' is in your PATH
    pause
    exit /b 1
)

REM Start bridge first (in background if possible)
echo Starting mining pool bridge...
start /b node phpminerBridge.js
timeout /t 2 /nobreak >nul

REM Run miner with JIT optimization
echo Starting miner with JIT enabled...
php8 -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.jit=1255 -d opcache.jit_buffer_size=256M -d memory_limit=512M phpminer.php

pause

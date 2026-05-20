#!/bin/bash
# PHP 8 Optimized phpminer startup script
# Usage: ./start.sh

set -e

echo "=== PHP 8 Optimized phpminer ==="
echo ""

# Check PHP 8
if ! command -v php8 &> /dev/null; then
    echo "ERROR: php8 not found. Checking for php..."
    if command -v php &> /dev/null; then
        PHP_CMD="php"
        PHP_VER=$(php -r "echo PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;")
        echo "Found php $PHP_VER"
        if [ "$PHP_VER" != "8.0" ] && [ "$PHP_VER" != "8.1" ] && [ "$PHP_VER" != "8.2" ] && [ "$PHP_VER" != "8.3" ] && [ "$PHP_VER" != "8.4" ]; then
            echo "WARNING: PHP $PHP_VER detected. PHP 8.0+ is required for best performance."
        fi
    else
        echo "ERROR: No PHP found. Please install PHP 8.0+"
        exit 1
    fi
else
    PHP_CMD="php8"
    echo "Found php8: $(php8 -v | head -1)"
fi

# Check Node.js for bridge
if ! command -v node &> /dev/null; then
    echo "WARNING: node not found. Bridge (phpminerBridge.js) requires Node.js"
    echo "You can still run the benchmark: $PHP_CMD benchmark.php"
fi

# Check architecture
ARCH=$($PHP_CMD -r "echo PHP_INT_SIZE * 8;")
if [ "$ARCH" != "64" ]; then
    echo "WARNING: Running on $ARCH-bit PHP. 64-bit is required for native u64 optimization."
fi

echo ""
echo "Starting mining pool bridge..."
node phpminerBridge.js &
BRIDGE_PID=$!
sleep 2

echo "Starting miner with JIT optimization..."
$PHP_CMD \
    -d opcache.enable=1 \
    -d opcache.enable_cli=1 \
    -d opcache.jit=1255 \
    -d opcache.jit_buffer_size=256M \
    -d memory_limit=512M \
    -d max_execution_time=0 \
    phpminer.php

# Cleanup
kill $BRIDGE_PID 2>/dev/null || true

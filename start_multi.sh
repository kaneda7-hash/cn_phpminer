#!/bin/bash
# PHP 8 Optimized phpminer — Multi-process launcher
# Spawns one miner per CPU core for maximum hashrate.
#
# Usage:
#   ./start_multi.sh                              # Stratum mode (auto-detect cores)
#   ./start_multi.sh 4                            # Stratum mode (4 workers)
#   ./start_multi.sh 4 pool.hashvault.pro:3333    # Stratum mode (custom pool)
#   ./start_multi.sh 4 pool.hashvault.pro:3333 WALLET x rig1
#   ./start_multi.sh --bridge                     # Legacy bridge mode (needs Node.js)
#
# Requirements: PHP 8.0+
#
# Environment variables:
#   POOL_URL    - Stratum pool address (default: pool.monero.hashvault.pro:3333)
#   WALLET      - Monero wallet address (REQUIRED for Stratum mode)
#   PASS        - Pool password (default: x)
#   WORKER      - Worker name prefix (default: phpminer)

set -e

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$SCRIPT_DIR"

# ─── Parse args ─────────────────────────────────────────────
BRIDGE_MODE=false
if [ "$1" = "--bridge" ]; then
    BRIDGE_MODE=true
    shift
fi

WORKERS="${1:-}"
POOL_URL="${2:-$POOL_URL}"
WALLET="${3:-$WALLET}"
POOL_PASS="${4:-$PASS}"
WORKER_NAME="${5:-$WORKER}"

if [ -z "$POOL_URL" ]; then
    POOL_URL="pool.monero.hashvault.pro:3333"
fi
if [ -z "$POOL_PASS" ]; then
    POOL_PASS="x"
fi
if [ -z "$WORKER_NAME" ]; then
    WORKER_NAME="phpminer"
fi

BRIDGE_PORT=8541
BRIDGE_PID=""

cleanup() {
    echo ""
    echo "=== Shutting down ==="
    if [ -n "$BRIDGE_PID" ] && kill -0 "$BRIDGE_PID" 2>/dev/null; then
        echo "Stopping bridge (PID $BRIDGE_PID)..."
        kill "$BRIDGE_PID" 2>/dev/null
    fi
    for pid in "${MINER_PIDS[@]}"; do
        kill "$pid" 2>/dev/null || true
    done
    echo "All workers stopped."
    exit 0
}
trap cleanup SIGINT SIGTERM

# ─── Detect CPU cores ───────────────────────────────────────
if [ -z "$WORKERS" ]; then
    if command -v nproc &>/dev/null; then
        WORKERS=$(nproc)
    elif command -v sysctl &>/dev/null; then
        WORKERS=$(sysctl -n hw.ncpu 2>/dev/null || echo 1)
    else
        WORKERS=$(grep -c ^processor /proc/cpuinfo 2>/dev/null || echo 1)
    fi
fi
WORKERS=$(echo "$WORKERS" | grep -o '[0-9]\+' | head -1)
if [ -z "$WORKERS" ] || [ "$WORKERS" -lt 1 ]; then
    WORKERS=1
fi

# ─── Find PHP binary ────────────────────────────────────────
if command -v php8 &>/dev/null; then
    PHP_CMD="php8"
elif command -v php &>/dev/null; then
    PHP_CMD="php"
else
    echo "ERROR: No PHP found. Install PHP 8.0+ and try again."
    exit 1
fi

PHP_VER=$($PHP_CMD -r "echo PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;")
ARCH=$($PHP_CMD -r "echo PHP_INT_SIZE * 8;")

# ─── Header ────────────────────────────────────────────────
echo "============================================"
echo "  phpminer PHP 8 — Multi-Process Mode"
echo "============================================"
echo "  PHP:      $PHP_CMD $PHP_VER ($ARCH-bit)"
echo "  Workers:  $WORKERS"

if [ "$BRIDGE_MODE" = true ]; then
    echo "  Mode:     Bridge (legacy)"
    echo "  Bridge:   http://127.0.0.1:$BRIDGE_PORT/"
else
    echo "  Mode:     Stratum (native)"
    echo "  Pool:     $POOL_URL"
    echo "  Wallet:   ${WALLET:-NOT SET — edit script or set WALLET env var}"
    echo "  Worker:   $WORKER_NAME"
fi
echo "============================================"
echo ""

if [ "$ARCH" != "64" ]; then
    echo "WARNING: $ARCH-bit PHP detected. 64-bit is recommended."
fi

# ─── Stratum mode ──────────────────────────────────────────
if [ "$BRIDGE_MODE" = false ]; then
    if [ -z "$WALLET" ]; then
        echo "ERROR: No wallet address set."
        echo ""
        echo "  Usage:"
        echo "    ./start_multi.sh 4 pool.hashvault.pro:3333 YOUR_WALLET_ADDRESS"
        echo "    WALLET=46YOUR...ADDR ./start_multi.sh"
        echo ""
        echo "  Popular Monero pools:"
        echo "    pool.monero.hashvault.pro:3333"
        echo "    pool.minexmr.com:4444"
        echo "    supportxmr.com:3333"
        echo "    xmrpool.eu:3333"
        exit 1
    fi

    echo "Launching $WORKERS Stratum workers..."
    echo "Press Ctrl+C to stop all workers."
    echo ""

    MINER_PIDS=()
    mkdir -p "$SCRIPT_DIR/logs"

    for i in $(seq 1 "$WORKERS"); do
        WORKER_ID="W$(printf '%02d' "$i")"
        WORKER_TAG="${WORKER_NAME}_${WORKER_ID}"
        LOG_FILE="$SCRIPT_DIR/logs/stratum_${WORKER_ID}.log"

        $PHP_CMD \
            -d opcache.enable=1 \
            -d opcache.enable_cli=1 \
            -d opcache.jit=1255 \
            -d opcache.jit_buffer_size=256M \
            -d memory_limit=512M \
            -d max_execution_time=0 \
            -d output_buffering=0 \
            -d implicit_flush=1 \
            stratum_miner.php \
            "$POOL_URL" "$WALLET" "$POOL_PASS" "$WORKER_TAG" \
            > "$LOG_FILE" 2>&1 \
            &
        PID=$!
        MINER_PIDS+=("$PID")
        echo "  [$WORKER_ID] PID $PID → logs/stratum_${WORKER_ID}.log"
    done

    echo ""
    echo "All $WORKERS workers running. Watching logs..."
    echo "---"
    tail -f "$SCRIPT_DIR/logs"/stratum_W*.log &
    TAIL_PID=$!
    wait -n 2>/dev/null || true
    echo ""
    echo "A worker exited. Cleaning up..."
    kill "$TAIL_PID" 2>/dev/null || true
    cleanup
fi

# ─── Legacy bridge mode ────────────────────────────────────
echo "WARNING: Bridge mode requires Node.js. Consider Stratum mode instead."
echo ""

if command -v node &>/dev/null; then
    echo "Starting pool bridge..."
    node phpminerBridge.js &
    BRIDGE_PID=$!
    sleep 2
    if ! kill -0 "$BRIDGE_PID" 2>/dev/null; then
        echo "ERROR: Bridge failed to start. Check phpminerBridge.js"
        exit 1
    fi
    echo "Bridge started (PID $BRIDGE_PID)"
else
    echo "ERROR: node not found. Bridge mode requires Node.js."
    echo "Use Stratum mode instead:  ./start_multi.sh"
    exit 1
fi

echo ""
echo "Launching $WORKERS bridge workers..."
echo "Press Ctrl+C to stop all workers."
echo ""

MINER_PIDS=()
mkdir -p "$SCRIPT_DIR/logs"

for i in $(seq 1 "$WORKERS"); do
    WORKER_ID="W$(printf '%02d' "$i")"
    LOG_FILE="$SCRIPT_DIR/logs/miner_${WORKER_ID}.log"

    $PHP_CMD \
        -d opcache.enable=1 \
        -d opcache.enable_cli=1 \
        -d opcache.jit=1255 \
        -d opcache.jit_buffer_size=256M \
        -d memory_limit=512M \
        -d max_execution_time=0 \
        -d output_buffering=0 \
        -d implicit_flush=1 \
        phpminer.php \
        > "$LOG_FILE" 2>&1 \
        &
    PID=$!
    MINER_PIDS+=("$PID")
    echo "  [$WORKER_ID] PID $PID → logs/miner_${WORKER_ID}.log"
done

echo ""
echo "All $WORKERS workers running. Watching logs..."
echo "---"
tail -f "$SCRIPT_DIR/logs"/miner_W*.log &
TAIL_PID=$!
wait -n 2>/dev/null || true
echo ""
echo "A worker exited. Cleaning up..."
kill "$TAIL_PID" 2>/dev/null || true
cleanup

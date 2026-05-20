# phpminer PHP 8 Optimized Edition

## Performance Optimizations

This is a PHP 8 optimized version of [phpminer](https://github.com/deepwn/phpminer) — a pure PHP CryptoNight miner originally achieving ~0.03 H/s.

### Key Optimizations Applied

#### 1. Native 64-bit Integers (BIGGEST WIN)
- **Original**: `o_u64` class with `hi`/`lo` 32-bit components — every arithmetic operation creates a **new object**
- **Optimized**: Uses PHP's native 64-bit `int` type (PHP_INT_SIZE=8 on 64-bit builds) — **zero object allocations** for u64 math
- **Impact**: Eliminates millions of `new o_u64()` calls per hash (each CryptoNight hash involves ~100K+ u64 operations in the main loop alone)

#### 2. Keccak-f State: Plain Arrays
- **Original**: State stored as `o_u64[]` objects with `clone` operations in every round
- **Optimized**: State stored as native `int[]` — no objects, no cloning
- **Impact**: 24 rounds × 25 state elements = 600+ eliminated clone+alloc operations per keccak call

#### 3. Pre-computed AES Round Keys
- **Original**: `slice($aes->key->exp_data, $j<<4, 16)` called **8 × 10 = 80 times** per 128-byte block
- **Optimized**: Round keys pre-computed once into arrays before memory init loop
- **Impact**: Eliminates 80 `slice()` calls × 16384 blocks = 1.3M fewer array allocations during init

#### 4. Flattened Lookup Tables (2D → 1D)
- **Original**: AES S-box accessed as `$sbox[$row][$col]` (two hash lookups)
- **Optimized**: Single flat array `$sbox[($row << 4) | $col]` (one hash lookup)
- **Impact**: Faster GF(2^8) multiplication, SubBytes, and T-table lookups

#### 5. PHP 8 `match` Expressions
- Replaced `switch/case` with `match` in GF multiplication
- Better performance for simple value dispatch

#### 6. PHP 8 Strict Types
- `declare(strict_types=1)` on all files
- Typed parameters and return types
- Helps engine optimize internal type checks

#### 7. PHP 8 Constructor Property Promotion
- `oaes_key` and `oaes_ctx` classes use promoted properties
- Cleaner code, slightly faster instantiation

#### 8. Eliminated Dead Code
- Removed commented-out code, debug prints (`var_dump`, `echo`)
- Removed unused functions (`set`, `setShiftLeft`, `setRotateLeft`, etc.)
- Cleaner execution paths

### Expected Performance Gains

| Optimization | Est. Speedup |
|---|---|
| Native u64 (no objects) | 3-5x |
| No clone in keccak | 1.2-1.5x |
| Pre-computed round keys | 1.1-1.3x |
| Flattened tables | 1.05-1.1x |
| PHP 8 JIT (if available) | 2-10x |
| **Combined (no JIT)** | **~5-10x** |
| **Combined (with JIT)** | **~20-50x** |

### Installation & Usage

#### Prerequisites
- PHP 8.0+ (8.2+ recommended)
- 64-bit PHP build (critical for native u64 optimization)
- Monero wallet address (for pool mining)

#### Quick Start

```bash
# Benchmark (no mining pool needed)
php benchmark.php

# With JIT enabled (recommended!)
php -d opcache.jit=1255 -d opcache.jit_buffer_size=256M benchmark.php

# === Stratum Mining (recommended — no Node.js needed) ===

# Single worker
php -d opcache.jit=1255 -d opcache.jit_buffer_size=256M stratum_miner.php \
    pool.monero.hashvault.pro:3333 YOUR_WALLET_ADDRESS x rig1

# Multi-process — all CPU cores
./start_multi.sh 4 pool.hashvault.pro:3333 YOUR_WALLET_ADDRESS

# Or use environment variables
WALLET=46YOUR...ADDR ./start_multi.sh

# === Legacy Bridge Mode (needs Node.js) ===
./start_multi.sh --bridge

# Windows Stratum mining
start_multi.cmd 4 pool.hashvault.pro:3333 YOUR_WALLET_ADDRESS
```

#### Popular Monero Pools

| Pool | Address |
|---|---|
| HashVault | `pool.monero.hashvault.pro:3333` |
| MineXMR | `pool.minexmr.com:4444` |
| SupportXMR | `supportxmr.com:3333` |
| XMR Pool | `xmrpool.eu:3333` |

#### JIT Configuration

For maximum performance, enable PHP 8's JIT compiler:

```bash
php8 -d opcache.enable=1 \
     -d opcache.enable_cli=1 \
     -d opcache.jit=1255 \
     -d opcache.jit_buffer_size=256M \
     -d memory_limit=512M \
     phpminer.php
```

Or use the provided `phpminer.ini`:
```bash
php8 -c phpminer.ini phpminer.php
```

### Files

| File | Description |
|---|---|
| `u64.php` | 64-bit integer utilities — replaces o_u64 class with native int functions |
| `keccak.php` | Keccak-1600 hash — native int64 state, no objects |
| `oaes.php` | AES implementation — flattened tables, PHP 8 match, constructor promotion |
| `mine.php` | CryptoNight algorithm — all optimizations combined |
| `stratum.php` | Pure PHP Stratum client — TCP, JSON-RPC, login/job/submit, reconnect |
| `stratum_miner.php` | Stratum mining entry point — direct pool connection, no Node.js bridge |
| `phpminer.php` | Legacy mining entry point — requires Node.js bridge |
| `benchmark.php` | Performance benchmark script (single + multi-process) |
| `phpminer.ini` | PHP OPcache/JIT configuration |
| `start_multi.sh` / `start_multi.cmd` | Multi-process launcher — Stratum (default) or bridge (--bridge) mode |
| `phpminerBridge.js` | Legacy mining pool bridge (Node.js, optional) |
| `phpCryptoLib/` | Hash function library (unchanged) |

### How to Install OPcache/JIT

```bash
# Ubuntu/Debian
sudo apt install php8.2-opcache

# Or via PECL
sudo pecl install zendopcache

# Verify
php8 -m | grep -i opcache
php8 -r "echo ini_get('opcache.jit');"
```

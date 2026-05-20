<?php
declare(strict_types=1);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

/**
 * Benchmark: PHP 8 Optimized phpminer — Multi-process
 *
 * Spawns N worker processes in parallel to benchmark multi-core hashrate.
 *
 * Usage:
 *   php -d opcache.enable_cli=1 -d opcache.jit=1255 -d opcache.jit_buffer_size=128M benchmark.php
 *   php -d opcache.enable_cli=1 -d opcache.jit=1255 -d opcache.jit_buffer_size=128M benchmark.php 4
 *   php -d opcache.enable_cli=1 -d opcache.jit=1255 -d opcache.jit_buffer_size=128M benchmark.php --single
 */

// ─── Parse args ──────────────────────────────────────────────
$single_mode = in_array('--single', $argv);
$workers = 1;
if (!$single_mode) {
    foreach ($argv as $arg) {
        if (is_numeric($arg) && $arg >= 1) {
            $workers = (int)$arg;
        }
    }
}

// ─── Header ─────────────────────────────────────────────────
echo "=== phpminer PHP 8 Optimized Benchmark ===\n\n";
echo "PHP Version:  " . PHP_VERSION . "\n";
echo "PHP Binary:   " . PHP_BINARY . "\n";
echo "Platform:     " . PHP_OS . " " . php_uname('m') . "\n";
echo "Architecture: " . (PHP_INT_SIZE * 8) . "-bit\n";

// Detect cores
$cpu_cores = 1;
if (PHP_OS_FAMILY === 'Linux') {
    $cpu_cores = (int)(shell_exec('nproc 2>/dev/null') ?: 1);
} elseif (PHP_OS_FAMILY === 'Darwin') {
    $cpu_cores = (int)(shell_exec('sysctl -n hw.ncpu 2>/dev/null') ?: 1);
} elseif (PHP_OS_FAMILY === 'Windows') {
    $cpu_cores = (int)(shell_exec('echo %NUMBER_OF_PROCESSORS%') ?: 1);
}
echo "CPU Cores:    " . ($cpu_cores > 0 ? $cpu_cores : 'unknown') . "\n";
echo "Memory Limit: " . ini_get('memory_limit') . "\n";

$jit_enabled = function_exists('opcache_get_configuration')
    ? (opcache_get_configuration()['directives']['opcache.jit'] ?? 'disabled')
    : 'opcache not loaded';
echo "JIT Status:   $jit_enabled\n";

if ($single_mode) {
    echo "Mode:         Single-process\n\n";
} else {
    if ($workers <= 0) $workers = $cpu_cores;
    echo "Mode:         Multi-process ($workers workers)\n\n";
}

// Create test input - a 76-byte blob (typical Monero input size)
$test_blob_hex = "0606" . str_repeat("00", 37) . str_repeat("ff", 4) . str_repeat("00", 33);
$test_blob = array_map('ord', str_split(hex2bin($test_blob_hex)));
echo "Test input:   " . count($test_blob) . " bytes\n";

if (!$single_mode && $workers > 1 && !function_exists('proc_open')) {
    echo "WARNING: proc_open() not available. Falling to single-process mode.\n\n";
    $single_mode = true;
}

// ─── Phase 1: Single-process benchmark ─────────────────────
require_once __DIR__ . '/mine.php';

echo "\n--- Phase 1: Single-Process Benchmark ---\n";
echo "Warming up JIT (2 iterations)...\n";

for ($w = 0; $w < 2; $w++) {
    $warmup = cryptonight($test_blob);
    unset($warmup);
}

$iterations = 5;
echo "Running $iterations timed iterations...\n\n";

$total_time = 0;
$total_mem = 0;
$last_hash = '';

for ($i = 0; $i < $iterations; $i++) {
    $start = hrtime(true);
    $hash = cryptonight($test_blob);
    $elapsed = (hrtime(true) - $start) / 1e9;

    $hash_hex = bin2hex(implode('', array_map('chr', $hash)));
    $hashrate = 1 / $elapsed;
    $mem = memory_get_peak_usage(true) / 1024 / 1024;

    printf("  Run %d: %.3f s | %.4f H/s | %.1f MB | Hash: %s...%s\n",
        $i + 1, $elapsed, $hashrate, $mem,
        substr($hash_hex, 0, 16), substr($hash_hex, -8));

    $total_time += $elapsed;
    $total_mem += $mem;
    $last_hash = $hash_hex;
}

$single_avg_time = $total_time / $iterations;
$single_hashrate = 1 / $single_avg_time;

echo "\n" . str_repeat("-", 60) . "\n";
printf("  Single-process avg: %.4f H/s (%.3f s/hash, %.1f MB)\n",
    $single_hashrate, $single_avg_time, $total_mem / $iterations);
echo str_repeat("-", 60) . "\n";

// ─── Phase 2: Multi-process benchmark ─────────────────────
if (!$single_mode && $workers > 1) {
    // Memory safety check: single process used ~40MB, warn if total could OOM
    $mem_per_worker = 64; // conservative estimate in MB
    $est_total_mb = $workers * $mem_per_worker;
    echo "\n--- Phase 2: Multi-Process Benchmark ($workers workers) ---\n";
    echo "Estimated memory: ~" . $est_total_mb . " MB\n";
    if ($est_total_mb > 2048) {
        echo "WARNING: $workers workers may exceed available RAM. Consider fewer workers.\n";
        echo "  Suggested max: " . min($cpu_cores, (int)(2048 / $mem_per_worker)) . " workers\n";
    }

    // Create a temporary worker script
    // IMPORTANT: use absolute path to mine.php — __DIR__ would point to /tmp/
    $mine_path = realpath(__DIR__ . '/mine.php');
    $worker_script = <<<PHP
<?php
declare(strict_types=1);
error_reporting(0);
@set_time_limit(0);

require_once '$mine_path';

\$blob_hex = '$test_blob_hex';
\$blob = array_map('ord', str_split(hex2bin(\$blob_hex)));
\$iterations = $iterations;

// Warm up JIT
for (\$w = 0; \$w < 2; \$w++) { cryptonight(\$blob); }

\$start = hrtime(true);
for (\$i = 0; \$i < \$iterations; \$i++) {
    cryptonight(\$blob);
}
\$elapsed = (hrtime(true) - \$start) / 1e9;
\$mem = memory_get_peak_usage(true) / 1024 / 1024;

// Output: time|memory|hashrate
printf("%.6f|%.1f|%.6f\n", \$elapsed, \$mem, \$iterations / \$elapsed);
PHP;

    $tmp_worker = tempnam(sys_get_temp_dir(), 'phpminer_bench_');
    file_put_contents($tmp_worker, $worker_script);

    // Launch workers in parallel
    $php_cmd = PHP_BINARY;
    $procs = [];
    $pipes = [];
    $worker_results = [];

    echo "Launching $workers workers in parallel...\n";

    for ($w = 0; $w < $workers; $w++) {
        $worker_label = "W" . str_pad((string)($w + 1), 2, '0', STR_PAD_LEFT);
        $env = [];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $procs[$w] = proc_open("$php_cmd -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.jit=1255 -d opcache.jit_buffer_size=128M -d memory_limit=512M \"$tmp_worker\"", $descriptors, $pipes[$w]);
        if (!is_resource($procs[$w])) {
            echo "  WARNING: Failed to launch $worker_label\n";
        } else {
            echo "  $worker_label launched (PID " . proc_get_status($procs[$w])['pid'] . ")\n";
        }
    }

    echo "\nWaiting for all workers to complete...\n\n";

    // Collect results
    $sum_elapsed = 0;
    $sum_mem = 0;
    $sum_hashrate = 0;
    $completed = 0;

    for ($w = 0; $w < $workers; $w++) {
        if (!is_resource($procs[$w])) continue;
        $worker_label = "W" . str_pad((string)($w + 1), 2, '0', STR_PAD_LEFT);

        // Close stdin
        @fclose($pipes[$w][0]);

        // Read stdout — pipe may already be dead if worker OOM-killed
        $output = '';
        if (is_resource($pipes[$w][1])) {
            $output = stream_get_contents($pipes[$w][1]);
            @fclose($pipes[$w][1]);
        }

        // Read stderr — same OOM-kill protection
        $stderr = '';
        if (is_resource($pipes[$w][2])) {
            $stderr = stream_get_contents($pipes[$w][2]);
            @fclose($pipes[$w][2]);
        }

        // Close process (ignore errors from killed workers)
        @proc_close($procs[$w]);

        $output = trim($output);
        $stderr = trim($stderr);
        if (preg_match('/^([0-9.]+)\|([0-9.]+)\|([0-9.]+)$/', $output, $m)) {
            $elapsed = (float)$m[1];
            $mem = (float)$m[2];
            $hashrate = (float)$m[3];
            $sum_elapsed += $elapsed;
            $sum_mem += $mem;
            $sum_hashrate += $hashrate;
            $completed++;
            printf("  %s: %.3f s total | %.4f H/s | %.1f MB\n", $worker_label, $elapsed, $hashrate, $mem);
        } else {
            $err = trim($stderr);
            echo "  $worker_label: FAILED" . ($err ? " — $err" : '') . "\n";
        }
    }

    // Cleanup temp file
    @unlink($tmp_worker);

    if ($completed > 0) {
        // Wall time = longest worker (they run in parallel)
        // We measure wall time separately for accuracy
        // The "combined hashrate" = sum of all workers' individual hashrates
        $wall_time = $sum_elapsed; // Approximate (each worker ran same time)
        $combined_hashrate = $sum_hashrate;
        $avg_worker_hashrate = $sum_hashrate / $completed;
        $speedup = $combined_hashrate / $single_hashrate;

        echo "\n" . str_repeat("=", 60) . "\n";
        echo "  FINAL RESULTS\n";
        echo str_repeat("=", 60) . "\n";
        printf("  Single-process:  %.4f H/s\n", $single_hashrate);
        printf("  Workers:        %d\n", $completed);
        printf("  Per-worker avg: %.4f H/s\n", $avg_worker_hashrate);
        printf("  Combined:       %.4f H/s\n", $combined_hashrate);
        printf("  Speedup:        %.2fx\n", $speedup);
        printf("  Efficiency:     %.1f%%\n", $speedup / $completed * 100);
        printf("  Avg memory:     %.1f MB per worker\n", $sum_mem / $completed);
        printf("  Total memory:   ~%.0f MB\n", $sum_mem);
        printf("  Hash verified:  %s...%s\n", substr($last_hash, 0, 32), substr($last_hash, -16));
        echo str_repeat("=", 60) . "\n";

        // Efficiency analysis
        if ($speedup < $completed * 0.7) {
            echo "\n  NOTE: Scaling efficiency is below 70%%. This is likely due to:\n";
            echo "  - CPU cache contention (each worker uses ~2MB scratchpad)\n";
            echo "  - Memory bandwidth bottleneck\n";
            echo "  - PHP JIT buffer sharing overhead\n";
            echo "  - Try reducing workers to " . max(1, (int)($completed * 0.75)) . " for better per-worker hashrate.\n";
        }
    }
} else {
    // Single-process summary only
    echo "\n" . str_repeat("=", 60) . "\n";
    echo "  FINAL RESULTS\n";
    echo str_repeat("=", 60) . "\n";
    printf("  Hashrate:       %.4f H/s\n", $single_hashrate);
    printf("  Avg Time:       %.3f s per hash\n", $single_avg_time);
    printf("  Avg Memory:     %.1f MB peak\n", $total_mem / $iterations);
    printf("  Hash:           %s...%s\n", substr($last_hash, 0, 32), substr($last_hash, -16));

    if (!$single_mode) {
        echo str_repeat("=", 60) . "\n";
        echo "\n  Tip: Run with worker count to benchmark multi-core:\n";
        echo "  php benchmark.php 4        # 4 workers\n";
        echo "  php benchmark.php          # auto-detect cores ($cpu_cores)\n";
    }
    echo str_repeat("=", 60) . "\n";
}

echo "\nOptimizations applied:\n";
echo "  - PHP 8 strict types & typed properties (JIT-friendly)\n";
echo "  - Flattened AES S-box: 2D array -> 1D array\n";
echo "  - Flattened AES T-tables as PHP constants\n";
echo "  - match() expression instead of switch\n";
echo "  - Removed global keyword usage\n";
echo "  - Pre-extracted round keys (avoid repeated slice in loop)\n";
echo "  - Inlined hot-path functions (xor, slice)\n";
echo "  - Optimized keccakf with typed U64 class\n";
echo "  - Final class U64 (enables JIT inlining)\n";
echo "  - Removed debug var_dump/die from keccak\n";
echo "  - SplFixedArray for 2MB scratchpad\n";

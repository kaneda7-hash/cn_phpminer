<?php
declare(strict_types=1);

/**
 * phpminer — Native Stratum Mining Entry Point
 *
 * Mines directly to a CryptoNote pool via Stratum protocol.
 * No Node.js bridge required.
 *
 * Usage:
 *   php stratum_miner.php <pool> <wallet> [pass] [worker_id]
 *
 * Examples:
 *   php stratum_miner.php bytecoin.network:3333 YOUR_BCN_WALLET
 *   php stratum_miner.php pool.hashvault.pro:3333 46YOUR_XMR_ADDRESS x rig1
 *   php stratum_miner.php stratum+ssl://pool.supportxmr.com:443 46YOUR_XMR_ADDRESS
 */

@set_time_limit(0);
@ini_set('memory_limit', '512M');

// Disable all output buffering so log file gets messages immediately
@ini_set('output_buffering', '0');
@ini_set('implicit_flush', '1');
if (function_exists('ob_implicit_flush')) {
    ob_implicit_flush(true);
}
while (ob_get_level() > 0) {
    ob_end_flush();
}

require_once __DIR__ . '/mine.php';
require_once __DIR__ . '/stratum.php';

/**
 * Log helper — always flushes to ensure log files are current.
 */
function miner_log(string $msg): void {
    echo $msg;
    if (ob_get_level() > 0) {
        ob_flush();
    }
    fflush(STDOUT);
}

// ─── Parse CLI args ─────────────────────────────────────────
$pool   = $argv[1] ?? 'pool.monero.hashvault.pro:3333';
$user   = $argv[2] ?? 'YOUR_WALLET_ADDRESS';
$pass   = $argv[3] ?? 'x';
$worker = $argv[4] ?? 'phpminer';

miner_log("=== phpminer Stratum Miner ===\n");
miner_log("PHP:        " . PHP_VERSION . " (" . (PHP_INT_SIZE * 8) . "-bit)\n");
miner_log("Pool:       $pool\n");
miner_log("Worker:     $user ($worker)\n");
miner_log("Pass:       $pass\n");
miner_log("Time:       " . date('Y-m-d H:i:s') . "\n\n");

if ($user === 'YOUR_WALLET_ADDRESS') {
    miner_log("ERROR: Set your wallet address.\n");
    miner_log("Usage: php stratum_miner.php <pool> <wallet> [pass] [worker_id]\n");
    miner_log("Example:\n");
    miner_log("  php stratum_miner.php bytecoin.network:3333 YOUR_BCN_WALLET\n");
    miner_log("  php stratum_miner.php pool.hashvault.pro:3333 46YOUR_XMR_ADDRESS x rig1\n");
    exit(1);
}

// Memory check
$memLimit = ini_get('memory_limit');
$memBytes = return_bytes($memLimit);
miner_log("Memory:     $memLimit\n");
if ($memBytes < 100 * 1024 * 1024) {
    miner_log("WARNING: Memory limit is low. CryptoNight needs ~64MB per process.\n");
    miner_log("  Run with: php -d memory_limit=512M stratum_miner.php ...\n");
}

function return_bytes(string $val): int {
    $val = trim($val);
    $last = strtolower($val[strlen($val) - 1] ?? '');
    $num = (int)$val;
    switch ($last) {
        case 'g': $num *= 1024; // fall through
        case 'm': $num *= 1024; // fall through
        case 'k': $num *= 1024;
    }
    return $num;
}

// ─── Connect to pool (with retries) ───────────────────────
$reconnectDelay = 5;
$maxRetries = 100;
$attempt = 0;
$stratum = null;

while (true) {
    $attempt++;
    $stratum = new StratumClient($pool, $user, $pass, -1, $worker);

    if ($stratum->connect()) {
        miner_log("[MAIN] Connected and logged in successfully!\n");
        break;
    }

    if ($attempt >= $maxRetries) {
        miner_log("[MAIN] Failed after $maxRetries attempts. Exiting.\n");
        exit(1);
    }

    miner_log("[MAIN] Reconnecting in {$reconnectDelay}s (attempt $attempt/$maxRetries)...\n");
    sleep($reconnectDelay);
}

// ─── Mining loop ───────────────────────────────────────────
$stratum->startTime = microtime(true);
$reportInterval = 30; // Print stats every 30 seconds
$lastReport    = microtime(true);
$lastHashCount = 0;
$pollCount     = 0;

miner_log("[MAIN] Mining started...\n");
miner_log(str_repeat("-", 70) . "\n\n");

while (true) {
    // Poll for new jobs / submit responses (non-blocking, short timeout)
    $events = $stratum->poll(0.01);

    foreach ($events as $event) {
        if ($event['type'] === 'new_job') {
            miner_log("[MAIN] Switched to new job: {$event['job_id']}\n");
        }
        if ($event['type'] === 'disconnected') {
            miner_log("[MAIN] Connection lost. Reconnecting...\n");
            sleep($reconnectDelay);

            $attempt = 0;
            while (true) {
                $attempt++;
                $stratum = new StratumClient($pool, $user, $pass, -1, $worker);
                if ($stratum->connect()) {
                    miner_log("[MAIN] Reconnected successfully!\n");
                    $stratum->startTime = microtime(true);
                    $stratum->hashCount = 0;
                    $lastHashCount = 0;
                    $lastReport = microtime(true);
                    $pollCount = 0;
                    break;
                }
                if ($attempt >= $maxRetries) {
                    miner_log("[MAIN] Cannot reconnect after $maxRetries attempts. Exiting.\n");
                    exit(1);
                }
                miner_log("[MAIN] Retry $attempt/$maxRetries in {$reconnectDelay}s...\n");
                sleep($reconnectDelay);
            }
            continue 2; // Skip rest of mining loop iteration after reconnect
        }
    }

    // Get job data (blob with random nonce injected)
    $jobData = $stratum->getJobData();
    if ($jobData === null) {
        // No job yet — wait and poll more aggressively
        usleep(100000); // 100ms
        $stratum->poll(0.1);
        continue;
    }

    [$blobBytes, $nonceHex] = $jobData;

    // Run CryptoNight hash
    $hash = cryptonight($blobBytes);
    $hashHex = bin2hex(byteArraytoStr($hash));

    $stratum->hashCount++;
    $pollCount++;

    // Check if hash meets target (share found!)
    if ($stratum->meetsTarget($hashHex)) {
        miner_log(sprintf(
            "[MAIN] SHARE FOUND! Nonce: %s  Hash: %s...  Job: %s\n",
            $nonceHex,
            substr($hashHex, 0, 16),
            $stratum->getJobId() ?? '?'
        ));
        $stratum->submit($nonceHex, $hashHex);
    }

    // Periodic stats report
    $now = microtime(true);
    if ($now - $lastReport >= $reportInterval) {
        $elapsed = $now - $lastReport;
        $intervalHashes  = $stratum->hashCount - $lastHashCount;
        $intervalHashrate = $intervalHashes / $elapsed;
        $overallHashrate = $stratum->getHashrate();

        $uptime = $now - $stratum->startTime;
        $hours  = (int)($uptime / 3600);
        $mins   = (int)(($uptime % 3600) / 60);
        $secs   = (int)($uptime % 60);

        miner_log(sprintf(
            "[%02d:%02d:%02d] %.4f H/s (avg) | %.4f H/s (int) | %d hashes | %d accepted | %d rejected | job: %s\n",
            $hours, $mins, $secs,
            $overallHashrate,
            $intervalHashrate,
            $stratum->hashCount,
            $stratum->shareCount,
            $stratum->rejectCount,
            $stratum->getJobId() ?? 'none'
        ));

        $lastReport    = $now;
        $lastHashCount = $stratum->hashCount;
    }

    // Every 50 hashes, do a longer poll to catch server messages
    if ($pollCount % 50 === 0) {
        $stratum->poll(0.1);
    }
}

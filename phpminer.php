<?php
declare(strict_types=1);
/**
 * PHP 8 Optimized phpminer.php — Main entry point
 * 
 * Optimizations:
 * - Strict types
 * - Typed parameters where possible
 * - Cleaner code structure
 * - Loop-based mining with hashrate reporting
 */

@set_time_limit(0);
require_once("mine.php");

$server = "http://127.0.0.1:8541/";

function get(string $data): array {
    global $server;
    return explode("-", file_get_contents($server . "*" . $data . "*"));
}

function getJob(): array {
    return get("getjob-");
}

function pushHash(string $a, string $b): void {
    get("hash-" . $a . "-" . $b);
}

function dec2hex(int $dec): string {
    $str = dechex($dec);
    return strlen($str) === 1 ? "0" . $str : $str;
}

function genNonce(): string {
    return dec2hex(random_int(0, 255)) . dec2hex(random_int(0, 255))
         . dec2hex(random_int(0, 255)) . dec2hex(random_int(0, 255));
}

// Main mining loop
echo "PHP 8 Optimized phpminer starting...\n";
echo "PHP Version: " . PHP_VERSION . " (" . (PHP_INT_SIZE * 8) . "-bit)\n\n";

$hashCount = 0;
$startTime = microtime(true);

while (true) {
    $arr = getJob();
    if (count($arr) !== 3) {
        echo "Error getting job from bridge, retrying in 3s...\n";
        sleep(3);
        continue;
    }

    $blob = $arr[2];
    $target = $arr[1];
    $nonce = genNonce();
    $blob = substr_replace($blob, $nonce, 39 * 2, 8);

    $hashStart = microtime(true);
    $blobarr = array_values(unpack('C*', hex2bin($blob)));
    $hash = bin2hex(byteArraytoStr(cryptonight($blobarr)));
    $hashTime = microtime(true) - $hashStart;

    $hashCount++;
    $elapsed = microtime(true) - $startTime;
    $hashrate = $hashCount / $elapsed;

    echo sprintf(
        "[%.1f H/s] Target: %s  Nonce: %s  Hash: %s  Time: %.3fs\n",
        $hashrate,
        $target,
        $nonce,
        substr($hash, 0, 16) . "...",
        $hashTime
    );

    pushHash($hash, $nonce);
}

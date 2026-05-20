<?php
declare(strict_types=1);

/**
 * Pure PHP CryptoNote Stratum client (no Node.js bridge needed).
 *
 * Implements the Stratum protocol used by Monero/Bytecoin pools:
 *   Client -> Server:  {"id":N,"method":"login","params":{agent,login,pass,variant}}
 *   Server -> Client:  {"id":N,"result":{id,status,job:{blob,job_id,target},...}}
 *   Server -> Client:  {"method":"job","params":{blob,job_id,target}}
 *   Client -> Server:  {"id":N,"method":"submit","params":{id,job_id,nonce,result}}
 *
 * Messages are newline-delimited JSON over TCP (with optional TLS).
 */

// ─── Logging helper (always flushes) ──────────────────────
if (!function_exists('stratum_log')) {
    function stratum_log(string $msg): void {
        echo $msg;
        if (ob_get_level() > 0) {
            ob_flush();
        }
        fflush(STDOUT);
    }
}

class StratumClient
{
    private const CONNECT_TIMEOUT = 10;
    private const READ_TIMEOUT    = 30;
    private const RECONNECT_DELAY = 5;

    private string $host;
    private int    $port;
    private bool   $useTls;
    private string $user;
    private string $pass;
    private string $workerId;
    private int    $variant;
    private string $agent;

    /** @var resource|null TCP/TLS socket */
    private $socket = null;

    /** Session ID assigned by pool in login response (result.id) */
    private string $sessionId = '';

    private int   $msgId = 0;
    private ?string $jobId    = null;
    private string   $blobHex  = '';
    private string   $targetHex = '';

    /** Pending submit response tracking: msgId => submitTime */
    private array $pendingSubmits = [];

    /** Stats */
    public int   $hashCount   = 0;
    public int   $shareCount  = 0;
    public int   $rejectCount = 0;
    public float $startTime   = 0;

    private bool $newJobAvailable = false;

    // ─── Construction ──────────────────────────────────────

    public function __construct(
        string $poolUrl,
        string $user = 'YOUR_WALLET_ADDRESS',
        string $pass = 'x',
        int    $variant = -1,
        string $workerId = 'phpminer',
    ) {
        // Parse pool URL
        $url = $poolUrl;
        $this->useTls = false;

        // Handle ssl://, tls:// prefixes
        if (preg_match('#^(ssl|tls)://#i', $url)) {
            $this->useTls = true;
            $url = preg_replace('#^(ssl|tls)://#i', '', $url);
        } elseif (preg_match('#^stratum\+tcp://#i', $url)) {
            $url = preg_replace('#^stratum(\+tcp)?://#i', '', $url);
        } elseif (preg_match('#^stratum\+ssl://#i', $url)) {
            $this->useTls = true;
            $url = preg_replace('#^stratum\+ssl://#i', '', $url);
        }

        $parts = explode(':', $url, 2);
        $this->host = trim($parts[0]);
        $this->port = isset($parts[1]) ? (int)$parts[1] : 3333;

        // Auto-detect TLS for common SSL ports
        if (!$this->useTls && in_array($this->port, [443, 14433, 3334, 11444])) {
            $this->useTls = true;
        }

        $this->user     = $user;
        $this->pass     = $pass;
        $this->variant  = $variant;
        $this->workerId = $workerId;
        $this->agent    = 'phpminer-php8/1.0';
    }

    // ─── Public API ────────────────────────────────────────

    public function connect(): bool {
        stratum_log("[STRATUM] Connecting to {$this->host}:{$this->port}" .
            ($this->useTls ? ' (TLS)' : '') . "...\n");

        // Build connection address
        $proto = $this->useTls ? 'tls' : 'tcp';
        $addr  = "{$proto}://{$this->host}:{$this->port}";

        $ctx = stream_context_create();
        if ($this->useTls) {
            stream_context_set_option($ctx, 'ssl', [
                'verify_peer'      => false,
                'verify_peer_name' => false,
                'allow_self_signed'=> true,
            ]);
        }

        $this->socket = @stream_socket_client(
            $addr,
            $errno,
            $errstr,
            self::CONNECT_TIMEOUT,
            STREAM_CLIENT_CONNECT,
            $ctx,
        );

        if (!$this->socket) {
            stratum_log("[STRATUM] Connection FAILED: [$errno] $errstr\n");
            return false;
        }

        // IMPORTANT: Keep socket BLOCKING during login for reliability.
        // Non-blocking fread() returns '' on no-data, which is ambiguous with EOF.
        // We switch to non-blocking only for the mining poll loop.
        stream_set_blocking($this->socket, true);
        stream_set_read_buffer($this->socket, 65536);

        // TCP keepalive
        if (function_exists('socket_import_stream')) {
            $sock = @socket_import_stream($this->socket);
            if ($sock) {
                @socket_set_option($sock, SOL_SOCKET, SO_KEEPALIVE, 1);
            }
        }

        stratum_log("[STRATUM] Connected to {$this->host}:{$this->port}\n");

        // ── Login ──
        $loginParams = [
            'agent' => $this->agent,
            'login' => $this->user,
            'pass'  => $this->pass,
        ];
        if ($this->variant >= 0) {
            $loginParams['variant'] = $this->variant;
        }

        stratum_log("[STRATUM] Sending login as {$this->user}...\n");

        $response = $this->sendRequest('login', $loginParams, self::READ_TIMEOUT);

        if (!$response) {
            stratum_log("[STRATUM] Login failed: no response from pool\n");
            $this->closeSocket();
            return false;
        }

        if (!isset($response->result)) {
            stratum_log("[STRATUM] Login failed: no result in response\n");
            stratum_log("[STRATUM] Raw response: " . json_encode($response) . "\n");
            $this->closeSocket();
            return false;
        }

        if (isset($response->result->status) && $response->result->status !== 'OK') {
            stratum_log("[STRATUM] Login REJECTED: " . ($response->result->status ?? 'unknown') . "\n");
            $this->closeSocket();
            return false;
        }

        stratum_log("[STRATUM] Logged in as {$this->user} ({$this->workerId})\n");

        // Store session ID from pool (required for submit authentication)
        if (isset($response->result->id)) {
            $this->sessionId = is_object($response->result->id)
                ? json_encode($response->result->id)
                : (string)$response->result->id;
            stratum_log("[STRATUM] Session ID: {$this->sessionId}\n");
        } else {
            stratum_log("[STRATUM] WARNING: No session ID in login response — submits may fail\n");
        }

        // Parse initial job
        if (isset($response->result->job)) {
            $this->setJob($response->result->job);
            $targetDiff = $this->targetHex !== '' ? $this->targetToDifficulty($this->targetHex) : '?';
            stratum_log("[STRATUM] Got initial job: {$this->jobId} (target: {$this->targetHex}, diff: {$targetDiff})\n");
        } else {
            stratum_log("[STRATUM] WARNING: No initial job in login response, waiting for job notification...\n");
        }

        // Now switch to non-blocking for the mining loop
        stream_set_blocking($this->socket, false);

        return true;
    }

    /**
     * Get current job data with a new random nonce injected.
     * Returns [blobBytes, nonceHex] or null if no job.
     */
    public function getJobData(): ?array {
        if ($this->blobHex === '' || $this->jobId === null) {
            return null;
        }

        $blobBytes = $this->hexToBytes($this->blobHex);

        // Generate random 32-bit nonce
        $nonce = random_int(0, 0xFFFFFFFF);

        // Inject nonce at bytes 39-42 (big-endian)
        // This is the standard nonce position for CryptoNote blobs
        $blobBytes[39] = ($nonce >> 24) & 0xFF;
        $blobBytes[40] = ($nonce >> 16) & 0xFF;
        $blobBytes[41] = ($nonce >> 8)  & 0xFF;
        $blobBytes[42] =  $nonce        & 0xFF;

        $nonceHex = sprintf('%08x', $nonce);

        return [$blobBytes, $nonceHex];
    }

    /**
     * Check if a hash meets the current target difficulty.
     * Exact port of the original phpminerBridge.js checkMetTarget().
     *
     * The target from the pool is typically shorter than the hash (e.g. 8 hex chars
     * for a 4-byte difficulty target). We compare only the LAST target.length hex
     * characters of the hash against the target, aligned at the END.
     * This checks the most-significant bytes of the LE hash.
     */
    public function meetsTarget(string $hashHex): bool {
        if ($this->targetHex === '') return false;

        $hash   = strtolower($hashHex);
        $target = strtolower($this->targetHex);
        $hashLen   = strlen($hash);
        $targetLen = strlen($target);

        // Compare last targetLen chars of hash against target (char by char, from end)
        for ($i = 0; $i < $targetLen; $i++) {
            $hi = $hashLen - $i - 1;    // from last char of hash
            $ti = $targetLen - $i - 1;  // from last char of target

            if ($hash[$hi] > $target[$ti]) return false;
            if ($hash[$hi] < $target[$ti]) return true;
        }

        return false; // Equal = doesn't meet (must be strictly below)
    }

    /**
     * Submit a share to the pool.
     */
    public function submit(string $nonceHex, string $resultHex): bool {
        $msgId = ++$this->msgId;
        $this->pendingSubmits[$msgId] = microtime(true);

        $this->sendJson([
            'id'     => $msgId,
            'method' => 'submit',
            'params' => [
                'id'      => $this->sessionId !== '' ? $this->sessionId : $this->workerId,
                'job_id'  => $this->jobId,
                'nonce'   => $nonceHex,
                'result'  => $resultHex,
            ],
        ]);

        return true; // Async — result comes later via poll()
    }

    /**
     * Poll for incoming messages (job updates, submit responses).
     * Must be called periodically in the mining loop.
     */
    public function poll(float $timeoutSec = 0.0): array {
        $events = [];

        if (!$this->socket || !is_resource($this->socket)) {
            return $events;
        }

        $r = [$this->socket];
        $w = null;
        $e = null;

        $sec = (int)$timeoutSec;
        $usec = (int)(($timeoutSec - $sec) * 1000000);
        $changed = @stream_select($r, $w, $e, $sec, $usec);

        if ($changed === false || $changed === 0) {
            return $events;
        }

        // Read all available data
        $data = $this->readAll();

        if ($data === null) {
            // Connection closed or error
            stratum_log("[STRATUM] Connection lost during poll\n");
            $this->socket = null;
            return [['type' => 'disconnected']];
        }

        if ($data === '') {
            return $events; // No data (non-blocking, shouldn't happen after select)
        }

        // Parse newline-delimited JSON
        $lines = explode("\n", $data);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;

            $msg = @json_decode($line);
            if ($msg === null) continue;

            $events = array_merge($events, $this->handleMessage($msg));
        }

        return $events;
    }

    public function isConnected(): bool {
        return $this->socket !== null && is_resource($this->socket);
    }

    public function getHashrate(): float {
        if ($this->startTime <= 0) return 0.0;
        $elapsed = microtime(true) - $this->startTime;
        return $elapsed > 0 ? $this->hashCount / $elapsed : 0.0;
    }

    public function getJobId(): ?string {
        return $this->jobId;
    }

    public function getTarget(): string {
        return $this->targetHex;
    }

    // ─── Internal: message handling ─────────────────────────

    private function handleMessage(object $msg): array {
        $events = [];

        // Server notification (no "id" field, or method field present)
        if (isset($msg->method) && !isset($msg->id)) {
            switch ($msg->method) {
                case 'job':
                    if (isset($msg->params)) {
                        $this->setJob($msg->params);
                        $events[] = ['type' => 'new_job', 'job_id' => $this->jobId];
                        stratum_log("[STRATUM] New job: {$this->jobId} (target: {$this->targetHex})\n");
                    }
                    break;

                case 'keepalived':
                case 'keepalive':
                    // Pool keepalive, ignore
                    break;

                default:
                    stratum_log("[STRATUM] Server notification: {$msg->method}\n");
                    break;
            }
            return $events;
        }

        // Response to our request (has "id")
        if (isset($msg->id)) {
            // Check if this is a submit response
            if (isset($this->pendingSubmits[$msg->id])) {
                unset($this->pendingSubmits[$msg->id]);

                $statusVal = $msg->result->status ?? null;
                $statusStr = is_object($statusVal) ? json_encode($statusVal) : (string)$statusVal;

                if ($statusStr === 'OK') {
                    $this->shareCount++;
                    $events[] = ['type' => 'accepted'];
                    stratum_log("[STRATUM] Share ACCEPTED!\n");
                } elseif (isset($msg->error)) {
                    $this->rejectCount++;
                    $errMsg = json_encode($msg->error);
                    $events[] = ['type' => 'rejected', 'reason' => $errMsg];
                    stratum_log("[STRATUM] Share REJECTED: $errMsg\n");
                } else {
                    $this->rejectCount++;
                    $events[] = ['type' => 'rejected', 'reason' => $statusStr];
                    stratum_log("[STRATUM] Share REJECTED: $statusStr\n");
                }
                return $events;
            }

            // Other responses we don't track (e.g. login already handled)
            // Ignore silently
        }

        return $events;
    }

    private function setJob(object $job): void {
        if (isset($job->job_id)) {
            $this->jobId = $job->job_id;
        }
        if (isset($job->blob)) {
            $this->blobHex = $job->blob;
        }
        if (isset($job->target)) {
            $this->targetHex = $job->target;
        }
        $this->newJobAvailable = true;
    }

    // ─── Internal: networking ───────────────────────────────

    /**
     * Send a JSON-RPC request and wait for the response (BLOCKING).
     * Socket MUST be in blocking mode when calling this.
     */
    private function sendRequest(string $method, array $params, float $timeoutSec = self::READ_TIMEOUT): ?object {
        $msgId = ++$this->msgId;
        $payload = json_encode([
            'id'     => $msgId,
            'method' => $method,
            'params' => $params,
        ]);

        $written = $this->writeLine($payload);
        if (!$written) {
            stratum_log("[STRATUM] Failed to send $method request\n");
            return null;
        }

        stratum_log("[STRATUM] Sent: $method (id=$msgId), waiting for response...\n");

        // Read until we get our response (blocking read with timeout via stream_select)
        $buffer = '';
        $start  = microtime(true);

        while (true) {
            $elapsed = microtime(true) - $start;
            if ($elapsed > $timeoutSec) {
                stratum_log("[STRATUM] Timeout after {$timeoutSec}s waiting for $method response\n");
                return null;
            }

            if (!$this->socket || !is_resource($this->socket)) {
                stratum_log("[STRATUM] Socket closed while waiting for $method response\n");
                return null;
            }

            // Wait up to 1 second for data (then loop to check timeout)
            $r = [$this->socket];
            $w = null;
            $e = null;
            $changed = @stream_select($r, $w, $e, 1, 0);

            if ($changed === false) {
                // stream_select error (interrupted by signal, etc.)
                continue;
            }

            if ($changed === 0) {
                // No data within 1s, loop back to check overall timeout
                continue;
            }

            // Data available — read it (blocking socket, so fread will return data)
            $chunk = @fread($this->socket, 65536);

            if ($chunk === false) {
                stratum_log("[STRATUM] Read error while waiting for $method response\n");
                return null;
            }

            if ($chunk === '') {
                // EOF — connection closed by server
                stratum_log("[STRATUM] Connection closed by pool while waiting for $method response\n");
                $this->socket = null;
                return null;
            }

            $buffer .= $chunk;

            // Try to parse complete lines from buffer
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line   = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 1);

                $line = trim($line);
                if ($line === '') continue;

                stratum_log("[STRATUM] Recv: $line\n");

                $msg = @json_decode($line);
                if ($msg === null) {
                    stratum_log("[STRATUM] Invalid JSON from pool, skipping\n");
                    continue;
                }

                // Is this our response?
                if (isset($msg->id) && (int)$msg->id === $msgId) {
                    return $msg;
                }

                // Handle other messages that arrive while we wait (e.g. job notifications)
                if (isset($msg->method) && $msg->method === 'job' && isset($msg->params)) {
                    $this->setJob($msg->params);
                    stratum_log("[STRATUM] Got job notification while waiting for login response\n");
                }
            }
        }
    }

    /**
     * Read all available data from socket (non-blocking friendly).
     * Returns string data, empty string if no data, null on error/disconnect.
     */
    private function readAll(): ?string {
        $data = '';
        while (true) {
            $chunk = @fread($this->socket, 65536);
            if ($chunk === false) {
                return null; // Error
            }
            if ($chunk === '') {
                return $data; // No more data available
            }
            $data .= $chunk;
        }
    }

    /**
     * Send a JSON message (fire-and-forget).
     */
    private function sendJson(array $msg): void {
        $this->writeLine(json_encode($msg));
    }

    /**
     * Write a line to socket. Returns true on success, false on failure.
     */
    private function writeLine(string $data): bool {
        if (!$this->socket || !is_resource($this->socket)) {
            stratum_log("[STRATUM] Write error: not connected\n");
            return false;
        }

        $result = @fwrite($this->socket, $data . "\n");
        if ($result === false) {
            stratum_log("[STRATUM] Write failed — connection lost\n");
            $this->socket = null;
            return false;
        }

        return true;
    }

    private function closeSocket(): void {
        if ($this->socket && is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    // ─── Internal: utilities ────────────────────────────────

    private function hexToBytes(string $hex): array {
        $bytes = [];
        $len = strlen($hex);
        for ($i = 0; $i < $len; $i += 2) {
            $bytes[] = hexdec(substr($hex, $i, 2));
        }
        return $bytes;
    }

    /**
     * Convert target hex to difficulty (for display).
     */
    private function targetToDifficulty(string $targetHex): string {
        // Difficulty = 2^256 / target (approximately)
        // For display, we just show the target string
        try {
            $target = gmp_init($targetHex, 16);
            $max    = gmp_pow(2, 256);
            if (gmp_cmp($target, 0) <= 0) return 'inf';
            $diff   = gmp_div($max, $target);
            $str    = gmp_strval($diff);
            if (strlen($str) > 12) {
                return substr($str, 0, 4) . '.' . substr($str, 4, 2) . 'e' . (strlen($str) - 1);
            }
            return $str;
        } catch (\Throwable $e) {
            return '?';
        }
    }

    public function __destruct() {
        $this->closeSocket();
    }
}

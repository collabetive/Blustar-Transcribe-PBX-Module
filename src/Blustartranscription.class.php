<?php

namespace FreePBX\modules;

class Blustartranscription extends \FreePBX_Helpers implements \BMO
{
    private const CONF_FILE = '/etc/asterisk/transcription.conf';

    /** The transcribe connector container's spool, shared with it by a bind mount. */
    public const SPOOL_DIR = '/var/spool/asterisk/blustar-transcribe';

    /** The connector rewrites its heartbeat every few seconds; older than this means it is down. */
    private const HEARTBEAT_MAX_AGE = 120;

    private const DEFAULTS = [
        'delivery'           => 'http',
        'server_host'        => '',
        'server_port'        => '8600',
        'api_key'            => '',
        'enabled'            => 'true',
        'log_retention_days' => '30',
    ];

    public function install()
    {
    }

    public function uninstall()
    {
    }

    public function backup()
    {
    }

    public function restore($backup)
    {
    }

    /** Error message from the last failed save in this request, shown by the view. */
    private ?string $saveError = null;

    public function doConfigPageInit($page)
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return;
        }

        if (isset($_POST['action']) && $_POST['action'] === 'save_settings') {
            if (!$this->verifyCsrfToken($_POST['csrf_token'] ?? '')) {
                $this->saveError = 'Security token missing or expired. Please reload the page and try again.';
                return;
            }
            try {
                $this->saveSettings($_POST);
            } catch (\InvalidArgumentException $e) {
                $this->saveError = $e->getMessage();
            }
        }
    }

    public function getSaveError(): ?string
    {
        return $this->saveError;
    }

    // --- CSRF protection ---

    private const CSRF_SESSION_KEY = 'blustartranscription_csrf';

    public function getCsrfToken(): string
    {
        if (empty($_SESSION[self::CSRF_SESSION_KEY])) {
            $_SESSION[self::CSRF_SESSION_KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::CSRF_SESSION_KEY];
    }

    public function verifyCsrfToken(string $token): bool
    {
        $expected = $_SESSION[self::CSRF_SESSION_KEY] ?? '';
        return $expected !== '' && $token !== '' && hash_equals($expected, $token);
    }

    // --- AJAX (FreePBX BMO pattern) ---

    public function ajaxRequest($req, &$setting)
    {
        switch ($req) {
            case 'test_api':
            case 'purge_logs':
                return true;
        }
        return false;
    }

    public function ajaxHandler()
    {
        $command = $_REQUEST['command'] ?? '';

        // State-changing / outbound-request commands must be POSTed with a valid token
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return ['success' => false, 'message' => 'Method not allowed'];
        }
        if (!$this->verifyCsrfToken($_POST['csrf_token'] ?? '')) {
            return ['success' => false, 'message' => 'Security token missing or expired. Please reload the page and try again.'];
        }

        switch ($command) {
            case 'test_api':
                return $this->testApiConnection();

            case 'purge_logs':
                $deleted = $this->purgeLogs();
                return ['success' => true, 'message' => "Purged {$deleted} old log entries"];

            default:
                return ['success' => false, 'message' => 'Unknown command'];
        }
    }

    // --- Configuration ---

    public function getSettingValue(string $key): string
    {
        $val = $this->getConfig($key);
        if ($val === false || $val === null) {
            return self::DEFAULTS[$key] ?? '';
        }
        return (string) $val;
    }

    public function getAllSettings(): array
    {
        $settings = [];
        foreach (self::DEFAULTS as $key => $default) {
            $settings[$key] = $this->getSettingValue($key);
        }
        return $settings;
    }

    /**
     * Validate and persist settings.
     *
     * @throws \InvalidArgumentException on invalid input (nothing is written)
     */
    public function saveSettings(array $post): bool
    {
        $clean = [];
        foreach (self::DEFAULTS as $key => $default) {
            if (isset($post[$key]) && is_string($post[$key])) {
                $clean[$key] = $this->validateSetting($key, trim($post[$key]));
            }
        }

        // The transcription server's address and key are only used for direct HTTP delivery
        $delivery = $clean['delivery'] ?? $this->getSettingValue('delivery');
        if ($delivery === 'http') {
            $host = $clean['server_host'] ?? $this->getSettingValue('server_host');
            $key  = $clean['api_key'] ?? $this->getSettingValue('api_key');
            if ($host === '' || $key === '') {
                throw new \InvalidArgumentException('Server host and API key are required for direct HTTP delivery');
            }
        }

        // Radio buttons always send a value, but normalize to 'true'/'false'
        $enabledVal = ($post['enabled'] ?? 'false') === 'true' ? 'true' : 'false';

        foreach ($clean as $key => $value) {
            $this->setConfig($key, $value);
        }
        $this->setConfig('enabled', $enabledVal);

        $this->writeConfFile();
        needreload();
        return true;
    }

    /**
     * Validate a single setting value. Values end up in a shell-sourced config
     * file and in URLs, so they are restricted to safe character sets.
     */
    private function validateSetting(string $key, string $value): string
    {
        switch ($key) {
            case 'delivery':
                if (!in_array($value, ['connector', 'http'], true)) {
                    throw new \InvalidArgumentException('Delivery must be connector or http');
                }
                return $value;

            case 'server_host':
                if ($value === '') {
                    return ''; // required only for direct HTTP delivery, checked in saveSettings()
                }
                $isIp = filter_var($value, FILTER_VALIDATE_IP) !== false;
                $isHost = strlen($value) <= 253
                    && preg_match('/^(?!-)[A-Za-z0-9-]{1,63}(?<!-)(\.(?!-)[A-Za-z0-9-]{1,63}(?<!-))*$/', $value) === 1;
                if (!$isIp && !$isHost) {
                    throw new \InvalidArgumentException('Server host must be a valid hostname or IP address');
                }
                return $value;

            case 'server_port':
                if (preg_match('/^\d{1,5}$/', $value) !== 1 || (int) $value < 1 || (int) $value > 65535) {
                    throw new \InvalidArgumentException('Server port must be a number between 1 and 65535');
                }
                return (string) (int) $value;

            case 'log_retention_days':
                if (preg_match('/^\d{1,3}$/', $value) !== 1 || (int) $value < 1 || (int) $value > 365) {
                    throw new \InvalidArgumentException('Log retention must be between 1 and 365 days');
                }
                return (string) (int) $value;

            case 'api_key':
                // Sent as an HTTP header; reject control characters (header injection) and absurd lengths
                if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || strlen($value) > 512) {
                    throw new \InvalidArgumentException('API key contains invalid characters');
                }
                return $value;

            case 'enabled':
                return $value === 'true' ? 'true' : 'false';

            default:
                return $value;
        }
    }

    public function writeConfFile(): void
    {
        $settings = $this->getAllSettings();

        $lines = [
            '# Auto-generated by FreePBX Transcription module',
            '# Do not edit manually — changes will be overwritten',
            '',
        ];

        foreach ($settings as $key => $value) {
            // Shell-safe quoting
            $escaped = str_replace("'", "'\\''", $value);
            $lines[] = strtoupper($key) . "='" . $escaped . "'";
        }

        $content = implode("\n", $lines) . "\n";
        file_put_contents(self::CONF_FILE, $content);
        chmod(self::CONF_FILE, 0640);
        chown(self::CONF_FILE, 'asterisk');
        chgrp(self::CONF_FILE, 'asterisk');
    }

    // --- Logging ---

    public function addLog(string $filename, string $status, string $errorMsg = ''): void
    {
        $db = \FreePBX::Database();
        $stmt = $db->prepare(
            "INSERT INTO transcription_log (filename, status, error_msg) VALUES (?, ?, ?)"
        );
        $stmt->execute([$filename, $status, $errorMsg]);
    }

    /**
     * Move the connector's outcomes (results/*.json, one per recording) into the
     * transfer log. The connector cannot reach the FreePBX database, so it drops
     * these files instead. Returns how many were imported.
     */
    public function ingestConnectorResults(): int
    {
        $files = glob(self::SPOOL_DIR . '/results/*.json') ?: [];
        $imported = 0;
        foreach ($files as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (is_array($data) && isset($data['fileName'], $data['status'])) {
                $status = $data['status'] === 'success' ? 'success' : 'error';
                $this->addLog((string) $data['fileName'], $status, substr((string) ($data['error'] ?? ''), 0, 2000));
                $imported++;
            }
            @unlink($file);
        }
        return $imported;
    }

    public function getLogs(int $page = 1, int $perPage = 50, string $statusFilter = ''): array
    {
        try {
            $this->ingestConnectorResults();
        } catch (\Throwable $e) {
            // Never let a bad result file break the log page
        }

        $db = \FreePBX::Database();
        $offset = ($page - 1) * $perPage;

        $where = '';
        $params = [];
        if ($statusFilter !== '') {
            $where = 'WHERE status = ?';
            $params[] = $statusFilter;
        }

        // Count total
        $countSql = "SELECT COUNT(*) FROM transcription_log $where";
        $stmt = $db->prepare($countSql);
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();

        // Fetch page — LIMIT/OFFSET must be bound as integers
        $sql = "SELECT * FROM transcription_log $where ORDER BY timestamp DESC LIMIT " . (int) $perPage . " OFFSET " . (int) $offset;
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return [
            'rows'     => $rows,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => (int) ceil($total / $perPage),
        ];
    }

    public function purgeLogs(): int
    {
        $days = (int) $this->getSettingValue('log_retention_days');
        if ($days <= 0) {
            $days = 30;
        }

        $db = \FreePBX::Database();
        $stmt = $db->prepare(
            "DELETE FROM transcription_log WHERE timestamp < DATE_SUB(NOW(), INTERVAL ? DAY)"
        );
        $stmt->execute([$days]);
        return $stmt->rowCount();
    }

    // --- Connection Testing ---

    public function testApiConnection(): array
    {
        if ($this->getSettingValue('delivery') === 'connector') {
            return $this->testConnector();
        }

        $host = $this->getSettingValue('server_host');
        $port = $this->getSettingValue('server_port');
        $apiKey = $this->getSettingValue('api_key');

        if (empty($host)) {
            return ['success' => false, 'message' => 'Server host is required'];
        }

        $results = [];

        // Test 1: Health endpoint (no auth required)
        $healthUrl = "http://{$host}:{$port}/health";
        $ch = curl_init($healthUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $connectTime = round(curl_getinfo($ch, CURLINFO_CONNECT_TIME) * 1000);
        $totalTime = round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($error) {
            $detail = match ($errno) {
                7       => "Connection refused — is the transcription service running on {$host}:{$port}?",
                6       => "Could not resolve host '{$host}' — check the hostname/IP",
                28      => "Connection timed out after 5s — check firewall rules and that {$host}:{$port} is reachable",
                default => $error,
            };
            return [
                'success' => false,
                'message' => "Cannot reach {$healthUrl} — {$detail}",
            ];
        }

        if ($httpCode !== 200) {
            return [
                'success' => false,
                'message' => "Health check returned HTTP {$httpCode} (expected 200). Response: " . substr($response, 0, 200),
            ];
        }

        $results[] = "Health OK ({$totalTime}ms)";

        // Test 2: Webhook auth (send empty body to verify API key works)
        if (!empty($apiKey)) {
            $webhookUrl = "http://{$host}:{$port}/webhook";
            $ch = curl_init($webhookUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => '{}',
                CURLOPT_HTTPHEADER     => [
                    'Content-Type: application/json',
                    'X-API-KEY: ' . $apiKey,
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 401) {
                $results[] = "API key REJECTED — check the key matches the server's API_KEY";
                return [
                    'success' => false,
                    'message' => implode('. ', $results),
                ];
            } elseif ($httpCode === 400) {
                // 400 = Bad Request means auth passed but payload was invalid (expected)
                $results[] = "API key accepted";
            } else {
                $results[] = "Webhook returned HTTP {$httpCode}: " . substr($response, 0, 200);
            }
        } else {
            $results[] = "API key not configured — skipped auth test";
        }

        return [
            'success' => true,
            'message' => implode('. ', $results),
        ];
    }

    /**
     * Connector mode: the container writes a heartbeat file (JSON) into the spool
     * every few seconds with what it is doing. Report whether it is alive and healthy.
     */
    public function testConnector(): array
    {
        $file = self::SPOOL_DIR . '/heartbeat.json';
        if (!is_file($file)) {
            return [
                'success' => false,
                'message' => 'Transcribe connector not running: no heartbeat at ' . $file
                    . '. Start the blustar-transcribe-connector container on this PBX.',
            ];
        }

        $age = time() - (int) filemtime($file);
        $hb  = json_decode((string) @file_get_contents($file), true) ?: [];
        $pending = (int) ($hb['pending'] ?? 0);
        $lastError = (string) ($hb['lastError'] ?? '');

        if ($age > self::HEARTBEAT_MAX_AGE) {
            return [
                'success' => false,
                'message' => "Transcribe connector heartbeat is {$age}s old — the container looks stopped. {$pending} recording(s) waiting.",
            ];
        }

        $parts = ["Connector running (heartbeat {$age}s ago)", "{$pending} recording(s) waiting"];
        if (!empty($hb['lastSentAt'])) {
            $parts[] = 'last sent ' . $hb['lastSentAt'];
        }
        if ($lastError !== '') {
            $parts[] = 'last error: ' . $lastError;
        }
        return [
            'success' => ($hb['healthy'] ?? true) && $lastError === '',
            'message' => implode('. ', $parts),
        ];
    }

    // --- Agent lookup ---

    /**
     * Resolve who answered a call from Asterisk's own records.
     *
     * FreePBX names queue recordings q-<queue>-<callerid>-...-<uniqueid>, so the
     * filename never carries the agent. Asterisk does record it, keyed on the
     * caller channel's uniqueid (the trailing "epoch.seq" of every recording):
     *
     *   1. queue_log CONNECT   -> queue + member name, written the moment an agent answers
     *   2. CDR rows (linkedid)  -> the answered extension; also covers direct and ring-group calls
     *   3. FreePBX users table  -> display name for an extension, or extension for a unique name
     *
     * Every value is '' when unknown. Never throws.
     */
    public function lookupAgent(string $uniqueid): array
    {
        $agent = ['extension' => '', 'name' => '', 'queue' => ''];
        if ($uniqueid === '') {
            return $agent;
        }

        try {
            $peerUniqueid = '';
            $connect = $this->queueConnectEvent($uniqueid);
            if ($connect !== null) {
                $agent['queue'] = $connect['queue'];
                $peerUniqueid  = $connect['peer_uniqueid'];
                // FreePBX normally logs the member's display name; some setups log the interface.
                $ext = $this->extensionFromChannel($connect['agent']);
                if ($ext !== '') {
                    $agent['extension'] = $ext;
                } else {
                    $agent['name'] = $connect['agent'];
                }
            }

            if ($agent['extension'] === '') {
                $agent['extension'] = $this->answeredExtensionFromCdr($uniqueid, $peerUniqueid, $agent['queue']);
            }
            if ($agent['extension'] === '' && $agent['name'] !== '') {
                $agent['extension'] = $this->extensionForName($agent['name']);
            }
            if ($agent['name'] === '' && $agent['extension'] !== '') {
                $agent['name'] = $this->nameForExtension($agent['extension']);
            }
        } catch (\Throwable $e) {
            error_log('blustartranscription: agent lookup failed for ' . $uniqueid . ': ' . $e->getMessage());
        }

        return $agent;
    }

    /** Extract the uniqueid ("1712345678.123") from a recording filename, or '' if absent. */
    public static function uniqueidFromFilename(string $filename): string
    {
        $stem = basename($filename);
        if (preg_match('/^\d+\.\d+$/', $stem)) {
            return $stem;
        }
        return preg_match('/-(\d+\.\d+)(?:\.\w+)?$/', $stem, $m) ? $m[1] : '';
    }

    /**
     * The queue_log CONNECT event for a call: from the queuelog table when queue_log is routed
     * to the CDR database, otherwise from the flat file. Keys: queue, agent, peer_uniqueid.
     */
    private function queueConnectEvent(string $uniqueid): ?array
    {
        $cdr = $this->cdrDb();
        if ($cdr !== null) {
            try {
                $stmt = $cdr->prepare(
                    "SELECT queuename, agent, data2 FROM queuelog WHERE callid = ? AND event = 'CONNECT' ORDER BY time LIMIT 1"
                );
                $stmt->execute([$uniqueid]);
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);
                if ($row) {
                    return [
                        'queue'         => (string) $row['queuename'],
                        'agent'         => (string) $row['agent'],
                        'peer_uniqueid' => (string) $row['data2'],
                    ];
                }
            } catch (\PDOException) {
                // No queuelog table on this box; fall through to the file.
            }
        }

        $file = '/var/log/asterisk/queue_log';
        if (is_readable($file)) {
            $lines = [];
            exec('grep -F -- ' . escapeshellarg('|' . $uniqueid . '|') . ' ' . escapeshellarg($file), $lines);
            foreach ($lines as $line) {
                // time|callid|queuename|agent|event|data1|data2|data3...
                $f = explode('|', trim($line));
                if (($f[1] ?? '') === $uniqueid && ($f[4] ?? '') === 'CONNECT') {
                    return [
                        'queue'         => $f[2] ?? '',
                        'agent'         => $f[3] ?? '',
                        'peer_uniqueid' => $f[6] ?? '',
                    ];
                }
            }
        }

        return null;
    }

    /**
     * The extension that answered, from CDR rows sharing the caller's linkedid.
     * CDRs are posted at channel teardown, so they can trail the recording by a
     * moment; the CLI helper retries to cover that.
     */
    private function answeredExtensionFromCdr(string $uniqueid, string $peerUniqueid, string $queue): string
    {
        $cdr = $this->cdrDb();
        if ($cdr === null) {
            return '';
        }

        $candidates = [];

        if ($peerUniqueid !== '') {
            $stmt = $cdr->prepare('SELECT channel FROM cdr WHERE uniqueid = ? LIMIT 1');
            $stmt->execute([$peerUniqueid]);
            $candidates[] = $this->extensionFromChannel((string) $stmt->fetchColumn());
        }

        $stmt = $cdr->prepare(
            "SELECT channel, dst, dstchannel FROM cdr WHERE linkedid = ? AND disposition = 'ANSWERED' ORDER BY calldate"
        );
        $stmt->execute([$uniqueid]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $candidates[] = $this->extensionFromChannel((string) $row['dstchannel']);
            if (preg_match('/^\d{2,7}$/', (string) $row['dst']) && (string) $row['dst'] !== $queue) {
                $candidates[] = (string) $row['dst'];
            }
            $candidates[] = $this->extensionFromChannel((string) $row['channel']);
        }

        $candidates = array_values(array_unique(array_filter($candidates)));
        // Prefer a candidate that is a real extension: dst can also be a ring group or queue number.
        foreach ($candidates as $ext) {
            if ($this->nameForExtension($ext) !== '') {
                return $ext;
            }
        }
        return $candidates[0] ?? '';
    }

    /** "Local/201@from-queue-0000000a;1" or "PJSIP/201-00000abc" -> "201"; '' for anything else. */
    private function extensionFromChannel(string $channel): string
    {
        return preg_match('#^(?:Local|PJSIP|SIP|IAX2)/(\d{2,7})[@-]#', $channel, $m) ? $m[1] : '';
    }

    private function nameForExtension(string $extension): string
    {
        $stmt = \FreePBX::Database()->prepare('SELECT name FROM users WHERE extension = ? LIMIT 1');
        $stmt->execute([$extension]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    /** Extension for a display name, only when exactly one extension carries that name. */
    private function extensionForName(string $name): string
    {
        $stmt = \FreePBX::Database()->prepare('SELECT extension FROM users WHERE name = ? LIMIT 2');
        $stmt->execute([$name]);
        $rows = $stmt->fetchAll(\PDO::FETCH_COLUMN);
        return count($rows) === 1 ? (string) $rows[0] : '';
    }

    /**
     * PDO handle to the CDR database. Honours the CDRDB* advanced settings and falls
     * back to the main FreePBX credentials, as the stock cdr module does. null if unreachable.
     */
    private function cdrDb(): ?\PDO
    {
        static $pdo = false;
        if ($pdo !== false) {
            return $pdo;
        }

        $get = static function (string $key): string {
            $v = \FreePBX::Config()->get($key);
            if ($v === null || $v === false || $v === '') {
                global $amp_conf;
                $v = $amp_conf[$key] ?? '';
            }
            return (string) $v;
        };

        $host = $get('CDRDBHOST') ?: ($get('AMPDBHOST') ?: 'localhost');
        $port = $get('CDRDBPORT') ?: ($get('AMPDBPORT') ?: '3306');
        $name = $get('CDRDBNAME') ?: 'asteriskcdrdb';
        $user = $get('CDRDBUSER') ?: $get('AMPDBUSER');
        $pass = $get('CDRDBPASS') ?: $get('AMPDBPASS');

        try {
            $pdo = new \PDO(
                "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4",
                $user,
                $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5]
            );
        } catch (\PDOException $e) {
            error_log('blustartranscription: cannot connect to CDR database: ' . $e->getMessage());
            $pdo = null;
        }
        return $pdo;
    }
}

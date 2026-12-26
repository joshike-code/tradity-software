<?php

require_once __DIR__ . '/../config/db.php';

class EmailRiskService
{
    private static bool $schemaEnsured = false;
    private static ?array $blocklistMap = null;

    public const BLOCKLIST_URLS = [
        'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/main/disposable_email_blocklist.conf',
        'https://raw.githubusercontent.com/disposable/disposable-email-domains/master/domains.txt',
    ];

    public const TRUSTED_DOMAINS = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
        'yahoo.com', 'yahoo.co.uk', 'yahoo.ca', 'yahoo.fr', 'yahoo.de',
        'icloud.com', 'me.com', 'mac.com',
        'proton.me', 'protonmail.com', 'pm.me',
        'aol.com', 'zoho.com', 'gmx.com', 'gmx.de', 'yandex.com', 'yandex.ru',
        'mail.com', 'fastmail.com', 'hey.com', 'tutanota.com', 'tuta.io',
    ];

    public const SEED_DISPOSABLE_DOMAINS = [
        'uvorion.com', 'orcagator.com', 'grabmail.io', 'mailinator.com', 'guerrillamail.com',
        'guerrillamail.org', 'guerrillamail.net', 'guerrillamailblock.com', 'guerrillamail.biz',
        'guerrillamail.de', 'grr.la', 'sharklasers.com', '10minutemail.com', '10minutemail.net',
        'yopmail.com', 'yopmail.fr', 'yopmail.net', 'tempmail.com', 'temp-mail.org', 'temp-mail.io',
        'tempmailo.com', 'tmpmail.org', 'tmpmail.net', 'trashmail.com', 'trashmail.net',
        'dispostable.com', 'maildrop.cc', 'getnada.com', 'nada.email', 'mohmal.com',
        '1secmail.com', '1secmail.org', '1secmail.net', 'emailondeck.com', 'fakeinbox.com',
        'throwawaymail.com', 'burnermail.io', 'inboxkitten.com', 'moakt.com', 'mailnesia.com',
        'tempail.com', 'mintemail.com', 'spamgourmet.com', 'mytemp.email', 'harakirimail.com',
        'crazymailing.com', 'dropmail.me', 'mailsac.com', 'mailcatch.com', 'mail.tm',
        'mail.gw', 'discard.email',
    ];

    public const SUSPICIOUS_MX_FRAGMENTS = [
        'grabmail', 'tempmail', 'temp-mail', 'guerrillamail', 'mailinator', 'yopmail',
        'maildrop', 'trashmail', '1secmail', 'sharklasers', 'mohmal', 'emailondeck',
        'inboxkitten', 'burnermail', 'dispostable', 'moakt', 'mailnesia', 'fakemail',
        'throwaway', 'dropmail', 'mailsac', 'mailcatch', 'tempmailo', 'tmpmail',
        'mail.tm', 'mailgw', '10minutemail', 'tempail', 'grr.la', 'anonaddy',
        'simplelogin', 'cock.li',
    ];

    private static function storageDir(): string
    {
        $dir = __DIR__ . '/../storage';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir;
    }

    private static function blocklistFile(): string
    {
        return self::storageDir() . '/disposable_domains.txt';
    }

    private static function metaFile(): string
    {
        return self::storageDir() . '/disposable_domains.meta.json';
    }

    public static function ensureSchema($conn = null): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        try {
            $db = $conn ?: Database::ensureConnection();
            $existingCols = [];
            $colRes = $db->query("SHOW COLUMNS FROM users");
            if ($colRes) {
                while ($r = $colRes->fetch_assoc()) {
                    $existingCols[$r['Field']] = true;
                }
            }

            $cols = [
                'kyc_overrides_json'    => "ALTER TABLE users ADD COLUMN kyc_overrides_json TEXT NULL DEFAULT NULL",
                'is_suspicious'         => "ALTER TABLE users ADD COLUMN is_suspicious TINYINT UNSIGNED NOT NULL DEFAULT 0",
                'risk_score'            => "ALTER TABLE users ADD COLUMN risk_score TINYINT UNSIGNED NOT NULL DEFAULT 0",
                'risk_reasons_json'     => "ALTER TABLE users ADD COLUMN risk_reasons_json TEXT NULL DEFAULT NULL",
                'risk_source'           => "ALTER TABLE users ADD COLUMN risk_source VARCHAR(80) NULL DEFAULT NULL",
                'suspicious_flagged_at' => "ALTER TABLE users ADD COLUMN suspicious_flagged_at DATETIME NULL DEFAULT NULL",
                'suspicious_cleared_at' => "ALTER TABLE users ADD COLUMN suspicious_cleared_at DATETIME NULL DEFAULT NULL",
                'suspicious_cleared_by' => "ALTER TABLE users ADD COLUMN suspicious_cleared_by INT NULL DEFAULT NULL",
            ];
            foreach ($cols as $name => $sql) {
                if (!isset($existingCols[$name])) {
                    @$db->query($sql);
                }
            }

            $idxRes = $db->query("SHOW INDEX FROM users WHERE Key_name = 'idx_users_suspicious'");
            if (!$idxRes || $idxRes->num_rows === 0) {
                @$db->query("ALTER TABLE users ADD INDEX idx_users_suspicious (role, is_suspicious)");
            }

            @$db->query("CREATE TABLE IF NOT EXISTS suspicious_email_domains_cache (
                domain VARCHAR(190) NOT NULL PRIMARY KEY,
                is_disposable TINYINT UNSIGNED NOT NULL DEFAULT 1,
                source VARCHAR(64) NOT NULL,
                mx_hosts VARCHAR(255) NULL DEFAULT NULL,
                checked_at DATETIME NOT NULL,
                INDEX idx_sedc_checked (checked_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (\Throwable $e) {
            error_log('EmailRiskService::ensureSchema warning: ' . $e->getMessage());
        }
    }

    public static function extractDomain(string $email): string
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return '';
        }
        return trim(substr($email, $at + 1));
    }

    private static function loadBlocklistMap(): array
    {
        if (self::$blocklistMap !== null) {
            return self::$blocklistMap;
        }

        $map = [];
        foreach (self::SEED_DISPOSABLE_DOMAINS as $d) {
            $map[strtolower($d)] = true;
        }

        $file = self::blocklistFile();
        if (is_file($file) && is_readable($file)) {
            $fh = @fopen($file, 'r');
            if ($fh) {
                while (($line = fgets($fh)) !== false) {
                    $d = strtolower(trim($line));
                    if ($d !== '' && $d[0] !== '#') {
                        $map[$d] = true;
                    }
                }
                fclose($fh);
            }
        }

        self::$blocklistMap = $map;
        return $map;
    }

    private static function isInBlocklist(string $domain): bool
    {
        if ($domain === '') {
            return false;
        }
        $map = self::loadBlocklistMap();
        if (isset($map[$domain])) {
            return true;
        }
        // Check parent domains for subdomains (e.g. a.b.mailinator.com -> mailinator.com)
        $parts = explode('.', $domain);
        while (count($parts) > 2) {
            array_shift($parts);
            $parent = implode('.', $parts);
            if (isset($map[$parent])) {
                return true;
            }
        }
        return false;
    }

    public static function syncBlocklistsIfDue(bool $force = false): array
    {
        $listPath = self::blocklistFile();
        $metaPath = self::metaFile();

        if (!$force && is_file($listPath) && @filesize($listPath) > 1000 && is_file($metaPath)) {
            $meta = json_decode((string)@file_get_contents($metaPath), true);
            $syncedAt = is_array($meta) ? strtotime((string)($meta['synced_at'] ?? '')) : false;
            if ($syncedAt !== false && (time() - $syncedAt) < 86400) {
                return ['ok' => true, 'skipped' => true, 'reason' => 'not_due', 'domain_count' => (int)($meta['domain_count'] ?? 0)];
            }
        }

        $domains = [];
        foreach (self::SEED_DISPOSABLE_DOMAINS as $d) {
            $domains[strtolower($d)] = true;
        }

        $sourcesOk = [];
        $sourcesFailed = [];

        foreach (self::BLOCKLIST_URLS as $url) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT        => 12,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'Traditi-RiskSync/1.0',
            ]);
            $body = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if (!is_string($body) || $httpCode < 200 || $httpCode >= 300 || strlen($body) < 100) {
                $sourcesFailed[] = $url;
                continue;
            }

            $added = 0;
            $lines = preg_split('/\r\n|\r|\n/', $body);
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $d = strtolower(trim($line));
                    if ($d === '' || $d[0] === '#') {
                        continue;
                    }
                    if (preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $d)) {
                        $domains[$d] = true;
                        $added++;
                    }
                }
            }
            if ($added > 0) {
                $sourcesOk[] = $url;
            } else {
                $sourcesFailed[] = $url;
            }
        }

        // Preserve existing good file if all remote downloads failed
        if (empty($sourcesOk) && is_file($listPath) && @filesize($listPath) > 1000) {
            return ['ok' => false, 'skipped' => false, 'reason' => 'all_sources_failed', 'sources_failed' => $sourcesFailed];
        }

        $sorted = array_keys($domains);
        sort($sorted, SORT_STRING);

        $tmpPath = $listPath . '.tmp.' . getmypid();
        $content = implode("\n", $sorted) . "\n";
        if (@file_put_contents($tmpPath, $content, LOCK_EX) === false) {
            return ['ok' => false, 'error' => 'failed_to_write_blocklist'];
        }
        if (!@rename($tmpPath, $listPath)) {
            @unlink($tmpPath);
            return ['ok' => false, 'error' => 'failed_to_rename_blocklist'];
        }

        $meta = [
            'synced_at'      => gmdate('Y-m-d\TH:i:s\Z'),
            'domain_count'   => count($sorted),
            'sources_ok'     => $sourcesOk,
            'sources_failed' => $sourcesFailed,
        ];
        @file_put_contents($metaPath, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);

        // Reset in-memory map so fresh list is used immediately
        self::$blocklistMap = null;

        return [
            'ok'             => true,
            'skipped'        => false,
            'domain_count'   => count($sorted),
            'sources_ok'     => $sourcesOk,
            'sources_failed' => $sourcesFailed,
        ];
    }

    private static function cacheGet($db, string $domain): ?array
    {
        try {
            $st = $db->prepare("SELECT domain, is_disposable, source, mx_hosts, checked_at FROM suspicious_email_domains_cache WHERE domain = ? LIMIT 1");
            if (!$st) {
                return null;
            }
            $st->bind_param('s', $domain);
            $st->execute();
            $row = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$row) {
                return null;
            }
            $ttl = !empty($row['is_disposable']) ? (30 * 86400) : (7 * 86400);
            $checkedTs = strtotime((string)$row['checked_at'] . ' UTC');
            if ($checkedTs === false || (time() - $checkedTs) > $ttl) {
                return null;
            }
            return $row;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function cachePut($db, string $domain, bool $isDisposable, string $source, array $mxHosts = []): void
    {
        try {
            $dispInt = $isDisposable ? 1 : 0;
            $src = mb_substr($source, 0, 64);
            $mxStr = !empty($mxHosts) ? mb_substr(implode(',', $mxHosts), 0, 255) : null;
            $now = gmdate('Y-m-d H:i:s');
            $st = $db->prepare(
                "INSERT INTO suspicious_email_domains_cache (domain, is_disposable, source, mx_hosts, checked_at)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE is_disposable = VALUES(is_disposable), source = VALUES(source), mx_hosts = COALESCE(VALUES(mx_hosts), mx_hosts), checked_at = VALUES(checked_at)"
            );
            if ($st) {
                $st->bind_param('sisss', $domain, $dispInt, $src, $mxStr, $now);
                $st->execute();
                $st->close();
            }
        } catch (\Throwable $e) {
            // Non-fatal
        }
    }

    private static function httpGetJson(string $url): ?array
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT        => 2,
            CURLOPT_TIMEOUT_MS     => 2500,
            CURLOPT_CONNECTTIMEOUT_MS => 1500,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'Traditi-RiskCheck/1.0',
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($raw) || $code < 200 || $code >= 300 || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function checkLiveDisposableApis(string $email, string $domain): ?array
    {
        // 1. DeBounce (zero key)
        $r1 = self::httpGetJson('https://disposable.debounce.io/?email=' . rawurlencode($email));
        if (is_array($r1) && array_key_exists('disposable', $r1)) {
            $isDisp = ($r1['disposable'] === true || strtolower((string)$r1['disposable']) === 'true');
            return ['is_disposable' => $isDisp, 'source' => 'api_debounce'];
        }

        // 2. Kickbox open endpoint (zero key)
        $r2 = self::httpGetJson('https://open.kickbox.com/v1/disposable/' . rawurlencode($domain));
        if (is_array($r2) && array_key_exists('disposable', $r2)) {
            return ['is_disposable' => ($r2['disposable'] === true), 'source' => 'api_kickbox'];
        }

        // 3. Disify (zero key)
        $r3 = self::httpGetJson('https://www.disify.com/api/email/' . rawurlencode($email));
        if (is_array($r3) && array_key_exists('disposable', $r3)) {
            return ['is_disposable' => ($r3['disposable'] === true), 'source' => 'api_disify'];
        }

        return null;
    }

    public static function evaluateEmail(string $email, ?string $ipAddress = null, array $options = []): array
    {
        $domain = self::extractDomain($email);
        $score = 0;
        $reasons = [];
        $source = 'clean';
        $mxHosts = [];

        $allowNetwork = array_key_exists('allow_network', $options) ? (bool)$options['allow_network'] : true;
        $allowDns = array_key_exists('allow_dns', $options) ? (bool)$options['allow_dns'] : true;
        $mockMx = (isset($options['mock_mx_hosts']) && is_array($options['mock_mx_hosts'])) ? $options['mock_mx_hosts'] : null;

        $db = null;
        try {
            $db = Database::ensureConnection();
            self::ensureSchema($db);
        } catch (\Throwable $e) {
            $db = null;
        }

        $isTrusted = ($domain !== '' && in_array($domain, self::TRUSTED_DOMAINS, true));

        // Layer 1: Local synced blocklist + built-in seed (also catches subdomains)
        if ($domain !== '' && self::isInBlocklist($domain)) {
            $score = max($score, 95);
            $reasons[] = "Email domain '{$domain}' is on the disposable/burner email blocklist";
            $source = 'blocklist';
        }

        // Layer 2: DB cache + real-time zero-key API lookup (skip trusted providers)
        if ($domain !== '' && !$isTrusted && $score < 60) {
            $cached = $db ? self::cacheGet($db, $domain) : null;
            if ($cached !== null) {
                if (!empty($cached['is_disposable'])) {
                    $score = max($score, 90);
                    $reasons[] = "Email domain '{$domain}' is cached as disposable ({$cached['source']})";
                    $source = (string)$cached['source'];
                }
                if (!empty($cached['mx_hosts'])) {
                    $mxHosts = array_filter(array_map('trim', explode(',', (string)$cached['mx_hosts'])));
                }
            } elseif ($allowNetwork) {
                $apiRes = self::checkLiveDisposableApis($email, $domain);
                if ($apiRes !== null) {
                    if ($db) {
                        self::cachePut($db, $domain, (bool)$apiRes['is_disposable'], (string)$apiRes['source']);
                    }
                    if (!empty($apiRes['is_disposable'])) {
                        $score = max($score, 90);
                        $reasons[] = "Email domain '{$domain}' flagged as disposable by real-time verification ({$apiRes['source']})";
                        $source = (string)$apiRes['source'];
                    }
                }
            }
        }

        // Layer 3: Live DNS MX-record fingerprinting (catches rotating alias domains instantly)
        if ($domain !== '' && !$isTrusted && ($allowDns || $mockMx !== null)) {
            if ($mockMx !== null) {
                foreach ($mockMx as $h) {
                    $hl = strtolower(rtrim(trim((string)$h), '.'));
                    if ($hl !== '') {
                        $mxHosts[] = $hl;
                    }
                }
            } else {
                $records = @dns_get_record($domain, DNS_MX);
                if (is_array($records)) {
                    foreach ($records as $rec) {
                        $target = strtolower(rtrim(trim((string)($rec['target'] ?? '')), '.'));
                        if ($target !== '') {
                            $mxHosts[] = $target;
                        }
                    }
                }
            }
            $mxHosts = array_values(array_unique($mxHosts));

            $matchedMx = null;
            foreach ($mxHosts as $mx) {
                foreach (self::SUSPICIOUS_MX_FRAGMENTS as $frag) {
                    if (strpos($mx, $frag) !== false) {
                        $matchedMx = $mx;
                        break 2;
                    }
                }
            }

            if ($matchedMx !== null) {
                $score = max($score, 90);
                $reasons[] = "Domain MX server ({$matchedMx}) belongs to known disposable mail infrastructure";
                if ($source === 'clean') {
                    $source = 'mx_fingerprint';
                }
                if ($db && $mockMx === null) {
                    self::cachePut($db, $domain, true, 'mx_fingerprint', $mxHosts);
                }
            }
        }

        // Layer 4: Same-IP registration velocity (>= 3 signups in 24h)
        $ip = trim((string)($ipAddress ?? ''));
        if ($db && $ip !== '' && !in_array($ip, ['127.0.0.1', '::1', 'localhost'], true)) {
            try {
                $st = $db->prepare("SELECT COUNT(*) AS c FROM users WHERE ip_address = ? AND date_registered >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)");
                if ($st) {
                    $st->bind_param('s', $ip);
                    $st->execute();
                    $cnt = (int)($st->get_result()->fetch_assoc()['c'] ?? 0);
                    $st->close();
                    if ($cnt >= 3) {
                        $score = min(100, $score + 65);
                        $reasons[] = "High registration velocity from IP {$ip} ({$cnt} signups in 24h)";
                        if ($source === 'clean') {
                            $source = 'ip_velocity';
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Non-fatal
            }
        }

        return [
            'is_suspicious' => ($score >= 60),
            'risk_score'    => min(100, max(0, (int)$score)),
            'reasons'       => array_values(array_unique($reasons)),
            'source'        => $source,
            'domain'        => $domain,
            'mx_hosts'      => $mxHosts,
        ];
    }

    public static function flagUserAsSuspicious(int $userId, array $riskResult, string $triggerContext = 'registration', array $options = []): array
    {
        if ($userId <= 0) {
            return ['ok' => false, 'error' => 'invalid_user_id'];
        }

        require_once __DIR__ . '/KycService.php';
        $db = Database::ensureConnection();
        self::ensureSchema($db);
        KycService::ensureV2Schema();

        $uRes = $db->query("SELECT id, fname, lname, email, ip_address, COALESCE(excluded_from_system, 0) AS excluded_from_system, risk_reasons_json, COALESCE(risk_score, 0) AS risk_score FROM users WHERE id = {$userId} LIMIT 1");
        $user = $uRes ? $uRes->fetch_assoc() : null;
        if (!$user) {
            return ['ok' => false, 'error' => 'user_not_found'];
        }

        $existingReasons = [];
        if (!empty($user['risk_reasons_json'])) {
            $dec = json_decode((string)$user['risk_reasons_json'], true);
            if (is_array($dec)) {
                $existingReasons = $dec;
            }
        }
        $incomingReasons = is_array($riskResult['reasons'] ?? null) ? $riskResult['reasons'] : [];
        $mergedReasons = array_values(array_unique(array_filter(array_map('strval', array_merge($existingReasons, $incomingReasons)))));
        if (empty($mergedReasons)) {
            $mergedReasons = ['Flagged as suspicious account'];
        }

        $newScore = max((int)($user['risk_score'] ?? 0), (int)($riskResult['risk_score'] ?? 85));
        $newScore = max(60, min(100, $newScore));
        $riskSource = mb_substr((string)($riskResult['source'] ?? $triggerContext), 0, 80);
        $reasonsJson = json_encode($mergedReasons, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $st = $db->prepare(
            "UPDATE users
             SET is_suspicious = 1,
                 risk_score = ?,
                 risk_reasons_json = ?,
                 risk_source = ?,
                 suspicious_flagged_at = COALESCE(suspicious_flagged_at, UTC_TIMESTAMP()),
                 suspicious_cleared_at = NULL,
                 suspicious_cleared_by = NULL
             WHERE id = ?"
        );
        if ($st) {
            $st->bind_param('issi', $newScore, $reasonsJson, $riskSource, $userId);
            $st->execute();
            $st->close();
        }

        // Auto-lock all 6 KYC gates ON for this user
        KycService::setAllStrictOverridesForUser($userId);

        // Pin compliance_hold in CRM profile
        try {
            $now = gmdate('Y-m-d H:i:s');
            $ps = $db->prepare(
                "INSERT INTO crm_client_profiles (user_id, lifecycle_stage, stage_locked_by_admin, profile_dirty, updated_at)
                 VALUES (?, 'compliance_hold', 1, 1, ?)
                 ON DUPLICATE KEY UPDATE lifecycle_stage = 'compliance_hold', stage_locked_by_admin = 1, profile_dirty = 1, updated_at = VALUES(updated_at)"
            );
            if ($ps) {
                $ps->bind_param('is', $userId, $now);
                $ps->execute();
                $ps->close();
            }
        } catch (\Throwable $e) {
            error_log('EmailRiskService CRM pin warning: ' . $e->getMessage());
        }

        // Create/update critical Admin Home security alert
        $userLabel = trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? '')) ?: (string)$user['email'];
        $domain = (string)($riskResult['domain'] ?? self::extractDomain((string)$user['email']));
        $title = $triggerContext === 'deposit_scraping'
            ? "⚠️ Deposit-Rail Scraping Detected: {$userLabel}"
            : "⚠️ Suspicious Account: {$userLabel}" . ($domain !== '' ? " (@{$domain})" : '');
        $summary = implode('; ', $mergedReasons) . '. All 6 KYC gates have been auto-locked ON and payment addresses hidden.';
        $rec = 'Review Client 360° activity and email domain before taking action. Keep locked, suspend, or click Mark Safe & Reset KYC if legitimate.';
        $meta = [
            'security_alert'  => true,
            'trigger_context' => $triggerContext,
            'domain'          => $domain,
            'risk_score'      => $newScore,
            'risk_source'     => $riskSource,
            'risk_reasons'    => $mergedReasons,
            'ip_address'      => (string)($user['ip_address'] ?? ''),
        ];
        $metaJson = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $dedupeKey = "security_suspicious:{$userId}";

        try {
            $chk = $db->prepare("SELECT id FROM crm_action_items WHERE dedupe_key = ? AND status = 'open' LIMIT 1");
            $existingItemId = 0;
            if ($chk) {
                $chk->bind_param('s', $dedupeKey);
                $chk->execute();
                $exRow = $chk->get_result()->fetch_assoc();
                $existingItemId = $exRow ? (int)$exRow['id'] : 0;
                $chk->close();
            }

            if ($existingItemId > 0) {
                $up = $db->prepare("UPDATE crm_action_items SET priority = 'critical', priority_score = 965, title = ?, summary = ?, ai_recommendation = ?, meta_json = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?");
                if ($up) {
                    $up->bind_param('ssssi', $title, $summary, $rec, $metaJson, $existingItemId);
                    $up->execute();
                    $up->close();
                }
            } else {
                // Remove old completed dedupe key collision if re-flagged
                $delKey = "security_suspicious:{$userId}:" . time();
                @$db->query("UPDATE crm_action_items SET dedupe_key = '{$delKey}' WHERE dedupe_key = '{$dedupeKey}' AND status != 'open'");

                $ins = $db->prepare(
                    "INSERT INTO crm_action_items
                        (dedupe_key, user_id, source_type, priority, priority_score, title, summary, ai_recommendation, suggested_channel, meta_json, status, created_at, updated_at)
                     VALUES (?, ?, 'ai_risk_alert', 'critical', 965, ?, ?, ?, 'support_mail', ?, 'open', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
                );
                if ($ins) {
                    $ins->bind_param('sissss', $dedupeKey, $userId, $title, $summary, $rec, $metaJson);
                    $ins->execute();
                    $ins->close();
                }
            }
        } catch (\Throwable $e) {
            error_log('EmailRiskService action item warning: ' . $e->getMessage());
        }

        // Send instant Telegram alert (non-excluded users only)
        if (empty($options['skip_telegram']) && empty($user['excluded_from_system'])) {
            try {
                require_once __DIR__ . '/TelegramService.php';
                $alertTitle = $triggerContext === 'deposit_scraping'
                    ? '⚠️ Deposit-Rail Scraping Detected'
                    : '⚠️ Suspicious Account Flagged';
                $details = [
                    'User'        => "{$userLabel} (#{$userId})",
                    'Email'       => (string)$user['email'],
                    'Risk Score'  => "{$newScore}/100 ({$riskSource})",
                    'Reasons'     => implode(' | ', $mergedReasons),
                    'Protection'  => 'All 6 KYC gates auto-locked ON; payment addresses hidden.',
                ];
                if (!empty($user['ip_address'])) {
                    $details['IP'] = (string)$user['ip_address'];
                }
                TelegramService::notifyUserAction('users', $alertTitle, $details);
            } catch (\Throwable $e) {
                error_log('EmailRiskService Telegram alert warning: ' . $e->getMessage());
            }
        }

        return [
            'ok'            => true,
            'is_suspicious' => true,
            'risk_score'    => $newScore,
            'reasons'       => $mergedReasons,
            'source'        => $riskSource,
            'domain'        => $domain,
        ];
    }

    public static function evaluateAndApplyOnRegistration(int $userId, string $email, ?string $ipAddress = null, array $options = []): array
    {
        try {
            $risk = self::evaluateEmail($email, $ipAddress, $options);
            if (!empty($risk['is_suspicious'])) {
                self::flagUserAsSuspicious($userId, $risk, 'registration', $options);
            }
            return $risk;
        } catch (\Throwable $e) {
            error_log('EmailRiskService::evaluateAndApplyOnRegistration warning: ' . $e->getMessage());
            return [
                'is_suspicious' => false,
                'risk_score'    => 0,
                'reasons'       => [],
                'source'        => 'error_fail_open',
                'domain'        => self::extractDomain($email),
                'mx_hosts'      => [],
            ];
        }
    }

    public static function clearSuspiciousFlag(int $userId, int $adminId = 0, bool $resetKycToGlobal = true): array
    {
        require_once __DIR__ . '/KycService.php';
        $db = Database::ensureConnection();
        self::ensureSchema($db);

        $st = $db->prepare(
            "UPDATE users
             SET is_suspicious = 0,
                 suspicious_cleared_at = UTC_TIMESTAMP(),
                 suspicious_cleared_by = ?
             WHERE id = ?"
        );
        if ($st) {
            $aid = $adminId > 0 ? $adminId : 0;
            $st->bind_param('ii', $aid, $userId);
            $st->execute();
            $st->close();
        }

        $kycSummary = null;
        if ($resetKycToGlobal) {
            $kycSummary = KycService::updateUserKycOverrides($userId, []);
        } else {
            $kycSummary = KycService::getUserKycSummary($userId);
        }

        // Unlock compliance_hold and refresh CRM stage
        try {
            $db->query("UPDATE crm_client_profiles SET stage_locked_by_admin = 0, profile_dirty = 1, updated_at = UTC_TIMESTAMP() WHERE user_id = {$userId}");
            require_once __DIR__ . '/CrmProfileService.php';
            CrmProfileService::refreshUserMetrics($userId);
        } catch (\Throwable $e) {
            // Non-fatal
        }

        // Resolve open suspicious security alert action items for this user
        try {
            $dedupeKey = "security_suspicious:{$userId}";
            $rs = $db->prepare("UPDATE crm_action_items SET status = 'resolved', resolved_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE user_id = ? AND status = 'open' AND (dedupe_key = ? OR (source_type = 'ai_risk_alert' AND meta_json LIKE '%\"security_alert\":true%'))");
            if ($rs) {
                $rs->bind_param('is', $userId, $dedupeKey);
                $rs->execute();
                $rs->close();
            }
        } catch (\Throwable $e) {
            // Non-fatal
        }

        return [
            'ok'            => true,
            'is_suspicious' => false,
            'kyc_reset'     => $resetKycToGlobal,
            'kyc'           => $kycSummary,
        ];
    }

    public static function checkDepositScrapingBehavior($conn, int $userId, array $options = []): bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            $db = $conn ?: Database::ensureConnection();
            self::ensureSchema($db);

            $uRes = $db->query(
                "SELECT id, email, role, COALESCE(is_suspicious, 0) AS is_suspicious,
                        COALESCE(excluded_from_system, 0) AS excluded_from_system,
                        COALESCE(first_deposit, 'no') AS first_deposit,
                        COALESCE(poi_status, 'unverified') AS poi_status,
                        suspicious_cleared_at, date_registered
                 FROM users
                 WHERE id = {$userId}
                   AND role = 'user'
                   AND COALESCE(is_suspicious, 0) = 0
                   AND COALESCE(excluded_from_system, 0) = 0
                   AND COALESCE(first_deposit, 'no') = 'no'
                   AND COALESCE(poi_status, 'unverified') != 'verified'
                   AND suspicious_cleared_at IS NULL
                   AND date_registered >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)
                 LIMIT 1"
            );
            $user = $uRes ? $uRes->fetch_assoc() : null;
            if (!$user) {
                return false;
            }

            $depRes = $db->query(
                "SELECT COUNT(*) AS c FROM crm_page_visits
                 WHERE user_id = {$userId}
                   AND page_category = 'deposit'
                   AND event_type = 'page_view'
                   AND visited_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)"
            );
            $depCnt = $depRes ? (int)($depRes->fetch_assoc()['c'] ?? 0) : 0;
            if ($depCnt < 5) {
                return false;
            }

            $trRes = $db->query(
                "SELECT COUNT(*) AS c FROM crm_page_visits
                 WHERE user_id = {$userId}
                   AND page_category IN ('options', 'cfds', 'trading')
                   AND visited_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)"
            );
            $trCnt = $trRes ? (int)($trRes->fetch_assoc()['c'] ?? 0) : 0;
            if ($trCnt > 0) {
                return false;
            }

            $domain = self::extractDomain((string)$user['email']);
            self::flagUserAsSuspicious($userId, [
                'is_suspicious' => true,
                'risk_score'    => 85,
                'reasons'       => ["Rapid deposit-page scraping: {$depCnt} deposit page hits within 5 minutes with zero trading/demo activity"],
                'source'        => 'deposit_scraping',
                'domain'        => $domain,
                'mx_hosts'      => [],
            ], 'deposit_scraping', $options);

            return true;
        } catch (\Throwable $e) {
            error_log('EmailRiskService::checkDepositScrapingBehavior warning: ' . $e->getMessage());
            return false;
        }
    }
}

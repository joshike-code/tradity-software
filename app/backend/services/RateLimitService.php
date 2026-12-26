<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';

class RateLimitService
{
    private static bool $schemaEnsured = false;

    public static function ensureSchema($conn = null): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        self::$schemaEnsured = true;

        try {
            $db = $conn ?: Database::ensureConnection();
            @$db->query("CREATE TABLE IF NOT EXISTS rate_limits (
                bucket_key VARCHAR(191) NOT NULL PRIMARY KEY,
                scope VARCHAR(48) NOT NULL,
                hits INT UNSIGNED NOT NULL DEFAULT 1,
                window_start DATETIME NOT NULL,
                window_expires_at DATETIME NOT NULL,
                blocked_until DATETIME NULL DEFAULT NULL,
                last_ip VARCHAR(64) NULL DEFAULT NULL,
                updated_at DATETIME NOT NULL,
                INDEX idx_rl_expires (window_expires_at),
                INDEX idx_rl_blocked (blocked_until)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            @$db->query("CREATE TABLE IF NOT EXISTS security_events (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                event_type VARCHAR(48) NOT NULL,
                endpoint VARCHAR(64) NOT NULL,
                ip_address VARCHAR(64) NULL DEFAULT NULL,
                identifier VARCHAR(190) NULL DEFAULT NULL,
                details_json TEXT NULL DEFAULT NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_se_created (created_at),
                INDEX idx_se_ip_created (ip_address, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        } catch (\Throwable $e) {
            error_log('RateLimitService::ensureSchema warning: ' . $e->getMessage());
        }
    }

    public static function getClientIp(): string
    {
        // Trust Cloudflare connecting IP when valid
        $cfIp = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP)) {
            return $cfIp;
        }

        $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        $isPrivateOrLoopback = ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP) &&
            !filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE));

        // Only inspect X-Forwarded-For when behind a private/loopback reverse proxy
        if ($isPrivateOrLoopback) {
            $xff = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
            if ($xff !== '') {
                $first = trim(explode(',', $xff)[0]);
                if ($first !== '' && filter_var($first, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    return $first;
                }
            }
        }

        if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP)) {
            return $remote;
        }
        return '0.0.0.0';
    }

    public static function checkAndConsume(
        string $scope,
        string $identifier,
        int $maxHits,
        int $windowSeconds,
        int $blockSeconds = 0,
        ?string $ipForLog = null
    ): array {
        $maxHits = max(1, $maxHits);
        $windowSeconds = max(1, $windowSeconds);
        $bucketKey = 'rl:' . substr($scope, 0, 40) . ':' . hash('sha256', strtolower(trim($identifier)));

        try {
            $db = Database::ensureConnection();
            self::ensureSchema($db);

            $now = time();
            $nowSql = gmdate('Y-m-d H:i:s', $now);
            $expSql = gmdate('Y-m-d H:i:s', $now + $windowSeconds);
            $lastIp = $ipForLog !== null ? mb_substr(trim($ipForLog), 0, 64) : null;

            $sel = $db->prepare("SELECT hits, window_expires_at, blocked_until FROM rate_limits WHERE bucket_key = ? LIMIT 1");
            $row = null;
            if ($sel) {
                $sel->bind_param('s', $bucketKey);
                $sel->execute();
                $row = $sel->get_result()->fetch_assoc();
                $sel->close();
            }

            if ($row) {
                $blockedTs = !empty($row['blocked_until']) ? strtotime((string)$row['blocked_until'] . ' UTC') : false;
                if ($blockedTs !== false && $blockedTs > $now) {
                    return [
                        'allowed'     => false,
                        'retry_after' => max(1, $blockedTs - $now),
                        'remaining'   => 0,
                        'hits'        => (int)$row['hits'],
                        'limit'       => $maxHits,
                    ];
                }

                $expTs = !empty($row['window_expires_at']) ? strtotime((string)$row['window_expires_at'] . ' UTC') : false;
                if ($expTs !== false && $expTs > $now) {
                    $newHits = (int)$row['hits'] + 1;
                    if ($newHits > $maxHits) {
                        $lockSec = max($blockSeconds, max(1, $expTs - $now));
                        $blockSql = gmdate('Y-m-d H:i:s', $now + $lockSec);
                        $up = $db->prepare("UPDATE rate_limits SET hits = ?, blocked_until = ?, last_ip = COALESCE(?, last_ip), updated_at = ? WHERE bucket_key = ?");
                        if ($up) {
                            $up->bind_param('issss', $newHits, $blockSql, $lastIp, $nowSql, $bucketKey);
                            $up->execute();
                            $up->close();
                        }
                        return [
                            'allowed'     => false,
                            'retry_after' => $lockSec,
                            'remaining'   => 0,
                            'hits'        => $newHits,
                            'limit'       => $maxHits,
                        ];
                    }

                    $up = $db->prepare("UPDATE rate_limits SET hits = ?, last_ip = COALESCE(?, last_ip), updated_at = ? WHERE bucket_key = ?");
                    if ($up) {
                        $up->bind_param('isss', $newHits, $lastIp, $nowSql, $bucketKey);
                        $up->execute();
                        $up->close();
                    }
                    return [
                        'allowed'     => true,
                        'retry_after' => 0,
                        'remaining'   => max(0, $maxHits - $newHits),
                        'hits'        => $newHits,
                        'limit'       => $maxHits,
                    ];
                }
            }

            // New or expired window — reset counter cleanly
            $scopeTrim = mb_substr($scope, 0, 48);
            $ins = $db->prepare(
                "INSERT INTO rate_limits (bucket_key, scope, hits, window_start, window_expires_at, blocked_until, last_ip, updated_at)
                 VALUES (?, ?, 1, ?, ?, NULL, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    scope = VALUES(scope),
                    hits = 1,
                    window_start = VALUES(window_start),
                    window_expires_at = VALUES(window_expires_at),
                    blocked_until = NULL,
                    last_ip = COALESCE(VALUES(last_ip), last_ip),
                    updated_at = VALUES(updated_at)"
            );
            if ($ins) {
                $ins->bind_param('ssssss', $bucketKey, $scopeTrim, $nowSql, $expSql, $lastIp, $nowSql);
                $ins->execute();
                $ins->close();
            }

            return [
                'allowed'     => true,
                'retry_after' => 0,
                'remaining'   => max(0, $maxHits - 1),
                'hits'        => 1,
                'limit'       => $maxHits,
            ];
        } catch (\Throwable $e) {
            error_log('RateLimitService::checkAndConsume fail-open warning: ' . $e->getMessage());
            return [
                'allowed'     => true,
                'retry_after' => 0,
                'remaining'   => $maxHits,
                'hits'        => 0,
                'limit'       => $maxHits,
            ];
        }
    }

    public static function formatRetryWait(int $seconds): string
    {
        $seconds = max(1, $seconds);
        if ($seconds < 90) {
            return $seconds === 1 ? '1 second' : "{$seconds} seconds";
        }
        $mins = (int)ceil($seconds / 60);
        return $mins === 1 ? '1 minute' : "{$mins} minutes";
    }

    public static function enforce(string $scope, array $rules, array $context = []): void
    {
        $ip = self::getClientIp();
        $minRemaining = null;
        $appliedLimit = null;

        foreach ($rules as $rule) {
            $ruleKey = (string)($rule['key'] ?? '');
            if ($ruleKey === '') {
                continue;
            }
            $max = (int)($rule['max'] ?? 10);
            $window = (int)($rule['window'] ?? 60);
            $block = (int)($rule['block'] ?? 0);

            $res = self::checkAndConsume($scope, $ruleKey, $max, $window, $block, $ip);
            if ($minRemaining === null || $res['remaining'] < $minRemaining) {
                $minRemaining = $res['remaining'];
                $appliedLimit = $res['limit'];
            }

            if (empty($res['allowed'])) {
                $retryAfter = max(1, (int)$res['retry_after']);
                if (!headers_sent()) {
                    header('X-RateLimit-Limit: ' . $res['limit']);
                    header('X-RateLimit-Remaining: 0');
                    header('Retry-After: ' . $retryAfter);
                }

                try {
                    require_once __DIR__ . '/AntiBotService.php';
                    AntiBotService::recordSecurityEvent(
                        'rate_limit',
                        $scope,
                        $ip,
                        isset($context['identifier']) ? (string)$context['identifier'] : null,
                        [
                            'rule'        => $ruleKey,
                            'hits'        => $res['hits'],
                            'limit'       => $res['limit'],
                            'retry_after' => $retryAfter,
                        ],
                        !empty($context['skip_alert'])
                    );
                } catch (\Throwable $e) {
                    // Non-fatal
                }

                $waitText = self::formatRetryWait($retryAfter);
                Response::error("Too many requests. Please wait {$waitText} before trying again.", 429);
                return;
            }
        }

        if ($appliedLimit !== null && !headers_sent()) {
            header('X-RateLimit-Limit: ' . $appliedLimit);
            header('X-RateLimit-Remaining: ' . max(0, (int)$minRemaining));
        }
    }

    public static function pruneExpired(int $eventRetentionDays = 30): array
    {
        $rlDeleted = 0;
        $seDeleted = 0;
        $days = max(1, $eventRetentionDays);

        try {
            $db = Database::ensureConnection();
            self::ensureSchema($db);

            if ($db->query("DELETE FROM rate_limits WHERE window_expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) AND (blocked_until IS NULL OR blocked_until < UTC_TIMESTAMP())")) {
                $rlDeleted = (int)$db->affected_rows;
            }
            if ($db->query("DELETE FROM security_events WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY)")) {
                $seDeleted = (int)$db->affected_rows;
            }
        } catch (\Throwable $e) {
            error_log('RateLimitService::pruneExpired warning: ' . $e->getMessage());
        }

        return [
            'rate_limits_deleted'     => $rlDeleted,
            'security_events_deleted' => $seDeleted,
        ];
    }
}

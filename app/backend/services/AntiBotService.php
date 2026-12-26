<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/RateLimitService.php';

class AntiBotService
{
    public const MIN_SUBMIT_SECONDS = 2;
    public const MAX_CHALLENGE_AGE_SECONDS = 3600;

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string|false
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }

    public static function getTurnstileConfig(): array
    {
        $keysFile = __DIR__ . '/../config/keys.php';
        $keys = is_file($keysFile) ? (require $keysFile) : [];
        $siteKey = trim((string)($keys['turnstile']['site_key'] ?? ($_ENV['TURNSTILE_SITE_KEY'] ?? getenv('TURNSTILE_SITE_KEY') ?: '')));
        $secretKey = trim((string)($keys['turnstile']['secret_key'] ?? ($_ENV['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY') ?: '')));

        return [
            'site_key'   => $siteKey,
            'secret_key' => $secretKey,
            'enabled'    => ($siteKey !== '' && $secretKey !== ''),
        ];
    }

    public static function isTurnstileEnabled(): bool
    {
        $cfg = self::getTurnstileConfig();
        return !empty($cfg['enabled']);
    }

    public static function getTurnstileSiteKey(): string
    {
        $cfg = self::getTurnstileConfig();
        return !empty($cfg['enabled']) ? (string)$cfg['site_key'] : '';
    }

    private static function getSigningSecret(): string
    {
        $keysFile = __DIR__ . '/../config/keys.php';
        $keys = is_file($keysFile) ? (require $keysFile) : [];
        $base = trim((string)($keys['jwt']['secret_key'] ?? ($_ENV['JWT_SECRET_KEY'] ?? getenv('JWT_SECRET_KEY') ?: '')));
        if ($base === '') {
            $base = trim((string)($keys['cron_secret_key'] ?? ($_ENV['CRON_SECRET_KEY'] ?? getenv('CRON_SECRET_KEY') ?: '')));
        }
        if ($base === '') {
            $base = trim((string)($keys['db']['password'] ?? ($_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: 'traditi_default_key')));
        }
        return $base . ':traditi_antibot_v1';
    }

    public static function issueChallenge(string $scope = 'auth', ?int $issuedAt = null): array
    {
        $cleanScope = preg_replace('/[^a-z0-9_\-]/i', '', strtolower(trim($scope)));
        if ($cleanScope === '') {
            $cleanScope = 'auth';
        }
        $iat = $issuedAt ?? time();
        $payload = [
            's'   => $cleanScope,
            'iat' => $iat,
            'n'   => bin2hex(random_bytes(8)),
        ];
        $b64 = self::base64UrlEncode((string)json_encode($payload));
        $sig = hash_hmac('sha256', $b64, self::getSigningSecret());
        $ts = self::getTurnstileConfig();

        return [
            'challenge_token'    => $b64 . '.' . $sig,
            'scope'              => $cleanScope,
            'issued_at'          => $iat,
            'min_submit_seconds' => self::MIN_SUBMIT_SECONDS,
            'turnstile_enabled'  => !empty($ts['enabled']),
            'turnstile_site_key' => !empty($ts['enabled']) ? (string)$ts['site_key'] : '',
        ];
    }

    private static function verifyTurnstileToken(string $token, string $ip): bool
    {
        $cfg = self::getTurnstileConfig();
        if (empty($cfg['enabled'])) {
            return true;
        }
        if ($token === '') {
            return false;
        }
        if (!function_exists('curl_init')) {
            return true;
        }

        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'secret'   => $cfg['secret_key'],
                'response' => $token,
                'remoteip' => $ip,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw) || $raw === '' || $httpCode < 200 || $httpCode >= 300) {
            error_log("AntiBotService::verifyTurnstileToken network fail-open (HTTP {$httpCode}): {$curlErr}");
            return true;
        }

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return true;
        }
        return !empty($json['success']);
    }

    public static function verifySubmission(array $input, string $scope, array $options = []): array
    {
        $requireTurnstile = !empty($options['require_turnstile']);
        $requireChallenge = !empty($options['require_challenge']);
        $minSeconds = isset($options['min_seconds']) ? max(0, (int)$options['min_seconds']) : self::MIN_SUBMIT_SECONDS;
        $maxSeconds = isset($options['max_seconds']) ? max(60, (int)$options['max_seconds']) : self::MAX_CHALLENGE_AGE_SECONDS;
        $checkUa = array_key_exists('check_ua', $options) ? (bool)$options['check_ua'] : true;
        $skipAlert = !empty($options['skip_alert']);

        $ip = isset($options['ip_address']) ? (string)$options['ip_address'] : RateLimitService::getClientIp();
        $identifier = isset($input['email']) ? strtolower(trim((string)$input['email'])) : null;

        // 1. Honeypot decoy fields (invisible to humans, filled by automated bots)
        foreach (['_hp_website', 'website_url', 'company_hp'] as $hpField) {
            if (!empty($input[$hpField]) && trim((string)$input[$hpField]) !== '') {
                self::recordSecurityEvent('honeypot', $scope, $ip, $identifier, ['field' => $hpField], $skipAlert);
                return [
                    'ok'      => false,
                    'code'    => 'honeypot',
                    'status'  => 400,
                    'message' => 'Unable to process request. Please refresh and try again.',
                ];
            }
        }

        // 2. Request hygiene: reject empty or scripted bot User-Agents
        if ($checkUa) {
            $ua = trim((string)($options['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')));
            if ($ua === '' || preg_match('/\b(curl|wget|python-requests|python-urllib|scrapy|go-http-client|libwww-perl|headlesschrome|phantomjs|nikto|sqlmap|masscan|httpclient)\b/i', $ua)) {
                self::recordSecurityEvent('bad_ua', $scope, $ip, $identifier, ['ua' => mb_substr($ua, 0, 120)], $skipAlert);
                return [
                    'ok'      => false,
                    'code'    => 'bad_ua',
                    'status'  => 403,
                    'message' => 'Automated requests are not allowed. Please use a standard web browser.',
                ];
            }
        }

        // 3. HMAC-signed form timing challenge token
        $token = trim((string)($input['_bot_token'] ?? ''));
        if ($token !== '') {
            $parts = explode('.', $token, 2);
            if (count($parts) !== 2) {
                self::recordSecurityEvent('challenge_invalid', $scope, $ip, $identifier, ['reason' => 'malformed'], $skipAlert);
                return [
                    'ok'      => false,
                    'code'    => 'challenge_invalid',
                    'status'  => 400,
                    'message' => 'Security verification invalid. Please refresh the page and try again.',
                ];
            }

            [$b64, $sig] = $parts;
            $expected = hash_hmac('sha256', $b64, self::getSigningSecret());
            if (!hash_equals($expected, $sig)) {
                self::recordSecurityEvent('challenge_invalid', $scope, $ip, $identifier, ['reason' => 'bad_signature'], $skipAlert);
                return [
                    'ok'      => false,
                    'code'    => 'challenge_invalid',
                    'status'  => 400,
                    'message' => 'Security verification invalid. Please refresh the page and try again.',
                ];
            }

            $rawJson = self::base64UrlDecode($b64);
            $payload = $rawJson !== false ? json_decode($rawJson, true) : null;
            if (!is_array($payload) || empty($payload['iat']) || empty($payload['s'])) {
                self::recordSecurityEvent('challenge_invalid', $scope, $ip, $identifier, ['reason' => 'bad_payload'], $skipAlert);
                return [
                    'ok'      => false,
                    'code'    => 'challenge_invalid',
                    'status'  => 400,
                    'message' => 'Security verification invalid. Please refresh the page and try again.',
                ];
            }

            $tokScope = strtolower((string)$payload['s']);
            $reqScope = strtolower(trim($scope));
            if ($tokScope !== $reqScope && $tokScope !== 'auth') {
                self::recordSecurityEvent('challenge_invalid', $scope, $ip, $identifier, ['reason' => 'scope_mismatch', 'tok_scope' => $tokScope], $skipAlert);
                return [
                    'ok'      => false,
                    'code'    => 'challenge_invalid',
                    'status'  => 400,
                    'message' => 'Security verification invalid. Please refresh the page and try again.',
                ];
            }

            $age = time() - (int)$payload['iat'];
            if ($age < $minSeconds) {
                self::recordSecurityEvent('timing_bot', $scope, $ip, $identifier, ['age_seconds' => $age, 'min' => $minSeconds], $skipAlert);
                return [
                    'ok'      => false,
                    'code'    => 'timing_bot',
                    'status'  => 429,
                    'message' => 'Submission was too fast. Please wait a moment and try again.',
                ];
            }

            if ($age > $maxSeconds) {
                return [
                    'ok'      => false,
                    'code'    => 'challenge_expired',
                    'status'  => 400,
                    'message' => 'Security session expired. Please refresh the page and try again.',
                ];
            }
        } elseif ($requireChallenge) {
            self::recordSecurityEvent('challenge_invalid', $scope, $ip, $identifier, ['reason' => 'missing'], $skipAlert);
            return [
                'ok'      => false,
                'code'    => 'challenge_invalid',
                'status'  => 400,
                'message' => 'Security verification missing. Please refresh the page and try again.',
            ];
        }

        // 4. Optional Cloudflare Turnstile verification (active only when BOTH keys are configured)
        $tsEnabled = array_key_exists('turnstile_enabled_override', $options)
            ? (bool)$options['turnstile_enabled_override']
            : self::isTurnstileEnabled();

        if ($tsEnabled && $requireTurnstile) {
            $cfToken = trim((string)($input['cf_turnstile_response'] ?? $input['turnstile_token'] ?? ''));
            if ($cfToken === '') {
                self::recordSecurityEvent('turnstile_fail', $scope, $ip, $identifier, ['reason' => 'missing_token'], $skipAlert);
                return [
                    'ok'      => false,
                    'code'    => 'turnstile_fail',
                    'status'  => 400,
                    'message' => 'Please complete the security check before continuing.',
                ];
            }

            if (!array_key_exists('turnstile_enabled_override', $options) && !self::verifyTurnstileToken($cfToken, $ip)) {
                self::recordSecurityEvent('turnstile_fail', $scope, $ip, $identifier, ['reason' => 'rejected_by_cloudflare'], $skipAlert);
                return [
                    'ok'      => false,
                    'code'    => 'turnstile_fail',
                    'status'  => 403,
                    'message' => 'Security verification failed. Please retry the security check.',
                ];
            }
        }

        return [
            'ok'      => true,
            'code'    => 'ok',
            'status'  => 200,
            'message' => '',
        ];
    }

    public static function enforceOrFail(array $input, string $scope, array $options = []): void
    {
        $res = self::verifySubmission($input, $scope, $options);
        if (empty($res['ok'])) {
            Response::error((string)$res['message'], (int)$res['status']);
        }
    }

    public static function recordSecurityEvent(
        string $eventType,
        string $endpoint,
        ?string $ip = null,
        ?string $identifier = null,
        array $details = [],
        bool $skipAlert = false
    ): void {
        try {
            $db = Database::ensureConnection();
            RateLimitService::ensureSchema($db);

            $et = mb_substr($eventType, 0, 48);
            $ep = mb_substr($endpoint, 0, 64);
            $ipVal = $ip !== null ? mb_substr(trim($ip), 0, 64) : null;
            $idVal = $identifier !== null ? mb_substr(trim($identifier), 0, 190) : null;
            $detJson = !empty($details) ? json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null;
            $now = gmdate('Y-m-d H:i:s');

            $ins = $db->prepare(
                "INSERT INTO security_events (event_type, endpoint, ip_address, identifier, details_json, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)"
            );
            if ($ins) {
                $ins->bind_param('ssssss', $et, $ep, $ipVal, $idVal, $detJson, $now);
                $ins->execute();
                $ins->close();
            }

            if ($ipVal === null || $ipVal === '' || $ipVal === '0.0.0.0') {
                return;
            }

            // Escalate repeated attack spikes (>= 5 events from same IP in 10 minutes)
            $cnt = 0;
            $cSt = $db->prepare("SELECT COUNT(*) AS c FROM security_events WHERE ip_address = ? AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)");
            if ($cSt) {
                $cSt->bind_param('s', $ipVal);
                $cSt->execute();
                $cnt = (int)($cSt->get_result()->fetch_assoc()['c'] ?? 0);
                $cSt->close();
            }

            if ($cnt >= 5) {
                $bucket = gmdate('Ymd') . '_' . (int)floor((int)gmdate('H') / 6);
                $dedupeKey = 'security_attack_spike:' . sha1($ipVal) . ':' . $bucket;

                $chk = $db->prepare("SELECT id FROM crm_action_items WHERE dedupe_key = ? LIMIT 1");
                $exists = false;
                if ($chk) {
                    $chk->bind_param('s', $dedupeKey);
                    $chk->execute();
                    $exists = (bool)$chk->get_result()->fetch_assoc();
                    $chk->close();
                }

                if (!$exists) {
                    $title = "🛡️ Bot / Brute-Force Blocked ({$cnt} hits in 10m): {$ipVal}";
                    $summary = "Blocked {$cnt} automated/rate-limited requests from IP {$ipVal} (latest: {$et} on {$ep}).";
                    $rec = 'Automatic rate limiting and anti-bot checks are actively blocking this source. Consider adding Cloudflare Turnstile keys in Platform APIs if attacks persist.';
                    $metaJson = json_encode([
                        'security_alert' => true,
                        'attack_alert'   => true,
                        'ip'             => $ipVal,
                        'endpoint'       => $ep,
                        'event_type'     => $et,
                        'count_10m'      => $cnt,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                    $ai = $db->prepare(
                        "INSERT IGNORE INTO crm_action_items
                            (dedupe_key, user_id, source_type, priority, priority_score, title, summary, ai_recommendation, suggested_channel, meta_json, status, created_at, updated_at)
                         VALUES (?, NULL, 'ai_risk_alert', 'high', 930, ?, ?, ?, 'support_mail', ?, 'open', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
                    );
                    if ($ai) {
                        $ai->bind_param('sssss', $dedupeKey, $title, $summary, $rec, $metaJson);
                        $ai->execute();
                        $ai->close();
                    }

                    if (!$skipAlert) {
                        try {
                            require_once __DIR__ . '/TelegramService.php';
                            TelegramService::notifyUserAction('users', '🛡️ Bot / Brute-Force Activity Blocked', [
                                'IP Address' => $ipVal,
                                'Hits (10m)' => (string)$cnt,
                                'Latest'     => "{$et} on {$ep}",
                                'Action'     => 'Blocked automatically (HTTP 429 / anti-bot).',
                            ]);
                        } catch (\Throwable $e) {
                            // Non-fatal
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('AntiBotService::recordSecurityEvent warning: ' . $e->getMessage());
        }
    }
}

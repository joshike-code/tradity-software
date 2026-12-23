<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/WebhookHelper.php';
require_once __DIR__ . '/PlatformService.php';
require_once __DIR__ . '/SupportMailProtocolClient.php';
require_once __DIR__ . '/DeepSeekService.php';
require_once __DIR__ . '/ChatService.php';
require_once __DIR__ . '/NotificationService.php';
require_once __DIR__ . '/WebSocketNotificationQueue.php';

use PHPMailer\PHPMailer\PHPMailer;

class SupportMailService
{
    private static bool $tablesEnsured = false;
    private static string $lockFile = __DIR__ . '/../cache/support_mail_sync.lock';

    // ─────────────────────────────────────────────────
    // Platform & Crypto Helpers
    // ─────────────────────────────────────────────────

    public static function getPlatformInfo(): array
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $name = trim((string)($keys['platform']['name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($_ENV['PLATFORM_NAME'] ?? getenv('PLATFORM_NAME') ?: 'Platform'));
        }
        $url = trim((string)($keys['platform']['url'] ?? ''));
        if ($url === '') {
            $url = trim((string)($_ENV['PLATFORM_URL'] ?? getenv('PLATFORM_URL') ?: ''));
        }
        $domain = '';
        if ($url !== '') {
            $host = parse_url(strpos($url, '://') !== false ? $url : 'https://' . $url, PHP_URL_HOST);
            if (is_string($host)) {
                $domain = preg_replace('/^www\./i', '', strtolower($host));
            }
        }
        $supportEmail = '';
        try {
            $supportEmail = trim((string)PlatformService::getSupportEmail());
        } catch (\Throwable $e) {
            $supportEmail = '';
        }

        return [
            'name'          => $name !== '' ? $name : 'Platform',
            'url'           => $url,
            'domain'        => $domain,
            'support_email' => $supportEmail,
        ];
    }

    private static function getCipherKey(): string
    {
        $keys = require __DIR__ . '/../config/keys.php';
        $secret = (string)($keys['jwt']['secret_key'] ?? '');
        if ($secret === '') {
            $secret = (string)($keys['degiant']['passkey'] ?? 'tradity-support-mail-key');
        }
        return hash('sha256', $secret . '|support_mail', true);
    }

    public static function encryptSecret(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', self::getCipherKey(), OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            return '';
        }
        return base64_encode($iv . $cipher);
    }

    public static function decryptSecret(?string $encoded): string
    {
        if (!$encoded || trim($encoded) === '') {
            return '';
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= 16) {
            return '';
        }
        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', self::getCipherKey(), OPENSSL_RAW_DATA, $iv);
        return $plain === false ? '' : $plain;
    }

    public static function ensureTables($conn = null): void
    {
        if (self::$tablesEnsured) {
            return;
        }
        $conn = $conn ?: Database::ensureConnection();
        $conn->query("CREATE TABLE IF NOT EXISTS support_mail_config (
            id INT UNSIGNED NOT NULL PRIMARY KEY,
            support_email VARCHAR(190) DEFAULT NULL,
            from_name VARCHAR(120) DEFAULT NULL,
            incoming_protocol ENUM('imap','pop3') NOT NULL DEFAULT 'imap',
            incoming_host VARCHAR(190) DEFAULT NULL,
            incoming_port INT NOT NULL DEFAULT 993,
            incoming_encryption ENUM('ssl','tls','none') NOT NULL DEFAULT 'ssl',
            incoming_username VARCHAR(190) DEFAULT NULL,
            incoming_password_enc TEXT DEFAULT NULL,
            incoming_folder VARCHAR(100) NOT NULL DEFAULT 'INBOX',
            smtp_host VARCHAR(190) DEFAULT NULL,
            smtp_port INT NOT NULL DEFAULT 465,
            smtp_encryption ENUM('ssl','tls','none') NOT NULL DEFAULT 'ssl',
            smtp_username VARCHAR(190) DEFAULT NULL,
            smtp_password_enc TEXT DEFAULT NULL,
            smtp_auth TINYINT(1) NOT NULL DEFAULT 1,
            anti_spam_enabled TINYINT(1) NOT NULL DEFAULT 1,
            ai_spam_enabled TINYINT(1) NOT NULL DEFAULT 1,
            sync_enabled TINYINT(1) NOT NULL DEFAULT 1,
            last_sync_at DATETIME DEFAULT NULL,
            last_sync_error TEXT DEFAULT NULL,
            last_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $conn->query("CREATE TABLE IF NOT EXISTS support_mail_contacts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(190) NOT NULL,
            display_name VARCHAR(150) DEFAULT NULL,
            user_id INT DEFAULT NULL,
            is_whitelisted TINYINT(1) NOT NULL DEFAULT 0,
            is_blocked TINYINT(1) NOT NULL DEFAULT 0,
            notes TEXT DEFAULT NULL,
            linked_by_admin_id INT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_sm_contact_email (email),
            KEY idx_sm_contact_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $conn->query("CREATE TABLE IF NOT EXISTS support_mail_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            folder ENUM('inbox','notifications','sent','spam','trash') NOT NULL DEFAULT 'inbox',
            direction ENUM('inbound','outbound') NOT NULL DEFAULT 'inbound',
            remote_uid VARCHAR(128) DEFAULT NULL,
            message_id_header VARCHAR(255) DEFAULT NULL,
            in_reply_to VARCHAR(255) DEFAULT NULL,
            references_header TEXT DEFAULT NULL,
            thread_key VARCHAR(190) NOT NULL,
            from_email VARCHAR(190) NOT NULL,
            from_name VARCHAR(150) DEFAULT NULL,
            to_email VARCHAR(190) NOT NULL,
            to_name VARCHAR(150) DEFAULT NULL,
            reply_to_email VARCHAR(190) DEFAULT NULL,
            subject VARCHAR(500) NOT NULL DEFAULT '(No Subject)',
            snippet VARCHAR(300) DEFAULT NULL,
            body_text MEDIUMTEXT DEFAULT NULL,
            body_html MEDIUMTEXT DEFAULT NULL,
            attachments_json TEXT DEFAULT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            is_starred TINYINT(1) NOT NULL DEFAULT 0,
            spam_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
            spam_verdict ENUM('ham','spam','whitelisted') NOT NULL DEFAULT 'ham',
            spam_reason VARCHAR(255) DEFAULT NULL,
            relevance_topic VARCHAR(80) DEFAULT NULL,
            linked_user_id INT DEFAULT NULL,
            suggested_user_id INT DEFAULT NULL,
            suggested_match_confidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
            suggested_match_reason VARCHAR(255) DEFAULT NULL,
            sent_by_admin_id INT DEFAULT NULL,
            in_app_sent TINYINT(1) NOT NULL DEFAULT 0,
            telegram_notified TINYINT(1) NOT NULL DEFAULT 0,
            mail_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_folder_read_date (folder, is_read, mail_date),
            KEY idx_thread (thread_key),
            KEY idx_linked_user (linked_user_id),
            KEY idx_suggested_user (suggested_user_id),
            KEY idx_from_email (from_email),
            KEY idx_remote_uid (remote_uid),
            KEY idx_msg_hdr (direction, message_id_header(190))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Upgrade existing installs lacking the 'notifications' folder ENUM value
        try {
            $colRes = $conn->query("SHOW COLUMNS FROM support_mail_messages LIKE 'folder'");
            if ($colRes && ($colRow = $colRes->fetch_assoc())) {
                $colType = strtolower((string)($colRow['Type'] ?? ''));
                if (strpos($colType, "'notifications'") === false) {
                    $conn->query("ALTER TABLE support_mail_messages MODIFY COLUMN folder ENUM('inbox','notifications','sent','spam','trash') NOT NULL DEFAULT 'inbox'");
                    self::reclassifyExistingAdminNotifications($conn);
                }
            }
        } catch (\Throwable $e) {
            error_log('SupportMailService::ensureTables folder upgrade warning: ' . $e->getMessage());
        }

        self::$tablesEnsured = true;
    }

    // ─────────────────────────────────────────────────
    // Configuration & Connectivity Tests
    // ─────────────────────────────────────────────────

    public static function getConfig(bool $includeSecrets = false): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $pInfo = self::getPlatformInfo();

        $res = $conn->query("SELECT * FROM support_mail_config WHERE id = 1 LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;

        $inPass = $row ? self::decryptSecret($row['incoming_password_enc'] ?? '') : '';
        $smtpPass = $row ? self::decryptSecret($row['smtp_password_enc'] ?? '') : '';

        $supportEmail = trim((string)($row['support_email'] ?? '')) ?: $pInfo['support_email'];
        $fromName = trim((string)($row['from_name'] ?? '')) ?: $pInfo['name'];

        $cfg = [
            'support_email'         => $supportEmail,
            'from_name'             => $fromName,
            'incoming_protocol'     => (string)($row['incoming_protocol'] ?? 'imap'),
            'incoming_host'         => (string)($row['incoming_host'] ?? ''),
            'incoming_port'         => (int)($row['incoming_port'] ?? 993),
            'incoming_encryption'   => (string)($row['incoming_encryption'] ?? 'ssl'),
            'incoming_username'     => (string)($row['incoming_username'] ?? ''),
            'incoming_password_set' => $inPass !== '',
            'incoming_folder'       => (string)($row['incoming_folder'] ?? 'INBOX'),
            'smtp_host'             => (string)($row['smtp_host'] ?? ''),
            'smtp_port'             => (int)($row['smtp_port'] ?? 465),
            'smtp_encryption'       => (string)($row['smtp_encryption'] ?? 'ssl'),
            'smtp_username'         => (string)($row['smtp_username'] ?? ''),
            'smtp_password_set'     => $smtpPass !== '',
            'smtp_auth'             => isset($row['smtp_auth']) ? (int)$row['smtp_auth'] : 1,
            'anti_spam_enabled'     => isset($row['anti_spam_enabled']) ? (int)$row['anti_spam_enabled'] : 1,
            'ai_spam_enabled'       => isset($row['ai_spam_enabled']) ? (int)$row['ai_spam_enabled'] : 1,
            'sync_enabled'          => isset($row['sync_enabled']) ? (int)$row['sync_enabled'] : 1,
            'last_sync_at'          => $row['last_sync_at'] ?? null,
            'last_sync_error'       => $row['last_sync_error'] ?? null,
            'last_uid'              => (int)($row['last_uid'] ?? 0),
            'platform_name'         => $pInfo['name'],
        ];

        $cfg['incoming_configured'] = $cfg['incoming_host'] !== '' && $cfg['incoming_username'] !== '' && $inPass !== '';
        $cfg['smtp_configured'] = $supportEmail !== '' && $cfg['smtp_host'] !== '' && ($cfg['smtp_auth'] ? ($cfg['smtp_username'] !== '' && $smtpPass !== '') : true);
        $cfg['is_configured'] = $cfg['incoming_configured'] && $cfg['smtp_configured'];

        if ($includeSecrets) {
            $cfg['incoming_password'] = $inPass;
            $cfg['smtp_password'] = $smtpPass;
        }

        return $cfg;
    }

    public static function isSmtpConfigured(): bool
    {
        try {
            $cfg = self::getConfig(false);
            return !empty($cfg['smtp_configured']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function saveConfig(array $input): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        $existing = self::getConfig(true);
        $supportEmail = strtolower(trim((string)($input['support_email'] ?? $existing['support_email'])));
        if ($supportEmail !== '' && !filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Please enter a valid support email address.');
        }

        $pInfo = self::getPlatformInfo();
        $fromName = mb_substr(trim((string)($input['from_name'] ?? $existing['from_name'])) ?: $pInfo['name'], 0, 120);

        $inProto = strtolower(trim((string)($input['incoming_protocol'] ?? $existing['incoming_protocol'])));
        if (!in_array($inProto, ['imap', 'pop3'], true)) {
            $inProto = 'imap';
        }
        $inHost = trim((string)($input['incoming_host'] ?? $existing['incoming_host']));
        $inPort = (int)($input['incoming_port'] ?? ($inProto === 'pop3' ? 995 : 993));
        if ($inPort <= 0 || $inPort > 65535) {
            $inPort = $inProto === 'pop3' ? 995 : 993;
        }
        $inEnc = strtolower(trim((string)($input['incoming_encryption'] ?? $existing['incoming_encryption'])));
        if (!in_array($inEnc, ['ssl', 'tls', 'none'], true)) {
            $inEnc = 'ssl';
        }
        $inUser = trim((string)($input['incoming_username'] ?? $existing['incoming_username']));
        $inFolder = trim((string)($input['incoming_folder'] ?? $existing['incoming_folder'])) ?: 'INBOX';

        $newInPass = array_key_exists('incoming_password', $input) ? (string)$input['incoming_password'] : '';
        $finalInPass = $newInPass !== '' ? $newInPass : (string)$existing['incoming_password'];
        $inPassEnc = self::encryptSecret($finalInPass);

        $smtpHost = trim((string)($input['smtp_host'] ?? $existing['smtp_host']));
        $smtpPort = (int)($input['smtp_port'] ?? $existing['smtp_port']);
        if ($smtpPort <= 0 || $smtpPort > 65535) {
            $smtpPort = 465;
        }
        $smtpEnc = strtolower(trim((string)($input['smtp_encryption'] ?? $existing['smtp_encryption'])));
        if (!in_array($smtpEnc, ['ssl', 'tls', 'none'], true)) {
            $smtpEnc = 'ssl';
        }
        $smtpUser = trim((string)($input['smtp_username'] ?? $existing['smtp_username']));
        $smtpAuth = isset($input['smtp_auth']) ? ((filter_var($input['smtp_auth'], FILTER_VALIDATE_BOOLEAN) || (string)$input['smtp_auth'] === '1') ? 1 : 0) : (int)$existing['smtp_auth'];

        $newSmtpPass = array_key_exists('smtp_password', $input) ? (string)$input['smtp_password'] : '';
        $finalSmtpPass = $newSmtpPass !== '' ? $newSmtpPass : (string)$existing['smtp_password'];
        $smtpPassEnc = self::encryptSecret($finalSmtpPass);

        $antiSpam = isset($input['anti_spam_enabled']) ? ((filter_var($input['anti_spam_enabled'], FILTER_VALIDATE_BOOLEAN) || (string)$input['anti_spam_enabled'] === '1') ? 1 : 0) : (int)$existing['anti_spam_enabled'];
        $aiSpam = isset($input['ai_spam_enabled']) ? ((filter_var($input['ai_spam_enabled'], FILTER_VALIDATE_BOOLEAN) || (string)$input['ai_spam_enabled'] === '1') ? 1 : 0) : (int)$existing['ai_spam_enabled'];
        $syncEnabled = isset($input['sync_enabled']) ? ((filter_var($input['sync_enabled'], FILTER_VALIDATE_BOOLEAN) || (string)$input['sync_enabled'] === '1') ? 1 : 0) : (int)$existing['sync_enabled'];

        // Reset UID watermark if incoming server/username/protocol/folder changed
        $serverChanged = ($inHost !== $existing['incoming_host'])
            || ($inUser !== $existing['incoming_username'])
            || ($inProto !== $existing['incoming_protocol'])
            || ($inFolder !== $existing['incoming_folder']);
        $lastUid = $serverChanged ? 0 : (int)$existing['last_uid'];
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $conn->prepare(
            "INSERT INTO support_mail_config (
                id, support_email, from_name, incoming_protocol, incoming_host, incoming_port, incoming_encryption,
                incoming_username, incoming_password_enc, incoming_folder,
                smtp_host, smtp_port, smtp_encryption, smtp_username, smtp_password_enc, smtp_auth,
                anti_spam_enabled, ai_spam_enabled, sync_enabled, last_uid, updated_at
             ) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                support_email = VALUES(support_email),
                from_name = VALUES(from_name),
                incoming_protocol = VALUES(incoming_protocol),
                incoming_host = VALUES(incoming_host),
                incoming_port = VALUES(incoming_port),
                incoming_encryption = VALUES(incoming_encryption),
                incoming_username = VALUES(incoming_username),
                incoming_password_enc = VALUES(incoming_password_enc),
                incoming_folder = VALUES(incoming_folder),
                smtp_host = VALUES(smtp_host),
                smtp_port = VALUES(smtp_port),
                smtp_encryption = VALUES(smtp_encryption),
                smtp_username = VALUES(smtp_username),
                smtp_password_enc = VALUES(smtp_password_enc),
                smtp_auth = VALUES(smtp_auth),
                anti_spam_enabled = VALUES(anti_spam_enabled),
                ai_spam_enabled = VALUES(ai_spam_enabled),
                sync_enabled = VALUES(sync_enabled),
                last_uid = VALUES(last_uid),
                updated_at = VALUES(updated_at)"
        );
        if (!$stmt) {
            throw new Exception('Database error preparing support mail config update.');
        }
        $stmt->bind_param(
            'ssssisssssisssiiiiis',
            $supportEmail,
            $fromName,
            $inProto,
            $inHost,
            $inPort,
            $inEnc,
            $inUser,
            $inPassEnc,
            $inFolder,
            $smtpHost,
            $smtpPort,
            $smtpEnc,
            $smtpUser,
            $smtpPassEnc,
            $smtpAuth,
            $antiSpam,
            $aiSpam,
            $syncEnabled,
            $lastUid,
            $now
        );
        $stmt->execute();
        $stmt->close();

        // Sync support_email to platform table (Admin Config source of truth)
        if ($supportEmail !== '' && filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                PlatformService::upsertSettings(['support_email' => $supportEmail]);
            } catch (\Throwable $e) {
                error_log('SupportMailService::saveConfig platform sync warning: ' . $e->getMessage());
            }
        }

        return self::getConfig(false);
    }

    public static function testIncoming(array $override = []): array
    {
        $cfg = self::getConfig(true);
        foreach (['incoming_protocol', 'incoming_host', 'incoming_port', 'incoming_encryption', 'incoming_username', 'incoming_folder'] as $k) {
            if (isset($override[$k]) && trim((string)$override[$k]) !== '') {
                $cfg[$k] = $override[$k];
            }
        }
        if (!empty($override['incoming_password'])) {
            $cfg['incoming_password'] = (string)$override['incoming_password'];
        }
        return SupportMailProtocolClient::testConnection($cfg);
    }

    public static function testSmtp(array $override = []): array
    {
        $cfg = self::getConfig(true);
        foreach (['support_email', 'from_name', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_username'] as $k) {
            if (isset($override[$k]) && trim((string)$override[$k]) !== '') {
                $cfg[$k] = $override[$k];
            }
        }
        if (isset($override['smtp_auth'])) {
            $cfg['smtp_auth'] = (filter_var($override['smtp_auth'], FILTER_VALIDATE_BOOLEAN) || (string)$override['smtp_auth'] === '1') ? 1 : 0;
        }
        if (!empty($override['smtp_password'])) {
            $cfg['smtp_password'] = (string)$override['smtp_password'];
        }

        $start = microtime(true);
        try {
            $mail = self::buildMailer($cfg);
            $connected = $mail->smtpConnect();
            if (!$connected) {
                return ['ok' => false, 'message' => 'SMTP connection failed.', 'latency_ms' => (int)round((microtime(true) - $start) * 1000)];
            }
            $mail->smtpClose();
            return [
                'ok'         => true,
                'message'    => "SMTP connected and authenticated ({$cfg['smtp_host']}:{$cfg['smtp_port']}).",
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
            ];
        } catch (\Throwable $e) {
            return [
                'ok'         => false,
                'message'    => 'SMTP test failed: ' . $e->getMessage(),
                'latency_ms' => (int)round((microtime(true) - $start) * 1000),
            ];
        }
    }

    private static function buildMailer(array $cfg): PHPMailer
    {
        $host = trim((string)($cfg['smtp_host'] ?? ''));
        $port = (int)($cfg['smtp_port'] ?? 465) ?: 465;
        $enc = strtolower(trim((string)($cfg['smtp_encryption'] ?? 'ssl')));
        $auth = !empty($cfg['smtp_auth']);
        $user = trim((string)($cfg['smtp_username'] ?? ''));
        $pass = (string)($cfg['smtp_password'] ?? '');
        $fromEmail = trim((string)($cfg['support_email'] ?? ''));
        $pInfo = self::getPlatformInfo();
        $fromName = trim((string)($cfg['from_name'] ?? '')) ?: $pInfo['name'];

        if ($host === '' || $fromEmail === '') {
            throw new Exception('Support email and SMTP host are required.');
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $host;
        $mail->Port = $port;
        $mail->SMTPAuth = $auth;
        $mail->Timeout = 12;
        if ($auth) {
            $mail->Username = $user;
            $mail->Password = $pass;
        }
        if ($enc === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($enc === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        }
        $mail->SMTPOptions = [
            'ssl' => [
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'allow_self_signed' => true,
            ],
        ];
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($fromEmail, $fromName);
        $mail->addReplyTo($fromEmail, $fromName);
        $mail->isHTML(true);
        return $mail;
    }

    // ─────────────────────────────────────────────────
    // Clue-Based Sender-to-User Pairing
    // ─────────────────────────────────────────────────

    public static function matchSenderToUser(array $mail): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        $fromEmail = strtolower(trim((string)($mail['from_email'] ?? '')));
        $fromName = trim((string)($mail['from_name'] ?? ''));
        $subject = trim((string)($mail['subject'] ?? ''));
        $bodyText = trim((string)($mail['body_text'] ?? ''));
        $combined = $subject . "\n" . $bodyText;

        // 1. Check saved contacts
        if ($fromEmail !== '') {
            $cStmt = $conn->prepare("SELECT user_id, is_whitelisted, is_blocked FROM support_mail_contacts WHERE email = ? LIMIT 1");
            if ($cStmt) {
                $cStmt->bind_param('s', $fromEmail);
                $cStmt->execute();
                $cRow = $cStmt->get_result()->fetch_assoc();
                $cStmt->close();
                if ($cRow && !empty($cRow['user_id'])) {
                    return [
                        'linked_user_id'    => (int)$cRow['user_id'],
                        'suggested_user_id' => null,
                        'confidence'        => 100,
                        'reason'            => 'Saved contact',
                        'contact'           => $cRow,
                    ];
                }
            }

            // 2. Exact registered user email -> auto-link & whitelist
            $uStmt = $conn->prepare("SELECT id, fname, lname, email FROM users WHERE LOWER(email) = ? LIMIT 1");
            if ($uStmt) {
                $uStmt->bind_param('s', $fromEmail);
                $uStmt->execute();
                $uRow = $uStmt->get_result()->fetch_assoc();
                $uStmt->close();
                if ($uRow) {
                    $uid = (int)$uRow['id'];
                    $display = trim(((string)($uRow['fname'] ?? '')) . ' ' . ((string)($uRow['lname'] ?? ''))) ?: $fromName;
                    self::upsertContact($fromEmail, $display, $uid, 1, 0, null);
                    return [
                        'linked_user_id'    => $uid,
                        'suggested_user_id' => null,
                        'confidence'        => 100,
                        'reason'            => 'Exact registered email match',
                    ];
                }
            }
        }

        // 3. Clue A: Another email address mentioned in subject/body
        if (preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $combined, $em)) {
            foreach (array_unique($em[0]) as $candEmail) {
                $cand = strtolower(trim($candEmail));
                if ($cand === $fromEmail) {
                    continue;
                }
                $uStmt = $conn->prepare("SELECT id, email FROM users WHERE LOWER(email) = ? LIMIT 1");
                if ($uStmt) {
                    $uStmt->bind_param('s', $cand);
                    $uStmt->execute();
                    $uRow = $uStmt->get_result()->fetch_assoc();
                    $uStmt->close();
                    if ($uRow) {
                        return [
                            'linked_user_id'    => null,
                            'suggested_user_id' => (int)$uRow['id'],
                            'confidence'        => 95,
                            'reason'            => "Mentions registered email {$uRow['email']}",
                        ];
                    }
                }
            }
        }

        // 4. Clue B: Trade account hash (id_hash) mentioned in subject/body
        if (preg_match_all('/\b[A-Za-z0-9]{6,20}\b/', $combined, $toks)) {
            $checked = 0;
            foreach (array_unique($toks[0]) as $tok) {
                if (!preg_match('/\d/', $tok) || !preg_match('/[A-Za-z]/', $tok)) {
                    continue;
                }
                $checked++;
                if ($checked > 15) {
                    break;
                }
                $aStmt = $conn->prepare("SELECT user_id, id_hash FROM accounts WHERE id_hash = ? LIMIT 1");
                if ($aStmt) {
                    $aStmt->bind_param('s', $tok);
                    $aStmt->execute();
                    $aRow = $aStmt->get_result()->fetch_assoc();
                    $aStmt->close();
                    if ($aRow && !empty($aRow['user_id'])) {
                        return [
                            'linked_user_id'    => null,
                            'suggested_user_id' => (int)$aRow['user_id'],
                            'confidence'        => 95,
                            'reason'            => "Mentions account ID {$aRow['id_hash']}",
                        ];
                    }
                }
            }
        }

        // 5. Clue C: Phone number (>= 8 digits) mentioned in body
        if (preg_match_all('/(?:\+?\d[\d\-\s\(\)]{7,18}\d)/', $bodyText, $pm)) {
            $candidates = [];
            foreach (array_slice(array_unique($pm[0]), 0, 5) as $rawPhone) {
                $digits = preg_replace('/\D+/', '', $rawPhone);
                if (strlen($digits) >= 8 && strlen($digits) <= 15) {
                    $candidates[] = substr($digits, -9);
                }
            }
            if (!empty($candidates)) {
                $pRes = $conn->query("SELECT id, phone FROM users WHERE phone IS NOT NULL AND phone != '' LIMIT 500");
                if ($pRes) {
                    while ($uRow = $pRes->fetch_assoc()) {
                        $uDigits = preg_replace('/\D+/', '', (string)$uRow['phone']);
                        if (strlen($uDigits) < 8) {
                            continue;
                        }
                        $uTail = substr($uDigits, -9);
                        if (in_array($uTail, $candidates, true)) {
                            return [
                                'linked_user_id'    => null,
                                'suggested_user_id' => (int)$uRow['id'],
                                'confidence'        => 90,
                                'reason'            => 'Matches registered phone number',
                            ];
                        }
                    }
                }
            }
        }

        // 6. Clue D: Sender display name matches full user name
        $cleanName = strtolower(trim((string)preg_replace('/[^a-zA-Z\s]/', ' ', $fromName)));
        $cleanName = (string)preg_replace('/\s+/', ' ', $cleanName);
        if (strlen($cleanName) >= 5 && strpos($cleanName, ' ') !== false) {
            $nStmt = $conn->prepare("SELECT id, fname, lname FROM users WHERE LOWER(TRIM(CONCAT(COALESCE(fname,''), ' ', COALESCE(lname,'')))) = ? LIMIT 1");
            if ($nStmt) {
                $nStmt->bind_param('s', $cleanName);
                $nStmt->execute();
                $uRow = $nStmt->get_result()->fetch_assoc();
                $nStmt->close();
                if ($uRow) {
                    return [
                        'linked_user_id'    => null,
                        'suggested_user_id' => (int)$uRow['id'],
                        'confidence'        => 85,
                        'reason'            => "Sender name matches {$uRow['fname']} {$uRow['lname']}",
                    ];
                }
            }
        }

        // 7. Clue E: Email local-part matches registered user's email local-part
        if ($fromEmail !== '' && strpos($fromEmail, '@') !== false) {
            $localPart = explode('@', $fromEmail)[0];
            $localClean = preg_replace('/[^a-z0-9]/', '', strtolower($localPart));
            $genericLocals = ['info', 'support', 'admin', 'sales', 'hello', 'contact', 'noreply', 'billing', 'mail', 'team', 'help'];
            if (strlen($localClean) >= 6 && !in_array($localClean, $genericLocals, true)) {
                $likePrefix = $conn->real_escape_string($localPart) . '@%';
                $lRes = $conn->query("SELECT id, email FROM users WHERE LOWER(email) LIKE '{$likePrefix}' LIMIT 1");
                if ($lRes && ($uRow = $lRes->fetch_assoc())) {
                    return [
                        'linked_user_id'    => null,
                        'suggested_user_id' => (int)$uRow['id'],
                        'confidence'        => 75,
                        'reason'            => "Email username matches {$uRow['email']}",
                    ];
                }
            }
        }

        return [
            'linked_user_id'    => null,
            'suggested_user_id' => null,
            'confidence'        => 0,
            'reason'            => null,
        ];
    }

    // ─────────────────────────────────────────────────
    // Hybrid Rules + DeepSeek AI Anti-Spam Engine
    // ─────────────────────────────────────────────────

    public static function evaluateSpamAndRelevance(array $mail, array $cfg, array $matchInfo = []): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        $fromEmail = strtolower(trim((string)($mail['from_email'] ?? '')));

        // 1. Saved contact whitelist / block check
        if ($fromEmail !== '') {
            $cStmt = $conn->prepare("SELECT user_id, is_whitelisted, is_blocked FROM support_mail_contacts WHERE email = ? LIMIT 1");
            if ($cStmt) {
                $cStmt->bind_param('s', $fromEmail);
                $cStmt->execute();
                $cRow = $cStmt->get_result()->fetch_assoc();
                $cStmt->close();
                if ($cRow) {
                    if (!empty($cRow['is_blocked'])) {
                        return [
                            'spam_score'      => 100,
                            'spam_verdict'    => 'spam',
                            'spam_reason'     => 'Blocked sender',
                            'relevance_topic' => 'blocked',
                        ];
                    }
                    if (!empty($cRow['is_whitelisted'])) {
                        return [
                            'spam_score'      => 0,
                            'spam_verdict'    => 'whitelisted',
                            'spam_reason'     => !empty($cRow['user_id']) ? 'Saved registered user contact' : 'Whitelisted sender',
                            'relevance_topic' => 'account',
                        ];
                    }
                }
            }
        }

        // 2. Registered user exact match or direct reply to our outbound email
        if (!empty($matchInfo['linked_user_id'])) {
            return [
                'spam_score'      => 0,
                'spam_verdict'    => 'whitelisted',
                'spam_reason'     => 'Linked registered user',
                'relevance_topic' => 'account',
            ];
        }

        $inReplyTo = trim((string)($mail['in_reply_to'] ?? ''));
        $refs = trim((string)($mail['references_header'] ?? ''));
        if ($inReplyTo !== '' || $refs !== '') {
            $idTokens = array_filter(array_unique(array_merge([$inReplyTo], preg_split('/\s+/', $refs))));
            foreach ($idTokens as $tok) {
                $rStmt = $conn->prepare("SELECT id FROM support_mail_messages WHERE direction = 'outbound' AND message_id_header = ? LIMIT 1");
                if ($rStmt) {
                    $rStmt->bind_param('s', $tok);
                    $rStmt->execute();
                    $found = (bool)$rStmt->get_result()->fetch_assoc();
                    $rStmt->close();
                    if ($found) {
                        return [
                            'spam_score'      => 0,
                            'spam_verdict'    => 'whitelisted',
                            'spam_reason'     => 'Reply to support conversation',
                            'relevance_topic' => 'general_support',
                        ];
                    }
                }
            }
        }

        if (empty($cfg['anti_spam_enabled'])) {
            return [
                'spam_score'      => 0,
                'spam_verdict'    => 'ham',
                'spam_reason'     => 'Anti-spam disabled',
                'relevance_topic' => 'general_support',
            ];
        }

        // 3. Heuristic scoring
        $pInfo = self::getPlatformInfo();
        $platformName = strtolower($pInfo['name']);
        $platformDomain = strtolower($pInfo['domain']);

        $hdrs = is_array($mail['headers'] ?? null) ? $mail['headers'] : [];
        $subject = strtolower((string)($mail['subject'] ?? ''));
        $body = strtolower((string)($mail['body_text'] ?? ''));
        $text = $subject . "\n" . $body;

        $score = 0;
        $reasons = [];

        if (stripos((string)($hdrs['x_spam_flag'] ?? ''), 'yes') !== false || stripos((string)($hdrs['x_spam_status'] ?? ''), 'yes,') === 0) {
            $score += 65;
            $reasons[] = 'Flagged by mail server spam filter';
        }
        $prec = strtolower((string)($hdrs['precedence'] ?? ''));
        if (!empty($hdrs['list_unsubscribe']) || in_array($prec, ['bulk', 'list', 'junk'], true)) {
            $score += 45;
            $reasons[] = 'Bulk / mailing list header';
        }
        $autoSub = strtolower((string)($hdrs['auto_submitted'] ?? ''));
        if ($autoSub !== '' && $autoSub !== 'no') {
            $score += 35;
            $reasons[] = 'Automated bulk message';
        }
        if (preg_match('/^(noreply|no-reply|newsletter|marketing|promo|promotions|offers|deals|digest|bounce|mailer-daemon)@/i', $fromEmail)) {
            $score += 30;
            $reasons[] = 'Bulk/no-reply sender address';
        }
        if (preg_match('/\b(unsubscribe|manage preferences|opt out|view in browser|email preferences)\b/i', $body)) {
            $score += 25;
            $reasons[] = 'Marketing/unsubscribe footer';
        }
        if (preg_match('/\b(seo|backlink|backlinks|guest post|sponsored post|link building|google ranking|first page of google|web design|redesign your website|mobile app development|digital marketing|lead generation|virtual assistant|outsource|cold outreach|boost your traffic|rank higher|domain authority)\b/i', $text)) {
            $score += 45;
            $reasons[] = 'Cold sales / SEO / marketing pitch';
        }
        if (preg_match('/\b(casino|jackpot|lottery|free spins|claim your prize|airdrop|double your bitcoin|nigerian prince|wire transfer inheritance|viagra|cialis|weight loss miracle|adult dating)\b/i', $text)) {
            $score += 55;
            $reasons[] = 'Scam / spam keywords detected';
        }

        // Relevance signals (reduce spam score)
        $hasPlatformMention = ($platformName !== '' && strlen($platformName) >= 3 && strpos($text, $platformName) !== false)
            || ($platformDomain !== '' && strpos($text, $platformDomain) !== false);
        if ($hasPlatformMention) {
            $score -= 40;
        }
        $hasTradingMention = (bool)preg_match('/\b(deposit|withdraw|withdrawal|payout|kyc|verification|verify|identity|proof of address|options|cfd|cfds|trade|trading|investment|invest|plan|wallet|transfer|balance|account|login|log in|password|otp|passkey|broker|profit|automation|auto bot|leverage)\b/i', $text);
        if ($hasTradingMention) {
            $score -= 25;
        }

        $score = max(0, min(100, $score));
        $heuristicReason = !empty($reasons) ? implode('; ', array_slice($reasons, 0, 2)) : 'Unrelated or low relevance';

        // Definite spam — skip AI call for speed and zero cost
        if ($score >= 70) {
            return [
                'spam_score'      => $score,
                'spam_verdict'    => 'spam',
                'spam_reason'     => mb_substr($heuristicReason, 0, 220),
                'relevance_topic' => 'unrelated',
            ];
        }

        // 4. DeepSeek AI relevance classification for borderline / unknown senders
        if (!empty($cfg['ai_spam_enabled'])) {
            $ai = DeepSeekService::classifySupportEmail($mail, $pInfo['name'], $pInfo['domain']);
            if (!empty($ai['success'])) {
                $combinedScore = max(0, min(100, (int)round(($ai['spam_score'] * 0.7) + ($score * 0.3))));
                $isSpam = !empty($ai['is_spam']) || $combinedScore >= 60;
                return [
                    'spam_score'      => $isSpam ? max($combinedScore, 60) : $combinedScore,
                    'spam_verdict'    => $isSpam ? 'spam' : 'ham',
                    'spam_reason'     => mb_substr($ai['reason'] ?: $heuristicReason, 0, 220),
                    'relevance_topic' => $ai['relevance_topic'] ?: ($isSpam ? 'unrelated' : 'general_support'),
                ];
            }
        }

        // Fallback to heuristic threshold when AI is disabled or unavailable
        $isSpam = $score >= 45;
        return [
            'spam_score'      => $score,
            'spam_verdict'    => $isSpam ? 'spam' : 'ham',
            'spam_reason'     => $isSpam ? mb_substr($heuristicReason, 0, 220) : ($hasPlatformMention ? 'Mentions platform' : ($hasTradingMention ? 'Trading/account support topic' : 'Passed heuristic check')),
            'relevance_topic' => $isSpam ? 'unrelated' : ($hasTradingMention ? 'trading' : 'general_support'),
        ];
    }

    // ─────────────────────────────────────────────────
    // Threading & Sync Engine
    // ─────────────────────────────────────────────────

    private static function normalizeSubject(string $subject): string
    {
        $s = trim($subject);
        $s = (string)preg_replace('/^(?:re|fw|fwd)\s*:\s*/i', '', $s);
        $s = (string)preg_replace('/^(?:re|fw|fwd)\s*:\s*/i', '', $s);
        $s = strtolower(trim($s));
        return $s !== '' ? $s : '(no subject)';
    }

    private static function resolveThreadKey(array $mail, string $counterpartyEmail): string
    {
        $conn = Database::ensureConnection();
        $inReplyTo = trim((string)($mail['in_reply_to'] ?? ''));
        $refs = trim((string)($mail['references_header'] ?? ''));
        $tokens = array_filter(array_unique(array_merge([$inReplyTo], preg_split('/\s+/', $refs))));

        foreach ($tokens as $tok) {
            $stmt = $conn->prepare("SELECT thread_key FROM support_mail_messages WHERE message_id_header = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('s', $tok);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($row && !empty($row['thread_key'])) {
                    return (string)$row['thread_key'];
                }
            }
        }

        $normSubj = self::normalizeSubject((string)($mail['subject'] ?? ''));
        return substr(sha1(strtolower(trim($counterpartyEmail)) . '|' . $normSubj), 0, 40);
    }

    // ─────────────────────────────────────────────────
    // Automated Platform Admin Notification Detection
    // ─────────────────────────────────────────────────

    public static function detectSystemAdminNotification(array $mail, array $cfg = []): array
    {
        $headers = is_array($mail['headers'] ?? null) ? $mail['headers'] : [];
        $category = strtolower(trim((string)($headers['x_platform_mail_category'] ?? '')));
        if ($category === 'contact_form') {
            return ['is_admin_notification' => false, 'reason' => ''];
        }
        if (in_array($category, ['admin_notification', 'system_notification', 'crm_escalation'], true)) {
            return ['is_admin_notification' => true, 'reason' => 'Platform admin notification header'];
        }

        $subject = trim((string)($mail['subject'] ?? ''));
        $bodyText = (string)($mail['body_text'] ?? '');
        $bodyHtml = (string)($mail['body_html'] ?? '');
        $body = $bodyText !== '' ? $bodyText : strip_tags($bodyHtml);
        $fromEmail = strtolower(trim((string)($mail['from_email'] ?? '')));

        // 1. MailService::sendAdminNotification signature
        if (
            preg_match('/\[(success|warning|alert|info)\]\s+.+\s+-\s+User\s+#\d+/i', $subject)
            || (
                stripos($body, 'Admin Notification =====') !== false
                && (
                    stripos($body, 'NOTIFICATION TYPE:') !== false
                    || stripos($body, 'MESSAGE SENT TO USER:') !== false
                    || stripos($body, 'This is an automated notification. Do not reply.') !== false
                )
            )
        ) {
            return ['is_admin_notification' => true, 'reason' => 'Automated platform admin notification'];
        }

        // 2. MailService::sendCrmEscalationEmail signature
        if (
            preg_match('/^\[(LOW|NORMAL|HIGH|URGENT|CRITICAL)\]\s+Support Escalation from Andy AI\b/i', $subject)
            || (
                stripos($body, 'Andy (AI Support)') !== false
                && stripos($body, 'has escalated a conversation requiring human follow-up') !== false
            )
        ) {
            return ['is_admin_notification' => true, 'reason' => 'Andy AI escalation notification'];
        }

        // 3. Own transactional mailer sender (excluding real visitor Contact Form emails)
        if ($fromEmail !== '' && stripos($subject, 'New Contact Message from ') !== 0) {
            $ownSenders = [];
            try {
                $keys = require __DIR__ . '/../config/keys.php';
                foreach ([$keys['phpmailer']['from'] ?? '', $keys['phpmailer']['username'] ?? ''] as $cand) {
                    $c = strtolower(trim((string)$cand));
                    if ($c !== '' && strpos($c, '@') !== false) {
                        $ownSenders[] = $c;
                    }
                }
            } catch (\Throwable $e) {
                $ownSenders = [];
            }

            if (in_array($fromEmail, $ownSenders, true)) {
                $autoSub = strtolower(trim((string)($headers['auto_submitted'] ?? '')));
                $combined = $subject . "\n" . $body;
                if (
                    ($autoSub !== '' && $autoSub !== 'no')
                    || preg_match('/\b(automated notification|do not reply|admin notification|notification type:|system alert)\b/i', $combined)
                ) {
                    return ['is_admin_notification' => true, 'reason' => 'Automated notification from platform mailer'];
                }
            }
        }

        return ['is_admin_notification' => false, 'reason' => ''];
    }

    public static function reclassifyExistingAdminNotifications($conn = null): int
    {
        $conn = $conn ?: Database::ensureConnection();
        $moved = 0;
        $res = $conn->query(
            "SELECT id, from_email, subject, body_text, body_html
             FROM support_mail_messages
             WHERE direction = 'inbound' AND folder IN ('inbox', 'spam')
             ORDER BY id DESC
             LIMIT 500"
        );
        if (!$res) {
            return 0;
        }
        $up = $conn->prepare(
            "UPDATE support_mail_messages
             SET folder = 'notifications',
                 spam_verdict = 'whitelisted',
                 spam_score = 0,
                 spam_reason = ?,
                 relevance_topic = 'admin_notification',
                 linked_user_id = NULL,
                 suggested_user_id = NULL,
                 suggested_match_confidence = 0,
                 suggested_match_reason = NULL
             WHERE id = ?"
        );
        if (!$up) {
            return 0;
        }
        while ($row = $res->fetch_assoc()) {
            $det = self::detectSystemAdminNotification($row);
            if (!empty($det['is_admin_notification'])) {
                $reason = mb_substr((string)$det['reason'], 0, 250);
                $id = (int)$row['id'];
                $up->bind_param('si', $reason, $id);
                if ($up->execute()) {
                    $moved++;
                }
            }
        }
        $up->close();
        return $moved;
    }

    public static function syncMailboxIfDue(int $minIntervalSec = 60): array
    {
        try {
            $cfg = self::getConfig(false);
            if (empty($cfg['incoming_configured']) || empty($cfg['sync_enabled'])) {
                return ['ok' => true, 'skipped' => true, 'reason' => 'not_configured_or_disabled'];
            }
            if (!empty($cfg['last_sync_at'])) {
                $lastTs = strtotime($cfg['last_sync_at'] . ' UTC');
                if ($lastTs !== false && (time() - $lastTs) < $minIntervalSec) {
                    return ['ok' => true, 'skipped' => true, 'reason' => 'not_due'];
                }
            }
            return self::syncMailbox(25);
        } catch (\Throwable $e) {
            error_log('SupportMailService::syncMailboxIfDue error: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function syncMailbox(int $maxFetch = 30): array
    {
        $dir = dirname(self::$lockFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fp = @fopen(self::$lockFile, 'w');
        if (!$fp || !flock($fp, LOCK_EX | LOCK_NB)) {
            if ($fp) {
                fclose($fp);
            }
            return ['ok' => true, 'skipped' => true, 'reason' => 'sync_already_running'];
        }

        try {
            $conn = Database::ensureConnection();
            self::ensureTables($conn);
            $cfg = self::getConfig(true);
            if (empty($cfg['incoming_configured'])) {
                return ['ok' => false, 'error' => 'Incoming IMAP/POP3 server is not fully configured.'];
            }

            $knownUids = [];
            $uRes = $conn->query("SELECT remote_uid FROM support_mail_messages WHERE remote_uid IS NOT NULL ORDER BY id DESC LIMIT 1000");
            if ($uRes) {
                while ($ur = $uRes->fetch_assoc()) {
                    $knownUids[] = (string)$ur['remote_uid'];
                }
            }

            $fetch = SupportMailProtocolClient::fetchNewMessages($cfg, (int)$cfg['last_uid'], $knownUids, $maxFetch);
            $now = gmdate('Y-m-d H:i:s');

            if (empty($fetch['ok'])) {
                $err = (string)($fetch['error'] ?? 'Unknown sync error');
                $eStmt = $conn->prepare("UPDATE support_mail_config SET last_sync_at = ?, last_sync_error = ?, updated_at = ? WHERE id = 1");
                if ($eStmt) {
                    $eStmt->bind_param('sss', $now, $err, $now);
                    $eStmt->execute();
                    $eStmt->close();
                }
                return ['ok' => false, 'error' => $err];
            }

            $imported = 0;
            $spamCount = 0;
            $inboxCount = 0;
            $notifCount = 0;
            $newInboxAlerts = [];

            foreach ($fetch['messages'] as $mail) {
                $remoteUid = (string)($mail['remote_uid'] ?? '');
                $msgIdHdr = (string)($mail['message_id_header'] ?? '');
                $fromEmail = strtolower(trim((string)($mail['from_email'] ?? '')));

                // Skip duplicate message-id or self-sent copies
                if ($msgIdHdr !== '') {
                    $dStmt = $conn->prepare("SELECT id FROM support_mail_messages WHERE message_id_header = ? LIMIT 1");
                    if ($dStmt) {
                        $dStmt->bind_param('s', $msgIdHdr);
                        $dStmt->execute();
                        $exists = (bool)$dStmt->get_result()->fetch_assoc();
                        $dStmt->close();
                        if ($exists) {
                            continue;
                        }
                    }
                }
                if ($remoteUid !== '') {
                    $dStmt2 = $conn->prepare("SELECT id FROM support_mail_messages WHERE remote_uid = ? LIMIT 1");
                    if ($dStmt2) {
                        $dStmt2->bind_param('s', $remoteUid);
                        $dStmt2->execute();
                        $exists2 = (bool)$dStmt2->get_result()->fetch_assoc();
                        $dStmt2->close();
                        if ($exists2) {
                            continue;
                        }
                    }
                }
                if ($fromEmail === '') {
                    continue;
                }
                if ($cfg['support_email'] !== '' && $fromEmail === strtolower($cfg['support_email'])) {
                    $sysCheck = self::detectSystemAdminNotification($mail, $cfg);
                    if (empty($sysCheck['is_admin_notification'])) {
                        continue;
                    }
                }

                $stored = self::ingestInboundEmail($mail, $cfg, true);
                if ($stored) {
                    $imported++;
                    if ($stored['folder'] === 'notifications') {
                        $notifCount++;
                    } elseif ($stored['folder'] === 'spam') {
                        $spamCount++;
                    } else {
                        $inboxCount++;
                        $newInboxAlerts[] = $stored;
                    }
                }
            }

            $newHighestUid = max((int)$cfg['last_uid'], (int)($fetch['highest_uid'] ?? 0));
            $uUp = $conn->prepare("UPDATE support_mail_config SET last_sync_at = ?, last_sync_error = NULL, last_uid = ?, updated_at = ? WHERE id = 1");
            if ($uUp) {
                $uUp->bind_param('sis', $now, $newHighestUid, $now);
                $uUp->execute();
                $uUp->close();
            }

            return [
                'ok'                   => true,
                'imported'             => $imported,
                'inbox_added'          => $inboxCount,
                'notifications_routed' => $notifCount,
                'spam_blocked'         => $spamCount,
                'last_sync_at'         => $now,
                'new_alerts'           => $newInboxAlerts,
            ];
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Public helper to classify, match, store, and notify on a parsed inbound email.
     * Used by syncMailbox() and CLI verification tests.
     */
    public static function ingestInboundEmail(array $mail, ?array $cfg = null, bool $dispatchAlerts = true): ?array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $cfg = $cfg ?: self::getConfig(true);

        $sysNotif = self::detectSystemAdminNotification($mail, $cfg);
        if (!empty($sysNotif['is_admin_notification'])) {
            $match = [
                'linked_user_id'    => null,
                'suggested_user_id' => null,
                'confidence'        => 0,
                'reason'            => null,
            ];
            $spam = [
                'spam_score'      => 0,
                'spam_verdict'    => 'whitelisted',
                'spam_reason'     => $sysNotif['reason'],
                'relevance_topic' => 'admin_notification',
            ];
            $folder = 'notifications';
        } else {
            $match = self::matchSenderToUser($mail);
            $spam = self::evaluateSpamAndRelevance($mail, $cfg, $match);
            $folder = ($spam['spam_verdict'] === 'spam') ? 'spam' : 'inbox';
        }
        $direction = 'inbound';
        $remoteUid = (string)($mail['remote_uid'] ?? '') ?: null;
        $msgIdHdr = (string)($mail['message_id_header'] ?? '') ?: null;
        $inReplyTo = (string)($mail['in_reply_to'] ?? '') ?: null;
        $refs = (string)($mail['references_header'] ?? '') ?: null;
        $fromEmail = strtolower(trim((string)($mail['from_email'] ?? '')));
        $fromName = mb_substr(trim((string)($mail['from_name'] ?? '')), 0, 150) ?: null;
        $toEmail = strtolower(trim((string)($mail['to_email'] ?? ($cfg['support_email'] ?? ''))));
        $toName = mb_substr(trim((string)($mail['to_name'] ?? ($cfg['from_name'] ?? ''))), 0, 150) ?: null;
        $replyTo = strtolower(trim((string)($mail['reply_to_email'] ?? $fromEmail)));
        $subject = mb_substr(trim((string)($mail['subject'] ?? '')) ?: '(No Subject)', 0, 480);
        $bodyText = (string)($mail['body_text'] ?? '');
        $bodyHtml = (string)($mail['body_html'] ?? '');
        $snippet = mb_substr(trim((string)($mail['snippet'] ?? preg_replace('/\s+/', ' ', $bodyText))), 0, 280);
        $attachmentsJson = !empty($mail['attachments']) ? json_encode($mail['attachments'], JSON_UNESCAPED_SLASHES) : null;
        $threadKey = self::resolveThreadKey($mail, $fromEmail);
        $mailDate = (string)($mail['mail_date'] ?? gmdate('Y-m-d H:i:s'));
        $now = gmdate('Y-m-d H:i:s');

        $spamScore = (int)$spam['spam_score'];
        $spamVerdict = (string)$spam['spam_verdict'];
        $spamReason = mb_substr((string)($spam['spam_reason'] ?? ''), 0, 250) ?: null;
        $relTopic = mb_substr((string)($spam['relevance_topic'] ?? ''), 0, 80) ?: null;
        $linkedUid = !empty($match['linked_user_id']) ? (int)$match['linked_user_id'] : null;
        $suggestedUid = !empty($match['suggested_user_id']) ? (int)$match['suggested_user_id'] : null;
        $suggestedConf = (int)($match['confidence'] ?? 0);
        $suggestedReason = !empty($match['reason']) && $suggestedUid ? mb_substr((string)$match['reason'], 0, 250) : null;
        $isRead = ($folder === 'spam') ? 1 : 0;
        $tgNotified = 0;

        $stmt = $conn->prepare(
            "INSERT INTO support_mail_messages (
                folder, direction, remote_uid, message_id_header, in_reply_to, references_header,
                thread_key, from_email, from_name, to_email, to_name, reply_to_email,
                subject, snippet, body_text, body_html, attachments_json,
                is_read, is_starred, spam_score, spam_verdict, spam_reason, relevance_topic,
                linked_user_id, suggested_user_id, suggested_match_confidence, suggested_match_reason,
                sent_by_admin_id, in_app_sent, telegram_notified, mail_date, created_at
             ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, 0, ?, ?, ?, ?,
                ?, ?, ?, ?,
                NULL, 0, ?, ?, ?
             )"
        );
        if (!$stmt) {
            error_log('SupportMailService::ingestInboundEmail prepare error: ' . $conn->error);
            return null;
        }
        $stmt->bind_param(
            'sssssssssssssssssiisssiiisiss',
            $folder,
            $direction,
            $remoteUid,
            $msgIdHdr,
            $inReplyTo,
            $refs,
            $threadKey,
            $fromEmail,
            $fromName,
            $toEmail,
            $toName,
            $replyTo,
            $subject,
            $snippet,
            $bodyText,
            $bodyHtml,
            $attachmentsJson,
            $isRead,
            $spamScore,
            $spamVerdict,
            $spamReason,
            $relTopic,
            $linkedUid,
            $suggestedUid,
            $suggestedConf,
            $suggestedReason,
            $tgNotified,
            $mailDate,
            $now
        );
        $ok = $stmt->execute();
        $id = (int)$conn->insert_id;
        $stmt->close();

        if (!$ok || $id <= 0) {
            return null;
        }

        $record = self::getMessageById($id);
        if ($record && $folder === 'inbox' && $dispatchAlerts) {
            $linkedLabel = null;
            if (!empty($record['linked_user_email'])) {
                $linkedLabel = trim(($record['linked_user_name'] ?? '') . " ({$record['linked_user_email']})");
            } elseif (!empty($record['suggested_user_email'])) {
                $linkedLabel = "Possible match: " . trim(($record['suggested_user_name'] ?? '') . " ({$record['suggested_user_email']})") . " [{$record['suggested_match_confidence']}%]";
            }

            try {
                require_once __DIR__ . '/TelegramService.php';
                TelegramService::notifySupportMailReceived($record, $linkedLabel);
                $conn->query("UPDATE support_mail_messages SET telegram_notified = 1 WHERE id = {$id}");
                $record['telegram_notified'] = 1;
            } catch (\Throwable $te) {
                error_log('SupportMailService Telegram notify error: ' . $te->getMessage());
            }

            try {
                WebSocketNotificationQueue::queueSupportMailAlert($record);
            } catch (\Throwable $we) {
                error_log('SupportMailService WS queue error: ' . $we->getMessage());
            }

            if (!empty($record['linked_user_id'])) {
                try {
                    require_once __DIR__ . '/CrmProfileService.php';
                    CrmProfileService::markDirty((int)$record['linked_user_id']);
                } catch (\Throwable $ce) {}
            }
        }

        return $record;
    }

    // ─────────────────────────────────────────────────
    // Sending & Replying
    // ─────────────────────────────────────────────────

    public static function sendSupportEmail(array $params, int $adminId = 0): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $cfg = self::getConfig(true);
        if (empty($cfg['smtp_configured'])) {
            throw new Exception('Support Mail SMTP is not configured. Go to Settings → Support Mail Client first.');
        }

        $replyToId = isset($params['reply_to_message_id']) ? (int)$params['reply_to_message_id'] : 0;
        $origMsg = $replyToId > 0 ? self::getMessageById($replyToId) : null;

        $toEmail = strtolower(trim((string)($params['to_email'] ?? ($origMsg['reply_to_email'] ?? ($origMsg['from_email'] ?? '')))));
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Please provide a valid recipient email address.');
        }

        $toName = mb_substr(trim((string)($params['to_name'] ?? ($origMsg['from_name'] ?? ''))), 0, 150);
        $subject = trim((string)($params['subject'] ?? ''));
        if ($subject === '' && $origMsg) {
            $origSubj = (string)$origMsg['subject'];
            $subject = stripos($origSubj, 're:') === 0 ? $origSubj : 'Re: ' . $origSubj;
        }
        if ($subject === '') {
            throw new Exception('Subject is required.');
        }
        $bodyRaw = trim((string)($params['body'] ?? ''));
        if ($bodyRaw === '') {
            throw new Exception('Message body is required.');
        }

        $pInfo = self::getPlatformInfo();
        $fromEmail = strtolower(trim((string)$cfg['support_email']));
        $fromName = trim((string)$cfg['from_name']) ?: $pInfo['name'];

        $inReplyTo = $origMsg && !empty($origMsg['message_id_header']) ? (string)$origMsg['message_id_header'] : '';
        $references = '';
        if ($origMsg) {
            $parts = array_filter([trim((string)($origMsg['references_header'] ?? '')), $inReplyTo]);
            $references = implode(' ', $parts);
        }

        $linkedUserId = isset($params['linked_user_id']) && (int)$params['linked_user_id'] > 0
            ? (int)$params['linked_user_id']
            : ($origMsg && !empty($origMsg['linked_user_id']) ? (int)$origMsg['linked_user_id'] : null);
        if (!$linkedUserId) {
            $uStmt = $conn->prepare("SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1");
            if ($uStmt) {
                $uStmt->bind_param('s', $toEmail);
                $uStmt->execute();
                if ($ur = $uStmt->get_result()->fetch_assoc()) {
                    $linkedUserId = (int)$ur['id'];
                }
                $uStmt->close();
            }
        }

        $htmlBody = self::wrapEmailHtml($bodyRaw, $pInfo['name'], $fromEmail);
        $mailer = self::buildMailer($cfg);
        $mailer->addAddress($toEmail, $toName);
        $mailer->Subject = $subject;
        $mailer->Body = $htmlBody;
        $mailer->AltBody = $bodyRaw;
        if ($inReplyTo !== '') {
            $mailer->addCustomHeader('In-Reply-To', $inReplyTo);
        }
        if ($references !== '') {
            $mailer->addCustomHeader('References', $references);
        }

        if (!$mailer->send()) {
            throw new Exception('Failed to send email: ' . $mailer->ErrorInfo);
        }

        $sentMsgId = trim((string)$mailer->getLastMessageID());
        if ($sentMsgId === '') {
            $sentMsgId = '<' . bin2hex(random_bytes(12)) . '@' . ($pInfo['domain'] ?: 'localhost') . '>';
        }

        $threadKey = $origMsg && !empty($origMsg['thread_key'])
            ? (string)$origMsg['thread_key']
            : substr(sha1($toEmail . '|' . self::normalizeSubject($subject)), 0, 40);

        $sendInApp = !empty($params['send_in_app']);
        $inAppSent = 0;
        if ($sendInApp && $linkedUserId && $linkedUserId > 0) {
            $inAppOk = NotificationService::saveInAppNotification(
                $linkedUserId,
                'admin_message',
                mb_substr($subject, 0, 60),
                mb_substr(strip_tags($bodyRaw), 0, 240),
                null,
                null
            );
            $inAppSent = $inAppOk ? 1 : 0;
        }

        $folder = 'sent';
        $direction = 'outbound';
        $snippet = mb_substr(trim((string)preg_replace('/\s+/', ' ', strip_tags($bodyRaw))), 0, 280);
        $now = gmdate('Y-m-d H:i:s');
        $adminIdVal = $adminId > 0 ? $adminId : null;
        $subjSave = mb_substr($subject, 0, 480);

        $stmt = $conn->prepare(
            "INSERT INTO support_mail_messages (
                folder, direction, remote_uid, message_id_header, in_reply_to, references_header,
                thread_key, from_email, from_name, to_email, to_name, reply_to_email,
                subject, snippet, body_text, body_html, attachments_json,
                is_read, is_starred, spam_score, spam_verdict, spam_reason, relevance_topic,
                linked_user_id, suggested_user_id, suggested_match_confidence, suggested_match_reason,
                sent_by_admin_id, in_app_sent, telegram_notified, mail_date, created_at
             ) VALUES (
                ?, ?, NULL, ?, ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, NULL,
                1, 0, 0, 'whitelisted', 'Outbound support email', 'general_support',
                ?, NULL, 0, NULL,
                ?, ?, 0, ?, ?
             )"
        );
        if (!$stmt) {
            throw new Exception('Email sent, but failed saving sent copy: ' . $conn->error);
        }
        $stmt->bind_param(
            'sssssssssssssssiiiss',
            $folder,
            $direction,
            $sentMsgId,
            $inReplyTo,
            $references,
            $threadKey,
            $fromEmail,
            $fromName,
            $toEmail,
            $toName,
            $fromEmail,
            $subjSave,
            $snippet,
            $bodyRaw,
            $htmlBody,
            $linkedUserId,
            $adminIdVal,
            $inAppSent,
            $now,
            $now
        );
        $stmt->execute();
        $newId = (int)$conn->insert_id;
        $stmt->close();

        // Mark original message read if replying
        if ($origMsg) {
            $conn->query("UPDATE support_mail_messages SET is_read = 1 WHERE id = " . (int)$origMsg['id']);
        }

        // Save recipient contact record if linked
        if ($linkedUserId && $linkedUserId > 0) {
            self::upsertContact($toEmail, $toName ?: null, $linkedUserId, 1, 0, $adminIdVal);
            try {
                require_once __DIR__ . '/CrmProfileService.php';
                CrmProfileService::markDirty((int)$linkedUserId);
            } catch (\Throwable $ce) {}
        }

        return self::getMessageById($newId) ?? ['id' => $newId, 'subject' => $subject, 'to_email' => $toEmail];
    }

    private static function wrapEmailHtml(string $bodyText, string $platformName, string $supportEmail): string
    {
        $safePlatform = htmlspecialchars($platformName, ENT_QUOTES, 'UTF-8');
        $safeSupport = htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8');
        $safeBody = nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));
        return "<div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif; color: #1f2937; font-size: 15px; line-height: 1.6; max-width: 640px;\">"
            . "<div>{$safeBody}</div>"
            . "<hr style=\"border: none; border-top: 1px solid #e5e7eb; margin: 24px 0 12px;\">"
            . "<p style=\"font-size: 12px; color: #6b7280; margin: 0;\">{$safePlatform} Support &bull; <a href=\"mailto:{$safeSupport}\" style=\"color: #2563eb; text-decoration: none;\">{$safeSupport}</a></p>"
            . "</div>";
    }

    // ─────────────────────────────────────────────────
    // Queries, Actions, Contacts & User Overview
    // ─────────────────────────────────────────────────

    private static function formatMessageRow(array $row): array
    {
        $attachments = [];
        if (!empty($row['attachments_json'])) {
            $dec = json_decode((string)$row['attachments_json'], true);
            if (is_array($dec)) {
                $attachments = $dec;
            }
        }
        $linkedName = trim(((string)($row['linked_fname'] ?? '')) . ' ' . ((string)($row['linked_lname'] ?? '')));
        $suggestedName = trim(((string)($row['suggested_fname'] ?? '')) . ' ' . ((string)($row['suggested_lname'] ?? '')));

        return [
            'id'                         => (int)$row['id'],
            'folder'                     => (string)$row['folder'],
            'direction'                  => (string)$row['direction'],
            'remote_uid'                 => $row['remote_uid'],
            'message_id_header'          => $row['message_id_header'],
            'in_reply_to'                => $row['in_reply_to'],
            'references_header'          => $row['references_header'],
            'thread_key'                 => (string)$row['thread_key'],
            'from_email'                 => (string)$row['from_email'],
            'from_name'                  => (string)($row['from_name'] ?? ''),
            'to_email'                   => (string)$row['to_email'],
            'to_name'                    => (string)($row['to_name'] ?? ''),
            'reply_to_email'             => (string)($row['reply_to_email'] ?? $row['from_email']),
            'subject'                    => (string)($row['subject'] ?? '(No Subject)'),
            'snippet'                    => (string)($row['snippet'] ?? ''),
            'body_text'                  => (string)($row['body_text'] ?? ''),
            'body_html'                  => (string)($row['body_html'] ?? ''),
            'attachments'                => $attachments,
            'is_read'                    => (int)$row['is_read'],
            'is_starred'                 => (int)$row['is_starred'],
            'spam_score'                 => (int)$row['spam_score'],
            'spam_verdict'               => (string)$row['spam_verdict'],
            'spam_reason'                => (string)($row['spam_reason'] ?? ''),
            'relevance_topic'            => (string)($row['relevance_topic'] ?? ''),
            'linked_user_id'             => $row['linked_user_id'] ? (int)$row['linked_user_id'] : null,
            'linked_user_name'           => $linkedName,
            'linked_user_email'          => (string)($row['linked_email'] ?? ''),
            'suggested_user_id'          => $row['suggested_user_id'] ? (int)$row['suggested_user_id'] : null,
            'suggested_user_name'        => $suggestedName,
            'suggested_user_email'       => (string)($row['suggested_email'] ?? ''),
            'suggested_match_confidence' => (int)($row['suggested_match_confidence'] ?? 0),
            'suggested_match_reason'     => (string)($row['suggested_match_reason'] ?? ''),
            'sent_by_admin_id'           => $row['sent_by_admin_id'] ? (int)$row['sent_by_admin_id'] : null,
            'in_app_sent'                => (int)($row['in_app_sent'] ?? 0),
            'telegram_notified'          => (int)($row['telegram_notified'] ?? 0),
            'mail_date'                  => (string)$row['mail_date'],
            'mail_date_iso'              => gmdate('c', strtotime((string)$row['mail_date'] . ' UTC') ?: time()),
            'created_at'                 => (string)$row['created_at'],
        ];
    }

    public static function getMessageById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $sql = "SELECT m.*,
                    lu.fname AS linked_fname, lu.lname AS linked_lname, lu.email AS linked_email,
                    su.fname AS suggested_fname, su.lname AS suggested_lname, su.email AS suggested_email
                FROM support_mail_messages m
                LEFT JOIN users lu ON lu.id = m.linked_user_id
                LEFT JOIN users su ON su.id = m.suggested_user_id
                WHERE m.id = ? LIMIT 1";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? self::formatMessageRow($row) : null;
    }

    public static function getSummary(): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $cfg = self::getConfig(false);

        $counts = [
            'inbox_unread'         => 0,
            'inbox_total'          => 0,
            'notifications_unread' => 0,
            'notifications_total'  => 0,
            'sent_total'           => 0,
            'spam_total'           => 0,
            'trash_total'          => 0,
            'starred_total'        => 0,
        ];

        $res = $conn->query("SELECT folder, COUNT(*) AS cnt, SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread_cnt FROM support_mail_messages GROUP BY folder");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $f = (string)$r['folder'];
                if ($f === 'inbox') {
                    $counts['inbox_total'] = (int)$r['cnt'];
                    $counts['inbox_unread'] = (int)$r['unread_cnt'];
                } elseif ($f === 'notifications') {
                    $counts['notifications_total'] = (int)$r['cnt'];
                    $counts['notifications_unread'] = (int)$r['unread_cnt'];
                } elseif ($f === 'sent') {
                    $counts['sent_total'] = (int)$r['cnt'];
                } elseif ($f === 'spam') {
                    $counts['spam_total'] = (int)$r['cnt'];
                } elseif ($f === 'trash') {
                    $counts['trash_total'] = (int)$r['cnt'];
                }
            }
        }
        $starRes = $conn->query("SELECT COUNT(*) AS cnt FROM support_mail_messages WHERE is_starred = 1 AND folder != 'trash'");
        if ($starRes && ($sr = $starRes->fetch_assoc())) {
            $counts['starred_total'] = (int)$sr['cnt'];
        }

        $latestUnread = [];
        $luRes = $conn->query(
            "SELECT m.*, lu.fname AS linked_fname, lu.lname AS linked_lname, lu.email AS linked_email,
                    su.fname AS suggested_fname, su.lname AS suggested_lname, su.email AS suggested_email
             FROM support_mail_messages m
             LEFT JOIN users lu ON lu.id = m.linked_user_id
             LEFT JOIN users su ON su.id = m.suggested_user_id
             WHERE m.folder = 'inbox' AND m.is_read = 0
             ORDER BY m.mail_date DESC, m.id DESC
             LIMIT 5"
        );
        if ($luRes) {
            while ($r = $luRes->fetch_assoc()) {
                $latestUnread[] = self::formatMessageRow($r);
            }
        }

        return array_merge($counts, [
            'latest_unread'       => $latestUnread,
            'is_configured'       => !empty($cfg['is_configured']),
            'incoming_configured' => !empty($cfg['incoming_configured']),
            'smtp_configured'     => !empty($cfg['smtp_configured']),
            'support_email'       => $cfg['support_email'],
            'last_sync_at'        => $cfg['last_sync_at'],
            'last_sync_error'     => $cfg['last_sync_error'],
        ]);
    }

    public static function listMessages(array $filters = []): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        $folder = strtolower(trim((string)($filters['folder'] ?? 'inbox')));
        $search = trim((string)($filters['search'] ?? ''));
        $userId = isset($filters['user_id']) ? (int)$filters['user_id'] : 0;
        $unreadOnly = !empty($filters['unread_only']);
        $limit = max(1, min(100, (int)($filters['limit'] ?? 40)));
        $offset = max(0, (int)($filters['offset'] ?? 0));

        $where = [];
        $types = '';
        $vals = [];

        if ($folder === 'starred') {
            $where[] = "m.is_starred = 1 AND m.folder != 'trash'";
        } elseif ($folder === 'all') {
            $where[] = "m.folder != 'trash'";
        } elseif (in_array($folder, ['inbox', 'notifications', 'sent', 'spam', 'trash'], true)) {
            $where[] = "m.folder = ?";
            $types .= 's';
            $vals[] = $folder;
        } else {
            $where[] = "m.folder = 'inbox'";
        }

        if ($unreadOnly) {
            $where[] = "m.is_read = 0";
        }
        if ($userId > 0) {
            $where[] = "(m.linked_user_id = ? OR m.suggested_user_id = ?)";
            $types .= 'ii';
            $vals[] = $userId;
            $vals[] = $userId;
        }
        if ($search !== '') {
            $where[] = "(m.subject LIKE ? OR m.from_email LIKE ? OR m.from_name LIKE ? OR m.to_email LIKE ? OR m.snippet LIKE ?)";
            $like = '%' . $search . '%';
            $types .= 'sssss';
            array_push($vals, $like, $like, $like, $like, $like);
        }

        $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
        $sql = "SELECT m.*,
                    lu.fname AS linked_fname, lu.lname AS linked_lname, lu.email AS linked_email,
                    su.fname AS suggested_fname, su.lname AS suggested_lname, su.email AS suggested_email
                FROM support_mail_messages m
                LEFT JOIN users lu ON lu.id = m.linked_user_id
                LEFT JOIN users su ON su.id = m.suggested_user_id
                {$whereSql}
                ORDER BY m.mail_date DESC, m.id DESC
                LIMIT ? OFFSET ?";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $types .= 'ii';
        $vals[] = $limit;
        $vals[] = $offset;
        $stmt->bind_param($types, ...$vals);
        $stmt->execute();
        $res = $stmt->get_result();

        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $rows[] = self::formatMessageRow($r);
        }
        $stmt->close();
        return $rows;
    }

    public static function getThread(int $messageId): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $msg = self::getMessageById($messageId);
        if (!$msg) {
            throw new Exception('Message not found.');
        }

        // Mark inbound message in this thread read
        $tKey = $msg['thread_key'];
        $mr = $conn->prepare("UPDATE support_mail_messages SET is_read = 1 WHERE thread_key = ? AND folder IN ('inbox', 'notifications') AND is_read = 0");
        if ($mr) {
            $mr->bind_param('s', $tKey);
            $mr->execute();
            $mr->close();
        }
        $msg['is_read'] = 1;

        $stmt = $conn->prepare(
            "SELECT m.*,
                lu.fname AS linked_fname, lu.lname AS linked_lname, lu.email AS linked_email,
                su.fname AS suggested_fname, su.lname AS suggested_lname, su.email AS suggested_email
             FROM support_mail_messages m
             LEFT JOIN users lu ON lu.id = m.linked_user_id
             LEFT JOIN users su ON su.id = m.suggested_user_id
             WHERE m.thread_key = ? AND m.folder != 'trash'
             ORDER BY m.mail_date ASC, m.id ASC"
        );
        $thread = [];
        if ($stmt) {
            $stmt->bind_param('s', $tKey);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $thread[] = self::formatMessageRow($r);
            }
            $stmt->close();
        }
        if (empty($thread)) {
            $thread = [$msg];
        }

        $counterpartyEmail = $msg['direction'] === 'inbound' ? $msg['from_email'] : $msg['to_email'];
        $contact = null;
        $cStmt = $conn->prepare("SELECT * FROM support_mail_contacts WHERE email = ? LIMIT 1");
        if ($cStmt) {
            $cStmt->bind_param('s', $counterpartyEmail);
            $cStmt->execute();
            $contact = $cStmt->get_result()->fetch_assoc() ?: null;
            $cStmt->close();
        }

        return [
            'message' => $msg,
            'thread'  => $thread,
            'contact' => $contact,
        ];
    }

    public static function updateMessageAction(int $messageId, string $action, int $adminId = 0): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);

        if ($action === 'empty_spam') {
            $conn->query("DELETE FROM support_mail_messages WHERE folder = 'spam'");
            return ['ok' => true, 'action' => $action];
        }
        if ($action === 'empty_trash') {
            $conn->query("DELETE FROM support_mail_messages WHERE folder = 'trash'");
            return ['ok' => true, 'action' => $action];
        }
        if ($action === 'mark_all_notifications_read') {
            $conn->query("UPDATE support_mail_messages SET is_read = 1 WHERE folder = 'notifications' AND is_read = 0");
            return ['ok' => true, 'action' => $action];
        }
        if ($action === 'empty_notifications') {
            $conn->query("DELETE FROM support_mail_messages WHERE folder = 'notifications'");
            return ['ok' => true, 'action' => $action];
        }

        $msg = self::getMessageById($messageId);
        if (!$msg) {
            throw new Exception('Message not found.');
        }

        switch ($action) {
            case 'mark_read':
                $conn->query("UPDATE support_mail_messages SET is_read = 1 WHERE id = {$messageId}");
                break;
            case 'mark_unread':
                $conn->query("UPDATE support_mail_messages SET is_read = 0 WHERE id = {$messageId}");
                break;
            case 'star':
                $conn->query("UPDATE support_mail_messages SET is_starred = 1 WHERE id = {$messageId}");
                break;
            case 'unstar':
                $conn->query("UPDATE support_mail_messages SET is_starred = 0 WHERE id = {$messageId}");
                break;
            case 'mark_spam':
                $conn->query("UPDATE support_mail_messages SET folder = 'spam', spam_verdict = 'spam', spam_score = 100, spam_reason = 'Manually marked as spam', is_read = 1 WHERE id = {$messageId}");
                if ($msg['direction'] === 'inbound' && $msg['from_email'] !== '') {
                    self::upsertContact($msg['from_email'], $msg['from_name'] ?: null, $msg['linked_user_id'], 0, 1, $adminId ?: null);
                }
                break;
            case 'not_spam':
                $conn->query("UPDATE support_mail_messages SET folder = 'inbox', spam_verdict = 'whitelisted', spam_score = 0, spam_reason = 'Whitelisted by admin', is_read = 0 WHERE id = {$messageId}");
                if ($msg['direction'] === 'inbound' && $msg['from_email'] !== '') {
                    self::upsertContact($msg['from_email'], $msg['from_name'] ?: null, $msg['linked_user_id'], 1, 0, $adminId ?: null);
                    $em = $msg['from_email'];
                    $st = $conn->prepare("UPDATE support_mail_messages SET folder = 'inbox', spam_verdict = 'whitelisted', spam_score = 0 WHERE from_email = ? AND folder = 'spam'");
                    if ($st) {
                        $st->bind_param('s', $em);
                        $st->execute();
                        $st->close();
                    }
                }
                break;
            case 'move_to_inbox':
                $conn->query("UPDATE support_mail_messages SET folder = 'inbox' WHERE id = {$messageId}");
                break;
            case 'move_to_notifications':
                $conn->query("UPDATE support_mail_messages SET folder = 'notifications' WHERE id = {$messageId}");
                break;
            case 'trash':
                $conn->query("UPDATE support_mail_messages SET folder = 'trash' WHERE id = {$messageId}");
                break;
            case 'restore':
                $targetFolder = ($msg['relevance_topic'] === 'admin_notification')
                    ? 'notifications'
                    : ($msg['direction'] === 'outbound' ? 'sent' : 'inbox');
                $conn->query("UPDATE support_mail_messages SET folder = '{$targetFolder}' WHERE id = {$messageId}");
                break;
            case 'delete_permanent':
                $conn->query("DELETE FROM support_mail_messages WHERE id = {$messageId}");
                return ['ok' => true, 'deleted' => true, 'id' => $messageId];
            default:
                throw new Exception('Unsupported mail action.');
        }

        return ['ok' => true, 'action' => $action, 'message' => self::getMessageById($messageId)];
    }

    public static function upsertContact(string $email, ?string $displayName, ?int $userId, int $isWhitelisted = 0, int $isBlocked = 0, ?int $adminId = null): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $email = strtolower(trim($email));
        $now = gmdate('Y-m-d H:i:s');
        $disp = $displayName ? mb_substr(trim($displayName), 0, 150) : null;

        $stmt = $conn->prepare(
            "INSERT INTO support_mail_contacts (email, display_name, user_id, is_whitelisted, is_blocked, linked_by_admin_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                display_name = COALESCE(VALUES(display_name), display_name),
                user_id = COALESCE(VALUES(user_id), user_id),
                is_whitelisted = VALUES(is_whitelisted),
                is_blocked = VALUES(is_blocked),
                linked_by_admin_id = COALESCE(VALUES(linked_by_admin_id), linked_by_admin_id),
                updated_at = VALUES(updated_at)"
        );
        if ($stmt) {
            $stmt->bind_param('ssiiiiss', $email, $disp, $userId, $isWhitelisted, $isBlocked, $adminId, $now, $now);
            $stmt->execute();
            $stmt->close();
        }
        $q = $conn->prepare("SELECT * FROM support_mail_contacts WHERE email = ? LIMIT 1");
        $q->bind_param('s', $email);
        $q->execute();
        $row = $q->get_result()->fetch_assoc() ?: [];
        $q->close();
        return $row;
    }

    public static function linkContactToUser(string $email, int $userId, int $adminId = 0, ?string $displayName = null): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception('Valid email address required.');
        }
        if ($userId <= 0) {
            throw new Exception('Valid user ID required.');
        }

        $uStmt = $conn->prepare("SELECT id, fname, lname, email FROM users WHERE id = ? LIMIT 1");
        $uStmt->bind_param('i', $userId);
        $uStmt->execute();
        $user = $uStmt->get_result()->fetch_assoc();
        $uStmt->close();
        if (!$user) {
            throw new Exception('User not found.');
        }

        $name = $displayName ?: (trim(((string)($user['fname'] ?? '')) . ' ' . ((string)($user['lname'] ?? ''))) ?: $user['email']);
        $contact = self::upsertContact($email, $name, $userId, 1, 0, $adminId ?: null);

        // Retroactively link all messages from/to this email address & rescue spam from them
        $up = $conn->prepare(
            "UPDATE support_mail_messages
             SET linked_user_id = ?, suggested_user_id = NULL, suggested_match_confidence = 0, suggested_match_reason = NULL,
                 folder = CASE WHEN folder = 'spam' THEN 'inbox' ELSE folder END,
                 spam_verdict = CASE WHEN spam_verdict = 'spam' THEN 'whitelisted' ELSE spam_verdict END
             WHERE LOWER(from_email) = ? OR LOWER(to_email) = ?"
        );
        if ($up) {
            $up->bind_param('iss', $userId, $email, $email);
            $up->execute();
            $up->close();
        }

        return ['ok' => true, 'contact' => $contact, 'user' => $user];
    }

    public static function dismissUserSuggestion(int $messageId): bool
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $stmt = $conn->prepare("UPDATE support_mail_messages SET suggested_user_id = NULL, suggested_match_confidence = 0, suggested_match_reason = NULL WHERE id = ?");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $messageId);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    public static function listContacts(string $search = ''): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $where = '';
        $types = '';
        $vals = [];
        if ($search !== '') {
            $where = "WHERE c.email LIKE ? OR c.display_name LIKE ? OR u.email LIKE ? OR u.fname LIKE ? OR u.lname LIKE ?";
            $like = '%' . $search . '%';
            $types = 'sssss';
            $vals = [$like, $like, $like, $like, $like];
        }
        $sql = "SELECT c.*, u.email AS user_email, u.fname AS user_fname, u.lname AS user_lname,
                    (SELECT COUNT(*) FROM support_mail_messages m WHERE LOWER(m.from_email) = LOWER(c.email) OR LOWER(m.to_email) = LOWER(c.email)) AS message_count
                FROM support_mail_contacts c
                LEFT JOIN users u ON u.id = c.user_id
                {$where}
                ORDER BY c.updated_at DESC
                LIMIT 200";
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            return [];
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$vals);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($r = $res->fetch_assoc()) {
            $rows[] = [
                'id'             => (int)$r['id'],
                'email'          => (string)$r['email'],
                'display_name'   => (string)($r['display_name'] ?? ''),
                'user_id'        => $r['user_id'] ? (int)$r['user_id'] : null,
                'user_email'     => (string)($r['user_email'] ?? ''),
                'user_name'      => trim(((string)($r['user_fname'] ?? '')) . ' ' . ((string)($r['user_lname'] ?? ''))),
                'is_whitelisted' => (int)$r['is_whitelisted'],
                'is_blocked'     => (int)$r['is_blocked'],
                'message_count'  => (int)$r['message_count'],
                'updated_at'     => (string)$r['updated_at'],
            ];
        }
        $stmt->close();
        return $rows;
    }

    public static function unlinkContact(int $contactId): bool
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        $stmt = $conn->prepare("UPDATE support_mail_contacts SET user_id = NULL, updated_at = NOW() WHERE id = ?");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $contactId);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }

    public static function getAiReplySuggestions(int $messageId): array
    {
        $data = self::getThread($messageId);
        $msg = $data['message'];
        $pInfo = self::getPlatformInfo();
        $cfg = self::getConfig(false);

        $userCtx = null;
        if (!empty($msg['linked_user_id'])) {
            try {
                $userCtx = ChatService::getFullUserContextForAndy((int)$msg['linked_user_id']);
            } catch (\Throwable $e) {
                $userCtx = null;
            }
        }

        return DeepSeekService::generateSupportMailReply($data['thread'], $userCtx, $pInfo['name'], $cfg['support_email']);
    }

    public static function aiRewriteDraft(array $input): array
    {
        $body = trim((string)($input['body'] ?? ''));
        if ($body === '') {
            throw new Exception('Write a draft or a few key points first before using AI Improve.');
        }
        $body = mb_substr($body, 0, 6000);
        $subject = mb_substr(trim((string)($input['subject'] ?? '')), 0, 300);
        $mode = strtolower(trim((string)($input['mode'] ?? 'compose'))) === 'reply' ? 'reply' : 'compose';
        $tone = strtolower(trim((string)($input['tone'] ?? 'professional')));
        $toEmail = strtolower(trim((string)($input['to_email'] ?? '')));
        $toName = trim((string)($input['to_name'] ?? ''));
        $replyToId = isset($input['reply_to_message_id']) ? (int)$input['reply_to_message_id'] : 0;
        $linkedUid = isset($input['linked_user_id']) ? (int)$input['linked_user_id'] : 0;

        $pInfo = self::getPlatformInfo();
        $cfg = self::getConfig(false);
        $threadContext = [];

        if ($replyToId > 0) {
            try {
                $tData = self::getThread($replyToId);
                $threadContext = is_array($tData['thread'] ?? null) ? $tData['thread'] : [];
                $orig = $tData['message'] ?? null;
                if (is_array($orig)) {
                    if ($linkedUid <= 0 && !empty($orig['linked_user_id'])) {
                        $linkedUid = (int)$orig['linked_user_id'];
                    }
                    if ($toEmail === '') {
                        $toEmail = (string)($orig['direction'] === 'inbound' ? ($orig['reply_to_email'] ?: $orig['from_email']) : $orig['to_email']);
                    }
                    if ($toName === '') {
                        $toName = (string)($orig['direction'] === 'inbound' ? $orig['from_name'] : $orig['to_name']);
                    }
                }
            } catch (\Throwable $e) {
                $threadContext = [];
            }
        }

        if ($linkedUid <= 0 && $toEmail !== '') {
            try {
                $conn = Database::ensureConnection();
                $uStmt = $conn->prepare("SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1");
                if ($uStmt) {
                    $uStmt->bind_param('s', $toEmail);
                    $uStmt->execute();
                    if ($uRow = $uStmt->get_result()->fetch_assoc()) {
                        $linkedUid = (int)$uRow['id'];
                    }
                    $uStmt->close();
                }
            } catch (\Throwable $e) {
                // Non-fatal
            }
        }

        $userCtx = null;
        if ($linkedUid > 0) {
            try {
                $userCtx = ChatService::getFullUserContextForAndy($linkedUid);
            } catch (\Throwable $e) {
                $userCtx = null;
            }
        }

        $res = DeepSeekService::rewriteSupportMail([
            'body'            => $body,
            'subject'         => $subject,
            'mode'            => $mode,
            'tone'            => $tone,
            'recipient_name'  => $toName,
            'recipient_email' => $toEmail,
            'thread_context'  => $threadContext,
            'user_context'    => $userCtx,
            'platform_name'   => $pInfo['name'],
            'support_email'   => $cfg['support_email'],
        ]);

        if (empty($res['success'])) {
            throw new Exception($res['error'] ?? 'Failed to rewrite message with AI.');
        }

        return [
            'subject' => (string)$res['subject'],
            'body'    => (string)$res['body'],
            'tone'    => (string)$res['tone'],
        ];
    }

    // ─────────────────────────────────────────────────
    // UserDetails.js Live Overview Badges
    // ─────────────────────────────────────────────────

    public static function getUserDetailsOverview(int $userId): array
    {
        $conn = Database::ensureConnection();
        self::ensureTables($conn);
        if ($userId <= 0) {
            throw new Exception('Valid user ID required.');
        }

        // Mail stats
        $unreadMails = 0;
        $totalMails = 0;
        $pendingMatches = 0;
        $mRes = $conn->query(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN folder = 'inbox' AND is_read = 0 AND linked_user_id = {$userId} THEN 1 ELSE 0 END) AS unread,
                SUM(CASE WHEN linked_user_id IS NULL AND suggested_user_id = {$userId} AND folder != 'trash' THEN 1 ELSE 0 END) AS matches
             FROM support_mail_messages
             WHERE (linked_user_id = {$userId} OR suggested_user_id = {$userId}) AND folder != 'trash'"
        );
        if ($mRes && ($mr = $mRes->fetch_assoc())) {
            $totalMails = (int)$mr['total'];
            $unreadMails = (int)$mr['unread'];
            $pendingMatches = (int)$mr['matches'];
        }

        // Andy / Live chat stats
        $chatSessions = 0;
        $activeSessionId = null;
        $activeHandler = 'bot';
        $unreadChatMsgs = 0;
        $openEsc = 0;
        $csRes = $conn->query("SELECT id, handler_type FROM chat_sessions WHERE user_id = {$userId} AND admin_ended = 0 ORDER BY COALESCE(last_message_at, created_at) DESC LIMIT 1");
        if ($csRes && ($csr = $csRes->fetch_assoc())) {
            $activeSessionId = (int)$csr['id'];
            $activeHandler = (string)$csr['handler_type'];
        }
        $ctRes = $conn->query("SELECT COUNT(*) AS c FROM chat_sessions WHERE user_id = {$userId}");
        if ($ctRes && ($ctr = $ctRes->fetch_assoc())) {
            $chatSessions = (int)$ctr['c'];
        }
        $cuRes = $conn->query("SELECT COUNT(*) AS c FROM chat_messages WHERE user_id = {$userId} AND sender = 'user' AND is_read = 0 AND is_ended = 0");
        if ($cuRes && ($cur = $cuRes->fetch_assoc())) {
            $unreadChatMsgs = (int)$cur['c'];
        }
        $ceRes = $conn->query("SELECT COUNT(*) AS c FROM chat_escalations WHERE user_id = {$userId} AND status IN ('open','claimed')");
        if ($ceRes && ($cer = $ceRes->fetch_assoc())) {
            $openEsc = (int)$cer['c'];
        }

        // Pending deposits
        $depCount = 0;
        $depAmt = 0.0;
        try {
            $depRes = $conn->query("SELECT COUNT(*) AS c, COALESCE(SUM(amount),0) AS s FROM payments WHERE user_id = {$userId} AND status = 'pending' AND type = 'credit'");
            if ($depRes && ($dr = $depRes->fetch_assoc())) {
                $depCount = (int)$dr['c'];
                $depAmt = (float)$dr['s'];
            }
        } catch (\Throwable $e) {}

        // Pending withdrawals
        $wdCount = 0;
        $wdAmt = 0.0;
        try {
            $wdRes = $conn->query("SELECT COUNT(*) AS c, COALESCE(SUM(amount),0) AS s FROM pending_withdrawals WHERE user_id = {$userId}");
            if ($wdRes && ($wr = $wdRes->fetch_assoc())) {
                $wdCount = (int)$wr['c'];
                $wdAmt = (float)$wr['s'];
            }
        } catch (\Throwable $e) {}

        // Pending KYC & tax request
        $poiPending = 0;
        $poaPending = 0;
        $taxRequested = 0;
        try {
            $uRes = $conn->query("SELECT poi_status, poi_submitted_at, poa_status, poa_submitted_at, tax_info_required, tax_info_filled FROM users WHERE id = {$userId} LIMIT 1");
            if ($uRes && ($ur = $uRes->fetch_assoc())) {
                $poiPending = (!empty($ur['poi_submitted_at']) && $ur['poi_status'] === 'unverified') ? 1 : 0;
                $poaPending = (!empty($ur['poa_submitted_at']) && $ur['poa_status'] === 'unverified') ? 1 : 0;
                $taxRequested = (!empty($ur['tax_info_required']) && empty($ur['tax_info_filled'])) ? 1 : 0;
            }
        } catch (\Throwable $e) {}

        // Open trades / running automation
        $cfdsOpen = 0;
        $optionsOpen = 0;
        $runningAuto = 0;
        try {
            $cfRes = $conn->query("SELECT COUNT(*) AS c FROM cfds_positions WHERE user_id = {$userId} AND status = 'open'");
            if ($cfRes && ($cfr = $cfRes->fetch_assoc())) {
                $cfdsOpen = (int)$cfr['c'];
            }
        } catch (\Throwable $e) {}
        try {
            $opRes = $conn->query("SELECT COUNT(*) AS c FROM options_contracts WHERE user_id = {$userId} AND status = 'open'");
            if ($opRes && ($opr = $opRes->fetch_assoc())) {
                $optionsOpen = (int)$opr['c'];
            }
        } catch (\Throwable $e) {}
        try {
            $auRes = $conn->query("SELECT COUNT(*) AS c FROM options_automation_sessions WHERE user_id = {$userId} AND status = 'running'");
            if ($auRes && ($aur = $auRes->fetch_assoc())) {
                $runningAuto = (int)$aur['c'];
            }
        } catch (\Throwable $e) {}

        $cfg = self::getConfig(false);

        return [
            'user_id'                 => $userId,
            'support_email'           => $cfg['support_email'],
            'smtp_configured'         => !empty($cfg['smtp_configured']),
            'unread_mails'            => $unreadMails,
            'total_mails'             => $totalMails,
            'pending_contact_matches' => $pendingMatches,
            'andy_chats'              => [
                'total_sessions'    => $chatSessions,
                'active_session_id' => $activeSessionId,
                'active_handler'    => $activeHandler,
                'unread_messages'   => $unreadChatMsgs,
                'open_escalations'  => $openEsc,
            ],
            'pending_deposits'        => [
                'count'        => $depCount,
                'total_amount' => round($depAmt, 2),
            ],
            'pending_withdrawals'     => [
                'count'        => $wdCount,
                'total_amount' => round($wdAmt, 2),
            ],
            'pending_kyc'             => [
                'count'         => $poiPending + $poaPending + $taxRequested,
                'poi_pending'   => $poiPending,
                'poa_pending'   => $poaPending,
                'tax_requested' => $taxRequested,
            ],
            'open_trades'             => [
                'cfds_open'           => $cfdsOpen,
                'options_open'        => $optionsOpen,
                'running_automations' => $runningAuto,
            ],
        ];
    }
}

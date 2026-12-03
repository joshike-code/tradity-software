<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/jwt_utils.php';
require_once __DIR__ . '/../services/OtpService.php';
require_once __DIR__ . '/../services/MailService.php';
require_once __DIR__ . '/../services/ActivityService.php';
require_once __DIR__ . '/../services/NotificationService.php';

class PasskeyService
{
    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }

    private static function resolveRpId(?string $requestedRpId = null): string
    {
        if (!empty($requestedRpId) && preg_match('/^[a-zA-Z0-9.-]+$/', $requestedRpId)) {
            return strtolower($requestedRpId);
        }
        if (!empty($_SERVER['HTTP_ORIGIN'])) {
            $host = parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST);
            if (!empty($host)) {
                return strtolower($host);
            }
        }
        if (!empty($_SERVER['HTTP_HOST'])) {
            $host = explode(':', $_SERVER['HTTP_HOST'])[0];
            if (!empty($host)) {
                return strtolower($host);
            }
        }
        return 'localhost';
    }

    public static function ensureTables($conn): void
    {
        $conn->query("
            CREATE TABLE IF NOT EXISTS user_passkeys (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                credential_id VARCHAR(512) NOT NULL UNIQUE,
                public_key TEXT NOT NULL,
                alg INT NOT NULL DEFAULT -7,
                sign_count INT UNSIGNED NOT NULL DEFAULT 0,
                transports VARCHAR(255) NULL DEFAULT NULL,
                device_name VARCHAR(255) NULL DEFAULT 'Passkey',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                last_used_at TIMESTAMP NULL DEFAULT NULL,
                INDEX idx_user_passkeys_user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $conn->query("
            CREATE TABLE IF NOT EXISTS passkey_challenges (
                id INT AUTO_INCREMENT PRIMARY KEY,
                challenge VARCHAR(255) NOT NULL UNIQUE,
                user_id INT NULL DEFAULT NULL,
                email VARCHAR(255) NULL DEFAULT NULL,
                type ENUM('register', 'login') NOT NULL,
                expires_at DATETIME NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    private static function cleanupExpiredChallenges($conn): void
    {
        $conn->query("DELETE FROM passkey_challenges WHERE expires_at < NOW()");
    }

    private static function storeChallenge($conn, string $challenge, string $type, ?int $userId = null, ?string $email = null): void
    {
        self::cleanupExpiredChallenges($conn);
        $expiresAt = date('Y-m-d H:i:s', time() + 300); // 5 minutes
        $stmt = $conn->prepare("INSERT INTO passkey_challenges (challenge, user_id, email, type, expires_at) VALUES (?, ?, ?, ?, ?)");
        if (!$stmt) {
            Response::error('Failed to initialize passkey challenge', 500);
        }
        $stmt->bind_param("sisss", $challenge, $userId, $email, $type, $expiresAt);
        $stmt->execute();
        $stmt->close();
    }

    private static function consumeChallenge($conn, string $challenge, string $type, ?int $userId = null): bool
    {
        self::cleanupExpiredChallenges($conn);

        if ($userId !== null) {
            $stmt = $conn->prepare("SELECT id FROM passkey_challenges WHERE challenge = ? AND type = ? AND user_id = ? AND expires_at > NOW() LIMIT 1");
            $stmt->bind_param("ssi", $challenge, $type, $userId);
        } else {
            $stmt = $conn->prepare("SELECT id FROM passkey_challenges WHERE challenge = ? AND type = ? AND expires_at > NOW() LIMIT 1");
            $stmt->bind_param("ss", $challenge, $type);
        }

        if (!$stmt) {
            return false;
        }

        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows !== 1) {
            $stmt->close();
            return false;
        }

        $row = $result->fetch_assoc();
        $stmt->close();

        // One-time use: delete challenge immediately
        $del = $conn->prepare("DELETE FROM passkey_challenges WHERE id = ?");
        if ($del) {
            $del->bind_param("i", $row['id']);
            $del->execute();
            $del->close();
        }

        return true;
    }

    private static function verifySetupToken(string $token, int $userId): bool
    {
        $decoded = verify_jwt($token, 'base');
        if (!$decoded) {
            return false;
        }
        if (($decoded->purpose ?? '') !== 'passkey_register') {
            return false;
        }
        if ((int)($decoded->user_id ?? 0) !== (int)$userId) {
            return false;
        }
        return true;
    }

    // 1. Send OTP to logged-in user's email before enabling passkey
    public static function sendRegistrationOtp(int $userId): void
    {
        try {
            $conn = Database::getConnection();
            self::ensureTables($conn);

            $stmt = $conn->prepare("SELECT id, email, status FROM users WHERE id = ? LIMIT 1");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res->num_rows === 0) {
                $stmt->close();
                Response::error('User not found', 404);
            }
            $user = $res->fetch_assoc();
            $stmt->close();

            if ($user['status'] === 'suspended') {
                Response::error('Account suspended', 403);
            }
            if ($user['status'] === 'closed') {
                Response::error('Account closed', 403);
            }

            $email = $user['email'];
            $otp = OtpService::generateOtp($email);

            if (!MailService::sendOtpEmail($email, $otp, 'passkey')) {
                error_log("PasskeyService::sendRegistrationOtp - Failed to send OTP to {$email}");
                Response::error('Failed to send verification code. Please try again.', 500);
            }

            Response::success([
                'message' => 'Verification code sent to your email',
                'email' => $email,
            ]);
        } catch (Exception $e) {
            error_log("PasskeyService::sendRegistrationOtp - " . $e->getMessage());
            Response::error('Failed to send verification code', 500);
        }
    }

    // 2. Verify OTP and issue short-lived passkey_setup_token
    public static function verifyRegistrationOtp(int $userId, string $otp): void
    {
        try {
            $conn = Database::getConnection();
            self::ensureTables($conn);

            $stmt = $conn->prepare("SELECT id, email, status FROM users WHERE id = ? LIMIT 1");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res->num_rows === 0) {
                $stmt->close();
                Response::error('User not found', 404);
            }
            $user = $res->fetch_assoc();
            $stmt->close();

            $email = $user['email'];
            if (!OtpService::validateOtp($email, $otp)) {
                Response::error('Invalid or expired verification code', 401);
            }

            // Clear used OTP
            $delStmt = $conn->prepare("DELETE FROM user_otp WHERE email = ?");
            if ($delStmt) {
                $delStmt->bind_param("s", $email);
                $delStmt->execute();
                $delStmt->close();
            }

            $setupToken = generate_jwt([
                'user_id' => $userId,
                'purpose' => 'passkey_register',
                'exp' => time() + 600, // 10 minutes
            ], 'base');

            Response::success([
                'message' => 'Verification successful',
                'passkey_setup_token' => $setupToken,
            ]);
        } catch (Exception $e) {
            error_log("PasskeyService::verifyRegistrationOtp - " . $e->getMessage());
            Response::error('Failed to verify code', 500);
        }
    }

    // 3. Get WebAuthn registration options (requires valid passkey_setup_token)
    public static function getRegistrationOptions(int $userId, string $setupToken, ?string $requestedRpId = null): void
    {
        try {
            if (!self::verifySetupToken($setupToken, $userId)) {
                Response::error('Verification expired. Please request a new code.', 401);
            }

            $conn = Database::getConnection();
            self::ensureTables($conn);

            $stmt = $conn->prepare("SELECT id, email, fname, lname FROM users WHERE id = ? LIMIT 1");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res->num_rows === 0) {
                $stmt->close();
                Response::error('User not found', 404);
            }
            $user = $res->fetch_assoc();
            $stmt->close();

            // Fetch existing credentials to exclude duplicates on same authenticator
            $excludeCredentials = [];
            $credStmt = $conn->prepare("SELECT credential_id, transports FROM user_passkeys WHERE user_id = ?");
            if ($credStmt) {
                $credStmt->bind_param("i", $userId);
                $credStmt->execute();
                $credRes = $credStmt->get_result();
                while ($row = $credRes->fetch_assoc()) {
                    $cred = [
                        'type' => 'public-key',
                        'id' => $row['credential_id'],
                    ];
                    if (!empty($row['transports'])) {
                        $decodedTransports = json_decode($row['transports'], true);
                        if (is_array($decodedTransports) && !empty($decodedTransports)) {
                            $cred['transports'] = $decodedTransports;
                        }
                    }
                    $excludeCredentials[] = $cred;
                }
                $credStmt->close();
            }

            $challenge = self::base64UrlEncode(random_bytes(32));
            self::storeChallenge($conn, $challenge, 'register', $userId, $user['email']);

            $keys = require __DIR__ . '/../config/keys.php';
            $platformName = $keys['platform']['name'] ?? 'Traditi';
            $rpId = self::resolveRpId($requestedRpId);
            $displayName = trim(($user['fname'] ?? '') . ' ' . ($user['lname'] ?? ''));
            if (empty($displayName)) {
                $displayName = $user['email'];
            }

            Response::success([
                'options' => [
                    'challenge' => $challenge,
                    'rp' => [
                        'name' => $platformName,
                        'id' => $rpId,
                    ],
                    'user' => [
                        'id' => self::base64UrlEncode((string)$user['id']),
                        'name' => $user['email'],
                        'displayName' => $displayName,
                    ],
                    'pubKeyCredParams' => [
                        ['type' => 'public-key', 'alg' => -7],   // ES256 (ECDSA P-256)
                        ['type' => 'public-key', 'alg' => -257], // RS256 (RSASSA-PKCS1-v1_5)
                    ],
                    'timeout' => 60000,
                    'attestation' => 'none',
                    'authenticatorSelection' => [
                        'residentKey' => 'preferred',
                        'requireResidentKey' => false,
                        'userVerification' => 'preferred',
                    ],
                    'excludeCredentials' => $excludeCredentials,
                ],
            ]);
        } catch (Exception $e) {
            error_log("PasskeyService::getRegistrationOptions - " . $e->getMessage());
            Response::error('Failed to generate passkey registration options', 500);
        }
    }

    // 4. Verify WebAuthn registration and store passkey
    public static function verifyRegistration(int $userId, array $input): void
    {
        try {
            $setupToken = $input['passkey_setup_token'] ?? '';
            if (!self::verifySetupToken($setupToken, $userId)) {
                Response::error('Verification expired. Please request a new code.', 401);
            }

            $credentialId = $input['credential_id'] ?? '';
            $clientDataJSONB64 = $input['clientDataJSON'] ?? '';
            $publicKeySpkiB64 = $input['public_key_spki'] ?? '';
            $alg = isset($input['alg']) ? (int)$input['alg'] : -7;
            $transports = isset($input['transports']) && is_array($input['transports']) ? json_encode($input['transports']) : null;
            $deviceName = !empty($input['device_name']) ? substr(trim((string)$input['device_name']), 0, 255) : 'Passkey';

            if (empty($credentialId) || empty($clientDataJSONB64) || empty($publicKeySpkiB64)) {
                Response::error('Incomplete passkey registration data', 422);
            }

            $clientDataRaw = self::base64UrlDecode($clientDataJSONB64);
            $clientData = json_decode($clientDataRaw, true);
            if (!is_array($clientData)) {
                Response::error('Invalid clientDataJSON', 400);
            }

            if (($clientData['type'] ?? '') !== 'webauthn.create') {
                Response::error('Invalid WebAuthn ceremony type', 400);
            }

            $challenge = $clientData['challenge'] ?? '';
            $conn = Database::getConnection();
            self::ensureTables($conn);

            if (empty($challenge) || !self::consumeChallenge($conn, $challenge, 'register', $userId)) {
                Response::error('Invalid or expired passkey challenge', 401);
            }

            // Convert DER SubjectPublicKeyInfo (SPKI) to PEM and validate via OpenSSL
            $spkiDer = self::base64UrlDecode($publicKeySpkiB64);
            if (empty($spkiDer)) {
                Response::error('Invalid public key data', 400);
            }

            $publicKeyPem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spkiDer), 64, "\n") . "-----END PUBLIC KEY-----\n";
            $pubKeyResource = openssl_pkey_get_public($publicKeyPem);
            if ($pubKeyResource === false) {
                Response::error('Unsupported or malformed passkey public key', 400);
            }

            // Insert credential
            $stmt = $conn->prepare("
                INSERT INTO user_passkeys (user_id, credential_id, public_key, alg, sign_count, transports, device_name)
                VALUES (?, ?, ?, ?, 0, ?, ?)
                ON DUPLICATE KEY UPDATE public_key = VALUES(public_key), alg = VALUES(alg), transports = VALUES(transports), device_name = VALUES(device_name)
            ");
            if (!$stmt) {
                Response::error('Failed to save passkey', 500);
            }
            $stmt->bind_param("ississ", $userId, $credentialId, $publicKeyPem, $alg, $transports, $deviceName);
            $stmt->execute();
            $insertId = $stmt->insert_id;
            $stmt->close();

            ActivityService::logActivitySilent($userId, [
                'action' => 'passkey_registered',
                'status' => 'success',
            ]);

            NotificationService::sendPasskeyAddedNotification($userId, $deviceName);

            Response::success([
                'message' => 'Passkey enabled successfully',
                'passkey' => [
                    'id' => $insertId,
                    'credential_id' => $credentialId,
                    'device_name' => $deviceName,
                ],
            ]);
        } catch (Exception $e) {
            error_log("PasskeyService::verifyRegistration - " . $e->getMessage());
            Response::error('Failed to register passkey', 500);
        }
    }

    // 5. Get WebAuthn login options (public)
    public static function getLoginOptions(?string $email = null, ?string $requestedRpId = null): void
    {
        try {
            $conn = Database::getConnection();
            self::ensureTables($conn);

            $allowCredentials = [];
            $cleanEmail = !empty($email) ? trim($email) : null;

            if ($cleanEmail) {
                $stmt = $conn->prepare("
                    SELECT up.credential_id, up.transports
                    FROM user_passkeys up
                    INNER JOIN users u ON u.id = up.user_id
                    WHERE u.email = ? AND u.status NOT IN ('suspended', 'closed')
                ");
                if ($stmt) {
                    $stmt->bind_param("s", $cleanEmail);
                    $stmt->execute();
                    $res = $stmt->get_result();
                    while ($row = $res->fetch_assoc()) {
                        $cred = [
                            'type' => 'public-key',
                            'id' => $row['credential_id'],
                        ];
                        if (!empty($row['transports'])) {
                            $decodedTransports = json_decode($row['transports'], true);
                            if (is_array($decodedTransports) && !empty($decodedTransports)) {
                                $cred['transports'] = $decodedTransports;
                            }
                        }
                        $allowCredentials[] = $cred;
                    }
                    $stmt->close();
                }
            }

            $challenge = self::base64UrlEncode(random_bytes(32));
            self::storeChallenge($conn, $challenge, 'login', null, $cleanEmail);

            $rpId = self::resolveRpId($requestedRpId);

            Response::success([
                'options' => [
                    'challenge' => $challenge,
                    'rpId' => $rpId,
                    'timeout' => 60000,
                    'userVerification' => 'preferred',
                    'allowCredentials' => $allowCredentials,
                ],
            ]);
        } catch (Exception $e) {
            error_log("PasskeyService::getLoginOptions - " . $e->getMessage());
            Response::error('Failed to initialize passkey login', 500);
        }
    }

    // 6. Verify WebAuthn login assertion and issue JWT
    public static function verifyLogin(array $input): void
    {
        try {
            $credentialId = $input['credential_id'] ?? '';
            $clientDataJSONB64 = $input['clientDataJSON'] ?? '';
            $authenticatorDataB64 = $input['authenticatorData'] ?? '';
            $signatureB64 = $input['signature'] ?? '';

            if (empty($credentialId) || empty($clientDataJSONB64) || empty($authenticatorDataB64) || empty($signatureB64)) {
                Response::error('Incomplete passkey authentication data', 422);
            }

            $clientDataRaw = self::base64UrlDecode($clientDataJSONB64);
            $clientData = json_decode($clientDataRaw, true);
            if (!is_array($clientData)) {
                Response::error('Invalid clientDataJSON', 400);
            }

            if (($clientData['type'] ?? '') !== 'webauthn.get') {
                Response::error('Invalid WebAuthn ceremony type', 400);
            }

            $challenge = $clientData['challenge'] ?? '';
            $conn = Database::getConnection();
            self::ensureTables($conn);

            if (empty($challenge) || !self::consumeChallenge($conn, $challenge, 'login')) {
                Response::error('Invalid or expired passkey challenge', 401);
            }

            // Look up passkey by credential_id
            $stmt = $conn->prepare("
                SELECT up.id AS passkey_id, up.user_id, up.public_key, up.alg, up.sign_count,
                       u.status, u.role, u.permissions
                FROM user_passkeys up
                INNER JOIN users u ON u.id = up.user_id
                WHERE up.credential_id = ?
                LIMIT 1
            ");
            $stmt->bind_param("s", $credentialId);
            $stmt->execute();
            $res = $stmt->get_result();

            if ($res->num_rows === 0) {
                $stmt->close();
                Response::error('Passkey not recognized for any account', 401);
            }

            $record = $res->fetch_assoc();
            $stmt->close();

            if ($record['status'] === 'suspended') {
                Response::error('Account suspended', 403);
            }
            if ($record['status'] === 'closed') {
                Response::error('Account closed', 403);
            }

            // Decode authenticatorData and signature
            $authData = self::base64UrlDecode($authenticatorDataB64);
            $signature = self::base64UrlDecode($signatureB64);

            if (strlen($authData) < 37 || empty($signature)) {
                Response::error('Invalid authenticator data', 400);
            }

            // Verify RP ID hash matches the origin host from clientDataJSON
            $origin = $clientData['origin'] ?? '';
            $originHost = parse_url($origin, PHP_URL_HOST);
            if (!empty($originHost)) {
                $expectedRpIdHash = hash('sha256', strtolower($originHost), true);
                $actualRpIdHash = substr($authData, 0, 32);
                if (!hash_equals($expectedRpIdHash, $actualRpIdHash)) {
                    Response::error('RP ID mismatch', 401);
                }
            }

            // Verify User Present (UP) flag
            $flags = ord($authData[32]);
            if (($flags & 0x01) === 0) {
                Response::error('User presence not verified', 401);
            }

            // Verify signature counter (replay protection when authenticator increments signCount)
            $signCountData = unpack('Ncount', substr($authData, 33, 4));
            $newSignCount = (int)($signCountData['count'] ?? 0);
            $storedSignCount = (int)$record['sign_count'];
            if ($storedSignCount > 0 && $newSignCount > 0 && $newSignCount <= $storedSignCount) {
                Response::error('Passkey signature counter invalid', 401);
            }

            // Verify cryptographic signature: sign(authenticatorData || SHA256(clientDataJSON))
            $clientDataHash = hash('sha256', $clientDataRaw, true);
            $signedData = $authData . $clientDataHash;

            $pubKey = openssl_pkey_get_public($record['public_key']);
            if ($pubKey === false) {
                Response::error('Stored passkey public key is invalid', 500);
            }

            $verified = openssl_verify($signedData, $signature, $pubKey, OPENSSL_ALGO_SHA256);
            if ($verified !== 1) {
                Response::error('Passkey verification failed', 401);
            }

            // Update sign_count and last_used_at
            $updateStmt = $conn->prepare("UPDATE user_passkeys SET sign_count = ?, last_used_at = NOW() WHERE id = ?");
            if ($updateStmt) {
                $updateStmt->bind_param("ii", $newSignCount, $record['passkey_id']);
                $updateStmt->execute();
                $updateStmt->close();
            }

            // Log login activity
            ActivityService::logActivitySilent($record['user_id'], [
                'action' => 'login',
                'status' => 'success',
            ]);

            $token = generate_jwt([
                'user_id' => $record['user_id'],
                'role' => $record['role'],
                'permissions' => $record['permissions'],
                'exp' => time() + 3600,
            ], 'base');

            Response::success(['token' => $token]);
        } catch (Exception $e) {
            error_log("PasskeyService::verifyLogin - " . $e->getMessage());
            Response::error('An error occurred during passkey login', 500);
        }
    }

    // 7. List passkeys for authenticated user
    public static function getUserPasskeys(int $userId): void
    {
        try {
            $conn = Database::getConnection();
            self::ensureTables($conn);

            $stmt = $conn->prepare("SELECT id, credential_id, device_name, created_at, last_used_at FROM user_passkeys WHERE user_id = ? ORDER BY created_at DESC");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $res = $stmt->get_result();

            $passkeys = [];
            while ($row = $res->fetch_assoc()) {
                $passkeys[] = $row;
            }
            $stmt->close();

            Response::success(['passkeys' => $passkeys]);
        } catch (Exception $e) {
            error_log("PasskeyService::getUserPasskeys - " . $e->getMessage());
            Response::error('Failed to fetch passkeys', 500);
        }
    }

    // 8. Delete passkey for authenticated user
    public static function deleteUserPasskey(int $userId, int $passkeyId): void
    {
        try {
            $conn = Database::getConnection();
            self::ensureTables($conn);

            $deviceName = 'Passkey';
            $selStmt = $conn->prepare("SELECT device_name FROM user_passkeys WHERE id = ? AND user_id = ? LIMIT 1");
            if ($selStmt) {
                $selStmt->bind_param("ii", $passkeyId, $userId);
                $selStmt->execute();
                $selRow = $selStmt->get_result()->fetch_assoc();
                $selStmt->close();
                if ($selRow && !empty($selRow['device_name'])) {
                    $deviceName = (string)$selRow['device_name'];
                }
            }

            $stmt = $conn->prepare("DELETE FROM user_passkeys WHERE id = ? AND user_id = ?");
            $stmt->bind_param("ii", $passkeyId, $userId);
            $stmt->execute();
            $affected = $stmt->affected_rows;
            $stmt->close();

            if ($affected === 0) {
                Response::error('Passkey not found', 404);
            }

            NotificationService::sendPasskeyRemovedNotification($userId, $deviceName);

            Response::success(['message' => 'Passkey removed successfully']);
        } catch (Exception $e) {
            error_log("PasskeyService::deleteUserPasskey - " . $e->getMessage());
            Response::error('Failed to remove passkey', 500);
        }
    }
}

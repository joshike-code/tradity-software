<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/jwt_utils.php';

class KycService {
    private static $cache = [];
    private static $cacheLoadedAt = 0;
    private static $schemaChecked = false;

    public static function clearCache(): void
    {
        self::$cache = [];
        self::$cacheLoadedAt = 0;
    }

    public const KYC_CONFIG_KEYS = [
        'basic_kyc_requires_deposit',
        'basic_kyc_requires_trade',
        'basic_kyc_requires_withdrawal',
        'full_kyc_requires_deposit',
        'full_kyc_requires_trade',
        'full_kyc_requires_withdrawal',
    ];

    public const DEFAULT_V2_CONFIG = [
        'basic_kyc_requires_deposit' => 'false',
        'basic_kyc_requires_trade' => 'true',
        'basic_kyc_requires_withdrawal' => 'true',
        'full_kyc_requires_deposit' => 'false',
        'full_kyc_requires_trade' => 'false',
        'full_kyc_requires_withdrawal' => 'true',
    ];

    public static function ensureV2Schema(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        self::$schemaChecked = true;

        try {
            $conn = Database::getConnection();

            $colRes = $conn->query("SHOW COLUMNS FROM users");
            $existingCols = [];
            if ($colRes) {
                while ($row = $colRes->fetch_assoc()) {
                    $existingCols[$row['Field']] = true;
                }
            }

            $v2ColumnsSql = [
                'country_of_birth' => "ALTER TABLE users ADD COLUMN country_of_birth VARCHAR(100) NULL DEFAULT NULL",
                'citizenship' => "ALTER TABLE users ADD COLUMN citizenship VARCHAR(100) NULL DEFAULT NULL",
                'account_opening_reason' => "ALTER TABLE users ADD COLUMN account_opening_reason VARCHAR(100) NULL DEFAULT NULL",
                'terms_accepted' => "ALTER TABLE users ADD COLUMN terms_accepted TINYINT(1) NOT NULL DEFAULT 0",
                'terms_accepted_at' => "ALTER TABLE users ADD COLUMN terms_accepted_at DATETIME NULL DEFAULT NULL",
                'basic_kyc_completed' => "ALTER TABLE users ADD COLUMN basic_kyc_completed TINYINT(1) NOT NULL DEFAULT 0",
                'basic_kyc_completed_at' => "ALTER TABLE users ADD COLUMN basic_kyc_completed_at DATETIME NULL DEFAULT NULL",

                'poi_country' => "ALTER TABLE users ADD COLUMN poi_country VARCHAR(100) NULL DEFAULT NULL",
                'poi_type' => "ALTER TABLE users ADD COLUMN poi_type VARCHAR(100) NULL DEFAULT NULL",
                'poi_front_image' => "ALTER TABLE users ADD COLUMN poi_front_image VARCHAR(255) NULL DEFAULT NULL",
                'poi_back_image' => "ALTER TABLE users ADD COLUMN poi_back_image VARCHAR(255) NULL DEFAULT NULL",
                'poi_selfie_image' => "ALTER TABLE users ADD COLUMN poi_selfie_image VARCHAR(255) NULL DEFAULT NULL",
                'poi_status' => "ALTER TABLE users ADD COLUMN poi_status ENUM('unverified','reverification','verified') NOT NULL DEFAULT 'unverified'",
                'poi_submitted_at' => "ALTER TABLE users ADD COLUMN poi_submitted_at DATETIME NULL DEFAULT NULL",
                'poi_reject_reason' => "ALTER TABLE users ADD COLUMN poi_reject_reason TEXT NULL DEFAULT NULL",

                'poa_method' => "ALTER TABLE users ADD COLUMN poa_method VARCHAR(50) NULL DEFAULT NULL",
                'poa_address' => "ALTER TABLE users ADD COLUMN poa_address TEXT NULL DEFAULT NULL",
                'poa_latitude' => "ALTER TABLE users ADD COLUMN poa_latitude VARCHAR(50) NULL DEFAULT NULL",
                'poa_longitude' => "ALTER TABLE users ADD COLUMN poa_longitude VARCHAR(50) NULL DEFAULT NULL",
                'poa_status' => "ALTER TABLE users ADD COLUMN poa_status ENUM('unverified','reverification','verified') NOT NULL DEFAULT 'unverified'",
                'poa_submitted_at' => "ALTER TABLE users ADD COLUMN poa_submitted_at DATETIME NULL DEFAULT NULL",
                'poa_reject_reason' => "ALTER TABLE users ADD COLUMN poa_reject_reason TEXT NULL DEFAULT NULL",

                'occupation' => "ALTER TABLE users ADD COLUMN occupation VARCHAR(150) NULL DEFAULT NULL",
                'industry' => "ALTER TABLE users ADD COLUMN industry VARCHAR(150) NULL DEFAULT NULL",
                'source_of_funds' => "ALTER TABLE users ADD COLUMN source_of_funds VARCHAR(150) NULL DEFAULT NULL",
                'source_of_wealth' => "ALTER TABLE users ADD COLUMN source_of_wealth VARCHAR(150) NULL DEFAULT NULL",
                'annual_investment' => "ALTER TABLE users ADD COLUMN annual_investment VARCHAR(100) NULL DEFAULT NULL",
                'financial_assessment_completed' => "ALTER TABLE users ADD COLUMN financial_assessment_completed TINYINT(1) NOT NULL DEFAULT 0",

                'has_tax' => "ALTER TABLE users ADD COLUMN has_tax VARCHAR(10) NULL DEFAULT NULL",
                'no_tin_reason' => "ALTER TABLE users ADD COLUMN no_tin_reason VARCHAR(100) NULL DEFAULT NULL",
                'tax_info_filled' => "ALTER TABLE users ADD COLUMN tax_info_filled TINYINT(1) NOT NULL DEFAULT 0",
                'tax_info_required' => "ALTER TABLE users ADD COLUMN tax_info_required TINYINT(1) NOT NULL DEFAULT 0",
                'tax_info_requested_at' => "ALTER TABLE users ADD COLUMN tax_info_requested_at DATETIME NULL DEFAULT NULL",
                'kyc_overrides_json' => "ALTER TABLE users ADD COLUMN kyc_overrides_json TEXT NULL DEFAULT NULL",
            ];

            $addedAny = false;
            foreach ($v2ColumnsSql as $colName => $alterSql) {
                if (!isset($existingCols[$colName])) {
                    $conn->query($alterSql);
                    $existingCols[$colName] = true;
                    $addedAny = true;
                }
            }

            if ($addedAny) {
                if (isset($existingCols['dob_place'])) {
                    $conn->query("UPDATE users SET country_of_birth = dob_place WHERE (country_of_birth IS NULL OR country_of_birth = '') AND dob_place IS NOT NULL AND dob_place != ''");
                }
                if (isset($existingCols['tax_country']) && isset($existingCols['tax_id'])) {
                    $conn->query("UPDATE users SET has_tax = 'yes', tax_info_filled = 1 WHERE tax_info_filled = 0 AND tax_country IS NOT NULL AND tax_country != '' AND tax_id IS NOT NULL AND tax_id != ''");
                }
                $conn->query("UPDATE users SET basic_kyc_completed = 1 WHERE basic_kyc_completed = 0 AND fname IS NOT NULL AND fname != '' AND lname IS NOT NULL AND lname != '' AND dob IS NOT NULL AND dob != '' AND street IS NOT NULL AND street != '' AND city IS NOT NULL AND city != ''");
            }

            // Ensure kyc_data has the 6 v2 config keys and remove obsolete v1 keys
            $conn->query("CREATE TABLE IF NOT EXISTS kyc_data (`key` VARCHAR(50) NOT NULL PRIMARY KEY, `value` TEXT)");

            $obsoleteKeys = [
                'personal_details_isRequired',
                'trading_assessment_isRequired',
                'financial_assessment_isRequired',
                'identity_verification_isRequired',
                'income_verification_isRequired',
                'address_verification_isRequired',
                'deposit_requiresKyc',
                'trade_requiresKyc',
                'withdrawal_requiresKyc',
            ];
            $inList = "'" . implode("','", $obsoleteKeys) . "'";
            $conn->query("DELETE FROM kyc_data WHERE `key` IN ($inList)");

            $existingCfgRes = $conn->query("SELECT `key` FROM kyc_data");
            $existingKeys = [];
            if ($existingCfgRes) {
                while ($row = $existingCfgRes->fetch_assoc()) {
                    $existingKeys[$row['key']] = true;
                }
            }

            $insertStmt = $conn->prepare("INSERT INTO kyc_data (`key`, `value`) VALUES (?, ?)");
            if ($insertStmt) {
                foreach (self::DEFAULT_V2_CONFIG as $k => $defaultVal) {
                    if (!isset($existingKeys[$k])) {
                        $insertStmt->bind_param("ss", $k, $defaultVal);
                        $insertStmt->execute();
                    }
                }
                $insertStmt->close();
            }
        } catch (Exception $e) {
            error_log("KycService::ensureV2Schema - " . $e->getMessage());
        }
    }

    public static function getPlatformKycConfig()
    {
        $config = self::fetchAllKycConfig();
        Response::success($config);
    }

    public static function getKycConfig($key, $default = null)
    {
        $config = self::fetchAllKycConfig();
        return $config[$key] ?? ($default ?? (self::DEFAULT_V2_CONFIG[$key] ?? null));
    }

    public static function fetchAllKycConfig()
    {
        self::ensureV2Schema();
        if (!empty(self::$cache) && (time() - self::$cacheLoadedAt) < 5) {
            return self::$cache;
        }

        $conn = Database::getConnection();
        $allowedKeys = array_keys(self::DEFAULT_V2_CONFIG);
        $inList = "'" . implode("','", $allowedKeys) . "'";
        $sql = "SELECT `key`, `value` FROM kyc_data WHERE `key` IN ($inList)";
        $result = $conn->query($sql);

        $settings = self::DEFAULT_V2_CONFIG;
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                if (isset($settings[$row['key']])) {
                    $settings[$row['key']] = ($row['value'] === 'true' || $row['value'] === '1') ? 'true' : 'false';
                }
            }
        }

        self::$cache = $settings;
        self::$cacheLoadedAt = time();
        return $settings;
    }

    public static function updateKycConfig($settings)
    {
        self::ensureV2Schema();
        $conn = Database::getConnection();
        $allowedKeys = array_keys(self::DEFAULT_V2_CONFIG);

        $checkStmt = $conn->prepare("SELECT `key` FROM kyc_data WHERE `key` = ?");
        $updateStmt = $conn->prepare("UPDATE kyc_data SET `value` = ? WHERE `key` = ?");
        $insertStmt = $conn->prepare("INSERT INTO kyc_data (`key`, `value`) VALUES (?, ?)");

        foreach ($settings as $key => $rawValue) {
            if (!in_array($key, $allowedKeys, true)) {
                continue;
            }
            $boolVal = filter_var($rawValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            $value = ($boolVal === true) ? 'true' : 'false';

            $checkStmt->bind_param("s", $key);
            $checkStmt->execute();
            $exists = $checkStmt->get_result()->num_rows > 0;

            if ($exists) {
                $updateStmt->bind_param("ss", $value, $key);
                $updateStmt->execute();
            } else {
                $insertStmt->bind_param("ss", $key, $value);
                $insertStmt->execute();
            }

            self::$cache[$key] = $value;
        }

        if ($checkStmt) $checkStmt->close();
        if ($updateStmt) $updateStmt->close();
        if ($insertStmt) $insertStmt->close();

        self::clearCache();
        $kycConfig = self::fetchAllKycConfig();
        Response::success($kycConfig);
    }

    public static function getUserKycOverrides(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        self::ensureV2Schema();
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT kyc_overrides_json FROM users WHERE id = ? LIMIT 1");
            if (!$stmt) {
                return [];
            }
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$row || empty($row['kyc_overrides_json'])) {
                return [];
            }
            $decoded = json_decode((string)$row['kyc_overrides_json'], true);
            if (!is_array($decoded)) {
                return [];
            }
            $clean = [];
            foreach (self::KYC_CONFIG_KEYS as $key) {
                if (array_key_exists($key, $decoded) && is_bool($decoded[$key])) {
                    $clean[$key] = $decoded[$key];
                } elseif (array_key_exists($key, $decoded) && ($decoded[$key] === 1 || $decoded[$key] === 0)) {
                    $clean[$key] = ((int)$decoded[$key] === 1);
                }
            }
            return $clean;
        } catch (Exception $e) {
            error_log("KycService::getUserKycOverrides - " . $e->getMessage());
            return [];
        }
    }

    public static function updateUserKycOverrides(int $userId, array $overrides): array
    {
        self::ensureV2Schema();
        $clean = [];
        foreach (self::KYC_CONFIG_KEYS as $key) {
            if (!array_key_exists($key, $overrides)) {
                continue;
            }
            $val = $overrides[$key];
            if ($val === null || $val === '' || $val === 'inherit') {
                continue;
            }
            $parsed = filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                $clean[$key] = $parsed;
            }
        }

        $json = !empty($clean) ? json_encode($clean) : null;
        $conn = Database::getConnection();
        $stmt = $conn->prepare("UPDATE users SET kyc_overrides_json = ? WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("si", $json, $userId);
            $stmt->execute();
            $stmt->close();
        }

        return self::getUserKycSummary($userId);
    }

    public static function setAllStrictOverridesForUser(int $userId): array
    {
        $strict = [];
        foreach (self::KYC_CONFIG_KEYS as $key) {
            $strict[$key] = true;
        }
        return self::updateUserKycOverrides($userId, $strict);
    }

    public static function getUserKycSummary(int $user_id): array
    {
        self::ensureV2Schema();
        $rawConfig = self::fetchAllKycConfig();
        $globalConfig = [];
        foreach ($rawConfig as $k => $v) {
            $globalConfig[$k] = ($v === 'true');
        }
        $overrides = self::getUserKycOverrides($user_id);
        $config = $globalConfig;
        foreach ($overrides as $k => $v) {
            if (array_key_exists($k, $config)) {
                $config[$k] = (bool)$v;
            }
        }

        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                SELECT
                    basic_kyc_completed,
                    basic_kyc_completed_at,
                    terms_accepted,
                    terms_accepted_at,
                    poi_status,
                    poi_submitted_at,
                    poi_reject_reason,
                    poa_status,
                    poa_submitted_at,
                    poa_reject_reason,
                    financial_assessment_completed,
                    tax_info_filled,
                    tax_info_required,
                    tax_info_requested_at
                FROM users
                WHERE id = ?
            ");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$row) {
                return self::emptySummary($config, $globalConfig, $overrides);
            }

            $poiStatus = $row['poi_status'] ?? 'unverified';
            $poiDisplayStatus = ($poiStatus === 'unverified' && !empty($row['poi_submitted_at']))
                ? 'pending'
                : $poiStatus;

            $poaStatus = $row['poa_status'] ?? 'unverified';
            $poaDisplayStatus = ($poaStatus === 'unverified' && !empty($row['poa_submitted_at']))
                ? 'pending'
                : $poaStatus;

            $basicDone = (bool)($row['basic_kyc_completed'] ?? false);
            $faDone = (bool)($row['financial_assessment_completed'] ?? false);
            $isFullVerified = ($poiStatus === 'verified' && $poaStatus === 'verified' && $faDone);

            $missingFull = [];
            if ($poiStatus !== 'verified') $missingFull[] = 'poi';
            if ($poaStatus !== 'verified') $missingFull[] = 'poa';
            if (!$faDone) $missingFull[] = 'financial_assessment';

            $actionNeededFull = [];
            if ($poiDisplayStatus === 'unverified' || $poiDisplayStatus === 'reverification') {
                $actionNeededFull[] = 'poi';
            }
            if ($poaDisplayStatus === 'unverified' || $poaDisplayStatus === 'reverification') {
                $actionNeededFull[] = 'poa';
            }
            if (!$faDone) {
                $actionNeededFull[] = 'financial_assessment';
            }

            return [
                'basic_kyc_completed' => $basicDone,
                'basic_kyc_completed_at' => $row['basic_kyc_completed_at'] ?? null,
                'terms_accepted' => (bool)($row['terms_accepted'] ?? false),
                'terms_accepted_at' => $row['terms_accepted_at'] ?? null,
                'poi_status' => $poiStatus,
                'poi_display_status' => $poiDisplayStatus,
                'poi_submitted_at' => $row['poi_submitted_at'] ?? null,
                'poi_reject_reason' => $row['poi_reject_reason'] ?? null,
                'poa_status' => $poaStatus,
                'poa_display_status' => $poaDisplayStatus,
                'poa_submitted_at' => $row['poa_submitted_at'] ?? null,
                'poa_reject_reason' => $row['poa_reject_reason'] ?? null,
                'financial_assessment_completed' => $faDone,
                'is_full_verified' => $isFullVerified,
                'missing_full_verifications' => $missingFull,
                'action_needed_full_verifications' => $actionNeededFull,
                'tax_info_filled' => (bool)($row['tax_info_filled'] ?? false),
                'tax_info_required' => (bool)($row['tax_info_required'] ?? false),
                'tax_info_requested_at' => $row['tax_info_requested_at'] ?? null,
                'config' => $config,
                'global_config' => $globalConfig,
                'overrides' => $overrides,
                'has_custom_overrides' => !empty($overrides),
            ];
        } catch (Exception $e) {
            error_log("KycService::getUserKycSummary - " . $e->getMessage());
            return self::emptySummary($config, $globalConfig, $overrides);
        }
    }

    private static function emptySummary(array $config, array $globalConfig = [], array $overrides = []): array
    {
        return [
            'basic_kyc_completed' => false,
            'basic_kyc_completed_at' => null,
            'terms_accepted' => false,
            'terms_accepted_at' => null,
            'poi_status' => 'unverified',
            'poi_display_status' => 'unverified',
            'poi_submitted_at' => null,
            'poi_reject_reason' => null,
            'poa_status' => 'unverified',
            'poa_display_status' => 'unverified',
            'poa_submitted_at' => null,
            'poa_reject_reason' => null,
            'financial_assessment_completed' => false,
            'is_full_verified' => false,
            'missing_full_verifications' => ['poi', 'poa', 'financial_assessment'],
            'action_needed_full_verifications' => ['poi', 'poa', 'financial_assessment'],
            'tax_info_filled' => false,
            'tax_info_required' => false,
            'tax_info_requested_at' => null,
            'config' => $config,
            'global_config' => !empty($globalConfig) ? $globalConfig : $config,
            'overrides' => $overrides,
            'has_custom_overrides' => !empty($overrides),
        ];
    }

    public static function checkUserKycPermission($service, $user_id)
    {
        try {
            $normalizedService = strtolower(trim((string)$service));
            if ($normalizedService === 'withdraw') {
                $normalizedService = 'withdrawal';
            }
            if (!in_array($normalizedService, ['deposit', 'trade', 'withdrawal'], true)) {
                return ['has_access' => true, 'status' => 'approved'];
            }

            $summary = self::getUserKycSummary((int)$user_id);
            $cfg = $summary['config'];

            // Gate 1: Basic KYC requirement
            if (!empty($cfg["basic_kyc_requires_{$normalizedService}"]) && !$summary['basic_kyc_completed']) {
                return [
                    'has_access' => false,
                    'status' => 'basic_required',
                    'error_message' => 'KYC_BASIC_REQUIRED',
                ];
            }

            // Gate 2: Full Verification requirement
            if (!empty($cfg["full_kyc_requires_{$normalizedService}"])) {
                if ($summary['poi_status'] === 'reverification') {
                    return [
                        'has_access' => false,
                        'status' => 'reverification',
                        'error_message' => 'KYC_REVERIFICATION_REQUIRED:poi',
                    ];
                }
                if ($summary['poa_status'] === 'reverification') {
                    return [
                        'has_access' => false,
                        'status' => 'reverification',
                        'error_message' => 'KYC_REVERIFICATION_REQUIRED:poa',
                    ];
                }
                if (!$summary['is_full_verified']) {
                    if (empty($summary['action_needed_full_verifications'])) {
                        return [
                            'has_access' => false,
                            'status' => 'pending',
                            'error_message' => 'KYC_PENDING_REVIEW',
                        ];
                    }
                    return [
                        'has_access' => false,
                        'status' => 'full_required',
                        'error_message' => 'KYC_FULL_REQUIRED:' . implode(',', $summary['action_needed_full_verifications']),
                    ];
                }
            }

            return [
                'has_access' => true,
                'status' => 'approved',
            ];
        } catch (Exception $e) {
            error_log("KycService::checkUserKycPermission - " . $e->getMessage());
            return [
                'has_access' => false,
                'status' => 'error',
                'error_message' => 'Access denied',
            ];
        }
    }
}
?>

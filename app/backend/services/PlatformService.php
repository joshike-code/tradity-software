<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1); 
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/jwt_utils.php';
require_once __DIR__ . '/../services/UsdPaymentMethodsService.php';

class PlatformService {
    private static $cache = [];

    public static function getPlatformSettings()
    {
        $keys = require __DIR__ . '/../config/keys.php';

        $settings = self::fetchAllSettings(true);

        // my defaults
        $settings['passkey'] = $keys['degiant']['passkey'];

        $keyId = !empty($keys['razorpay']['key_id']) ? trim($keys['razorpay']['key_id']) : '';
        $keySecret = !empty($keys['razorpay']['key_secret']) ? trim($keys['razorpay']['key_secret']) : '';
        $merchantUpi = !empty($keys['razorpay']['merchant_upi']) ? trim($keys['razorpay']['merchant_upi']) : '';
        $settings['upi_available'] = (!empty($keyId) && !empty($keySecret)) || !empty($merchantUpi);

        $paypalClientId = !empty($keys['paypal']['client_id']) ? trim($keys['paypal']['client_id']) : '';
        $paypalClientSecret = !empty($keys['paypal']['client_secret']) ? trim($keys['paypal']['client_secret']) : '';
        $settings['paypal_available'] = (!empty($paypalClientId) && !empty($paypalClientSecret));

        $cryptoSystem = strtolower(trim((string)($settings['crypto_payment_system'] ?? 'manual')));
        $settings['crypto_payment_system'] = in_array($cryptoSystem, ['manual', 'paymento'], true) ? $cryptoSystem : 'manual';

        $conn = Database::getConnection();
        $bankCountRes = $conn->query("SELECT COUNT(*) AS c FROM bank_accounts");
        $hasBankAccounts = $bankCountRes ? ((int)($bankCountRes->fetch_assoc()['c'] ?? 0) > 0) : false;

        $cardAvailable      = trim((string)($keys['stripe']['secret_key'] ?? '')) !== '';
        $paystackAvailable  = trim((string)($keys['paystack']['secret_key'] ?? '')) !== '';
        $airtmAvailable     = trim((string)($keys['airtm']['api_key'] ?? '')) !== '' && trim((string)($keys['airtm']['api_secret'] ?? '')) !== '';
        $skrillAvailable    = trim((string)($keys['skrill']['merchant_email'] ?? '')) !== '';
        $netellerAvailable  = trim((string)($keys['neteller']['client_id'] ?? '')) !== '' && trim((string)($keys['neteller']['client_secret'] ?? '')) !== '';
        $jetonAvailable     = trim((string)($keys['jeton']['api_key'] ?? '')) !== '';
        $polAvailable       = trim((string)($keys['polygon']['deposit_address'] ?? '')) !== '';
        $icashAvailable     = trim((string)($keys['icashone']['merchant_id'] ?? '')) !== '' && trim((string)($keys['icashone']['api_key'] ?? '')) !== '';
        $voucherryAvailable = trim((string)($keys['voucherry']['merchant_id'] ?? '')) !== '' && trim((string)($keys['voucherry']['api_key'] ?? '')) !== '';
        $paymentoConfigured = trim((string)($keys['paymento']['api_key'] ?? '')) !== '' && trim((string)($keys['paymento']['secret_key'] ?? '')) !== '';

        $settings['paymento_configured'] = $paymentoConfigured;
        $settings['cfds_enabled'] = self::isCfdsEnabled(false) ? '1' : '0';
        $settings['options_enabled'] = self::isOptionsEnabled(false) ? '1' : '0';
        $settings['available_payment_methods'] = [
            'card'          => $cardAvailable,
            'paypal'        => $settings['paypal_available'],
            'bank'          => $hasBankAccounts,
            'bank-transfer' => $hasBankAccounts,
            'upi'           => $settings['upi_available'],
            'paystack'      => $paystackAvailable,
            'airtm'         => $airtmAvailable,
            'skrill'        => $skrillAvailable,
            'skrill1tap'    => $skrillAvailable,
            'neteller'      => $netellerAvailable,
            'jeton'         => $jetonAvailable,
            'pol'           => $polAvailable,
            'icashone'      => $icashAvailable,
            'voucherry'     => $voucherryAvailable,
        ];
        $settings['available_withdrawal_methods'] = [
            'card'          => $cardAvailable,
            'paypal'        => $settings['paypal_available'],
            'bank'          => true,
            'bank-transfer' => true,
            'upi'           => $settings['upi_available'],
            'paystack'      => $paystackAvailable,
            'airtm'         => $airtmAvailable,
            'skrill'        => $skrillAvailable,
            'skrill1tap'    => false,
            'neteller'      => $netellerAvailable,
            'jeton'         => $jetonAvailable,
            'pol'           => $polAvailable,
            'icashone'      => $icashAvailable,
            'voucherry'     => $voucherryAvailable,
        ];

        if (UsdPaymentMethodsService::tableExists($conn)) {
            $usdRes = $conn->query("SELECT method_id, deposit_enabled, withdraw_enabled, supports_withdraw FROM usd_payment_methods");
            if ($usdRes) {
                $depMap = [];
                $wdMap = [];
                while ($uRow = $usdRes->fetch_assoc()) {
                    $mId = (string)$uRow['method_id'];
                    $depOk = (int)$uRow['deposit_enabled'] === 1;
                    $wdOk = ((int)$uRow['supports_withdraw'] === 1) && ((int)$uRow['withdraw_enabled'] === 1);
                    $depMap[$mId] = $depOk;
                    $wdMap[$mId] = $wdOk;
                    if ($mId === 'bank-transfer') {
                        $depMap['bank'] = $depOk;
                        $wdMap['bank'] = $wdOk;
                    }
                }
                if (!empty($depMap)) {
                    $settings['available_payment_methods'] = $depMap;
                    $settings['available_withdrawal_methods'] = $wdMap;
                }
            }
        }

        $pinned = UsdPaymentMethodsService::getPinnedMethodsForPlatform($conn);
        $settings['pinned_portfolio_methods'] = $pinned['portfolio'];
        $settings['pinned_payment_prompt_methods'] = $pinned['prompt'];

        Response::success($settings);
    }

    // Fetch single setting
    public static function getSetting($key, $default = null)
    {
        // Use cached if available
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $conn = Database::getConnection();
        $stmt = $conn->prepare("SELECT `value` FROM platform WHERE `key` = ?");
        $stmt->bind_param("s", $key);
        $stmt->execute();
        $result = $stmt->get_result();

        $value = $result->num_rows ? $result->fetch_assoc()['value'] : $default;
        self::$cache[$key] = $value; // Cache it

        return $value;
    }

    public static function fetchAllSettings($fresh = false)
    {
        if (!empty(self::$cache) && !$fresh) return self::$cache;

        $conn = Database::getConnection();
        $sql = "SELECT `key`, `value` FROM platform";
        $result = $conn->query($sql);

        $settings = [];

        while ($row = $result->fetch_assoc()) {
            $settings[$row['key']] = $row['value'];
        }

        if (!isset($settings['crypto_payment_system']) || !in_array($settings['crypto_payment_system'], ['manual', 'paymento'], true)) {
            $settings['crypto_payment_system'] = 'manual';
        }

        // Remove deprecated AI and legacy default leverage settings
        unset(
            $settings['ai_temperature'],
            $settings['ai_autonomy'],
            $settings['ai_suggestions_enabled'],
            $settings['ai_default_expiry'],
            $settings['default_leverage']
        );

        if (!isset($settings['cfds_enabled'])) {
            $cfdsFlag = '0';
            try {
                $cfdRes = $conn->query("SELECT cfds_enabled FROM cfds_settings WHERE id = 1 LIMIT 1");
                if ($cfdRes && ($cfdRow = $cfdRes->fetch_assoc())) {
                    $cfdsFlag = ((int)($cfdRow['cfds_enabled'] ?? 0) === 1) ? '1' : '0';
                }
            } catch (\Throwable $e) {
                $cfdsFlag = '0';
            }
            $settings['cfds_enabled'] = $cfdsFlag;
        } else {
            $rawCfds = strtolower(trim((string)$settings['cfds_enabled']));
            $settings['cfds_enabled'] = in_array($rawCfds, ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
        }

        if (!isset($settings['options_enabled'])) {
            $optionsFlag = '1';
            try {
                $optRes = $conn->query("SELECT options_enabled FROM options_settings WHERE id = 1 LIMIT 1");
                if ($optRes && ($optRow = $optRes->fetch_assoc())) {
                    $optionsFlag = ((int)($optRow['options_enabled'] ?? 1) === 1) ? '1' : '0';
                }
            } catch (\Throwable $e) {
                $optionsFlag = '1';
            }
            $settings['options_enabled'] = $optionsFlag;
        } else {
            $rawOpts = strtolower(trim((string)$settings['options_enabled']));
            $settings['options_enabled'] = in_array($rawOpts, ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
        }

        foreach (['support_email', 'whatsapp_number', 'telegram_number'] as $contactKey) {
            $settings[$contactKey] = trim((string)($settings[$contactKey] ?? ''));
        }

        self::$cache = $settings;
        return $settings;
    }

    public static function getSupportEmail(): string
    {
        return trim((string)(self::getSetting('support_email', '') ?? ''));
    }

    public static function getWhatsappNumber(): string
    {
        return trim((string)(self::getSetting('whatsapp_number', '') ?? ''));
    }

    public static function getTelegramNumber(): string
    {
        return trim((string)(self::getSetting('telegram_number', '') ?? ''));
    }

    public static function isCfdsEnabled(bool $fresh = true): bool
    {
        $settings = self::fetchAllSettings($fresh);
        $raw = strtolower(trim((string)($settings['cfds_enabled'] ?? '0')));
        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    public static function isOptionsEnabled(bool $fresh = true): bool
    {
        $settings = self::fetchAllSettings($fresh);
        $raw = strtolower(trim((string)($settings['options_enabled'] ?? '1')));
        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    public static function upsertSettings(array $settings): array
    {
        $conn = Database::getConnection();
        $checkStmt  = $conn->prepare("SELECT COUNT(*) AS cnt FROM platform WHERE `key` = ?");
        $updateStmt = $conn->prepare("UPDATE platform SET `value` = ? WHERE `key` = ?");
        $insertStmt = $conn->prepare("INSERT INTO platform (`key`, `value`) VALUES (?, ?)");

        $deprecatedKeys = ['ai_temperature', 'ai_autonomy', 'ai_suggestions_enabled', 'ai_default_expiry', 'default_leverage'];

        foreach ($settings as $key => $value) {
            if (in_array($key, $deprecatedKeys, true)) {
                continue;
            }
            if ($key === 'crypto_payment_system' && !in_array($value, ['manual', 'paymento'], true)) {
                Response::error('Invalid crypto payment system. Allowed: manual, paymento.', 422);
            }

            $strVal = (string)$value;
            $checkStmt->bind_param("s", $key);
            $checkStmt->execute();
            $exists = (int)($checkStmt->get_result()->fetch_assoc()['cnt'] ?? 0) > 0;

            if ($exists) {
                $updateStmt->bind_param("ss", $strVal, $key);
                $updateStmt->execute();
            } else {
                $insertStmt->bind_param("ss", $key, $strVal);
                $insertStmt->execute();
            }

            self::$cache[$key] = $strVal;
            if ($key === 'cfds_enabled') {
                require_once __DIR__ . '/CfdsMarketService.php';
                $enabledInt = in_array(strtolower(trim($strVal)), ['1', 'true', 'yes', 'on'], true) ? 1 : 0;
                CfdsMarketService::syncCfdsEnabledFlagFromPlatform($enabledInt);
            }
            if ($key === 'options_enabled') {
                require_once __DIR__ . '/OptionsMarketService.php';
                $enabledInt = in_array(strtolower(trim($strVal)), ['1', 'true', 'yes', 'on'], true) ? 1 : 0;
                OptionsMarketService::syncOptionsEnabledFlagFromPlatform($enabledInt);
            }
        }

        $checkStmt->close();
        $updateStmt->close();
        $insertStmt->close();

        return self::fetchAllSettings(true);
    }

    // DYNAMIC to allow me add in db and still update via frontend
    public static function updateSettings($settings)
    {
        $platformData = self::upsertSettings(is_array($settings) ? $settings : []);
        Response::success($platformData);
    }
}



?>
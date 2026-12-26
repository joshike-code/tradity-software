<?php  
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';

class ApiKeysService {

    private static string $envFile = __DIR__ . '/../.env';

    // Read API keys from .env - returns true/false for keys that have values or not
    public static function getApiKeys($keyNames = ['FINNHUB_API_KEY', 'TWELVE_DATA_API_KEY', 'DEEPSEEK_API_KEY', 'TELEGRAM_BOT_TOKEN', 'TELEGRAM_CHAT_ID', 'TELEGRAM_WEBHOOK_SECRET', 'TURNSTILE_SITE_KEY', 'TURNSTILE_SECRET_KEY', 'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'FACEBOOK_APP_ID', 'FACEBOOK_APP_SECRET', 'APPLE_CLIENT_ID', 'APPLE_TEAM_ID', 'APPLE_KEY_ID', 'APPLE_PRIVATE_KEY', 'PAYMENTO_API_KEY', 'PAYMENTO_SECRET_KEY'])
    {
        if (!file_exists(self::$envFile)) {
            Response::error(".env file not found", 500);
        }

        $lines = file(self::$envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $settings = [];

        // Initialize all requested keys as false (not found/empty)
        foreach ($keyNames as $keyName) {
            $settings[$keyName] = false;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            
            // Skip comments and empty lines
            if (empty($line) || $line[0] === '#') {
                continue;
            }

            if (strpos($line, '=') !== false) {
                [$key, $value] = explode('=', $line, 2);
                
                // Check if this key is in our list of keys to fetch
                if (in_array($key, $keyNames)) {
                    // Return true if key has a non-empty value, false if empty
                    $settings[$key] = !empty(trim($value));
                }
            }
        }

        return $settings;
    }

    // Write a single validated key to .env without emitting HTTP Response
    public static function setEnvValue(string $envKey, string $value): bool
    {
        if (!preg_match('/^[A-Z0-9_]+$/', $envKey)) {
            return false;
        }
        if (!file_exists(self::$envFile)) {
            return false;
        }

        $env = file_get_contents(self::$envFile);
        if ($env === false) {
            return false;
        }

        $cleanVal = str_replace(["\r", "\n"], '', trim($value));
        $quotedKey = preg_quote($envKey, '/');

        if (preg_match("/^{$quotedKey}=[^\r\n]*/m", $env)) {
            $env = preg_replace_callback("/^{$quotedKey}=[^\r\n]*/m", function () use ($envKey, $cleanVal) {
                return $envKey . '=' . $cleanVal;
            }, $env);
        } else {
            $env = rtrim($env, "\r\n") . "\n" . $envKey . '=' . $cleanVal . "\n";
        }

        if (file_put_contents(self::$envFile, $env) === false) {
            return false;
        }

        $_ENV[$envKey] = $cleanVal;
        putenv($envKey . '=' . $cleanVal);
        return true;
    }

    // Update API keys in .env - input key names should match ENV key names exactly
    public static function updateApiKeys($input)
    {
        if (!file_exists(self::$envFile)) {
            Response::error(".env file not found", 500);
        }

        $env = file_get_contents(self::$envFile);

        // Update each key in the input - input names match ENV names exactly
        foreach ($input as $envKey => $value) {
            if (!preg_match('/^[A-Z0-9_]+$/', (string)$envKey)) {
                continue;
            }
            $cleanVal = str_replace(["\r", "\n"], '', trim((string)$value));
            $quotedKey = preg_quote((string)$envKey, '/');

            // Replace or add the key safely (prevents $ / \ backreference corruption on secrets)
            if (preg_match("/^{$quotedKey}=[^\r\n]*/m", $env)) {
                $env = preg_replace_callback("/^{$quotedKey}=[^\r\n]*/m", function () use ($envKey, $cleanVal) {
                    return $envKey . '=' . $cleanVal;
                }, $env);
            } else {
                $env = rtrim($env, "\r\n") . "\n" . $envKey . '=' . $cleanVal . "\n";
            }
        }

        if (file_put_contents(self::$envFile, $env) === false) {
            Response::error("Failed to write to .env file", 500);
        }

        // Return updated settings - get the keys that were just updated
        $updatedKeys = array_keys($input);
        $updatedSettings = self::getApiKeys();
        Response::success($updatedSettings);
    }
}
?>
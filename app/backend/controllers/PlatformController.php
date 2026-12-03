<?php

use Core\SanitizationService;

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../services/PlatformService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class PlatformController {

    public static function getSettings() {
        PlatformService::getPlatformSettings();
    }

    public static function getPlatformData() {
        $platformData = PlatformService::fetchAllSettings();
        Response::success($platformData);
    }

    public static function updateSettings()
    {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);

        if (!is_array($input) || empty($input)) {
            Response::error('No platform settings provided', 422);
        }

        // Get allowed keys from DB
        $allowedKeys = array_keys(PlatformService::fetchAllSettings());
        foreach (['crypto_payment_system', 'andy_ai_enabled', 'andy_guest_enabled', 'andy_nudges_enabled', 'cfds_enabled'] as $extraKey) {
            if (!in_array($extraKey, $allowedKeys, true)) {
                $allowedKeys[] = $extraKey;
            }
        }

        if (isset($input['crypto_payment_system']) && !in_array($input['crypto_payment_system'], ['manual', 'paymento'], true)) {
            Response::error('Invalid crypto payment system. Allowed: manual, paymento.', 422);
        }

        if (isset($input['cfds_enabled'])) {
            if (is_bool($input['cfds_enabled'])) {
                $input['cfds_enabled'] = $input['cfds_enabled'] ? '1' : '0';
            } else {
                $rawCfds = strtolower(trim((string)$input['cfds_enabled']));
                if (in_array($rawCfds, ['1', 'true', 'yes', 'on'], true)) {
                    $input['cfds_enabled'] = '1';
                } elseif (in_array($rawCfds, ['0', 'false', 'no', 'off'], true)) {
                    $input['cfds_enabled'] = '0';
                } else {
                    Response::error('Invalid cfds_enabled value. Allowed: 0 or 1.', 422);
                }
            }
        }

        // Build rules only for known keys
        $rules = [];
        foreach ($allowedKeys as $key) {
            if (isset($input[$key])) {
                $rules[$key] = 'required|stringOrNumeric';
            }
        }

        if (empty($rules)) {
            Response::error('No valid platform keys found to update', 422);
        }

        $validator = new Validator();
        $input_errors = $validator::validate($input, $rules);

        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        PlatformService::updateSettings($input);
    }
}



?>
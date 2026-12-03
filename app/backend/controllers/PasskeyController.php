<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../services/PasskeyService.php';
require_once __DIR__ . '/../core/response.php';

class PasskeyController
{
    public static function listPasskeys(int $userId): void
    {
        PasskeyService::getUserPasskeys($userId);
    }

    public static function sendOtp(int $userId): void
    {
        PasskeyService::sendRegistrationOtp($userId);
    }

    public static function verifyOtp(int $userId): void
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $otp = isset($rawInput['otp']) ? trim((string)$rawInput['otp']) : '';

        if (empty($otp) || !preg_match('/^\d{6}$/', $otp)) {
            Response::error('Please enter a valid 6-digit verification code', 422);
        }

        PasskeyService::verifyRegistrationOtp($userId, $otp);
    }

    public static function registerOptions(int $userId): void
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $setupToken = isset($rawInput['passkey_setup_token']) ? trim((string)$rawInput['passkey_setup_token']) : '';
        $rpId = isset($rawInput['rp_id']) ? trim((string)$rawInput['rp_id']) : null;

        if (empty($setupToken)) {
            Response::error('OTP verification is required before registering a passkey', 401);
        }

        PasskeyService::getRegistrationOptions($userId, $setupToken, $rpId);
    }

    public static function registerVerify(int $userId): void
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        PasskeyService::verifyRegistration($userId, $rawInput);
    }

    public static function deletePasskey(int $userId): void
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $passkeyId = isset($rawInput['id']) ? (int)$rawInput['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : 0);

        if ($passkeyId <= 0) {
            Response::error('Passkey ID is required', 422);
        }

        PasskeyService::deleteUserPasskey($userId, $passkeyId);
    }
}

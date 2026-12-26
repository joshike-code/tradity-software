<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);


use Core\SanitizationService;
use Core\InputData;

require_once __DIR__ . '/../services/PaymentWalletsService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class PaymentWalletsController {

    public static function getWallets(bool $forUser = false, bool $redactAddresses = false, ?string $kycError = null) {
        PaymentWalletsService::getAllWallets(false, $forUser, $redactAddresses, $kycError);
    }

    public static function getSelectWallet($id) {
        $wallet = PaymentWalletsService::getWalletById($id);
        Response::success($wallet);
    }

    public static function deleteWallet($id) {
        PaymentWalletsService::deleteWallet($id);
    }

    public static function createWallet() {
        PaymentWalletsService::createWallet([]);
    }

    public static function updateWallet($id) {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);

        if (!is_array($input) || empty($input)) {
            Response::error('No wallet fields provided to update.', 422);
        }

        $rules = [];
        if (array_key_exists('min_amount', $input)) {
            $rules['min_amount'] = 'required|float';
        }
        if (array_key_exists('arrival_time', $input)) {
            $rules['arrival_time'] = 'null|string';
        }
        if (array_key_exists('address', $input)) {
            $rules['address'] = 'null|string';
        }

        if (!empty($rules)) {
            $input_errors = Validator::validate($input, $rules);
            if (!empty($input_errors)) {
                Response::error(['validation_errors' => $input_errors], 422);
            }
        }

        PaymentWalletsService::updateWallet($id, $input);
    }

}


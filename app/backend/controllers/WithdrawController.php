<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);


use Core\SanitizationService;

require_once __DIR__ . '/../services/WithdrawService.php';
require_once __DIR__ . '/../services/KycService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class WithdrawController {

    public static function getPendingWithdrawals() {
       WithdrawService::getPendingWithdrawals();
    }

    public static function getSelectPendingWithdrawals($id) {
       $select_withdrawal = WithdrawService::getPendingWithdrawalById($id);
       Response::success($select_withdrawal);
    }

    public static function updateWithdrawalStatus($id, $action) {
        if($action === 'approve') {
            WithdrawService::approveWithdrawal($id);
        } else {
            WithdrawService::declineWithdrawal($id);
        }
    }

    public static function createCryptoWithdrawal($user_id, $method) {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);
        
        // Validate Input
        $rules = [
            'amount' => 'required|float',
            'coin' => 'required|string',
            'network' => 'required|string',
            'address' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if(!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        $kycStatus = KycService::checkUserKycPermission('withdrawal', $user_id);
        if(!$kycStatus['has_access']) {
            Response::error($kycStatus['error_message'] ?? 'KYC verification required', 403);
        }

        WithdrawService::createWithdrawal($user_id, $input, $method);
    }

    public static function createBankWithdrawal($user_id, $method) {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);
        
        // Validate Input: User submits Bank Name, Account Number, IFSC Code/SWIFT, Account Name
        $rules = [
            'amount'         => 'required|float',
            'bank_name'      => 'required|string',
            'account_name'   => 'required|string',
            'account_number' => 'required|stringOrNumeric',
            'ifsc_code'      => 'required|stringOrNumeric',
            'branch'         => 'null|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if(!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        $kycStatus = KycService::checkUserKycPermission('withdrawal', $user_id);
        if(!$kycStatus['has_access']) {
            Response::error($kycStatus['error_message'] ?? 'KYC verification required', 403);
        }

        WithdrawService::createWithdrawal($user_id, $input, $method);
    }

    public static function createUpiWithdrawal($user_id, $method) {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);
        
        $rules = [
            'amount' => 'required|float',
            'upi_id' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if(!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        $kycStatus = KycService::checkUserKycPermission('withdrawal', $user_id);
        if(!$kycStatus['has_access']) {
            Response::error($kycStatus['error_message'] ?? 'KYC verification required', 403);
        }

        WithdrawService::createWithdrawal($user_id, $input, $method);
    }

    public static function createPayPalWithdrawal($user_id, $method) {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);

        if (empty($input['account_number']) && !empty($input['paypal_email'])) {
            $input['account_number'] = $input['paypal_email'];
        }

        $rules = [
            'amount' => 'required|float',
            'account_number' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if(!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        $kycStatus = KycService::checkUserKycPermission('withdrawal', $user_id);
        if(!$kycStatus['has_access']) {
            Response::error($kycStatus['error_message'] ?? 'KYC verification required', 403);
        }

        WithdrawService::createWithdrawal($user_id, $input, $method);
    }

    public static function createGatewayWithdrawal($user_id, $method) {
        $rawInput = json_decode(file_get_contents("php://input"), true);
        $input = SanitizationService::sanitize($rawInput);

        if ($method === 'skrill1tap') {
            Response::error('Skrill 1-Tap does not support withdrawals.', 400);
        }

        if (empty($input['account_number']) && !empty($input['email'])) {
            $input['account_number'] = $input['email'];
        }

        $rules = ['amount' => 'required|float'];
        if ($method === 'pol') {
            $rules['address'] = 'required|string';
        } elseif ($method === 'paystack') {
            $rules['bank_name']      = 'required|string';
            $rules['account_name']   = 'required|string';
            $rules['account_number'] = 'required|stringOrNumeric';
            $rules['ifsc_code']      = 'required|stringOrNumeric';
        } elseif ($method === 'card') {
            $rules['account_name']   = 'required|string';
            $rules['account_number'] = 'required|stringOrNumeric';
        } else {
            $rules['account_number'] = 'required|string';
        }

        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        $kycStatus = KycService::checkUserKycPermission('withdrawal', $user_id);
        if (!$kycStatus['has_access']) {
            Response::error($kycStatus['error_message'] ?? 'KYC verification required', 403);
        }

        WithdrawService::createWithdrawal($user_id, $input, $method);
    }
}


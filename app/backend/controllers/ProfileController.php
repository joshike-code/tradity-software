<?php

use Core\SanitizationService;

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../services/ProfileService.php';
require_once __DIR__ . '/../services/TradeAccountService.php';
require_once __DIR__ . '/../services/UserService.php';
require_once __DIR__ . '/../services/KycService.php';
require_once __DIR__ . '/../services/NotificationService.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

class ProfileController
{
    public static function getUserProfile($user_id)
    {
        $response = ProfileService::getUserProfile($user_id);
        Response::success($response);
    }

    private static function respondWithUpdatedProfile(int $user_id): void
    {
        $account = ProfileService::getUserProfile($user_id);
        $userData = UserService::getUserById($user_id);
        Response::success([
            'account' => $account,
            'user' => $userData,
        ]);
    }

    public static function updatePersonalDetails($user_id)
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $input = SanitizationService::sanitize($rawInput);

        $rules = [
            'fname' => 'required|string',
            'lname' => 'required|string',
            'gender' => 'required|string',
            'dob' => 'required|stringOrNumeric',
            'country_of_birth' => 'required|string',
            'citizenship' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        ProfileService::updatePersonalDetails((int)$user_id, $input);
        self::respondWithUpdatedProfile((int)$user_id);
    }

    public static function updateHomeAddress($user_id)
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $input = SanitizationService::sanitize($rawInput);

        $rules = [
            'street' => 'required|stringOrNumeric',
            'city' => 'required|string',
            'state' => 'required|stringOrNumeric',
            'postal' => 'required|stringOrNumeric',
            'country' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        ProfileService::updateHomeAddress((int)$user_id, $input);
        self::respondWithUpdatedProfile((int)$user_id);
    }

    public static function updateAdditionalInfo($user_id)
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $input = SanitizationService::sanitize($rawInput);

        $rules = [
            'account_opening_reason' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        ProfileService::updateAdditionalInfo((int)$user_id, $input);
        self::respondWithUpdatedProfile((int)$user_id);
    }

    public static function updateTaxInfo($user_id)
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $input = SanitizationService::sanitize($rawInput);
        $hasTax = strtolower(trim((string)($input['has_tax'] ?? '')));

        if (!in_array($hasTax, ['yes', 'no'], true)) {
            Response::error(['validation_errors' => ['has_tax' => ['Please select whether you have tax details to provide.']]], 422);
        }

        if ($hasTax === 'yes') {
            $rules = [
                'tax_country' => 'required|string',
                'tax_id' => 'required|stringOrNumeric',
            ];
        } else {
            $rules = [
                'no_tin_reason' => 'required|string',
            ];
        }

        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        ProfileService::updateTaxInfo((int)$user_id, $input);
        NotificationService::sendTaxInfoSubmittedNotification((int)$user_id);
        self::respondWithUpdatedProfile((int)$user_id);
    }

    public static function updateFinancialAssessment($user_id)
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $input = SanitizationService::sanitize($rawInput);

        $rules = [
            'employment_status' => 'required|string',
            'occupation' => 'required|string',
            'industry' => 'required|string',
            'source_of_funds' => 'required|string',
            'source_of_wealth' => 'required|string',
            'annual_income' => 'required|string',
            'net_worth' => 'required|string',
            'annual_investment' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        $prevSummary = KycService::getUserKycSummary((int)$user_id);
        $wasCompleted = !empty($prevSummary['financial_assessment_completed']);

        ProfileService::updateFinancialAssessment((int)$user_id, $input);
        NotificationService::sendFinancialAssessmentCompletedNotification((int)$user_id, $wasCompleted);
        self::respondWithUpdatedProfile((int)$user_id);
    }

    public static function updatePhone($user_id)
    {
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $input = SanitizationService::sanitize($rawInput);

        $rules = [
            'phone' => 'required|stringOrNumeric',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        ProfileService::updatePhone((int)$user_id, $input);
        NotificationService::sendPhoneUpdatedNotification((int)$user_id);
        self::respondWithUpdatedProfile((int)$user_id);
    }

    public static function completeBasicKyc($user_id)
    {
        $uid = (int)$user_id;
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $input = SanitizationService::sanitize($rawInput);

        $rules = [
            'fname' => 'required|string',
            'lname' => 'required|string',
            'gender' => 'required|string',
            'dob' => 'required|stringOrNumeric',
            'country_of_birth' => 'required|string',
            'citizenship' => 'required|string',
            'account_opening_reason' => 'required|string',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        $prevSummary = KycService::getUserKycSummary($uid);
        $wasCompleted = !empty($prevSummary['basic_kyc_completed']);

        ProfileService::completeBasicKyc($uid, $input);

        // Create Real CFDs trade account if user does not already have one (Real Options is created on switch or transfer)
        $existingAccounts = TradeAccountService::getUserAccounts($uid);
        $realAccount = null;
        foreach ($existingAccounts as $acc) {
            if (($acc['type'] ?? '') === 'real' && ($acc['service'] ?? 'cfds') === 'cfds') {
                $realAccount = $acc;
                break;
            }
        }
        if (!$realAccount) {
            $realAccount = TradeAccountService::createAccount($uid, 'real', '0', 'cfds');
            TradeAccountService::switchCurrentAccount($uid, $realAccount['id_hash']);
        }

        if (!$wasCompleted) {
            NotificationService::sendBasicKycCompletedNotification($uid);
        }

        $account = ProfileService::getUserProfile($uid);
        $trade_accounts = TradeAccountService::getUserAccounts($uid);
        $userData = UserService::getUserById($uid);

        Response::success([
            'account' => $account,
            'balance' => $realAccount['balance'] ?? 0,
            'trade_account' => $realAccount,
            'trade_accounts' => $trade_accounts,
            'user' => $userData,
        ]);
    }

    public static function submitPoi($user_id)
    {
        $uid = (int)$user_id;
        $rawInput = json_decode(file_get_contents("php://input"), true);
        if (!is_array($rawInput)) {
            $rawInput = [];
        }

        // Sanitize text metadata only; preserve raw base64 images
        $meta = SanitizationService::sanitize([
            'country' => isset($rawInput['country']) ? (string)$rawInput['country'] : '',
            'id_type' => isset($rawInput['id_type']) ? (string)$rawInput['id_type'] : '',
        ]);

        $payload = [
            'country' => (string)($meta['country'] ?? ''),
            'id_type' => (string)($meta['id_type'] ?? ''),
            'front_image' => $rawInput['front_image'] ?? null,
            'back_image' => $rawInput['back_image'] ?? null,
            'selfie_image' => $rawInput['selfie_image'] ?? null,
        ];

        ProfileService::submitPoi($uid, $payload);
        NotificationService::sendVerificationSubmittedNotification($uid, 'poi');
        self::respondWithUpdatedProfile($uid);
    }

    public static function submitPoa($user_id)
    {
        $uid = (int)$user_id;
        $rawInput = json_decode(file_get_contents("php://input"), true) ?? [];
        $input = SanitizationService::sanitize($rawInput);

        $rules = [
            'address' => 'required|stringOrNumeric',
        ];
        $input_errors = Validator::validate($input, $rules);
        if (!empty($input_errors)) {
            Response::error(['validation_errors' => $input_errors], 422);
        }

        ProfileService::submitPoa($uid, $input);
        NotificationService::sendVerificationSubmittedNotification($uid, 'poa');
        self::respondWithUpdatedProfile($uid);
    }

    public static function getUserProfileById($profile_user_id)
    {
        $profile = ProfileService::getUserProfile($profile_user_id);
        Response::success($profile);
    }

    public static function getAllUserProfiles()
    {
        ProfileService::getAllUserProfiles();
    }

    public static function searchUsersByName($name)
    {
        ProfileService::searchUsersByName($name);
    }
}

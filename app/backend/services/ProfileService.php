<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../services/KycService.php';

class ProfileService
{
    public static function getUserProfile($user_id)
    {
        try {
            KycService::ensureV2Schema();
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                SELECT
                    id,
                    email,
                    fname,
                    lname,
                    ref_code,
                    gender,
                    dob,
                    country_of_birth,
                    citizenship,
                    phone,
                    street,
                    city,
                    state,
                    postal,
                    country,
                    account_opening_reason,
                    terms_accepted,
                    terms_accepted_at,
                    basic_kyc_completed,
                    basic_kyc_completed_at,
                    poi_country,
                    poi_type,
                    poi_front_image,
                    poi_back_image,
                    poi_selfie_image,
                    poi_status,
                    poi_submitted_at,
                    poi_reject_reason,
                    poa_method,
                    poa_address,
                    poa_latitude,
                    poa_longitude,
                    poa_status,
                    poa_submitted_at,
                    poa_reject_reason,
                    employment_status,
                    occupation,
                    industry,
                    source_of_funds,
                    source_of_wealth,
                    annual_income,
                    net_worth,
                    annual_investment,
                    financial_assessment_completed,
                    has_tax,
                    tax_country,
                    tax_id,
                    no_tin_reason,
                    tax_info_filled,
                    tax_info_required,
                    tax_info_requested_at,
                    current_account,
                    date_registered
                FROM users
                WHERE id = ?
            ");
            $uid = (int)$user_id;
            $stmt->bind_param("i", $uid);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                Response::error('User not found', 404);
                return null;
            }

            $user = $result->fetch_assoc();
            $stmt->close();

            $user['terms_accepted'] = (bool)($user['terms_accepted'] ?? false);
            $user['basic_kyc_completed'] = (bool)($user['basic_kyc_completed'] ?? false);
            $user['financial_assessment_completed'] = (bool)($user['financial_assessment_completed'] ?? false);
            $user['tax_info_filled'] = (bool)($user['tax_info_filled'] ?? false);
            $user['tax_info_required'] = (bool)($user['tax_info_required'] ?? false);
            $user['kyc'] = KycService::getUserKycSummary($uid);

            return $user;
        } catch (Exception $e) {
            error_log("ProfileService::getUserProfile - " . $e->getMessage());
            Response::error('Failed to retrieve user profile', 500);
            return null;
        }
    }

    public static function updatePersonalDetails(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();

        $lockStmt = $conn->prepare("SELECT poi_status FROM users WHERE id = ?");
        $lockStmt->bind_param("i", $user_id);
        $lockStmt->execute();
        $row = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();

        if (!$row) {
            Response::error('User not found', 404);
        }
        if (($row['poi_status'] ?? 'unverified') === 'verified') {
            Response::error('Personal details are locked after identity verification. Contact support via live chat to update.', 403);
        }

        $fname = trim((string)($input['fname'] ?? ''));
        $lname = trim((string)($input['lname'] ?? ''));
        $gender = trim((string)($input['gender'] ?? ''));
        $dob = trim((string)($input['dob'] ?? ''));
        $countryOfBirth = trim((string)($input['country_of_birth'] ?? ''));
        $citizenship = trim((string)($input['citizenship'] ?? ''));

        $stmt = $conn->prepare("
            UPDATE users
            SET fname = ?, lname = ?, gender = ?, dob = ?, country_of_birth = ?, citizenship = ?
            WHERE id = ?
        ");
        $stmt->bind_param("ssssssi", $fname, $lname, $gender, $dob, $countryOfBirth, $citizenship, $user_id);

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to update personal details', 500);
        }
        $stmt->close();
        return true;
    }

    public static function updateHomeAddress(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();

        $lockStmt = $conn->prepare("SELECT poa_status FROM users WHERE id = ?");
        $lockStmt->bind_param("i", $user_id);
        $lockStmt->execute();
        $row = $lockStmt->get_result()->fetch_assoc();
        $lockStmt->close();

        if (!$row) {
            Response::error('User not found', 404);
        }
        if (($row['poa_status'] ?? 'unverified') === 'verified') {
            Response::error('Home address is locked after address verification. Contact support via live chat to update.', 403);
        }

        $street = trim((string)($input['street'] ?? ''));
        $city = trim((string)($input['city'] ?? ''));
        $state = trim((string)($input['state'] ?? ''));
        $postal = trim((string)($input['postal'] ?? ''));
        $country = trim((string)($input['country'] ?? ''));

        $stmt = $conn->prepare("
            UPDATE users
            SET street = ?, city = ?, state = ?, postal = ?, country = ?
            WHERE id = ?
        ");
        $stmt->bind_param("sssssi", $street, $city, $state, $postal, $country, $user_id);

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to update home address', 500);
        }
        $stmt->close();
        return true;
    }

    public static function updateAdditionalInfo(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();
        $reason = trim((string)($input['account_opening_reason'] ?? ''));

        $stmt = $conn->prepare("UPDATE users SET account_opening_reason = ? WHERE id = ?");
        $stmt->bind_param("si", $reason, $user_id);
        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to update additional information', 500);
        }
        $stmt->close();
        return true;
    }

    public static function updateTaxInfo(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();
        $hasTax = strtolower(trim((string)($input['has_tax'] ?? '')));

        if ($hasTax === 'yes') {
            $taxCountry = trim((string)($input['tax_country'] ?? ''));
            $taxId = trim((string)($input['tax_id'] ?? ''));
            $stmt = $conn->prepare("
                UPDATE users
                SET has_tax = 'yes', tax_country = ?, tax_id = ?, no_tin_reason = NULL, tax_info_filled = 1
                WHERE id = ?
            ");
            $stmt->bind_param("ssi", $taxCountry, $taxId, $user_id);
        } else {
            $noTinReason = trim((string)($input['no_tin_reason'] ?? ''));
            $stmt = $conn->prepare("
                UPDATE users
                SET has_tax = 'no', tax_country = NULL, tax_id = NULL, no_tin_reason = ?, tax_info_filled = 1
                WHERE id = ?
            ");
            $stmt->bind_param("si", $noTinReason, $user_id);
        }

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to save tax information', 500);
        }
        $stmt->close();
        try {
            require_once __DIR__ . '/TelegramService.php';
            TelegramService::notifyUserAction('users', 'Tax Info Submitted', "Has Tax ID: {$hasTax}", $user_id);
        } catch (\Throwable $e) {}
        return true;
    }

    public static function updateFinancialAssessment(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();

        $employment = trim((string)($input['employment_status'] ?? ''));
        $occupation = trim((string)($input['occupation'] ?? ''));
        $industry = trim((string)($input['industry'] ?? ''));
        $sourceOfFunds = trim((string)($input['source_of_funds'] ?? ''));
        $sourceOfWealth = trim((string)($input['source_of_wealth'] ?? ''));
        $annualIncome = trim((string)($input['annual_income'] ?? ''));
        $netWorth = trim((string)($input['net_worth'] ?? ''));
        $annualInvestment = trim((string)($input['annual_investment'] ?? ''));

        $stmt = $conn->prepare("
            UPDATE users
            SET
                employment_status = ?,
                occupation = ?,
                industry = ?,
                source_of_funds = ?,
                source_of_wealth = ?,
                annual_income = ?,
                net_worth = ?,
                annual_investment = ?,
                financial_assessment_completed = 1
            WHERE id = ?
        ");
        $stmt->bind_param(
            "ssssssssi",
            $employment,
            $occupation,
            $industry,
            $sourceOfFunds,
            $sourceOfWealth,
            $annualIncome,
            $netWorth,
            $annualInvestment,
            $user_id
        );

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to save financial assessment', 500);
        }
        $stmt->close();
        try {
            require_once __DIR__ . '/TelegramService.php';
            TelegramService::notifyUserAction('users', 'Financial Assessment Completed', "Employment: {$employment}\nIncome: {$annualIncome}", $user_id);
        } catch (\Throwable $e) {}
        return true;
    }

    public static function updatePhone(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();
        $phone = trim((string)($input['phone'] ?? ''));

        $stmt = $conn->prepare("UPDATE users SET phone = ? WHERE id = ?");
        $stmt->bind_param("si", $phone, $user_id);
        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to update phone number', 500);
        }
        $stmt->close();
        return true;
    }

    public static function completeBasicKyc(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();

        $fname = trim((string)($input['fname'] ?? ''));
        $lname = trim((string)($input['lname'] ?? ''));
        $gender = trim((string)($input['gender'] ?? ''));
        $dob = trim((string)($input['dob'] ?? ''));
        $countryOfBirth = trim((string)($input['country_of_birth'] ?? ''));
        $citizenship = trim((string)($input['citizenship'] ?? ''));
        $reason = trim((string)($input['account_opening_reason'] ?? ''));

        $fields = [
            'fname = ?',
            'lname = ?',
            'gender = ?',
            'dob = ?',
            'country_of_birth = ?',
            'citizenship = ?',
            'account_opening_reason = ?',
            'terms_accepted = 1',
            'terms_accepted_at = COALESCE(terms_accepted_at, NOW())',
            'basic_kyc_completed = 1',
            'basic_kyc_completed_at = COALESCE(basic_kyc_completed_at, NOW())',
        ];
        $values = [$fname, $lname, $gender, $dob, $countryOfBirth, $citizenship, $reason];
        $types = 'sssssss';

        $optionalStringFields = ['phone', 'street', 'city', 'state', 'postal', 'country'];
        foreach ($optionalStringFields as $col) {
            if (isset($input[$col]) && trim((string)$input[$col]) !== '') {
                $fields[] = "$col = ?";
                $values[] = trim((string)$input[$col]);
                $types .= 's';
            }
        }

        $values[] = $user_id;
        $types .= 'i';

        $sql = "UPDATE users SET " . implode(', ', $fields) . " WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param($types, ...$values);

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to complete basic KYC', 500);
        }
        $stmt->close();
        try {
            require_once __DIR__ . '/TelegramService.php';
            TelegramService::notifyUserAction('users', 'Basic KYC Completed', "Name: {$fname} {$lname}\nCitizenship: {$citizenship}", $user_id);
        } catch (\Throwable $e) {}
        return true;
    }

    private static function saveBase64KycImage(?string $fileData, int $user_id, string $prefix): ?string
    {
        if (!$fileData || !is_string($fileData)) {
            return null;
        }
        $trimmed = trim($fileData);
        if ($trimmed === '') {
            return null;
        }

        if (!preg_match('/^data:(image\/(?:jpeg|jpg|png|webp));base64,(.+)$/is', $trimmed, $matches)) {
            Response::error("Invalid base64 image format for {$prefix}. Only JPG, PNG, and WEBP images are allowed.", 400);
            return null;
        }

        $mimeType = strtolower($matches[1]);
        $base64Data = preg_replace('/\s+/', '', $matches[2]);
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        $ext = $extMap[$mimeType] ?? 'jpg';

        $binary = base64_decode($base64Data, true);
        if ($binary === false) {
            Response::error("Invalid image encoding for {$prefix}.", 400);
            return null;
        }

        if (strlen($binary) > 8 * 1024 * 1024) {
            Response::error("Image too large for {$prefix}. Maximum size is 8MB.", 400);
            return null;
        }

        $uploadDir = __DIR__ . '/../uploads/kyc/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $filename = 'poi_' . $prefix . '_' . $user_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $fullPath = $uploadDir . $filename;
        $relativePath = 'uploads/kyc/' . $filename;

        if (file_put_contents($fullPath, $binary) === false) {
            Response::error("Failed to save uploaded {$prefix} image.", 500);
            return null;
        }

        return $relativePath;
    }

    public static function submitPoi(int $user_id, array $rawInput): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();

        $country = trim((string)($rawInput['country'] ?? ''));
        $idType = trim((string)($rawInput['id_type'] ?? ''));
        $frontRaw = $rawInput['front_image'] ?? null;
        $backRaw = $rawInput['back_image'] ?? null;
        $selfieRaw = $rawInput['selfie_image'] ?? null;

        if ($country === '' || $idType === '') {
            Response::error('Issuing country and ID type are required.', 422);
        }
        if (empty($frontRaw) || empty($selfieRaw)) {
            Response::error('Front ID photo and selfie photo are required.', 422);
        }

        $frontPath = self::saveBase64KycImage($frontRaw, $user_id, 'front');
        $backPath = !empty($backRaw) ? self::saveBase64KycImage($backRaw, $user_id, 'back') : null;
        $selfiePath = self::saveBase64KycImage($selfieRaw, $user_id, 'selfie');

        $stmt = $conn->prepare("
            UPDATE users
            SET
                poi_country = ?,
                poi_type = ?,
                poi_front_image = ?,
                poi_back_image = ?,
                poi_selfie_image = ?,
                poi_status = 'unverified',
                poi_submitted_at = NOW(),
                poi_reject_reason = NULL
            WHERE id = ?
        ");
        $stmt->bind_param("sssssi", $country, $idType, $frontPath, $backPath, $selfiePath, $user_id);

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to submit proof of identity.', 500);
        }
        $stmt->close();
        try {
            require_once __DIR__ . '/TelegramService.php';
            TelegramService::notifyUserAction('users', 'Proof of Identity (POI) Submitted', "Country: {$country}\nID Type: {$idType}", $user_id);
        } catch (\Throwable $e) {}
        return true;
    }

    public static function submitPoa(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();

        $method = trim((string)($input['method'] ?? 'gps'));
        $address = trim((string)($input['address'] ?? ''));
        $latitude = isset($input['latitude']) && $input['latitude'] !== '' ? (string)$input['latitude'] : null;
        $longitude = isset($input['longitude']) && $input['longitude'] !== '' ? (string)$input['longitude'] : null;

        if ($address === '') {
            Response::error('Verified address is required.', 422);
        }

        $fields = [
            'poa_method = ?',
            'poa_address = ?',
            'poa_latitude = ?',
            'poa_longitude = ?',
            "poa_status = 'unverified'",
            'poa_submitted_at = NOW()',
            'poa_reject_reason = NULL',
        ];
        $values = [$method, $address, $latitude, $longitude];
        $types = 'ssss';

        foreach (['street', 'city', 'state', 'postal', 'country'] as $col) {
            if (isset($input[$col]) && trim((string)$input[$col]) !== '') {
                $fields[] = "$col = ?";
                $values[] = trim((string)$input[$col]);
                $types .= 's';
            }
        }

        $values[] = $user_id;
        $types .= 'i';

        $sql = "UPDATE users SET " . implode(', ', $fields) . " WHERE id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param($types, ...$values);

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to submit proof of address.', 500);
        }
        $stmt->close();
        try {
            require_once __DIR__ . '/TelegramService.php';
            TelegramService::notifyUserAction('users', 'Proof of Address (POA) Submitted', "Method: {$method}\nAddress: {$address}", $user_id);
        } catch (\Throwable $e) {}
        return true;
    }

    public static function getAllUserProfiles()
    {
        try {
            KycService::ensureV2Schema();
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                SELECT id, email, fname, lname, country, phone, basic_kyc_completed, poi_status, poa_status, financial_assessment_completed, current_account, date_registered
                FROM users
                WHERE role = 'user'
                ORDER BY date_registered DESC
            ");
            $stmt->execute();
            $result = $stmt->get_result();

            $profiles = [];
            while ($row = $result->fetch_assoc()) {
                $profiles[] = $row;
            }
            $stmt->close();

            Response::success($profiles);
        } catch (Exception $e) {
            error_log("ProfileService::getAllUserProfiles - " . $e->getMessage());
            Response::error('Failed to retrieve user profiles', 500);
        }
    }

    public static function searchUsersByName($name)
    {
        try {
            $conn = Database::getConnection();
            $stmt = $conn->prepare("
                SELECT id, email, fname, lname, country, phone
                FROM users
                WHERE (fname LIKE ? OR lname LIKE ? OR email LIKE ?) AND role = 'user'
                ORDER BY fname ASC
            ");
            $search_term = "%{$name}%";
            $stmt->bind_param("sss", $search_term, $search_term, $search_term);
            $stmt->execute();
            $result = $stmt->get_result();

            $profiles = [];
            while ($row = $result->fetch_assoc()) {
                $profiles[] = $row;
            }
            $stmt->close();

            Response::success($profiles);
        } catch (Exception $e) {
            error_log("ProfileService::searchUsersByName - " . $e->getMessage());
            Response::error('Failed to search user profiles', 500);
        }
    }
}

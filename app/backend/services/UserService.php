<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/jwt_utils.php';
require_once __DIR__ . '/../services/OtpService.php';
require_once __DIR__ . '/../services/MailService.php';
require_once __DIR__ . '/../services/TradeAccountService.php';
require_once __DIR__ . '/../services/ActivityService.php';
require_once __DIR__ . '/../services/KycService.php';
require_once __DIR__ . '/../services/OnlineActivityService.php';
require_once __DIR__ . '/../services/PlatformService.php';
require_once __DIR__ . '/../services/NotificationService.php';
require_once __DIR__ . '/../services/PasskeyService.php';
require_once __DIR__ . '/../services/PlanService.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/Validator.php';

use Core\SanitizationService;

class UserService
{

    // Option 1: Login with password
    public static function loginWithPassword(string $email, string $password) {
        try {
        
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT id, password, status, role, permissions FROM users WHERE email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $result = $stmt->get_result();
        
            // If the user is not found
            if ($result->num_rows === 0) {
                Response::error('Invalid credentials', 401);
            }
        
            // Fetch the user data
            $user = $result->fetch_assoc();

            if ($user['status'] === 'suspended') {
                Response::error('Account suspended', 403);
            }
            if ($user['status'] === 'closed') {
                Response::error('Account closed', 403);
            }

            // Verify the password
            if (!password_verify($password, $user['password'])) {
                Response::error('Invalid credentials', 401);
            }
        
            // Log successful login activity
            ActivityService::logActivitySilent($user['id'], [
                'action' => 'login',
                'status' => 'success'
            ]);
            
            $token = generate_jwt([
                'user_id' => $user['id'], 
                'role' => $user['role'], 
                'permissions' => $user['permissions'], 
                'exp' => time() + 3600
            ], 'base');

            if (class_exists('HookManager')) {
                HookManager::doAction('user.login.after', [
                    'user_id' => (int)$user['id'],
                    'email'   => $email,
                    'role'    => $user['role'],
                    'method'  => 'password',
                ]);
            }
            
            Response::success(['token' => $token]);
        
        } catch (Exception $e) {
            error_log("UserService::loginWithPassword - " . $e->getMessage());
            Response::error('An error occurred', 500);
        }
    }

    //  send OTP to email (secure: no user enumeration)
    public static function preLoginUser(string $email) {
        try {

            // Default superadmin
            if ($email === 'owner@traditi.com') {
                // Don't reveal account is suspended - just don't send OTP
                // Return generic success message
                usleep(rand(100000, 300000)); // Match timing
                Response::success('OTP sent. Check your email');
            }
        
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT id, role, status FROM users WHERE email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $result = $stmt->get_result();

            // SECURITY: Always return success to prevent user enumeration
            // But only send OTP if user actually exists
            if ($result->num_rows === 0) {
                // Add artificial delay to match timing of real OTP send
                usleep(rand(100000, 300000)); // 100-300ms delay
                
                // Return success even though email doesn't exist
                // This prevents attackers from knowing which emails are valid
                Response::success('OTP sent. Check your email');
            }
            
            // User exists - check if account is active
            $user = $result->fetch_assoc();
            
            if ($user['status'] === 'suspended' || $user['status'] === 'closed') {
                // Don't reveal account is suspended or closed - just don't send OTP
                // Return generic success message
                usleep(rand(100000, 300000)); // Match timing
                Response::success('OTP sent. Check your email');
            }

            // User exists and is active - send OTP
            $otp = OtpService::generateOtp($email);

            // Response::success(['message' => 'OTP sent', 'otp' => $otp]);
            if (!MailService::sendOtpEmail($email, $otp, 'login')) {
                // Log error but don't reveal to user
                error_log("Failed to send OTP to {$email}");
                Response::error('Failed to send OTP. Please try again', 500);
            }
            
            Response::success('OTP sent. Check your email');
        
        } catch (Exception $e) {
            error_log("UserService::preLoginUser - " . $e->getMessage());
            Response::error('An error occurred', 500);
        }
    }
    
    // Option 2: Login with OTP (after preLoginUser)
    public static function loginWithOtp(string $email, string $otp) {
        try {
            
            // Validate OTP first
            $validateOtp = OtpService::validateOtp($email, $otp);
            if (!$validateOtp) {
                Response::error('Invalid or expired OTP', 401);
            }
        
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT id, status, role, permissions FROM users WHERE email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $result = $stmt->get_result();
        
            // If the user is not found
            if ($result->num_rows === 0) {
                Response::error('User not found', 401);
            }
        
            // Fetch the user data
            $user = $result->fetch_assoc();

            if ($user['status'] === 'suspended') {
                Response::error('Account suspended', 403);
            }
            if ($user['status'] === 'closed') {
                Response::error('Account closed', 403);
            }
        
            // Log successful login activity
            ActivityService::logActivitySilent($user['id'], [
                'action' => 'login',
                'status' => 'success',
                'method' => 'otp'
            ]);
            
            $token = generate_jwt([
                'user_id' => $user['id'], 
                'role' => $user['role'], 
                'permissions' => $user['permissions'], 
                'exp' => time() + 3600
            ], 'base');

            if (class_exists('HookManager')) {
                HookManager::doAction('user.login.after', [
                    'user_id' => (int)$user['id'],
                    'email'   => $email,
                    'role'    => $user['role'],
                    'method'  => 'otp',
                ]);
            }
            
            Response::success(['token' => $token]);
        
        } catch (Exception $e) {
            error_log("UserService::loginWithOtp - " . $e->getMessage());
            Response::error('An error occurred', 500);
        }
    }

    // For Demo testing version of this software PLEASE DELETE LATER
    public static function loginAsDemoAdmin(string $email, string $password) {
        try {
        
            if($email !== 'owner@traditi.com' || $password !== 'Demo@1234') {
                Response::error('Invalid credentials', 401);
            }
            
            $token = generate_jwt([
                'user_id' => 1, 
                'role' => 'superadmin', 
                'permissions' => null, 
                'exp' => time() + 3600
            ], 'base');
            
            Response::success(['token' => $token]);
        
        } catch (Exception $e) {
            error_log("UserService::loginAsDemoAdmin - " . $e->getMessage());
            Response::error('An error occurred', 500);
        }
    }
    
    // Legacy method - kept for backward compatibility
    public static function loginUser(string $email, string $password, string $type) {
        try {

            if (empty($email) || empty($password)) {
                Response::error('Email and password are required', 400);
            }
        
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT id, password, status, role, permissions FROM users WHERE email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $result = $stmt->get_result();
        
            // If the user is not found
            if ($result->num_rows === 0) {
                Response::error('Invalid email', 401);
                exit;
            }
        
            // Fetch the user data
            $user = $result->fetch_assoc();

            if($user['status'] === 'suspended') {
                Response::error('User suspended', 400);
                exit;
            }
            if($user['status'] === 'closed') {
                Response::error('User account closed', 400);
                exit;
            }

            // Verify the password
            if (!password_verify($password, $user['password'])) {
                Response::error('Invalid password', 401);
                exit;
            }
        
            // Log successful login activity
            ActivityService::logActivitySilent($user['id'], [
                'action' => 'login',
                'status' => 'success'
            ]);
            
            $token = generate_jwt(['user_id' => $user['id'], 'role' => $user['role'], 'permissions' => $user['permissions'], 'exp' => time() + 3600], 'base');
            if (class_exists('HookManager')) {
                HookManager::doAction('user.login.after', [
                    'user_id' => (int)$user['id'],
                    'email'   => $email,
                    'role'    => $user['role'],
                    'method'  => 'legacy',
                ]);
            }
            Response::success(['token' => $token]);
        
        } catch (Exception $e) {
            error_log("UserService::loginUser - " . $e->getMessage());
            Response::error('An error occurred', 500);
        }
    }

    public static function preRegisterUser(array $input)
    {
        $conn = Database::getConnection();
        $email = $input['email'];

        // Check if email exists
        $stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result->num_rows > 0) {
            Response::error("Email already exists", 400);
        }

        // Generate OTP
        $otp = OtpService::generateOtp($email);

        // Response::success(['message' => 'OTP sent', 'otp' => $otp]);
        if (!MailService::sendOtpEmail($email, $otp, 'register')) {
            Response::error('Failed to send OTP email', 500);
        }
        Response::success('OTP Sent');
    }

    public static function verifyRegisterUser(array $input)
    {
        $conn = Database::getConnection();
        $email = $input['email'];
        $otp = $input['otp'];

        $validateOtp = OtpService::validateOtp($email, $otp);
        if(!$validateOtp) {
            Response::error('Invalid or expired OTP', 401);
        }

        Response::success('OTP Validated');
    }

    public static function registerUser(array $input)
    {
        session_start();
        $conn = Database::getConnection();

        $email = $input['email'];
        $otp = $input['otp'];
        $country = $input['country'];

        $validateOtp = OtpService::validateOtp($email, $otp);
        if(!$validateOtp) {
            Response::error('Invalid or expired OTP', 401);
        }

        $id = uniqid('usr_', true);
        $password = password_hash($input['password'], PASSWORD_DEFAULT);
        $fname = null;
        $lname = null;
        $role = 'user';

        // Generate unique referral code
        $ref_code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));

        $referred_by = $input['ref'] ?? null;
        if ($referred_by) {
            $checkRef = $conn->prepare("SELECT id FROM users WHERE ref_code = ?");
            $checkRef->bind_param("s", $referred_by);
            $checkRef->execute();
            $checkResult = $checkRef->get_result();
        
            if ($checkResult->num_rows === 0) {
                // No need to make noise
                // Response::error("Invalid referral code provided", 400);
                $referred_by = null;
            }
        }

        KycService::ensureV2Schema();

        $ipData = self::getIpData();
        $ip_address = $ipData['ipAddress'] ?? null;
        $reg_country = $ipData['countryCode'] ?? null;

        $stmt = $conn->prepare("INSERT INTO users (id, email, password, fname, lname, ip_address, reg_country, country, role, ref_code, referred_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$stmt) {
            Response::error('error: prepare failed', 500);
        }

        $stmt->bind_param("sssssssssss", $id, $email, $password, $fname, $lname, $ip_address, $reg_country, $country, $role, $ref_code, $referred_by);

        if ($stmt->execute()) {
            unset($_SESSION['verified_email']);

            // Create Demo Trade Account (CFDs) and Demo Options Account
            $user_id = $conn->insert_id;
            $default_balance = PlatformService::getSetting('demo_account_balance', 10000);
            $account = TradeAccountService::createAccount($user_id, 'demo', $default_balance, 'cfds');
            TradeAccountService::switchCurrentAccount($user_id, $account['id_hash']);
            TradeAccountService::ensureDemoOptionsAccount((int)$user_id);

            require_once __DIR__ . '/EmailRiskService.php';
            EmailRiskService::evaluateAndApplyOnRegistration((int)$user_id, (string)$email, $ip_address);

            NotificationService::sendWelcomeNotification($user_id);
            if (class_exists('HookManager')) {
                HookManager::doAction('user.register.after', [
                    'user_id'     => (int)$user_id,
                    'email'       => $email,
                    'country'     => $country,
                    'referred_by' => $referred_by,
                ]);
            }
            return true;
        } else {
            Response::error('Registration failed. Email may already be in use.', 400);
        }
    }

    public static function createNewUser(array $input)
    {
        $conn = Database::getConnection();

        $email = $input['email'];
        $country = $input['country'];

        // Check if email already exists
        $check = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $check->bind_param("s", $email);
        $check->execute();
        $checkResult = $check->get_result();

        if ($checkResult->num_rows > 0) {
            Response::error('Email already in use', 400);
        }
        $check->close();

        $id = uniqid('usr_', true);
        $password = password_hash($input['password'], PASSWORD_DEFAULT);
        $fname = $input['fname'];
        $lname = $input['lname'];
        $role = 'user';

        // Generate unique referral code
        $ref_code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));

        KycService::ensureV2Schema();

        $stmt = $conn->prepare("INSERT INTO users (id, email, password, fname, lname, reg_country, country, role, ref_code) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$stmt) {
            Response::error('error: prepare failed', 500);
        }

        $stmt->bind_param("sssssssss", $id, $email, $password, $fname, $lname, $country, $country, $role, $ref_code);

        if ($stmt->execute()) {

            // Create Demo Trade Account (CFDs) and Demo Options Account
            $user_id = $conn->insert_id;
            $default_balance = PlatformService::getSetting('demo_account_balance', 10000);
            $account = TradeAccountService::createAccount($user_id, 'demo', $default_balance, 'cfds');
            TradeAccountService::switchCurrentAccount($user_id, $account['id_hash']);
            TradeAccountService::ensureDemoOptionsAccount((int)$user_id);

            require_once __DIR__ . '/EmailRiskService.php';
            EmailRiskService::evaluateAndApplyOnRegistration((int)$user_id, (string)$email, $ip_address);

            NotificationService::sendWelcomeNotification($user_id);
            Response::success('User created successfully');
            return true;
        } else {
            Response::error('User creation failed', 500);
        }
    }

    public static function createUsersFromCsv(array $users)
    {
        $conn = Database::getConnection();
        KycService::ensureV2Schema();

        $default_balance = PlatformService::getSetting('demo_account_balance', 10000);

        $checkStmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $insertStmt = $conn->prepare("INSERT INTO users (id, email, password, fname, lname, reg_country, country, role, ref_code) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");

        if (!$checkStmt || !$insertStmt) {
            Response::error('Database prepare statement failed', 500);
        }

        $createdUsers = [];
        $failedUsers = [];
        $seenEmails = [];

        $rules = [
            'fname'     => 'required|string',
            'lname'     => 'required|string',
            'email'     => 'required|email',
            'country'   => 'required|string',
            'password'  => 'required|password',
        ];

        foreach ($users as $index => $rawUser) {
            $rowNum = $rawUser['_row'] ?? ($index + 2);
            $user = SanitizationService::sanitize($rawUser);

            if (!empty($user['country'])) {
                $user['country'] = self::normalizeCountryCode((string)$user['country']);
            }

            if (empty($user['country']) || strlen($user['country']) !== 2) {
                $failedUsers[] = [
                    'row' => $rowNum,
                    'email' => $user['email'] ?? 'N/A',
                    'error' => 'Invalid country code: Must be a valid 2-letter country code'
                ];
                continue;
            }

            // Validate fields
            $errors = Validator::validate($user, $rules);
            if (!empty($errors)) {
                $errorMsg = '';
                if (isset($errors['password'])) {
                    $errorMsg = 'Password must be at least 8 characters with uppercase, lowercase, and a number';
                } elseif (isset($errors['email'])) {
                    $errorMsg = 'Invalid email format';
                } else {
                    $firstKey = array_key_first($errors);
                    $errorMsg = $firstKey . ': ' . $errors[$firstKey][0];
                }
                $failedUsers[] = [
                    'row' => $rowNum,
                    'email' => $user['email'] ?? 'N/A',
                    'error' => $errorMsg
                ];
                continue;
            }

            $emailLower = strtolower($user['email']);

            // Check if duplicate in current CSV file batch
            if (isset($seenEmails[$emailLower])) {
                $failedUsers[] = [
                    'row' => $rowNum,
                    'email' => $user['email'],
                    'error' => "Duplicate email in CSV (same as row {$seenEmails[$emailLower]})"
                ];
                continue;
            }
            $seenEmails[$emailLower] = $rowNum;

            // Check if email already in database
            $checkStmt->bind_param("s", $user['email']);
            $checkStmt->execute();
            $checkResult = $checkStmt->get_result();

            if ($checkResult->num_rows > 0) {
                $failedUsers[] = [
                    'row' => $rowNum,
                    'email' => $user['email'],
                    'error' => 'Email already in use'
                ];
                continue;
            }

            // Generate user data
            $id = uniqid('usr_', true);
            $hashedPassword = password_hash($user['password'], PASSWORD_DEFAULT);
            $fname = $user['fname'];
            $lname = $user['lname'];
            $country = $user['country'];
            $email = $user['email'];
            $role = 'user';
            $ref_code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));

            $insertStmt->bind_param(
                "sssssssss",
                $id,
                $email,
                $hashedPassword,
                $fname,
                $lname,
                $country,
                $country,
                $role,
                $ref_code
            );

            if ($insertStmt->execute()) {
                $userId = $conn->insert_id;
                try {
                    $account = TradeAccountService::createAccount($userId, 'demo', $default_balance, 'cfds');
                    if ($account && isset($account['id_hash'])) {
                        TradeAccountService::switchCurrentAccount($userId, $account['id_hash']);
                    }
                    TradeAccountService::ensureDemoOptionsAccount((int)$userId);
                    NotificationService::sendWelcomeNotification($userId);
                } catch (Exception $e) {
                    error_log("Error initializing user account or welcome notification: " . $e->getMessage());
                }

                $createdUsers[] = [
                    'id' => $userId,
                    'email' => $email,
                    'fname' => $fname,
                    'lname' => $lname,
                    'row' => $rowNum
                ];
            } else {
                $failedUsers[] = [
                    'row' => $rowNum,
                    'email' => $email,
                    'error' => 'Database error: ' . $insertStmt->error
                ];
            }
        }

        $checkStmt->close();
        $insertStmt->close();

        $createdCount = count($createdUsers);
        $failedCount = count($failedUsers);

        if ($createdCount === 0) {
            Response::error([
                'message' => 'No users could be created.',
                'created_count' => 0,
                'failed_count' => $failedCount,
                'failed' => $failedUsers
            ], 400);
        } elseif ($failedCount > 0) {
            Response::success([
                'message' => "Successfully imported {$createdCount} user(s). {$failedCount} user(s) failed.",
                'created_count' => $createdCount,
                'failed_count' => $failedCount,
                'created' => $createdUsers,
                'failed' => $failedUsers
            ], 200);
        } else {
            Response::success([
                'message' => "Successfully imported all {$createdCount} user(s).",
                'created_count' => $createdCount,
                'failed_count' => 0,
                'created' => $createdUsers,
                'failed' => []
            ], 200);
        }
    }

    public static function normalizeCountryCode(string $country): string
    {
        $country = trim($country);

        // All 224 ISO-2 country codes matching countriesData.js exactly
        static $validCodes = [
            'AD'=>1,'AE'=>1,'AF'=>1,'AG'=>1,'AI'=>1,'AL'=>1,'AM'=>1,'AN'=>1,'AO'=>1,'AR'=>1,
            'AS'=>1,'AT'=>1,'AU'=>1,'AW'=>1,'AZ'=>1,'BA'=>1,'BB'=>1,'BD'=>1,'BE'=>1,'BF'=>1,
            'BG'=>1,'BH'=>1,'BI'=>1,'BJ'=>1,'BM'=>1,'BN'=>1,'BO'=>1,'BR'=>1,'BS'=>1,'BT'=>1,
            'BW'=>1,'BY'=>1,'BZ'=>1,'CA'=>1,'CD'=>1,'CF'=>1,'CG'=>1,'CH'=>1,'CI'=>1,'CK'=>1,
            'CL'=>1,'CM'=>1,'CN'=>1,'CO'=>1,'CR'=>1,'CU'=>1,'CV'=>1,'CY'=>1,'CZ'=>1,'DE'=>1,
            'DJ'=>1,'DK'=>1,'DM'=>1,'DO'=>1,'DZ'=>1,'EC'=>1,'EE'=>1,'EG'=>1,'EH'=>1,'ER'=>1,
            'ES'=>1,'ET'=>1,'FI'=>1,'FJ'=>1,'FK'=>1,'FM'=>1,'FO'=>1,'FR'=>1,'GA'=>1,'GB'=>1,
            'GD'=>1,'GE'=>1,'GH'=>1,'GI'=>1,'GL'=>1,'GM'=>1,'GN'=>1,'GQ'=>1,'GR'=>1,'GT'=>1,
            'GU'=>1,'HK'=>1,'HN'=>1,'HR'=>1,'HT'=>1,'HU'=>1,'ID'=>1,'IE'=>1,'IL'=>1,'IM'=>1,
            'IN'=>1,'IQ'=>1,'IR'=>1,'IS'=>1,'IT'=>1,'JE'=>1,'JM'=>1,'JO'=>1,'JP'=>1,'KE'=>1,
            'KG'=>1,'KH'=>1,'KI'=>1,'KM'=>1,'KN'=>1,'KR'=>1,'KW'=>1,'KY'=>1,'KZ'=>1,'LA'=>1,
            'LB'=>1,'LC'=>1,'LI'=>1,'LK'=>1,'LR'=>1,'LS'=>1,'LT'=>1,'LU'=>1,'LV'=>1,'LY'=>1,
            'MA'=>1,'MC'=>1,'MD'=>1,'ME'=>1,'MF'=>1,'MG'=>1,'MH'=>1,'MK'=>1,'ML'=>1,'MM'=>1,
            'MN'=>1,'MO'=>1,'MP'=>1,'MQ'=>1,'MR'=>1,'MS'=>1,'MT'=>1,'MU'=>1,'MV'=>1,'MW'=>1,
            'MX'=>1,'MY'=>1,'MZ'=>1,'NA'=>1,'NC'=>1,'NE'=>1,'NG'=>1,'NI'=>1,'NL'=>1,'NO'=>1,
            'NP'=>1,'NR'=>1,'NU'=>1,'NZ'=>1,'OM'=>1,'PA'=>1,'PE'=>1,'PF'=>1,'PG'=>1,'PH'=>1,
            'PK'=>1,'PL'=>1,'PN'=>1,'PR'=>1,'PT'=>1,'PW'=>1,'PY'=>1,'QA'=>1,'RO'=>1,'RS'=>1,
            'RU'=>1,'RW'=>1,'SA'=>1,'SB'=>1,'SC'=>1,'SD'=>1,'SE'=>1,'SG'=>1,'SH'=>1,'SI'=>1,
            'SK'=>1,'SL'=>1,'SM'=>1,'SN'=>1,'SO'=>1,'SR'=>1,'ST'=>1,'SV'=>1,'SY'=>1,'SZ'=>1,
            'TC'=>1,'TD'=>1,'TG'=>1,'TH'=>1,'TJ'=>1,'TK'=>1,'TL'=>1,'TM'=>1,'TN'=>1,'TO'=>1,
            'TR'=>1,'TT'=>1,'TV'=>1,'TW'=>1,'TZ'=>1,'UA'=>1,'UG'=>1,'US'=>1,'UY'=>1,'UZ'=>1,
            'VA'=>1,'VC'=>1,'VE'=>1,'VG'=>1,'VI'=>1,'VN'=>1,'VU'=>1,'WF'=>1,'WS'=>1,'YE'=>1,
            'YT'=>1,'ZA'=>1,'ZM'=>1,'ZW'=>1
        ];

        $upper = strtoupper($country);
        if (isset($validCodes[$upper])) {
            return $upper;
        }

        static $countryMap = [
            'united states' => 'US', 'united states of america' => 'US', 'usa' => 'US', 'u.s.' => 'US', 'u.s.a.' => 'US',
            'united kingdom' => 'GB', 'great britain' => 'GB', 'uk' => 'GB', 'england' => 'GB', 'u.k.' => 'GB',
            'canada' => 'CA', 'nigeria' => 'NG', 'germany' => 'DE', 'france' => 'FR',
            'australia' => 'AU', 'italy' => 'IT', 'spain' => 'ES', 'netherlands' => 'NL',
            'switzerland' => 'CH', 'sweden' => 'SE', 'norway' => 'NO', 'denmark' => 'DK',
            'brazil' => 'BR', 'india' => 'IN', 'china' => 'CN', 'japan' => 'JP',
            'south africa' => 'ZA', 'singapore' => 'SG', 'united arab emirates' => 'AE',
            'uae' => 'AE', 'u.a.e.' => 'AE', 'mexico' => 'MX', 'russia' => 'RU', 'turkey' => 'TR',
            'ghana' => 'GH', 'kenya' => 'KE', 'egypt' => 'EG', 'argentina' => 'AR',
            'new zealand' => 'NZ', 'ireland' => 'IE', 'poland' => 'PL', 'portugal' => 'PT',
            'belgium' => 'BE', 'austria' => 'AT', 'finland' => 'FI', 'greece' => 'GR',
            'philippines' => 'PH', 'indonesia' => 'ID', 'malaysia' => 'MY', 'vietnam' => 'VN',
            'thailand' => 'TH', 'pakistan' => 'PK', 'bangladesh' => 'BD', 'colombia' => 'CO',
            'chile' => 'CL', 'peru' => 'PE', 'venezuela' => 'VE', 'saudi arabia' => 'SA',
            'israel' => 'IL', 'ukraine' => 'UA', 'czech republic' => 'CZ', 'czechia' => 'CZ',
            'romania' => 'RO', 'hungary' => 'HU', 'south korea' => 'KR'
        ];
        $lower = strtolower($country);
        if (isset($countryMap[$lower]) && isset($validCodes[$countryMap[$lower]])) {
            return $countryMap[$lower];
        }
        return '';
    }

    public static function adminLoginAsUser(int $id) {
        try {
        
            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT id, password, status, role, permissions FROM users WHERE id = ?");
            $stmt->bind_param("s", $id);
            $stmt->execute();
            $result = $stmt->get_result();
        
            // If the user is not found
            if ($result->num_rows === 0) {
                Response::error('Invalid credentials', 400);
            }
        
            // Fetch the user data
            $user = $result->fetch_assoc();
            
            $token = generate_jwt([
                'user_id' => $user['id'], 
                'role' => $user['role'], 
                'permissions' => $user['permissions'], 
                'exp' => time() + 3600,
                'admin_login_as_user' => true
            ], 'base');
            
            Response::success(['token' => $token]);
        
        } catch (Exception $e) {
            error_log("UserService::adminLoginAsUser - " . $e->getMessage());
            Response::error('An error occurred', 500);
        }
    }

    //Forgot Password 1
    public static function checkEmail(array $input) {
        $email = $input['email'] ?? null;
        if (!$email) {
            Response::error('No email provided', 400);
        }
    
        $conn = Database::getConnection();
        $stmt = $conn->prepare("SELECT id, password, role FROM users WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
    
        // If the user is found
        if ($result) {
            // Generate OTP
            $otp = OtpService::generateOtp($email);
            
            if (!MailService::sendOtpEmail($email, $otp, 'forgot-password')) {
                Response::error('Failed to send OTP email', 500);
            }
            Response::success('OTP Sent');
        } else {
            Response::error('Invalid email', 401);
        }

        Response::error('Something went wrong', 500);
    }

    //Forgot Password 2
    public static function createNewPassword($input, $action)
    {
        
        $otp = $input['otp'] ?? null;
        $email = $input['email'] ?? null;
        $password = $input['password'] ?? null;
        if($action === 'confirm') {
            $validateOtp = OtpService::validateOtp($email, $otp);
            if($validateOtp) {
                Response::success('OTP validated');
            } else {
                Response::error('Invalid OTP', 401);
            }
        }

        $validateOtp = OtpService::validateOtp($email, $otp); //Validate again to block smart guys hahahahaah
        if(!$validateOtp) {
            Response::error('Invalid OTP', 401);
        }
        $conn = Database::getConnection();


        $hashed = password_hash($password, PASSWORD_DEFAULT);

        $stmt = $conn->prepare("UPDATE users SET password = ? WHERE email = ?");
        $stmt->bind_param("ss", $hashed, $email);

        if ($stmt->execute()) {
            $uidStmt = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            if ($uidStmt) {
                $uidStmt->bind_param("s", $email);
                $uidStmt->execute();
                $uidRow = $uidStmt->get_result()->fetch_assoc();
                $uidStmt->close();
                if ($uidRow && !empty($uidRow['id'])) {
                    NotificationService::sendPasswordChangedNotification((int)$uidRow['id'], true);
                }
            }
            Response::success(['message' => 'Password updated']);
        } else {
            Response::error('Password update failed', 500);
        }
    }

    private static bool $excludedColEnsured = false;

    public static function ensureExcludedColumn(): void
    {
        if (self::$excludedColEnsured) {
            return;
        }
        try {
            $conn = Database::ensureConnection();
            $chk = $conn->query("SHOW COLUMNS FROM users LIKE 'excluded_from_system'");
            if ($chk && $chk->num_rows === 0) {
                $conn->query("ALTER TABLE users ADD COLUMN excluded_from_system TINYINT(1) NOT NULL DEFAULT 0");
                @$conn->query("ALTER TABLE users ADD INDEX idx_users_role_excluded (role, excluded_from_system)");
            }
            self::$excludedColEnsured = true;
        } catch (\Throwable $e) {
            error_log('UserService::ensureExcludedColumn warning: ' . $e->getMessage());
        }
    }

    public static function getUserById($id)
    {
        KycService::ensureV2Schema();
        self::ensureExcludedColumn();
        require_once __DIR__ . '/EmailRiskService.php';
        $conn = Database::getConnection();
        EmailRiskService::ensureSchema($conn);
        
        // Consider accounts offline if no heartbeat in last 2 minutes
        $two_minutes_ago = gmdate('Y-m-d H:i:s', strtotime('-2 minutes'));
        $uid = (int)$id;
        
        $stmt = $conn->prepare("
            SELECT 
                u.id,
                u.email, 
                u.fname, 
                u.lname, 
                u.phone, 
                u.ip_address, 
                u.reg_country, 
                u.country, 
                u.ref_code, 
                u.permissions, 
                u.status, 
                COALESCE(u.excluded_from_system, 0) AS excluded_from_system,
                COALESCE(u.is_suspicious, 0) AS is_suspicious,
                COALESCE(u.risk_score, 0) AS risk_score,
                u.risk_reasons_json,
                u.risk_source,
                u.suspicious_flagged_at,
                u.suspicious_cleared_at,
                u.current_account,
                u.current_options_account,
                COALESCE(u.wallet_balance, 0.00) AS wallet_balance,
                COALESCE(u.first_deposit, 'no') AS first_deposit,
                u.date_registered,
                CASE 
                    WHEN COALESCE(u.excluded_from_system, 0) = 1 THEN 'offline'
                    WHEN EXISTS (
                        SELECT 1 
                        FROM accounts a 
                        WHERE a.user_id = u.id 
                        AND a.online_status IN ('online', 'away') 
                        AND a.last_heartbeat > ?
                    ) THEN 'online'
                    ELSE 'offline'
                END as online_status,
                (
                    SELECT MAX(a.last_heartbeat)
                    FROM accounts a
                    WHERE a.user_id = u.id
                ) as last_heartbeat,
                (
                    SELECT MAX(a.last_activity)
                    FROM accounts a
                    WHERE a.user_id = u.id
                ) as last_activity
            FROM users u
            WHERE u.id = ?
        ");
        $stmt->bind_param("si", $two_minutes_ago, $uid);
        $stmt->execute();
        if (!$stmt) {
            Response::error('Could not get user', 500);
        }

        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$result) {
            Response::error('User not found', 404);
        }

        $result['wallet_balance'] = isset($result['wallet_balance']) ? (float)$result['wallet_balance'] : 0.0;
        $result['first_deposit'] = (($result['first_deposit'] ?? 'no') === 'yes') ? 'yes' : 'no';
        $result['excluded_from_system'] = !empty($result['excluded_from_system']) ? 1 : 0;
        $result['is_suspicious'] = !empty($result['is_suspicious']) ? 1 : 0;
        $result['risk_score'] = (int)($result['risk_score'] ?? 0);
        $decodedReasons = !empty($result['risk_reasons_json']) ? json_decode((string)$result['risk_reasons_json'], true) : [];
        $result['risk_reasons'] = is_array($decodedReasons) ? array_values($decodedReasons) : [];
        if ($result['excluded_from_system'] === 1) {
            $result['online_status'] = 'offline';
        }
        $result['kyc'] = KycService::getUserKycSummary($uid);
        $result['active_plan'] = PlanService::getActiveUserPlan($uid);
        $result['expired_plan'] = PlanService::getExpiredPlanWithBalance($uid);
        $result['cfd_limits'] = PlanService::getEffectiveCfdLimits($uid);

        return $result;
    }

    // Admin methods
    public static function getAllUsers($role = 'user') {
        KycService::ensureV2Schema();
        self::ensureExcludedColumn();
        require_once __DIR__ . '/EmailRiskService.php';
        $conn = Database::getConnection();
        EmailRiskService::ensureSchema($conn);
        
        // Consider accounts offline if no heartbeat in last 2 minutes
        $two_minutes_ago = gmdate('Y-m-d H:i:s', strtotime('-2 minutes'));
        
        $stmt = $conn->prepare("
            SELECT 
                u.id, 
                u.fname, 
                u.lname, 
                u.email, 
                u.status, 
                COALESCE(u.excluded_from_system, 0) AS excluded_from_system,
                COALESCE(u.is_suspicious, 0) AS is_suspicious,
                COALESCE(u.risk_score, 0) AS risk_score,
                u.risk_source,
                u.reg_country, 
                u.permissions, 
                u.basic_kyc_completed,
                u.poi_status,
                u.poa_status,
                u.financial_assessment_completed,
                u.date_registered,
                CASE 
                    WHEN COALESCE(u.excluded_from_system, 0) = 1 THEN 'offline'
                    WHEN EXISTS (
                        SELECT 1 
                        FROM accounts a 
                        WHERE a.user_id = u.id 
                        AND a.online_status IN ('online', 'away') 
                        AND a.last_heartbeat > ?
                    ) THEN 'online'
                    ELSE 'offline'
                END as online_status,
                (
                    SELECT MAX(a.last_heartbeat)
                    FROM accounts a
                    WHERE a.user_id = u.id
                ) as last_heartbeat
            FROM users u
            WHERE u.role = ?
            ORDER BY COALESCE(u.excluded_from_system, 0) ASC, last_heartbeat DESC
        ");
        $stmt->bind_param("ss", $two_minutes_ago, $role);
        $stmt->execute();
        $result = $stmt->get_result();
        $users = [];
        
        while ($row = $result->fetch_assoc()) {
            $row['excluded_from_system'] = !empty($row['excluded_from_system']) ? 1 : 0;
            $row['is_suspicious'] = !empty($row['is_suspicious']) ? 1 : 0;
            $row['risk_score'] = (int)($row['risk_score'] ?? 0);
            if ($row['excluded_from_system'] === 1) {
                $row['online_status'] = 'offline';
            }
            $users[] = $row;
        }

        // Total users count (excluding test users excluded from system)
        $roleEsc = $conn->real_escape_string((string)$role);
        $excludedCond = ($role === 'user') ? " AND COALESCE(excluded_from_system, 0) = 0" : "";
        $stmtTotal = $conn->query("SELECT COUNT(*) AS total_users FROM users WHERE role = '{$roleEsc}'{$excludedCond}");
        $total_users_count = intval($stmtTotal->fetch_assoc()['total_users']);

        Response::success([
            'total_users'     => $users,
            'total_users_count' => $total_users_count
        ]);
    }

    public static function deleteUser($user_id, $role = 'user') {
        $conn = Database::getConnection();

        // Check if user exists
        $stmt = $conn->prepare("SELECT id FROM users WHERE id = ? AND role = ?");
        $stmt->bind_param("ss", $user_id, $role);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();

        if (!$result) {
            Response::error('User not found', 404);
        }

        $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
        $stmt->bind_param("s", $user_id);

        if ($stmt->execute()) {
            Response::success("User deleted successfully.");
        } else {
            Response::error("Failed to delete user.", 500);
        }
    }

    public static function getAdminUserStats()
    {
        self::ensureExcludedColumn();
        $conn = Database::getConnection();

        // Total users (excluding test users excluded from system)
        $stmtTotal = $conn->query("SELECT COUNT(*) AS total_users FROM users WHERE role = 'user' AND COALESCE(excluded_from_system, 0) = 0");
        $totalUsers = intval($stmtTotal->fetch_assoc()['total_users']);

        $onlineUsersCount = OnlineActivityService::getOnlineUsersCount();

        Response::success([
            'total_users'     => $totalUsers,
            'online_users'    => $onlineUsersCount
        ]);
    }

    public static function updateExcludeFromSystem(int $user_id, array $input): bool
    {
        self::ensureExcludedColumn();
        $conn = Database::getConnection();

        $excludedBool = filter_var($input['excluded'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $excludedInt = $excludedBool ? 1 : 0;

        $chk = $conn->prepare("SELECT id, role FROM users WHERE id = ? LIMIT 1");
        if (!$chk) {
            Response::error('Failed to verify user', 500);
        }
        $chk->bind_param("i", $user_id);
        $chk->execute();
        $uRow = $chk->get_result()->fetch_assoc();
        $chk->close();
        if (!$uRow) {
            Response::error('User not found', 404);
        }
        if (strtolower((string)($uRow['role'] ?? 'user')) !== 'user') {
            Response::error('Only standard user accounts can be excluded from system analytics.', 422);
        }

        $stmt = $conn->prepare("UPDATE users SET excluded_from_system = ? WHERE id = ? AND role = 'user'");
        if (!$stmt) {
            Response::error('Failed to update exclusion flag', 500);
        }
        $stmt->bind_param("ii", $excludedInt, $user_id);
        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to update exclusion flag', 500);
        }
        $stmt->close();

        if ($excludedInt === 1) {
            // Immediately drop online status & clear open/snoozed CRM feed items for this test user
            $off = $conn->prepare("UPDATE accounts SET online_status = 'offline' WHERE user_id = ?");
            if ($off) {
                $off->bind_param("i", $user_id);
                $off->execute();
                $off->close();
            }
            try {
                $dis = $conn->prepare("UPDATE crm_action_items SET status = 'dismissed', resolved_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE user_id = ? AND status IN ('open', 'snoozed')");
                if ($dis) {
                    $dis->bind_param("i", $user_id);
                    $dis->execute();
                    $dis->close();
                }
            } catch (\Throwable $e) {
                // Table may not exist yet on minimal installs
            }
        } else {
            try {
                require_once __DIR__ . '/CrmProfileService.php';
                CrmProfileService::markDirty($user_id);
            } catch (\Throwable $e) {
                // Non-fatal
            }
        }

        return true;
    }

    public static function updateUserStatus($user_id, $input)
    {
        $conn = Database::getConnection();

        $status = $input['status'];
        if(!in_array($status, ['active', 'suspended', 'closed'], true)) {
            Response::error('Invalid input', 422);
        };

        $stmt = $conn->prepare("UPDATE users SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $status, $user_id);

        if (!$stmt->execute()) {
            Response::error('Status update failed', 500);
        };

        if($status === 'active') {
            NotificationService::sendUserAccountReactivatedNotification($user_id);
        }
        if($status === 'suspended') {
            NotificationService::sendUserAccountSuspendedNotification($user_id);
        }

        return true;
    }

    public static function updateVerificationStatus(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();

        $docType = strtolower(trim((string)($input['doc_type'] ?? '')));
        $status = strtolower(trim((string)($input['status'] ?? '')));
        $reason = trim((string)($input['reason'] ?? ''));

        if (!in_array($docType, ['poi', 'poa'], true)) {
            Response::error('Invalid verification type. Must be poi or poa.', 422);
        }
        if (!in_array($status, ['verified', 'reverification', 'unverified'], true)) {
            Response::error('Invalid status. Must be verified, reverification, or unverified.', 422);
        }

        if ($docType === 'poi') {
            if ($status === 'verified') {
                $stmt = $conn->prepare("UPDATE users SET poi_status = 'verified', poi_reject_reason = NULL WHERE id = ?");
                $stmt->bind_param("i", $user_id);
            } elseif ($status === 'reverification') {
                $stmt = $conn->prepare("UPDATE users SET poi_status = 'reverification', poi_submitted_at = NULL, poi_reject_reason = ? WHERE id = ?");
                $stmt->bind_param("si", $reason, $user_id);
            } else {
                $stmt = $conn->prepare("UPDATE users SET poi_status = 'unverified', poi_submitted_at = NULL, poi_reject_reason = NULL WHERE id = ?");
                $stmt->bind_param("i", $user_id);
            }
        } else {
            if ($status === 'verified') {
                $stmt = $conn->prepare("UPDATE users SET poa_status = 'verified', poa_reject_reason = NULL WHERE id = ?");
                $stmt->bind_param("i", $user_id);
            } elseif ($status === 'reverification') {
                $stmt = $conn->prepare("UPDATE users SET poa_status = 'reverification', poa_submitted_at = NULL, poa_reject_reason = ? WHERE id = ?");
                $stmt->bind_param("si", $reason, $user_id);
            } else {
                $stmt = $conn->prepare("UPDATE users SET poa_status = 'unverified', poa_submitted_at = NULL, poa_reject_reason = NULL WHERE id = ?");
                $stmt->bind_param("i", $user_id);
            }
        }

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to update verification status', 500);
        }
        $stmt->close();

        if ($status === 'verified') {
            NotificationService::sendVerificationApprovedNotification($user_id, $docType);
        } elseif ($status === 'reverification') {
            NotificationService::sendReverificationRequiredNotification($user_id, $docType, $reason);
        }

        return true;
    }

    public static function updateTaxInfoRequirement(int $user_id, array $input): bool
    {
        KycService::ensureV2Schema();
        $conn = Database::getConnection();

        $requiredBool = filter_var($input['required'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $requiredInt = $requiredBool ? 1 : 0;

        if ($requiredInt === 1) {
            $stmt = $conn->prepare("UPDATE users SET tax_info_required = 1, tax_info_requested_at = NOW() WHERE id = ?");
        } else {
            $stmt = $conn->prepare("UPDATE users SET tax_info_required = 0 WHERE id = ?");
        }
        $stmt->bind_param("i", $user_id);

        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Failed to update tax information requirement', 500);
        }
        $stmt->close();

        if ($requiredInt === 1) {
            NotificationService::sendTaxInfoRequestedNotification($user_id);
        }

        return true;
    }

    public static function updateUserProfile($user_id, $input)
    {
        $conn = Database::getConnection();

        $fname = $input['fname'];
        $lname = $input['lname'];
        $email = $input['email'];
        $phone = $input['phone'] ?? null;
        $permissions = $input['permissions'] ?? null;
        if($permissions !== null) {
            $permissions = json_encode($permissions);
        };

        // Check email exists for another user
        $check = $conn->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $check->bind_param("ss", $email, $user_id);
        $check->execute();
        
        $checkResult = $check->get_result();

        if ($checkResult->num_rows > 0) {
            Response::error('Email already in use by another user', 400);
        }

        $stmt = $conn->prepare("UPDATE users SET fname = ?, lname = ?, email = ?, phone = ?, permissions = ? WHERE id = ?");
        $stmt->bind_param("ssssss", $fname, $lname, $email, $phone, $permissions, $user_id);

        if ($stmt->execute()) {
            $userData = self::getUserById($user_id);
            Response::success($userData);
        } else {
            Response::error('Profile update failed', 500);
        }
    }

    public static function createAdmin($input)
    {
        $conn = Database::getConnection();

        $fname = $input['fname'];
        $lname = $input['lname'];
        $email = $input['email'];
        $phone = $input['phone'] ?? null;
        $password = password_hash($input['password'], PASSWORD_DEFAULT);
        $permissions = json_encode($input['permissions']);

        $role = 'admin';
        $ref_code = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        $referred_by = null;
        $country = 'US';
        $account = 1;
        $date = gmdate('Y-m-d H:i:s');

        // Check email exists for another user
        $check = $conn->prepare("SELECT id FROM users WHERE email = ?");
        $check->bind_param("s", $email);
        $check->execute();
        
        $checkResult = $check->get_result();

        if ($checkResult->num_rows > 0) {
            Response::error('Email already in use by another user', 400);
        }

        $stmt = $conn->prepare("INSERT INTO users (role, permissions, fname, lname, email, phone, country, current_account,
                ref_code, referred_by, password, date_registered) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$stmt) {
            Response::error('error: prepare failed', 500);
        }

        $stmt->bind_param("ssssssssssss", $role, $permissions, $fname, $lname, $email, $phone, $country, $account, $ref_code, $referred_by, $password, $date);

        if ($stmt->execute()) {
            Response::success("Admin added successfully");
        } else {
            Response::error('Profile update failed', 500);
        }
    }

    public static function updateUserPassword($user_id, $oldPassword, $newPassword)
    {
        $conn = Database::getConnection();

        $stmt = $conn->prepare("SELECT id, password FROM users WHERE id = ?");
        $stmt->bind_param("s", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();

        // Verify the password
        if (!password_verify($oldPassword, $user['password'])) {
            Response::error('Invalid password', 400);
            exit;
        }

        $hashed = password_hash($newPassword, PASSWORD_DEFAULT);

        $stmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
        $stmt->bind_param("ss", $hashed, $user_id);

        if ($stmt->execute()) {
            NotificationService::sendPasswordChangedNotification((int)$user_id, true);
            Response::success(['message' => 'Password updated']);
        } else {
            Response::error('Password update failed', 500);
        }
    }

    public static function getUserReferralCount($user_id) {
        $conn = Database::getConnection();
    
        // Get the ref_code of the user
        $stmt = $conn->prepare("SELECT ref_code FROM users WHERE id = ?");
        $stmt->bind_param("s", $user_id);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
    
        if (!$result || !isset($result['ref_code'])) {
            Response::error('User not found or has no referral code', 404);
        }
    
        $ref_code = $result['ref_code'];
    
        // Count how many users used this ref_code
        $countStmt = $conn->prepare("SELECT COUNT(*) as count FROM users WHERE referred_by = ?");
        $countStmt->bind_param("s", $ref_code);
        $countStmt->execute();
        $countResult = $countStmt->get_result()->fetch_assoc();

        return $countResult;
    }

    public static function searchUsersByEmail($searchTerm)
    {
        $conn = Database::getConnection();

        $likeTerm = "%" . $searchTerm . "%";

        // Consider accounts offline if no heartbeat in last 2 minutes
        $two_minutes_ago = gmdate('Y-m-d H:i:s', strtotime('-2 minutes'));

        $query = "
            SELECT 
                u.id, 
                u.fname, 
                u.lname, 
                u.email, 
                u.status, 
                u.reg_country, 
                u.permissions, 
                u.basic_kyc_completed,
                u.poi_status,
                u.poa_status,
                u.financial_assessment_completed,
                u.date_registered,
                CASE 
                    WHEN EXISTS (
                        SELECT 1 
                        FROM accounts a 
                        WHERE a.user_id = u.id 
                        AND a.online_status IN ('online', 'away') 
                        AND a.last_heartbeat > ?
                    ) THEN 'online'
                    ELSE 'offline'
                END as online_status,
                (
                    SELECT MAX(a.last_heartbeat)
                    FROM accounts a
                    WHERE a.user_id = u.id
                ) as last_heartbeat
            FROM users u
            WHERE (
                u.email LIKE ? OR
                u.fname LIKE ? OR
                u.lname LIKE ?
            )
            ORDER BY last_heartbeat DESC
        ";

        $stmt = $conn->prepare($query);
        if (!$stmt) {
            // Response::error("Prepare failed: " . $conn->error, 500);
            return;
        }

        $stmt->bind_param("ssss", $two_minutes_ago, $likeTerm, $likeTerm, $likeTerm);
        $stmt->execute();

        $result = $stmt->get_result();
        $users = [];

        while ($row = $result->fetch_assoc()) {
            $users[] = $row;
        }

        Response::success($users);
    }

    public static function getClientIp(): string
    {
        $ipKeys = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_TRUE_CLIENT_IP',
            'HTTP_X_REAL_IP',
            'HTTP_CLIENT_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_FORWARDED',
            'HTTP_X_CLUSTER_CLIENT_IP',
            'HTTP_FORWARDED_FOR',
            'HTTP_FORWARDED',
            'REMOTE_ADDR'
        ];

        foreach ($ipKeys as $key) {
            if (!empty($_SERVER[$key])) {
                $ipList = explode(',', $_SERVER[$key]);
                foreach ($ipList as $ip) {
                    $ip = trim($ip);
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                        return $ip;
                    }
                }
            }
        }

        // Fallback
        return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    }


    public static function getIpData(): array
    {
        $clientIp = self::getClientIp();
        $isPublicIp = filter_var($clientIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

        // Instant shortcut when behind Cloudflare proxy (zero external HTTP latency)
        $cfCountry = strtoupper(trim((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
        if ($isPublicIp && strlen($cfCountry) === 2 && ctype_alpha($cfCountry) && !in_array($cfCountry, ['XX', 'T1'], true)) {
            return [
                'ipAddress'   => $clientIp,
                'countryCode' => $cfCountry,
                'countryName' => '',
            ];
        }

        // Providers to try in order (direct canonical HTTPS endpoints, no redirects)
        $providers = $isPublicIp
            ? [
                "https://get.geojs.io/v1/ip/country/{$clientIp}.json",
                "https://ipwho.is/{$clientIp}",
                "https://ipinfo.io/{$clientIp}/json",
                "https://free.freeipapi.com/api/v1/json/{$clientIp}",
            ]
            : [
                // Local/private IP (e.g., 127.0.0.1 / ::1 in dev): let provider resolve caller's public IP
                "https://get.geojs.io/v1/ip/country.json",
                "https://ipwho.is/",
                "https://ipinfo.io/json",
                "https://free.freeipapi.com/api/v1/json/",
            ];

        foreach ($providers as $url) {
            $ch = curl_init();

            // Basic options; prefer IPv4 to avoid IPv6/DNS problems on shared hosts
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,   // seconds to connect
                CURLOPT_TIMEOUT        => 5,   // total seconds
                CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; TradityApp/1.0)',
            ]);

            $response = curl_exec($ch);
            $errno    = curl_errno($ch);
            $err      = curl_error($ch);
            $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($response === false || $errno) {
                error_log("IpService: cURL error for {$url} — ({$errno}) {$err}");
                continue;
            }

            if ($status < 200 || $status >= 300) {
                error_log("IpService: HTTP status {$status} from {$url}");
                continue;
            }

            $decoded = json_decode($response, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                error_log("IpService: invalid JSON from {$url}: " . json_last_error_msg());
                continue;
            }

            // Skip explicit provider errors (e.g., ipwho.is {"success": false})
            if (isset($decoded['success']) && $decoded['success'] === false) {
                error_log("IpService: provider returned error from {$url}: " . ($decoded['message'] ?? 'unknown'));
                continue;
            }

            // Normalize countryCode across all providers
            $rawCountryCode = $decoded['countryCode']
                ?? $decoded['country_code']
                ?? (isset($decoded['country']) && is_string($decoded['country']) && strlen(trim($decoded['country'])) === 2 ? $decoded['country'] : '');
            $countryCode = strtoupper(trim((string)$rawCountryCode));

            if (strlen($countryCode) !== 2 || !ctype_alpha($countryCode) || in_array($countryCode, ['XX', 'T1'], true)) {
                error_log("IpService: missing/invalid countryCode from {$url}");
                continue;
            }

            $ipAddress = (string)($decoded['ipAddress'] ?? $decoded['ip'] ?? $decoded['query'] ?? ($isPublicIp ? $clientIp : ''));
            $countryName = (string)($decoded['countryName'] ?? $decoded['country_name'] ?? $decoded['name'] ?? (isset($decoded['country']) && strlen((string)$decoded['country']) > 2 ? $decoded['country'] : ''));

            return array_merge($decoded, [
                'ipAddress'   => $ipAddress,
                'countryCode' => $countryCode,
                'countryName' => $countryName,
            ]);
        }

        // All providers failed — return safe fallback with at least the resolved IP if public
        return $isPublicIp ? ['ipAddress' => $clientIp] : [];
    }

    // Option 3: Login with Passkey (WebAuthn)
    public static function passkeyLoginOptions(?string $email = null, ?string $rpId = null) {
        PasskeyService::getLoginOptions($email, $rpId);
    }

    public static function loginWithPasskey(array $input) {
        PasskeyService::verifyLogin($input);
    }

    public static function checkCloseAccountEligibility(int $userId): array
    {
        $conn = Database::getConnection();
        require_once __DIR__ . '/PlatformService.php';
        $cfdsEnabled = PlatformService::isCfdsEnabled(true);
        $optionsEnabled = PlatformService::isOptionsEnabled(true);

        $openOptionsCount = 0;
        $activeBotCount = 0;
        if ($optionsEnabled) {
            $stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM options_contracts WHERE user_id = ? AND account_type IN ('real', 'plan') AND status = 'open'");
            if ($stmt) {
                $stmt->bind_param("i", $userId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $openOptionsCount = (int)($row['cnt'] ?? 0);
                $stmt->close();
            }

            $stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM options_automation_sessions WHERE user_id = ? AND status IN ('running', 'paused')");
            if ($stmt) {
                $stmt->bind_param("i", $userId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $activeBotCount = (int)($row['cnt'] ?? 0);
                $stmt->close();
            }
        }

        $openCfdCount = 0;
        if ($cfdsEnabled) {
            try {
                $stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM cfds_positions WHERE user_id = ? AND account_type = 'real' AND status IN ('open', 'pending')");
                if ($stmt) {
                    $stmt->bind_param("i", $userId);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $openCfdCount = (int)($row['cnt'] ?? 0);
                    $stmt->close();
                }
            } catch (\Throwable $e) {
                $stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM trades WHERE userid = ? AND trade_acc = 'real' AND close_date IS NULL");
                if ($stmt) {
                    $stmt->bind_param("i", $userId);
                    $stmt->execute();
                    $row = $stmt->get_result()->fetch_assoc();
                    $openCfdCount = (int)($row['cnt'] ?? 0);
                    $stmt->close();
                }
            }
        }

        $tradingBalance = 0.0;
        if ($cfdsEnabled && $optionsEnabled) {
            $accSql = "SELECT COALESCE(SUM(balance), 0) AS total FROM accounts WHERE user_id = ? AND type = 'real' AND balance > 0";
        } elseif ($cfdsEnabled) {
            $accSql = "SELECT COALESCE(SUM(balance), 0) AS total FROM accounts WHERE user_id = ? AND type = 'real' AND service = 'cfds' AND balance > 0";
        } elseif ($optionsEnabled) {
            $accSql = "SELECT COALESCE(SUM(balance), 0) AS total FROM accounts WHERE user_id = ? AND type = 'real' AND service = 'options' AND balance > 0";
        } else {
            $accSql = null;
        }
        if ($accSql !== null) {
            $stmt = $conn->prepare($accSql);
            if ($stmt) {
                $stmt->bind_param("i", $userId);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $tradingBalance = (float)($row['total'] ?? 0);
                $stmt->close();
            }
        }

        $planBalance = 0.0;
        $activePlanCount = 0;
        $stmt = $conn->prepare("SELECT COALESCE(SUM(balance), 0) AS total, COALESCE(SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END), 0) AS active_cnt FROM user_plans WHERE user_id = ? AND status IN ('active', 'expired') AND balance > 0");
        if ($stmt) {
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $planBalance = (float)($row['total'] ?? 0);
            $activePlanCount = (int)($row['active_cnt'] ?? 0);
            $stmt->close();
        }

        $pendingTxCount = 0;
        $stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM payments WHERE user_id = ? AND status = 'pending'");
        if ($stmt) {
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $pendingTxCount = (int)($row['cnt'] ?? 0);
            $stmt->close();
        }

        $walletBalance = 0.0;
        $stmt = $conn->prepare("SELECT wallet_balance FROM users WHERE id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $walletBalance = (float)($row['wallet_balance'] ?? 0);
            $stmt->close();
        }

        $tasks = [
            'options_positions'    => (!$optionsEnabled || ($openOptionsCount === 0 && $activeBotCount === 0)),
            'cfd_positions'        => (!$cfdsEnabled || $openCfdCount === 0),
            'transfer_funds'       => ($tradingBalance <= 0 && $planBalance <= 0 && $activePlanCount === 0),
            'pending_transactions' => ($pendingTxCount === 0),
            'withdraw_wallet'      => ($walletBalance <= 0),
        ];

        $canClose = $tasks['options_positions']
            && $tasks['cfd_positions']
            && $tasks['transfer_funds']
            && $tasks['pending_transactions']
            && $tasks['withdraw_wallet'];

        return [
            'cfds_enabled'               => $cfdsEnabled,
            'options_enabled'            => $optionsEnabled,
            'open_options_count'         => $openOptionsCount,
            'active_automation_count'    => $activeBotCount,
            'open_cfd_count'             => $openCfdCount,
            'trading_accounts_balance'   => round($tradingBalance, 2),
            'plan_balance'               => round($planBalance, 2),
            'active_plan_count'          => $activePlanCount,
            'pending_transactions_count' => $pendingTxCount,
            'wallet_balance'             => round($walletBalance, 2),
            'tasks'                      => $tasks,
            'can_close'                  => $canClose,
        ];
    }

    public static function sendCloseAccountOtp(int $userId): void
    {
        try {
            $conn = Database::getConnection();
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

            $eligibility = self::checkCloseAccountEligibility($userId);
            if (empty($eligibility['can_close'])) {
                Response::error('Please complete all account closure requirements before proceeding.', 400);
            }

            $email = $user['email'];
            $otp = OtpService::generateOtp($email);

            if (!MailService::sendOtpEmail($email, $otp, 'close-account')) {
                error_log("UserService::sendCloseAccountOtp - Failed to send OTP to {$email}");
                Response::error('Failed to send verification code. Please try again.', 500);
            }

            Response::success([
                'message' => 'Verification code sent to your email',
                'email'   => $email,
            ]);
        } catch (Exception $e) {
            error_log("UserService::sendCloseAccountOtp - " . $e->getMessage());
            Response::error('Failed to send verification code', 500);
        }
    }

    public static function verifyCloseAccountOtp(int $userId, string $otp): void
    {
        try {
            $conn = Database::getConnection();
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

            if ($user['status'] !== 'active') {
                Response::error('Account cannot be closed in its current status', 403);
            }

            $email = $user['email'];
            if (!OtpService::validateOtp($email, $otp)) {
                Response::error('Invalid or expired verification code', 401);
            }

            $delStmt = $conn->prepare("DELETE FROM user_otp WHERE email = ?");
            if ($delStmt) {
                $delStmt->bind_param("s", $email);
                $delStmt->execute();
                $delStmt->close();
            }

            $closeToken = generate_jwt([
                'user_id' => $userId,
                'purpose' => 'close_account',
                'exp'     => time() + 600,
            ], 'base');

            Response::success([
                'message'             => 'Verification successful',
                'close_account_token' => $closeToken,
            ]);
        } catch (Exception $e) {
            error_log("UserService::verifyCloseAccountOtp - " . $e->getMessage());
            Response::error('Failed to verify code', 500);
        }
    }

    public static function closeUserAccount(int $userId, string $closeToken, array $reasons = []): void
    {
        try {
            $decoded = validate_jwt($closeToken);
            if (!$decoded || ($decoded->purpose ?? '') !== 'close_account' || (int)($decoded->user_id ?? 0) !== $userId) {
                Response::error('Verification expired or invalid. Please request a new code.', 401);
            }

            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT id, status FROM users WHERE id = ? LIMIT 1");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res->num_rows === 0) {
                $stmt->close();
                Response::error('User not found', 404);
            }
            $user = $res->fetch_assoc();
            $stmt->close();

            if ($user['status'] === 'closed') {
                Response::error('Account already closed', 400);
            }

            $eligibility = self::checkCloseAccountEligibility($userId);
            if (empty($eligibility['can_close'])) {
                Response::error('Please complete all account closure requirements before proceeding.', 400);
            }

            $cleanReasons = [];
            foreach ($reasons as $r) {
                $str = trim((string)$r);
                if ($str !== '') {
                    $cleanReasons[] = mb_substr($str, 0, 120);
                }
                if (count($cleanReasons) >= 3) break;
            }
            $reasonsJson = !empty($cleanReasons) ? json_encode($cleanReasons, JSON_UNESCAPED_UNICODE) : null;

            $updStmt = $conn->prepare("UPDATE users SET status = 'closed', closed_reasons = ?, closed_at = NOW() WHERE id = ?");
            if (!$updStmt) {
                Response::error('Failed to close account', 500);
            }
            $updStmt->bind_param("si", $reasonsJson, $userId);
            if (!$updStmt->execute()) {
                $updStmt->close();
                Response::error('Failed to close account', 500);
            }
            $updStmt->close();

            ActivityService::logActivitySilent($userId, [
                'action'  => 'close_account',
                'status'  => 'success',
                'reasons' => $cleanReasons,
            ]);

            Response::success([
                'message' => 'Your account has been permanently closed.',
            ]);
        } catch (Exception $e) {
            error_log("UserService::closeUserAccount - " . $e->getMessage());
            Response::error('Failed to close account', 500);
        }
    }
}

?>
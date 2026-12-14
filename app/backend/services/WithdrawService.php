<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../services/PaymentService.php';
require_once __DIR__ . '/../services/WalletService.php';
require_once __DIR__ . '/../services/TransactionService.php';
require_once __DIR__ . '/../services/NotificationService.php';
require_once __DIR__ . '/../services/UsdPaymentMethodsService.php';

class WithdrawService
{

    public static function getPendingWithdrawals() {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("
            SELECT 
                w.id AS withdrawal_id, w.payment_ref, w.amount, w.coin, w.network, w.address,
                w.bank_name, w.account_name, w.branch, w.account_number, w.ifsc_code, w.upi_id, w.date,
                u.id AS user_id, u.fname, u.lname, u.email
            FROM 
                pending_withdrawals w
            INNER JOIN 
                users u ON w.user_id = u.id
            ORDER BY w.date DESC
        ");
        $stmt->execute();
        $result = $stmt->get_result();
        $pending_withdrawals = [];
        
        while ($row = $result->fetch_assoc()) {
            $pending_withdrawals[] = $row;
        }
        $stmt->close();

        // Total pending withdrawals count
        $stmtTotal = $conn->query("SELECT COUNT(*) AS pending_withdrawals_count FROM pending_withdrawals");
        $pending_withdrawals_count = intval($stmtTotal->fetch_assoc()['pending_withdrawals_count']);

        Response::success([
            'pending_withdrawals'       => $pending_withdrawals,
            'pending_withdrawals_count' => $pending_withdrawals_count
        ]);
    }

    public static function getPendingWithdrawalById($id) {
        $conn = Database::getConnection();
        $stmt = $conn->prepare("
            SELECT 
                w.id AS withdrawal_id, w.payment_ref, w.amount, w.coin, w.network, w.address, 
                w.bank_name, w.account_name, w.account_number, w.ifsc_code, w.branch, w.upi_id, w.date,
                u.id AS user_id, u.fname, u.lname, u.email
            FROM 
                pending_withdrawals w
            INNER JOIN 
                users u ON w.user_id = u.id
        WHERE w.id = ?");
        $stmt->bind_param("s", $id);
        $stmt->execute();
        if (!$stmt) {
            Response::error('Could not get pending withdrawals', 500);
        }

        $result = $stmt->get_result()->fetch_assoc();

        if (!$result) {
            Response::error('Pending withdrawals not found', 404);
        }

        return $result;
    }

    public static function createWithdrawal(int $user_id, array $input, string $method) {
        $conn = Database::getConnection();
        $method = strtolower(trim($method));

        if ($method === 'skrill1tap') {
            Response::error('Skrill 1-Tap is deposit-only and does not support withdrawals.', 400);
        }

        $amount = isset($input['amount']) ? floatval($input['amount']) : 0;
        if ($amount <= 0) {
            Response::error('Invalid amount provided.', 400);
        }

        $bank_name      = $input['bank_name'] ?? null;
        $account_number = $input['account_number'] ?? null;
        $account_name   = $input['account_name'] ?? null;
        $ifsc_code      = $input['ifsc_code'] ?? null;
        $branch         = $input['branch'] ?? null;
        $upi_id         = $input['upi_id'] ?? null;
        $coin           = !empty($input['coin']) ? strtoupper(trim((string)$input['coin'])) : null;
        $network        = !empty($input['network']) ? trim((string)$input['network']) : null;
        $address        = !empty($input['address']) ? trim((string)$input['address']) : null;

        $keys = require __DIR__ . '/../config/keys.php';

        if ($method === 'crypto') {
            if (empty($coin) || empty($network) || empty($address)) {
                Response::error('Coin, network, and destination address are required.', 422);
            }
            $wStmt = $conn->prepare("SELECT id, coin, network, is_enabled, min_amount FROM payment_wallets WHERE UPPER(coin) = ? AND LOWER(network) = LOWER(?) AND sort_order > 0 LIMIT 1");
            $wStmt->bind_param("ss", $coin, $network);
            $wStmt->execute();
            $wallet = $wStmt->get_result()->fetch_assoc();
            $wStmt->close();

            if (!$wallet || (int)$wallet['is_enabled'] !== 1) {
                Response::error('Selected cryptocurrency/network is currently disabled.', 400);
            }
            $minAmount = floatval($wallet['min_amount'] ?? 0);
            if ($minAmount > 0 && $amount < $minAmount) {
                Response::error('Minimum withdrawal amount for ' . $wallet['coin'] . ' (' . $wallet['network'] . ') is $' . number_format($minAmount, 2) . ' USD.', 422);
            }
            $coin    = strtolower($wallet['coin']);
            $network = $wallet['network'];
            $branch  = 'crypto';
        } elseif ($method === 'bank' || $method === 'bank-transfer') {
            $branch = !empty($branch) ? $branch : 'Main';
        } elseif ($method === 'upi') {
            $keyId = trim((string)($keys['razorpay']['key_id'] ?? ''));
            $keySecret = trim((string)($keys['razorpay']['key_secret'] ?? ''));
            $merchantUpi = trim((string)($keys['razorpay']['merchant_upi'] ?? ''));
            if (($keyId === '' || $keySecret === '') && $merchantUpi === '') {
                Response::error('UPI withdrawals are currently unavailable. Merchant configuration is missing.', 400);
            }
            $bank_name = 'UPI';
            $branch = 'upi';
            $account_number = $upi_id;
        } elseif ($method === 'paypal') {
            $paypalClientId = trim((string)($keys['paypal']['client_id'] ?? ''));
            $paypalClientSecret = trim((string)($keys['paypal']['client_secret'] ?? ''));
            if ($paypalClientId === '' || $paypalClientSecret === '') {
                Response::error('PayPal withdrawals are currently unavailable. Merchant credentials are not configured.', 400);
            }
            $paypalEmail = trim((string)($input['account_number'] ?? ($input['paypal_email'] ?? '')));
            if ($paypalEmail === '' || !filter_var($paypalEmail, FILTER_VALIDATE_EMAIL)) {
                Response::error('A valid PayPal email address is required for withdrawal.', 422);
            }
            $bank_name = 'PayPal';
            $branch = 'paypal';
            $account_number = $paypalEmail;
            $account_name = !empty($input['account_name']) ? $input['account_name'] : 'PayPal User';
        } elseif ($method === 'card') {
            if (trim((string)($keys['stripe']['secret_key'] ?? '')) === '') {
                Response::error('Card withdrawals are currently unavailable.', 400);
            }
            $bank_name = 'Card Payout';
            $branch = 'card';
        } elseif ($method === 'airtm') {
            if (trim((string)($keys['airtm']['api_key'] ?? '')) === '' || trim((string)($keys['airtm']['api_secret'] ?? '')) === '') {
                Response::error('AirTM withdrawals are currently unavailable.', 400);
            }
            $bank_name = 'AirTM';
            $branch = 'airtm';
            $account_number = trim((string)($input['account_number'] ?? ($input['email'] ?? '')));
        } elseif ($method === 'skrill') {
            if (trim((string)($keys['skrill']['merchant_email'] ?? '')) === '') {
                Response::error('Skrill withdrawals are currently unavailable.', 400);
            }
            $skrillEmail = trim((string)($input['account_number'] ?? ($input['email'] ?? '')));
            if ($skrillEmail === '' || !filter_var($skrillEmail, FILTER_VALIDATE_EMAIL)) {
                Response::error('A valid Skrill email address is required for withdrawal.', 422);
            }
            $bank_name = 'Skrill';
            $branch = 'skrill';
            $account_number = $skrillEmail;
        } elseif ($method === 'neteller') {
            if (trim((string)($keys['neteller']['client_id'] ?? '')) === '' || trim((string)($keys['neteller']['client_secret'] ?? '')) === '') {
                Response::error('Neteller withdrawals are currently unavailable.', 400);
            }
            $bank_name = 'Neteller';
            $branch = 'neteller';
            $account_number = trim((string)($input['account_number'] ?? ($input['email'] ?? '')));
        } elseif ($method === 'jeton') {
            if (trim((string)($keys['jeton']['api_key'] ?? '')) === '') {
                Response::error('JetonBank withdrawals are currently unavailable.', 400);
            }
            $bank_name = 'JetonBank';
            $branch = 'jeton';
            $account_number = trim((string)($input['account_number'] ?? ($input['email'] ?? '')));
        } elseif ($method === 'pol') {
            if (trim((string)($keys['polygon']['deposit_address'] ?? '')) === '') {
                Response::error('Polygon (POL) withdrawals are currently unavailable.', 400);
            }
            if (empty($address)) {
                Response::error('A valid Polygon destination address is required.', 422);
            }
            $coin = 'pol';
            $network = 'Polygon';
            $bank_name = 'Polygon POL';
            $branch = 'pol';
        } elseif ($method === 'icashone') {
            if (trim((string)($keys['icashone']['merchant_id'] ?? '')) === '' || trim((string)($keys['icashone']['api_key'] ?? '')) === '') {
                Response::error('iCash.One withdrawals are currently unavailable.', 400);
            }
            $bank_name = 'iCash.One';
            $branch = 'icashone';
            $account_number = trim((string)($input['account_number'] ?? ($input['email'] ?? '')));
        } elseif ($method === 'voucherry') {
            if (trim((string)($keys['voucherry']['merchant_id'] ?? '')) === '' || trim((string)($keys['voucherry']['api_key'] ?? '')) === '') {
                Response::error('Voucherry withdrawals are currently unavailable.', 400);
            }
            $bank_name = 'Voucherry';
            $branch = 'voucherry';
            $account_number = trim((string)($input['account_number'] ?? ($input['email'] ?? '')));
        } elseif ($method === 'paystack') {
            if (trim((string)($keys['paystack']['secret_key'] ?? '')) === '') {
                Response::error('Paystack withdrawals are currently unavailable.', 400);
            }
            $branch = 'paystack';
        } else {
            Response::error('Unsupported withdrawal method.', 400);
        }

        $tx_ref = uniqid("tx_");
        $date = gmdate('Y-m-d H:i:s');
        $account_id = 'wallet';

        // Ensure user has no other pending withdrawal
        $check = $conn->prepare("SELECT id FROM pending_withdrawals WHERE user_id = ? LIMIT 1");
        $check->bind_param("i", $user_id);
        $check->execute();
        $pending_withdrawal = $check->get_result()->fetch_assoc();
        $check->close();
        if ($pending_withdrawal) {
            Response::error('You already have a pending withdrawal request awaiting admin review.', 400);
        }

        // Check central wallet balance before starting transaction
        $balance = WalletService::getBalance($user_id);
        if ($balance < $amount) {
            Response::error('Insufficient wallet balance', 402);
        }

        if (class_exists('HookManager')) {
            $gate = HookManager::applyFilters('withdraw.before_create', [
                'allowed'        => true,
                'message'        => '',
                'code'           => 400,
                'user_id'        => $user_id,
                'method'         => $method,
                'amount'         => $amount,
                'wallet_balance' => $balance,
            ]);
            if (is_array($gate) && array_key_exists('allowed', $gate) && !$gate['allowed']) {
                $errMsg = trim((string)($gate['message'] ?? '')) ?: 'Withdrawal blocked by platform rule.';
                $errCode = (int)($gate['code'] ?? 400);
                if ($errCode < 400 || $errCode >= 500) {
                    $errCode = 400;
                }
                Response::error($errMsg, $errCode);
            }
        }

        $conn->begin_transaction();

        try {
            // Atomic row lock + debit from users.wallet_balance (transaction logged upon admin approval)
            WalletService::debit($user_id, $amount, $tx_ref, 'withdraw', true, false);

            $stmt = $conn->prepare("INSERT INTO pending_withdrawals (user_id, account, payment_ref, amount, coin, network, address, bank_name, account_name, account_number, ifsc_code, branch, upi_id, date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            if (!$stmt) {
                throw new Exception('Prepare failed');
            }
            $stmt->bind_param("sssdssssssssss", $user_id, $account_id, $tx_ref, $amount, $coin, $network, $address, $bank_name, $account_name, $account_number, $ifsc_code, $branch, $upi_id, $date);
            if (!$stmt->execute()) {
                throw new Exception('Failed to create pending withdrawal');
            }
            $stmt->close();

            // Log to payments table
            $insert = $conn->prepare("INSERT INTO payments (user_id, account, amount, tx_ref, method, coin, network, address, bank_name, account_number, ifsc_code, branch, upi_id, type, status, date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $payMethod = "withdrawal";
            $type = "debit";
            $status = "pending";
            $insert->bind_param("ssdsssssssssssss", $user_id, $account_id, $amount, $tx_ref, $payMethod, $coin, $network, $address, $bank_name, $account_number, $ifsc_code, $branch, $upi_id, $type, $status, $date);
            if (!$insert->execute()) {
                throw new Exception('Failed to record withdrawal payment');
            }
            $insert->close();

            $conn->commit();

            $wdMethod = !empty($coin) ? 'crypto' : (!empty($upi_id) ? 'upi' : 'bank-transfer');
            UsdPaymentMethodsService::recordUsage($wdMethod, $coin ?: null, $network ?: null);

            $notifyMethod = $coin ? strtoupper($coin) . ($network ? " ({$network})" : '') : ($bank_name ?: 'Bank Transfer');
            NotificationService::sendWithdrawalPendingNotification($user_id, $amount, $notifyMethod);

            if (class_exists('HookManager')) {
                HookManager::doAction('withdraw.created', [
                    'user_id' => (int)$user_id,
                    'amount'  => (float)$amount,
                    'tx_ref'  => $tx_ref,
                    'method'  => $wdMethod,
                    'coin'    => $coin ?: null,
                    'network' => $network ?: null,
                ]);
            }

            $payments = PaymentService::getUserPayments($user_id);
            return Response::success($payments);
        } catch (Exception $e) {
            $conn->rollback();
            if ($e->getMessage() === 'Insufficient wallet balance.') {
                Response::error('Insufficient wallet balance', 402);
            }
            error_log("ERROR " . $e);
            Response::error('Something went wrong. Please try again', 500);
        }
    }

    public static function approveWithdrawal($id) {
        $conn = Database::getConnection();

        // Find pending withdrawal
        $check = $conn->prepare("SELECT id, user_id, amount, account, payment_ref, coin, network, bank_name, branch, account_name, account_number, ifsc_code, address, upi_id FROM pending_withdrawals WHERE id = ?");
        $check->bind_param("s", $id);
        if (!$check->execute()) {
            Response::error('Failed to fetch pending withdrawal', 500);
        }
        $pending_withdrawal = $check->get_result()->fetch_assoc();
        $check->close();
        if (!$pending_withdrawal) {
            Response::error('Pending withdrawal does not exist', 400);
        }

        // Automated Payout APIs (triggered only on Admin approval)
        $branch = strtolower((string)($pending_withdrawal['branch'] ?? ''));
        $bankName = (string)($pending_withdrawal['bank_name'] ?? '');
        if ($branch === 'paypal' || $bankName === 'PayPal') {
            require_once __DIR__ . '/PayPalService.php';
            $payoutResult = PayPalService::initiatePayout($pending_withdrawal);
            if (!$payoutResult['success']) {
                Response::error('PayPal payout failed: ' . ($payoutResult['message'] ?? 'Unknown error'), 400);
            }
        } elseif ($branch === 'paystack' && !empty($pending_withdrawal['ifsc_code'])) {
            require_once __DIR__ . '/PaystackService.php';
            $payoutResult = PaystackService::initiatePayout($pending_withdrawal);
            if (!$payoutResult['success']) {
                Response::error('Paystack payout failed: ' . ($payoutResult['message'] ?? 'Unknown error'), 400);
            }
        }

        $amount = floatval($pending_withdrawal['amount']);
        $user_id = (int)$pending_withdrawal['user_id'];
        $payment_ref = $pending_withdrawal['payment_ref'];

        $conn->begin_transaction();

        try {
            $stmt = $conn->prepare("DELETE FROM pending_withdrawals WHERE id = ?");
            $stmt->bind_param("s", $id);
            if (!$stmt->execute()) {
                throw new Exception('Failed to delete pending withdrawal');
            }
            $stmt->close();

            $status = 'success';
            $upd = $conn->prepare("UPDATE payments SET status = ? WHERE tx_ref = ?");
            $upd->bind_param("ss", $status, $payment_ref);
            if (!$upd->execute()) {
                throw new Exception('Status update failed');
            }
            $upd->close();

            $walletBalance = WalletService::getBalance($user_id);

            TransactionService::createTransaction(
                $user_id,
                'wallet',
                'wallet',
                'withdraw',
                $payment_ref,
                "-$amount",
                $walletBalance
            );

            $conn->commit();
            $methodName = !empty($pending_withdrawal['coin'])
                ? strtoupper((string)$pending_withdrawal['coin'])
                : (!empty($pending_withdrawal['bank_name']) ? $pending_withdrawal['bank_name'] : 'Withdrawal');
            NotificationService::sendWithdrawalApprovedNotification($user_id, $amount, $methodName);

            if (class_exists('HookManager')) {
                HookManager::doAction('withdraw.approved', [
                    'id'          => $id,
                    'user_id'     => $user_id,
                    'amount'      => $amount,
                    'payment_ref' => $payment_ref,
                    'method'      => $methodName,
                ]);
            }

            Response::success('Withdrawal approved');
        } catch (Exception $e) {
            $conn->rollback();
            error_log("ERROR " . $e);
            Response::error("An error occured: " . $e->getMessage(), 500);
        }
    }

    public static function declineWithdrawal($id) {
        $conn = Database::getConnection();

        $check = $conn->prepare("SELECT user_id, account, amount, payment_ref FROM pending_withdrawals WHERE id = ?");
        $check->bind_param("s", $id);
        if (!$check->execute()) {
            Response::error('Failed to fetch pending withdrawal', 500);
        }
        $pending_withdrawal = $check->get_result()->fetch_assoc();
        $check->close();
        if (!$pending_withdrawal) {
            Response::error('Pending withdrawal does not exist', 400);
        }

        $amount = floatval($pending_withdrawal['amount']);
        $user_id = (int)$pending_withdrawal['user_id'];
        $payment_ref = $pending_withdrawal['payment_ref'];

        $conn->begin_transaction();

        try {
            WalletService::credit($user_id, $amount, $payment_ref . '_refund', 'deposit', true);

            $stmt = $conn->prepare("DELETE FROM pending_withdrawals WHERE id = ?");
            $stmt->bind_param("s", $id);
            if (!$stmt->execute()) {
                throw new Exception('Failed to delete pending withdrawal');
            }
            $stmt->close();

            $status = 'cancelled';
            $upd = $conn->prepare("UPDATE payments SET status = ? WHERE tx_ref = ?");
            $upd->bind_param("ss", $status, $payment_ref);
            if (!$upd->execute()) {
                throw new Exception('Status update failed');
            }
            $upd->close();

            $conn->commit();
            NotificationService::sendWithdrawalRejectedNotification($user_id, $amount);

            if (class_exists('HookManager')) {
                HookManager::doAction('withdraw.declined', [
                    'id'          => $id,
                    'user_id'     => $user_id,
                    'amount'      => $amount,
                    'payment_ref' => $payment_ref,
                ]);
            }

            Response::success('Withdrawal declined and refunded to wallet');
        } catch (Exception $e) {
            $conn->rollback();
            error_log("ERROR " . $e);
            Response::error("An error occured: " . $e->getMessage(), 500);
        }
    }
}



?>
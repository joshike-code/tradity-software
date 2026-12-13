<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../services/WalletService.php';
require_once __DIR__ . '/../services/NotificationService.php';
require_once __DIR__ . '/../services/ReferralService.php';

class CryptoPaymentService
{
    public static function createCryptoPayment(int $user_id, array $input)
    {
        $conn = Database::getConnection();

        $amount  = isset($input['amount']) ? floatval($input['amount']) : 0;
        $address = trim((string)($input['address'] ?? ''));
        $coin    = strtoupper(trim((string)($input['coin'] ?? '')));
        $network = trim((string)($input['network'] ?? ''));

        if ($amount <= 0) {
            Response::error('Invalid amount provided.', 400);
        }
        if ($coin === '') {
            Response::error('Coin is required.', 422);
        }

        // Validate against official payment_wallets catalog (must be enabled)
        $matchedWallet = null;
        if ($network !== '') {
            $stmtW = $conn->prepare("SELECT id, coin, network, address, is_enabled, min_amount FROM payment_wallets WHERE UPPER(coin) = ? AND LOWER(network) = LOWER(?) AND sort_order > 0 LIMIT 1");
            $stmtW->bind_param("ss", $coin, $network);
        } else {
            $stmtW = $conn->prepare("SELECT id, coin, network, address, is_enabled, min_amount FROM payment_wallets WHERE UPPER(coin) = ? AND sort_order > 0 ORDER BY sort_order ASC LIMIT 1");
            $stmtW->bind_param("s", $coin);
        }
        $stmtW->execute();
        $matchedWallet = $stmtW->get_result()->fetch_assoc();
        $stmtW->close();

        if (!$matchedWallet || (int)$matchedWallet['is_enabled'] !== 1) {
            Response::error('Selected cryptocurrency/network is currently disabled.', 400);
        }

        $configuredAddress = trim((string)($matchedWallet['address'] ?? ''));
        if ($configuredAddress === '') {
            Response::error('Deposit address for this network is not configured yet.', 400);
        }
        if ($address !== '' && $address !== $configuredAddress) {
            Response::error('Invalid wallet address provided.', 400);
        }

        $minAmount = floatval($matchedWallet['min_amount'] ?? 0);
        if ($minAmount > 0 && $amount < $minAmount) {
            Response::error('Minimum deposit amount is $' . number_format($minAmount, 2) . ' USD.', 422);
        }

        $canonicalCoin    = strtolower($matchedWallet['coin']);
        $canonicalNetwork = $matchedWallet['network'];
        $account_id       = 'wallet';
        $tx_ref           = uniqid("tx_");
        $date             = gmdate('Y-m-d H:i:s');

        $proofPath = null;
        if (!empty($input['proof'])) {
            require_once __DIR__ . '/PaymentService.php';
            $proofPath = PaymentService::saveProofFile($user_id, $input['proof']);
            if (!$proofPath) {
                Response::error('Invalid payment proof file. Allowed types: JPG, PNG, WEBP, PDF up to 5MB.', 422);
            }
        }

        $stmt = $conn->prepare("INSERT INTO payments (user_id, account, amount, tx_ref, method, status, address, coin, network, proof, type, payment_type, date)
                                VALUES (?, ?, ?, ?, 'crypto', 'pending', ?, ?, ?, ?, 'credit', 'Crypto', ?)");
        if (!$stmt) {
            Response::error('Crypto payment failed.', 500);
        }

        $stmt->bind_param("isdssssss", $user_id, $account_id, $amount, $tx_ref, $configuredAddress, $canonicalCoin, $canonicalNetwork, $proofPath, $date);
        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Could not create crypto payment.', 500);
        }
        $stmt->close();

        NotificationService::sendDepositPendingNotification($user_id, $amount, strtoupper($canonicalCoin) . ' (' . $canonicalNetwork . ')');

        if (class_exists('HookManager')) {
            HookManager::doAction('deposit.created', [
                'user_id' => $user_id,
                'method'  => 'crypto',
                'coin'    => strtoupper($canonicalCoin),
                'network' => $canonicalNetwork,
                'amount'  => (float)$amount,
                'tx_ref'  => $tx_ref,
                'status'  => 'pending',
            ]);
        }

        return Response::success([
            'message' => 'Payment request submitted for approval',
            'amount'  => $amount,
            'coin'    => strtoupper($canonicalCoin),
            'network' => $canonicalNetwork,
            'tx_ref'  => $tx_ref,
            'status'  => 'pending',
        ]);
    }

    public static function updateCryptoPaymentStatus($id, $input)
    {
        $conn = Database::getConnection();

        $status = $input['status'] ?? null;
        $amount = isset($input['amount']) ? floatval($input['amount']) : null;
        if ($status !== 'success' && $status !== 'failed') {
            Response::error('Invalid status values', 400);
        }

        $paymentStmt = $conn->prepare("SELECT id, user_id, tx_ref, coin, amount, status FROM payments WHERE id = ? AND method IN ('crypto', 'paymento') LIMIT 1");
        if (!$paymentStmt) {
            Response::error('Invalid selection', 400);
        }
        $paymentStmt->bind_param("s", $id);
        $paymentStmt->execute();
        $payment = $paymentStmt->get_result()->fetch_assoc();
        $paymentStmt->close();

        if (!$payment) {
            Response::error('Crypto payment record not found', 404);
        }

        if ($amount === null || $amount <= 0) {
            $amount = floatval($payment['amount']);
        }

        if ($payment['status'] === 'success') {
            Response::success([
                'message' => 'Payment already approved',
                'status'  => 'success',
                'amount'  => $amount,
                'id'      => $id
            ]);
        }

        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("UPDATE payments SET status = ?, amount = ? WHERE id = ?");
            $stmt->bind_param("sds", $status, $amount, $id);
            if (!$stmt->execute()) {
                $stmt->close();
                throw new \RuntimeException('Status update failed');
            }
            $stmt->close();

            if ($status === 'success') {
                WalletService::credit((int)$payment['user_id'], $amount, $payment['tx_ref'], 'deposit', true);
                NotificationService::sendDepositApprovedNotification((int)$payment['user_id'], $amount, strtoupper((string)$payment['coin']));
                ReferralService::handleReferralBonus((string)$payment['user_id'], $amount, $payment['tx_ref']);
            } elseif ($status === 'failed') {
                NotificationService::sendDepositRejectedNotification((int)$payment['user_id'], $amount);
            }

            $conn->commit();

            if (class_exists('HookManager')) {
                HookManager::doAction('deposit.status_updated', [
                    'id'      => $id,
                    'user_id' => (int)$payment['user_id'],
                    'method'  => 'crypto',
                    'coin'    => strtoupper((string)($payment['coin'] ?? '')),
                    'status'  => $status,
                    'amount'  => (float)$amount,
                    'tx_ref'  => $payment['tx_ref'],
                ]);
            }

            Response::success([
                'message' => 'Status for user updated successfully',
                'status'  => $status,
                'amount'  => $amount,
                'id'      => $id
            ]);
        } catch (\Throwable $e) {
            $conn->rollback();
            Response::error('Failed to update crypto payment status: ' . $e->getMessage(), 500);
        }
    }
}

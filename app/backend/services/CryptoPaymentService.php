<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../services/PaymentWalletsService.php';
require_once __DIR__ . '/../services/TradeAccountService.php';
require_once __DIR__ . '/../services/TransactionService.php';
require_once __DIR__ . '/../services/NotificationService.php';

class CryptoPaymentService
{
    public static function createCryptoPayment(int $user_id, array $input) {
        $conn = Database::getConnection();
    
        $amount = $input['amount'] ?? null;
        $address = $input['address'] ?? null;
        $coin = $input['coin'] ?? null;
        $coin = strtolower($coin);
    
        // Validate amount
        if ($amount <= 0) {
          Response::error('Invalid amount provided.', 400);
        }
    
        // Validate that coin + address exists in allowed wallets
        $wallets = PaymentWalletsService::getAllWallets(true);
        $valid = false;

    
        if (is_array($wallets)) {
            foreach ($wallets as $wallet) {
                $walletCoin = strtolower($wallet['coin'] ?? '');
                $walletAddress = trim($wallet['address'] ?? '');
        
                if ($walletCoin === $coin && $walletAddress === $address) {
                    $valid = true;
                    break;
                }
            }
        }
    
        if (!$valid) {
          Response::error('Invalid coin or address. Please use one of the supported wallet addresses.', 400);
        }

        $account = TradeAccountService::getUserCurrentAccount($user_id);
        $account_id = $account['id_hash'];
    
        $tx_ref = uniqid("tx_");
        $date = gmdate('Y-m-d H:i:s');
    
        $proofPath = null;
        if (!empty($input['proof'])) {
            require_once __DIR__ . '/PaymentService.php';
            $proofPath = PaymentService::saveProofFile($user_id, $input['proof']);
        }

        $stmt = $conn->prepare("INSERT INTO payments (user_id, account, amount, tx_ref, method, status, address, coin, proof, date)
                                VALUES (?, ?, ?, ?, 'crypto', 'pending', ?, ?, ?, ?)");
    
        if (!$stmt) {
          Response::error('Crypto payment failed', 500);
        }
    
        $stmt->bind_param("isdsssss", $user_id, $account_id, $amount, $tx_ref, $address, $coin, $proofPath, $date);
    
        if (!$stmt->execute()) {
          Response::error('Could not create crypto payment.', 500);
        }
    
        $stmt->close();

        TradeAccountService::updateFirstDeposit($account);
        NotificationService::sendDepositPendingNotification($user_id, $amount, strtoupper($coin));
    
        return Response::success([
          'message' => 'Payment request submitted for approval',
          'amount' => $amount,
          'coin' => $coin,
          'tx_ref' => $tx_ref
        ]);
    }
      
      public static function updateCryptoPaymentStatus($id, $input)
      {
        $conn = Database::getConnection();

        $status = $input['status'] ?? null;
        $amount = $input['amount'] ?? null;
        if($status !== 'success' && $status !== 'failed') {
          Response::error('Invalid status values', 400);
        }

        $paymentStmt = $conn->prepare("SELECT user_id, tx_ref, coin, account FROM payments WHERE id = ? AND method = 'crypto'");
        if(!$paymentStmt) {
          Response::error('Invalid selection', 400);
        }
        $paymentStmt->bind_param("s", $id);
        $paymentStmt->execute();
        $paymentResult = $paymentStmt->get_result();
        $payment = $paymentResult->fetch_assoc();


        $stmt = $conn->prepare("UPDATE payments SET status = ?, amount = ? WHERE id = ?");
        $stmt->bind_param("sds", $status, $amount, $id);

        if(!$stmt->execute()) {
          Response::error('Status update failed', 500);
        }

        // Update user balance
        if ($status === 'success') {
          $updateBalanceSql = "UPDATE accounts SET balance = balance + ? WHERE id_hash = ?";
          $balanceStmt = $conn->prepare($updateBalanceSql);
          $balanceStmt->bind_param("ds", $amount, $payment['account']);
          $balanceStmt->execute();
          $balanceStmt->close();
          
          $account = TradeAccountService::getAccountById($payment['user_id'], $payment['account']);
          NotificationService::sendDepositApprovedNotification($payment['user_id'], $amount, strtoupper($payment['coin']));

          TransactionService::createTransaction(
            $payment['user_id'],
            $payment['account'],
            'wallet',
            'deposit',
            $payment['tx_ref'],
            "+$amount",
            $account['balance']
          );
        }

        if ($status === 'failed') {
          NotificationService::sendDepositRejectedNotification($payment['user_id'], $amount);
        }

        Response::success([
          'message' => 'Status for user updated successfully',
          'status' => $status,
          'amount' => $amount,
          'id' => $id
        ]);
    }
}



?>
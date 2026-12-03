<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/WebhookHelper.php';
require_once __DIR__ . '/../services/WalletService.php';
require_once __DIR__ . '/../services/NotificationService.php';
require_once __DIR__ . '/../services/ReferralService.php';

class PaystackService
{
    public static function createPaystackPayment(int $user_id, array $input)
    {
        $amount = isset($input['amount']) ? floatval($input['amount']) : 0;
        if ($amount <= 0) {
            return Response::error('Invalid amount provided.', 400);
        }

        $keys = require(__DIR__ . '/../config/keys.php');
        $secretKey = $keys['paystack']['secret_key'] ?? '';
        $publicKey = $keys['paystack']['public_key'] ?? '';

        if (empty($secretKey)) {
            return Response::error('Paystack API keys are not configured. Please add PAYSTACK_SECRET_KEY to .env', 400);
        }

        $account_id = 'wallet';
        $source = !empty($input['source']) ? trim((string)$input['source']) : 'portfolio';

        $conn = Database::getConnection();
        $tx_ref = uniqid("tx_paystack_");
        $date = gmdate('Y-m-d H:i:s');

        // Fetch user email
        $userStmt = $conn->prepare("SELECT email FROM users WHERE id = ? LIMIT 1");
        $userStmt->bind_param("i", $user_id);
        $userStmt->execute();
        $userRow = $userStmt->get_result()->fetch_assoc();
        $userStmt->close();
        $email = $input['email'] ?? ($userRow['email'] ?? 'customer@traditi.com');

        // Official Paystack Transaction Initialization API
        $ch = curl_init('https://api.paystack.co/transaction/initialize');
        $callbackUrl = WebhookHelper::buildFrontendCallbackUrl('paystack', $tx_ref, $source);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode([
                'email' => $email,
                'amount' => round($amount * 100), // in subunit (cents)
                'reference' => $tx_ref,
                'currency' => 'USD',
                'callback_url' => $callbackUrl,
                'metadata' => [
                    'user_id' => $user_id,
                    'account_id' => $account_id
                ]
            ]),
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer " . $secretKey,
                "Content-Type: application/json"
            ],
            CURLOPT_TIMEOUT => 30
        ]);
        $rawResponse = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $resData = $rawResponse ? json_decode($rawResponse, true) : null;
        if ($httpCode >= 400 || empty($resData['data']['authorization_url'])) {
            $msg = $resData['message'] ?? 'Failed to initialize transaction on Paystack API';
            return Response::error('Paystack API error: ' . $msg, 400);
        }

        $authorizationUrl = $resData['data']['authorization_url'];
        $accessCode = $resData['data']['access_code'] ?? null;

        // Record pending payment in database only after successful API initiation
        $stmt = $conn->prepare("INSERT INTO payments (user_id, account, amount, tx_ref, method, status, payment_type, date) VALUES (?, ?, ?, ?, 'paystack', 'pending', 'Paystack', ?)");
        $stmt->bind_param("isdss", $user_id, $account_id, $amount, $tx_ref, $date);
        if (!$stmt->execute()) {
            return Response::error('Could not create payment record', 500);
        }
        $stmt->close();

        return Response::success([
            'message' => 'Paystack payment initiated successfully',
            'tx_ref' => $tx_ref,
            'amount' => $amount,
            'method' => 'paystack',
            'public_key' => $publicKey,
            'checkout_url' => $authorizationUrl,
            'authorization_url' => $authorizationUrl,
            'access_code' => $accessCode,
            'embeddable' => false
        ]);
    }

    public static function confirmPaystackPayment(int $user_id, array $input)
    {
        $conn = Database::getConnection();
        $tx_ref = $input['tx_ref'] ?? null;

        if (!$tx_ref) {
            return Response::error('Missing transaction reference', 400);
        }

        $stmt = $conn->prepare("SELECT id, user_id, account, amount, status, tx_ref FROM payments WHERE tx_ref = ? AND user_id = ? LIMIT 1");
        $stmt->bind_param("si", $tx_ref, $user_id);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$payment) {
            return Response::error('Payment record not found', 404);
        }

        if ($payment['status'] === 'success') {
            return Response::success([
                'message' => 'Payment already completed',
                'tx_ref' => $tx_ref,
                'status' => 'success'
            ]);
        }

        $keys = require(__DIR__ . '/../config/keys.php');
        $secretKey = $keys['paystack']['secret_key'] ?? '';

        if (empty($secretKey)) {
            return Response::error('Paystack secret key is not configured in .env', 400);
        }

        // Official Paystack Verification Endpoint: GET https://api.paystack.co/transaction/verify/:reference
        $ch = curl_init("https://api.paystack.co/transaction/verify/" . urlencode($tx_ref));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer " . $secretKey,
                "Content-Type: application/json"
            ],
            CURLOPT_TIMEOUT => 30
        ]);
        $verifyResponse = curl_exec($ch);
        curl_close($ch);

        $verified = false;
        $verifiedAmount = $payment['amount'];

        if ($verifyResponse) {
            $vData = json_decode($verifyResponse, true);
            if (isset($vData['status']) && $vData['status'] === true && isset($vData['data']['status']) && $vData['data']['status'] === 'success') {
                $verified = true;
                if (isset($vData['data']['amount'])) {
                    $verifiedAmount = $vData['data']['amount'] / 100;
                }
            }
        }

        if (!$verified) {
            return Response::error('Payment has not been confirmed as paid on Paystack.', 400);
        }

        self::fulfillPayment($payment, $verifiedAmount, $tx_ref);

        $walletBalance = WalletService::getBalance((int)$payment['user_id']);
        return Response::success([
            'message' => 'Paystack payment confirmed and balance updated',
            'status' => 'success',
            'amount' => $verifiedAmount,
            'balance' => $walletBalance,
            'tx_ref' => $tx_ref
        ]);
    }

    public static function fulfillPayment(array $payment, float $amount, string $tx_ref)
    {
        $conn = Database::getConnection();
        $date = gmdate('Y-m-d H:i:s');
        $status = 'success';

        $conn->begin_transaction();
        try {
            $upStmt = $conn->prepare("UPDATE payments SET status = ?, amount = ?, date = ? WHERE id = ?");
            $upStmt->bind_param("sdsi", $status, $amount, $date, $payment['id']);
            $upStmt->execute();
            $upStmt->close();

            WalletService::credit((int)$payment['user_id'], $amount, $tx_ref, 'deposit', true);
            NotificationService::sendDepositApprovedNotification((int)$payment['user_id'], $amount, 'USD');
            ReferralService::handleReferralBonus((string)$payment['user_id'], $amount, $tx_ref);

            $conn->commit();
            return true;
        } catch (Exception $e) {
            $conn->rollback();
            throw $e;
        }
    }

    public static function handlePaystackWebhook()
    {
        $input = file_get_contents("php://input");
        $keys = require(__DIR__ . '/../config/keys.php');
        $secretKey = $keys['paystack']['secret_key'] ?? '';
        $signature = WebhookHelper::getHeader('X-Paystack-Signature');

        if (empty($secretKey)) {
            http_response_code(500);
            echo json_encode(['error' => 'Paystack secret key not configured']);
            exit;
        }

        // Validate HMAC-SHA512 signature
        $computed = hash_hmac('sha512', $input, $secretKey);
        if (!hash_equals($computed, $signature)) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Invalid signature']);
            exit;
        }

        $payload = json_decode($input, true);
        $eventName = $payload['event'] ?? '';
        $data = $payload['data'] ?? null;

        if ($eventName === 'charge.success') {
            if (!$data || !isset($data['reference'], $data['amount'])) {
                Response::error("Invalid webhook payload", 400);
            }

            $tx_ref = $data['reference'];
            $amount = $data['amount'] / 100;

            $conn = Database::getConnection();
            $stmt = $conn->prepare("SELECT id, user_id, account, amount, status FROM payments WHERE tx_ref = ? LIMIT 1");
            $stmt->bind_param("s", $tx_ref);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                Response::success("Transaction not recognized: $tx_ref");
            }

            $payment = $result->fetch_assoc();
            $stmt->close();

            if ($payment['status'] === 'success') {
                Response::success("Transaction already fulfilled");
            }

            try {
                self::fulfillPayment($payment, $amount, $tx_ref);
                Response::success("Webhook processed: wallet balance credited");
            } catch (Exception $e) {
                Response::error("Webhook error: " . $e->getMessage(), 500);
            }
        }

        if (in_array($eventName, ['transfer.success', 'transfer.failed', 'transfer.reversed'], true)) {
            $tx_ref = $data['reference'] ?? null;
            if ($tx_ref) {
                $conn = Database::getConnection();
                $stmt = $conn->prepare("SELECT id, user_id, amount, status FROM payments WHERE tx_ref = ? AND method = 'withdrawal' LIMIT 1");
                $stmt->bind_param("s", $tx_ref);
                $stmt->execute();
                $payment = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if ($payment) {
                    if ($eventName === 'transfer.success' && $payment['status'] !== 'success') {
                        $upd = $conn->prepare("UPDATE payments SET status = 'success' WHERE id = ?");
                        $upd->bind_param("i", $payment['id']);
                        $upd->execute();
                        $upd->close();
                    } elseif (($eventName === 'transfer.failed' || $eventName === 'transfer.reversed') && !in_array($payment['status'], ['failed', 'cancelled'], true)) {
                        $conn->begin_transaction();
                        try {
                            $upd = $conn->prepare("UPDATE payments SET status = 'failed' WHERE id = ?");
                            $upd->bind_param("i", $payment['id']);
                            $upd->execute();
                            $upd->close();

                            $refundAmount = floatval($payment['amount']);
                            WalletService::credit((int)$payment['user_id'], $refundAmount, $tx_ref . '_refund', 'deposit', true);
                            NotificationService::sendWithdrawalRejectedNotification((int)$payment['user_id'], $refundAmount, 'Paystack transfer failed (' . $eventName . ')');
                            $conn->commit();
                        } catch (\Throwable $e) {
                            $conn->rollback();
                        }
                    }
                }
            }
        }

        Response::success("Webhook event processed");
    }

    /**
     * Automated Paystack Transfer Payout triggered only when Admin approves a Paystack withdrawal.
     */
    public static function initiatePayout(array $pending_withdrawal): array
    {
        $keys = require(__DIR__ . '/../config/keys.php');
        $secretKey = trim((string)($keys['paystack']['secret_key'] ?? ''));
        if ($secretKey === '') {
            return [
                'success' => false,
                'message' => 'Paystack secret key is not configured.'
            ];
        }

        $accountNumber = trim((string)($pending_withdrawal['account_number'] ?? ''));
        $bankCode      = trim((string)($pending_withdrawal['ifsc_code'] ?? ''));
        $accountName   = trim((string)($pending_withdrawal['account_name'] ?? 'Customer'));
        $amountUsd     = floatval($pending_withdrawal['amount'] ?? 0);
        $reference     = trim((string)($pending_withdrawal['payment_ref'] ?? uniqid('ps_out_')));

        if ($accountNumber === '' || $bankCode === '' || $amountUsd <= 0) {
            return [
                'success' => false,
                'message' => 'Account number, bank code, and positive amount are required for Paystack transfer.'
            ];
        }

        // Step 1: Create Transfer Recipient
        $ch = curl_init('https://api.paystack.co/transferrecipient');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_POSTFIELDS     => json_encode([
                'type'           => 'nuban',
                'name'           => $accountName,
                'account_number' => $accountNumber,
                'bank_code'      => $bankCode,
                'currency'       => 'NGN',
            ]),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $secretKey,
                'Content-Type: application/json',
            ],
        ]);
        $recRaw = curl_exec($ch);
        $recCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $recData = $recRaw ? json_decode($recRaw, true) : null;
        $recipientCode = $recData['data']['recipient_code'] ?? '';
        if ($recCode >= 400 || empty($recipientCode)) {
            return [
                'success' => false,
                'message' => $recData['message'] ?? 'Failed to create Paystack transfer recipient.'
            ];
        }

        // Step 2: Convert USD using cached exchange rate if present, else fallback 1600
        $ngnRate = 1600.0;
        $cacheFile = __DIR__ . '/../cache/exchange_rate.json';
        if (file_exists($cacheFile)) {
            $rateCache = json_decode((string)@file_get_contents($cacheFile), true);
            if (!empty($rateCache['rate']) && floatval($rateCache['rate']) > 0) {
                $ngnRate = floatval($rateCache['rate']);
            }
        }
        $amountKobo = (int)round($amountUsd * $ngnRate * 100);

        $ch2 = curl_init('https://api.paystack.co/transfer');
        curl_setopt_array($ch2, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_POSTFIELDS     => json_encode([
                'source'    => 'balance',
                'amount'    => $amountKobo,
                'recipient' => $recipientCode,
                'reference' => $reference,
                'reason'    => 'Traditi Withdrawal #' . ($pending_withdrawal['id'] ?? ''),
            ]),
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $secretKey,
                'Content-Type: application/json',
            ],
        ]);
        $trRaw = curl_exec($ch2);
        $trCode = (int)curl_getinfo($ch2, CURLINFO_HTTP_CODE);
        curl_close($ch2);

        $trData = $trRaw ? json_decode($trRaw, true) : null;
        if ($trCode >= 400 || empty($trData['status'])) {
            return [
                'success' => false,
                'message' => $trData['message'] ?? 'Paystack transfer initiation failed.'
            ];
        }

        return [
            'success' => true,
            'message' => 'Paystack transfer initiated',
            'data'    => $trData['data'] ?? null,
        ];
    }
}
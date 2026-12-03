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

class PaymentoService
{
    private static string $baseUrl = 'https://api.paymento.io';
    private static string $coinsCacheFile = __DIR__ . '/../cache/paymento_coins.json';
    private static int $coinsCacheTtl = 300;

    private static function getKeys(): array
    {
        $keys = require __DIR__ . '/../config/keys.php';
        return [
            'api_key'    => trim((string)($keys['paymento']['api_key'] ?? '')),
            'secret_key' => trim((string)($keys['paymento']['secret_key'] ?? '')),
        ];
    }

    public static function isConfigured(): bool
    {
        $cfg = self::getKeys();
        return $cfg['api_key'] !== '' && $cfg['secret_key'] !== '';
    }

    private static function request(string $method, string $path, ?array $payload = null, ?string $apiKeyOverride = null): array
    {
        $cfg = self::getKeys();
        $apiKey = $apiKeyOverride !== null ? trim($apiKeyOverride) : $cfg['api_key'];
        $url = self::$baseUrl . $path;

        $ch = curl_init($url);
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        if ($apiKey !== '') {
            $headers[] = 'Api-Key: ' . $apiKey;
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
        ];

        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload ?? new \stdClass());
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $curlErr !== '') {
            return [
                'ok'        => false,
                'http_code' => $httpCode,
                'data'      => null,
                'error'     => $curlErr ?: 'Paymento API connection failed',
            ];
        }

        $decoded = json_decode($raw, true);
        $ok = ($httpCode >= 200 && $httpCode < 300);

        $errMsg = null;
        if (!$ok || (is_array($decoded) && isset($decoded['success']) && $decoded['success'] === false)) {
            $ok = false;
            $errMsg = is_array($decoded)
                ? ($decoded['message'] ?? ($decoded['error'] ?? 'Paymento returned HTTP ' . $httpCode))
                : 'Paymento returned HTTP ' . $httpCode;
        }

        return [
            'ok'        => $ok,
            'http_code' => $httpCode,
            'data'      => $decoded,
            'raw'       => $raw,
            'error'     => $errMsg,
        ];
    }

    private static function extractCoinCodes($decoded): array
    {
        if (!is_array($decoded)) {
            return [];
        }

        $items = $decoded['body'] ?? ($decoded['coins'] ?? ($decoded['data'] ?? $decoded));
        if (!is_array($items)) {
            return [];
        }

        $codes = [];
        foreach ($items as $item) {
            if (is_string($item) && trim($item) !== '') {
                $codes[] = strtoupper(trim($item));
            } elseif (is_array($item)) {
                if (isset($item['isEnable']) && !$item['isEnable']) {
                    continue;
                }
                if (isset($item['enabled']) && !$item['enabled']) {
                    continue;
                }
                $candidate = $item['code'] ?? ($item['symbol'] ?? ($item['name'] ?? ($item['coin'] ?? '')));
                if (is_string($candidate) && trim($candidate) !== '') {
                    $codes[] = strtoupper(trim($candidate));
                }
            }
        }

        return array_values(array_unique($codes));
    }

    public static function getSupportedCoins(bool $forceRefresh = false): array
    {
        $cfg = self::getKeys();
        if ($cfg['api_key'] === '') {
            return [
                'configured' => false,
                'reachable'  => false,
                'coins'      => [],
                'error'      => 'Paymento API key is not configured.',
            ];
        }

        $cacheDir = dirname(self::$coinsCacheFile);
        $cached = null;
        if (file_exists(self::$coinsCacheFile)) {
            $rawCache = @file_get_contents(self::$coinsCacheFile);
            $parsed = $rawCache ? json_decode($rawCache, true) : null;
            if (is_array($parsed) && isset($parsed['ts'], $parsed['coins']) && is_array($parsed['coins'])) {
                $cached = $parsed;
                if (!$forceRefresh && (time() - (int)$parsed['ts']) < self::$coinsCacheTtl) {
                    return [
                        'configured' => true,
                        'reachable'  => true,
                        'coins'      => $parsed['coins'],
                        'error'      => null,
                    ];
                }
            }
        }

        $res = self::request('GET', '/v1/payment/coins', null, $cfg['api_key']);
        if ($res['ok']) {
            $coins = self::extractCoinCodes($res['data']);
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0755, true);
            }
            @file_put_contents(self::$coinsCacheFile, json_encode([
                'ts'    => time(),
                'coins' => $coins,
            ]));

            return [
                'configured' => true,
                'reachable'  => true,
                'coins'      => $coins,
                'error'      => null,
            ];
        }

        if ($cached !== null) {
            return [
                'configured' => true,
                'reachable'  => false,
                'coins'      => $cached['coins'],
                'error'      => $res['error'],
            ];
        }

        return [
            'configured' => true,
            'reachable'  => false,
            'coins'      => [],
            'error'      => $res['error'] ?? 'Could not fetch Paymento coins.',
        ];
    }

    public static function isWalletSupported(array $wallet, ?array $liveCoins = null): array
    {
        $paymentoCoin = strtoupper(trim((string)($wallet['paymento_coin'] ?? '')));
        if ($paymentoCoin === '') {
            return [
                'supported' => false,
                'reason'    => 'Not supported by Paymento gateway. Switch crypto payment system to Manual or select a Paymento-supported network.',
            ];
        }

        if ($liveCoins !== null && !empty($liveCoins['configured']) && !empty($liveCoins['reachable']) && !empty($liveCoins['coins'])) {
            $normalizedTarget = preg_replace('/[^A-Z0-9]/', '', $paymentoCoin);
            $found = false;
            foreach ($liveCoins['coins'] as $merchantCoin) {
                $upperMerchant = strtoupper(trim((string)$merchantCoin));
                if ($upperMerchant === $paymentoCoin || preg_replace('/[^A-Z0-9]/', '', $upperMerchant) === $normalizedTarget) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                return [
                    'supported' => false,
                    'reason'    => "Enable {$paymentoCoin} in your Paymento dashboard first.",
                ];
            }
        }

        return [
            'supported' => true,
            'reason'    => null,
        ];
    }

    public static function testConnection(): void
    {
        if (!self::isConfigured()) {
            Response::error('Please save both Paymento API Key and Secret Key before testing.', 400);
        }

        $info = self::getSupportedCoins(true);
        if (empty($info['reachable'])) {
            Response::error('Paymento connection failed: ' . ($info['error'] ?? 'Unable to reach api.paymento.io'), 400);
        }

        Response::success([
            'connected'   => true,
            'coins_count' => count($info['coins']),
            'coins'       => $info['coins'],
            'ipn_url'     => WebhookHelper::getBackendBaseUrl() . 'api/webhook/paymento',
        ]);
    }

    public static function syncWebhookUrl(): void
    {
        if (!self::isConfigured()) {
            Response::error('Please save both Paymento API Key and Secret Key before syncing IPN.', 400);
        }

        $ipnUrl = WebhookHelper::getBackendBaseUrl() . 'api/webhook/paymento';
        $res = self::request('POST', '/v1/payment/settings', [
            'ipn_Url'        => $ipnUrl,
            'ipn_HttpMethod' => 1,
        ]);

        if (!$res['ok']) {
            Response::error('Failed to sync IPN webhook with Paymento: ' . ($res['error'] ?? 'Unknown error'), 400);
        }

        Response::success([
            'synced'   => true,
            'ipn_url'  => $ipnUrl,
            'response' => $res['data'],
        ]);
    }

    public static function createPayment(int $user_id, array $input): void
    {
        if (!self::isConfigured()) {
            Response::error('Paymento crypto gateway is not configured yet. Please contact support.', 400);
        }

        $conn = Database::getConnection();
        $amount  = isset($input['amount']) ? floatval($input['amount']) : 0;
        $coin    = strtoupper(trim((string)($input['coin'] ?? '')));
        $network = trim((string)($input['network'] ?? ''));
        $source  = !empty($input['source']) ? trim((string)$input['source']) : 'portfolio';

        if ($amount <= 0) {
            Response::error('Invalid amount provided.', 400);
        }
        if ($coin === '') {
            Response::error('Coin is required.', 422);
        }

        if ($network !== '') {
            $stmtW = $conn->prepare("SELECT id, coin, network, is_enabled, min_amount, paymento_coin FROM payment_wallets WHERE UPPER(coin) = ? AND LOWER(network) = LOWER(?) AND sort_order > 0 LIMIT 1");
            $stmtW->bind_param("ss", $coin, $network);
        } else {
            $stmtW = $conn->prepare("SELECT id, coin, network, is_enabled, min_amount, paymento_coin FROM payment_wallets WHERE UPPER(coin) = ? AND sort_order > 0 ORDER BY sort_order ASC LIMIT 1");
            $stmtW->bind_param("s", $coin);
        }
        $stmtW->execute();
        $wallet = $stmtW->get_result()->fetch_assoc();
        $stmtW->close();

        if (!$wallet || (int)$wallet['is_enabled'] !== 1) {
            Response::error('Selected cryptocurrency/network is currently disabled.', 400);
        }

        $liveCoins = self::getSupportedCoins(false);
        $support = self::isWalletSupported($wallet, $liveCoins);
        if (!$support['supported']) {
            Response::error($support['reason'] ?? 'Network not supported by Paymento.', 400);
        }

        $minAmount = floatval($wallet['min_amount'] ?? 0);
        if ($minAmount > 0 && $amount < $minAmount) {
            Response::error('Minimum deposit amount for ' . $wallet['coin'] . ' (' . $wallet['network'] . ') is $' . number_format($minAmount, 2) . ' USD.', 422);
        }

        $tx_ref = uniqid('tx_payo_');
        $date = gmdate('Y-m-d H:i:s');
        $returnUrl = WebhookHelper::buildFrontendCallbackUrl('paymento', $tx_ref, $source);

        $res = self::request('POST', '/v1/payment/request', [
            'fiatAmount'     => number_format($amount, 2, '.', ''),
            'fiatCurrency'   => 'USD',
            'returnUrl'      => $returnUrl,
            'orderId'        => $tx_ref,
            'speed'          => 1,
            'additionalData' => [
                ['key' => 'coin', 'value' => $wallet['coin']],
                ['key' => 'network', 'value' => $wallet['network']],
            ],
        ]);

        if (!$res['ok']) {
            Response::error('Paymento API error: ' . ($res['error'] ?? 'Could not initiate crypto invoice.'), 400);
        }

        $body = $res['data']['body'] ?? null;
        $token = '';
        if (is_string($body)) {
            $token = trim($body);
        } elseif (is_array($body)) {
            $token = trim((string)($body['token'] ?? ''));
        }
        if ($token === '' && !empty($res['data']['token'])) {
            $token = trim((string)$res['data']['token']);
        }

        if ($token === '') {
            Response::error('Paymento returned an empty payment token.', 400);
        }

        $accountId   = 'wallet';
        $canonicalCoin = strtolower($wallet['coin']);
        $canonicalNet  = $wallet['network'];

        $stmt = $conn->prepare("INSERT INTO payments (user_id, account, amount, tx_ref, method, coin, network, gateway_token, status, type, payment_type, date)
                                VALUES (?, ?, ?, ?, 'paymento', ?, ?, ?, 'pending', 'credit', 'Paymento', ?)");
        if (!$stmt) {
            Response::error('Could not prepare Paymento payment record.', 500);
        }
        $stmt->bind_param("isdsssss", $user_id, $accountId, $amount, $tx_ref, $canonicalCoin, $canonicalNet, $token, $date);
        if (!$stmt->execute()) {
            $stmt->close();
            Response::error('Could not record Paymento payment.', 500);
        }
        $stmt->close();

        Response::success([
            'message'      => 'Paymento payment initiated',
            'tx_ref'       => $tx_ref,
            'token'        => $token,
            'amount'       => $amount,
            'coin'         => $wallet['coin'],
            'network'      => $canonicalNet,
            'method'       => 'paymento',
            'checkout_url' => 'https://app.paymento.io/gateway?token=' . urlencode($token),
            'embeddable'   => false,
        ]);
    }

    private static function isPaidStatus($status): bool
    {
        if (is_numeric($status)) {
            return in_array((int)$status, [7, 8], true);
        }
        $s = strtolower(trim((string)$status));
        return in_array($s, ['paid', 'approved', 'approve', 'completed', 'finished', 'success'], true);
    }

    private static function isFailedStatus($status): bool
    {
        if (is_numeric($status)) {
            return in_array((int)$status, [4, 5, 6, 9], true);
        }
        $s = strtolower(trim((string)$status));
        return in_array($s, ['cancelled', 'canceled', 'timeout', 'failed', 'expired', 'rejected'], true);
    }

    public static function verifyPayment(int $user_id, array $input): void
    {
        $conn = Database::getConnection();
        $tx_ref = trim((string)($input['tx_ref'] ?? ''));
        $token  = trim((string)($input['token'] ?? ''));

        if ($tx_ref === '' && $token === '') {
            Response::error('Transaction reference or Paymento token is required.', 422);
        }

        $stmt = $conn->prepare("SELECT id, user_id, account, amount, status, tx_ref, gateway_token FROM payments WHERE (tx_ref = ? OR gateway_token = ?) AND user_id = ? AND method = 'paymento' LIMIT 1");
        $stmt->bind_param("ssi", $tx_ref, $token, $user_id);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$payment) {
            Response::error('Paymento payment record not found.', 404);
        }

        if ($payment['status'] === 'success') {
            Response::success([
                'status'  => 'success',
                'tx_ref'  => $payment['tx_ref'],
                'amount'  => (float)$payment['amount'],
                'balance' => WalletService::getBalance($user_id),
            ]);
        }

        $verifyToken = !empty($payment['gateway_token']) ? $payment['gateway_token'] : $token;
        if ($verifyToken === '') {
            Response::success([
                'status'  => $payment['status'] ?: 'pending',
                'tx_ref'  => $payment['tx_ref'],
                'message' => 'Payment awaiting blockchain confirmation',
            ]);
        }

        $res = self::request('POST', '/v1/payment/verify', ['token' => $verifyToken]);
        if ($res['ok'] && is_array($res['data'])) {
            $body = is_array($res['data']['body'] ?? null) ? $res['data']['body'] : $res['data'];
            $remoteStatus = $body['orderStatus'] ?? ($body['status'] ?? ($res['data']['orderStatus'] ?? ($res['data']['status'] ?? null)));
            $txHash = $body['txHash'] ?? ($body['tx_hash'] ?? null);
            $verifiedAmount = !empty($body['fiatAmount']) ? floatval($body['fiatAmount']) : floatval($payment['amount']);

            if (self::isPaidStatus($remoteStatus) || ($remoteStatus === null && !empty($res['data']['success']))) {
                self::fulfillPayment($payment, $verifiedAmount, $payment['tx_ref'], $txHash);
                Response::success([
                    'status'  => 'success',
                    'tx_ref'  => $payment['tx_ref'],
                    'amount'  => $verifiedAmount,
                    'balance' => WalletService::getBalance($user_id),
                ]);
            }

            if ($remoteStatus !== null && self::isFailedStatus($remoteStatus)) {
                $upd = $conn->prepare("UPDATE payments SET status = 'failed' WHERE id = ? AND status = 'pending'");
                $upd->bind_param("i", $payment['id']);
                $upd->execute();
                $upd->close();
                Response::success([
                    'status'  => 'failed',
                    'tx_ref'  => $payment['tx_ref'],
                    'message' => 'Payment cancelled or expired',
                ]);
            }
        }

        Response::success([
            'status'  => $payment['status'] ?: 'pending',
            'tx_ref'  => $payment['tx_ref'],
            'message' => 'Payment awaiting blockchain confirmation',
        ]);
    }

    public static function fulfillPayment(array $payment, float $amount, string $tx_ref, ?string $txHash = null): bool
    {
        $conn = Database::getConnection();
        $date = gmdate('Y-m-d H:i:s');
        $cleanHash = $txHash !== null && trim($txHash) !== '' ? trim($txHash) : null;

        $conn->begin_transaction();
        try {
            $lockStmt = $conn->prepare("SELECT status, tx_hash FROM payments WHERE id = ? FOR UPDATE");
            $lockStmt->bind_param("i", $payment['id']);
            $lockStmt->execute();
            $locked = $lockStmt->get_result()->fetch_assoc();
            $lockStmt->close();

            if (!$locked || $locked['status'] === 'success') {
                $conn->commit();
                return true;
            }

            // Ensure tx_hash uniqueness does not abort update if already recorded on same row
            if ($cleanHash !== null && $cleanHash !== ($locked['tx_hash'] ?? '')) {
                $dupStmt = $conn->prepare("SELECT id FROM payments WHERE tx_hash = ? AND id != ? LIMIT 1");
                $dupStmt->bind_param("si", $cleanHash, $payment['id']);
                $dupStmt->execute();
                $dup = $dupStmt->get_result()->fetch_assoc();
                $dupStmt->close();
                if ($dup) {
                    $cleanHash = null;
                }
            }

            if ($cleanHash !== null) {
                $upStmt = $conn->prepare("UPDATE payments SET status = 'success', amount = ?, tx_hash = ?, date = ? WHERE id = ?");
                $upStmt->bind_param("dssi", $amount, $cleanHash, $date, $payment['id']);
            } else {
                $upStmt = $conn->prepare("UPDATE payments SET status = 'success', amount = ?, date = ? WHERE id = ?");
                $upStmt->bind_param("dsi", $amount, $date, $payment['id']);
            }
            $upStmt->execute();
            $upStmt->close();

            WalletService::credit((int)$payment['user_id'], $amount, $tx_ref, 'deposit', true);
            NotificationService::sendDepositApprovedNotification((int)$payment['user_id'], $amount, 'USD');
            ReferralService::handleReferralBonus((string)$payment['user_id'], $amount, $tx_ref);

            $conn->commit();
            return true;
        } catch (\Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    public static function handleWebhook(): void
    {
        $rawBody = file_get_contents('php://input');
        $cfg = self::getKeys();
        $secretKey = $cfg['secret_key'];
        $signature = WebhookHelper::getHeader('X-HMAC-SHA256-SIGNATURE');

        if ($secretKey === '' || $signature === '') {
            Response::error('Missing Paymento secret or HMAC signature', 401);
        }

        $expected = strtoupper(hash_hmac('sha256', (string)$rawBody, $secretKey));
        if (!hash_equals($expected, strtoupper(trim($signature)))) {
            Response::error('Invalid Paymento HMAC signature', 401);
        }

        $event = json_decode((string)$rawBody, true);
        if (!is_array($event)) {
            Response::error('Invalid webhook JSON payload', 400);
        }

        $token       = trim((string)($event['Token'] ?? ($event['token'] ?? '')));
        $orderId     = trim((string)($event['OrderId'] ?? ($event['orderId'] ?? '')));
        $orderStatus = $event['OrderStatus'] ?? ($event['orderStatus'] ?? ($event['status'] ?? null));
        $txHash      = $event['TxHash'] ?? ($event['txHash'] ?? ($event['tx_hash'] ?? null));

        $conn = Database::getConnection();
        $stmt = $conn->prepare("SELECT id, user_id, account, amount, status, tx_ref, gateway_token FROM payments WHERE (tx_ref = ? OR gateway_token = ?) AND method = 'paymento' LIMIT 1");
        $stmt->bind_param("ss", $orderId, $token);
        $stmt->execute();
        $payment = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$payment) {
            Response::success(['received' => true, 'message' => 'Order not matched locally']);
        }

        if ($payment['status'] === 'success') {
            Response::success(['received' => true, 'status' => 'already_fulfilled']);
        }

        if (self::isPaidStatus($orderStatus)) {
            $verifiedAmount = isset($event['FiatAmount'])
                ? floatval($event['FiatAmount'])
                : (isset($event['fiatAmount']) ? floatval($event['fiatAmount']) : floatval($payment['amount']));

            // Double-verify via /v1/payment/verify when reachable
            $verifyToken = !empty($payment['gateway_token']) ? $payment['gateway_token'] : $token;
            if ($verifyToken !== '') {
                $verifyRes = self::request('POST', '/v1/payment/verify', ['token' => $verifyToken]);
                if ($verifyRes['ok'] && is_array($verifyRes['data'])) {
                    $vBody = is_array($verifyRes['data']['body'] ?? null) ? $verifyRes['data']['body'] : $verifyRes['data'];
                    if (!empty($vBody['fiatAmount'])) {
                        $verifiedAmount = floatval($vBody['fiatAmount']);
                    }
                    if (empty($txHash) && !empty($vBody['txHash'])) {
                        $txHash = $vBody['txHash'];
                    }
                }
            }

            try {
                self::fulfillPayment($payment, $verifiedAmount, $payment['tx_ref'], $txHash);
            } catch (\Throwable $e) {
                Response::error('Failed to fulfill Paymento payment: ' . $e->getMessage(), 500);
            }
        } elseif ($orderStatus !== null && self::isFailedStatus($orderStatus)) {
            $upd = $conn->prepare("UPDATE payments SET status = 'failed' WHERE id = ? AND status = 'pending'");
            $upd->bind_param("i", $payment['id']);
            $upd->execute();
            $upd->close();
        }

        Response::success(['received' => true]);
    }
}

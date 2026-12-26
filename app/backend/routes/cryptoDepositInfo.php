<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, OPTIONS");

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

use Core\SanitizationService;

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../services/PlatformService.php';
require_once __DIR__ . '/../services/CryptoRateService.php';
require_once __DIR__ . '/../services/PaymentoService.php';
require_once __DIR__ . '/../services/KycService.php';

$user = AuthMiddleware::handle(['user']);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Method not allowed']);
    exit;
}

$kycPerm = KycService::checkUserKycPermission('deposit', (int)$user->user_id);
if (empty($kycPerm['has_access'])) {
    Response::error($kycPerm['error_message'] ?? 'KYC_REQUIRED', 403);
}

require_once __DIR__ . '/../services/RateLimitService.php';
$ip = RateLimitService::getClientIp();
RateLimitService::enforce('deposit_info', [
    ['key' => 'user:' . $user->user_id, 'max' => 25, 'window' => 60],
    ['key' => 'ip:' . $ip, 'max' => 40, 'window' => 60],
], ['identifier' => (string)$user->user_id]);

$coin = strtoupper(trim((string)SanitizationService::sanitizeParam($_GET['coin'] ?? '')));
$network = trim((string)SanitizationService::sanitizeParam($_GET['network'] ?? ''));
$usdAmount = isset($_GET['usd_amount']) ? floatval($_GET['usd_amount']) : 0.0;

if ($coin === '') {
    Response::error('Coin parameter is required.', 422);
}

$conn = Database::getConnection();
if ($network !== '') {
    $stmt = $conn->prepare("SELECT id, coin, name, network, address, is_enabled, min_amount, arrival_time, recommended, cheapest, is_multi_network, sort_order, paymento_coin FROM payment_wallets WHERE UPPER(coin) = ? AND LOWER(network) = LOWER(?) AND sort_order > 0 LIMIT 1");
    $stmt->bind_param("ss", $coin, $network);
} else {
    $stmt = $conn->prepare("SELECT id, coin, name, network, address, is_enabled, min_amount, arrival_time, recommended, cheapest, is_multi_network, sort_order, paymento_coin FROM payment_wallets WHERE UPPER(coin) = ? AND sort_order > 0 ORDER BY sort_order ASC LIMIT 1");
    $stmt->bind_param("s", $coin);
}
$stmt->execute();
$wallet = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$wallet) {
    Response::error('Cryptocurrency network not found in catalog.', 404);
}

$wallet['id'] = (int)$wallet['id'];
$wallet['is_enabled'] = (int)$wallet['is_enabled'];
$wallet['min_amount'] = (float)$wallet['min_amount'];
$wallet['recommended'] = (bool)$wallet['recommended'];
$wallet['cheapest'] = (bool)$wallet['cheapest'];
$wallet['is_multi_network'] = (bool)$wallet['is_multi_network'];

$system = PlatformService::getSetting('crypto_payment_system', 'manual');
if (!in_array($system, ['manual', 'paymento'], true)) {
    $system = 'manual';
}

$effectiveUsd = $usdAmount > 0 ? $usdAmount : ($wallet['min_amount'] > 0 ? $wallet['min_amount'] : 10.0);
$conv = CryptoRateService::convertUsdToCrypto($effectiveUsd, $wallet['coin']);

$liveCoins = $system === 'paymento' ? PaymentoService::getSupportedCoins(false) : null;
$support = $system === 'paymento'
    ? PaymentoService::isWalletSupported($wallet, $liveCoins)
    : ['supported' => true, 'reason' => null];

Response::success([
    'crypto_payment_system'      => $system,
    'wallet'                     => $wallet,
    'usd_amount'                 => $effectiveUsd,
    'rate_usd'                   => $conv['rate_usd'],
    'crypto_amount'              => $conv['crypto_amount'],
    'decimals'                   => $conv['decimals'],
    'min_amount'                 => $wallet['min_amount'],
    'arrival_time'               => $wallet['arrival_time'],
    'supported_by_active_system' => $support['supported'],
    'unsupported_reason'         => $support['reason'],
    'paymento_configured'        => PaymentoService::isConfigured(),
]);

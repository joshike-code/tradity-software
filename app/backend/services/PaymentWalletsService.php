<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../utility/notify.php';
require_once __DIR__ . '/../services/PlatformService.php';
require_once __DIR__ . '/../services/PaymentoService.php';
require_once __DIR__ . '/../services/UsdPaymentMethodsService.php';

class PaymentWalletsService
{
    private static function parsePinFlag($val): int
    {
        $parsed = filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed !== null) {
            return $parsed ? 1 : 0;
        }
        return ((int)$val === 1) ? 1 : 0;
    }

    private static function annotateWallet(array $row, string $activeSystem, ?array $liveCoins = null, array $pinCounts = [], array $popData = []): array
    {
        $coinUpper = strtoupper((string)($row['coin'] ?? ''));
        $row['id']                     = (int)$row['id'];
        $row['is_enabled']             = (int)$row['is_enabled'];
        $row['min_amount']             = (float)$row['min_amount'];
        $row['recommended']            = (bool)$row['recommended'];
        $row['cheapest']               = (bool)$row['cheapest'];
        $row['is_multi_network']       = (bool)$row['is_multi_network'];
        $row['sort_order']             = (int)$row['sort_order'];
        $row['pinned_portfolio']       = (int)($row['pinned_portfolio'] ?? 0);
        $row['pinned_payment_prompt']  = (int)($row['pinned_payment_prompt'] ?? 0);
        $row['pinned_portfolio_order'] = (int)($row['pinned_portfolio_order'] ?? 0);
        $row['pinned_prompt_order']    = (int)($row['pinned_prompt_order'] ?? 0);
        $row['usage_count']            = (int)($row['usage_count'] ?? 0);
        $row['coin_usage_count']       = (int)($popData['coin_usage'][$coinUpper] ?? $row['usage_count']);
        $row['is_popular']             = (bool)($popData['popular_crypto'][$coinUpper] ?? false);
        $row['pinned_portfolio_count'] = (int)($pinCounts['portfolio'] ?? 0);
        $row['pinned_prompt_count']    = (int)($pinCounts['prompt'] ?? 0);
        $row['active_system']          = $activeSystem;

        if ($activeSystem === 'paymento') {
            $support = PaymentoService::isWalletSupported($row, $liveCoins);
            $row['supported_by_active_system'] = $support['supported'];
            $row['unsupported_reason']         = $support['reason'];
        } else {
            $row['supported_by_active_system'] = true;
            $row['unsupported_reason']         = null;
        }

        return $row;
    }

    public static function getAllWallets($getResult = false, bool $forUser = false, bool $redactAddresses = false, ?string $kycError = null)
    {
        $conn = Database::getConnection();

        $usageSelect = UsdPaymentMethodsService::usageColumnExists($conn, 'payment_wallets') ? ', usage_count' : ', 0 AS usage_count';
        $sql = "SELECT id, coin, name, network, address, is_enabled, min_amount, arrival_time, recommended, cheapest, is_multi_network, sort_order,
                       pinned_portfolio, pinned_payment_prompt, pinned_portfolio_order, pinned_prompt_order{$usageSelect}, paymento_coin, date
                FROM payment_wallets
                WHERE sort_order > 0";
        if ($forUser) {
            $sql .= " AND is_enabled = 1";
        }
        $sql .= " ORDER BY sort_order ASC";

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            Response::error('Failed to get payment_wallets', 500);
        }

        $stmt->execute();
        $result = $stmt->get_result();

        $activeSystem = PlatformService::getSetting('crypto_payment_system', 'manual');
        if (!in_array($activeSystem, ['manual', 'paymento'], true)) {
            $activeSystem = 'manual';
        }
        $liveCoins = $activeSystem === 'paymento' ? PaymentoService::getSupportedCoins(false) : null;
        $pinCounts = UsdPaymentMethodsService::getPinnedCounts($conn);
        $popData = UsdPaymentMethodsService::getPopularityData($conn);

        $wallets = [];
        while ($row = $result->fetch_assoc()) {
            $annotated = self::annotateWallet($row, $activeSystem, $liveCoins, $pinCounts, $popData);
            if ($redactAddresses) {
                $annotated['address'] = '';
                $annotated['address_redacted'] = true;
                $annotated['kyc_required_error'] = $kycError;
            }
            $wallets[] = $annotated;
        }

        $stmt->close();
        if ($getResult === true) {
            return $wallets;
        }
        Response::success($wallets);
    }

    public static function getWalletById($id)
    {
        $conn = Database::getConnection();
        $usageSelect = UsdPaymentMethodsService::usageColumnExists($conn, 'payment_wallets') ? ', usage_count' : ', 0 AS usage_count';
        $stmt = $conn->prepare("SELECT id, coin, name, network, address, is_enabled, min_amount, arrival_time, recommended, cheapest, is_multi_network, sort_order,
                pinned_portfolio, pinned_payment_prompt, pinned_portfolio_order, pinned_prompt_order{$usageSelect}, paymento_coin, date
            FROM payment_wallets
            WHERE id = ? AND sort_order > 0");
        if (!$stmt) {
            Response::error('Could not get wallet', 500);
        }
        $stmt->bind_param("s", $id);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$result) {
            Response::error('Wallet not found', 404);
        }

        $activeSystem = PlatformService::getSetting('crypto_payment_system', 'manual');
        if (!in_array($activeSystem, ['manual', 'paymento'], true)) {
            $activeSystem = 'manual';
        }
        $liveCoins = $activeSystem === 'paymento' ? PaymentoService::getSupportedCoins(false) : null;
        $pinCounts = UsdPaymentMethodsService::getPinnedCounts($conn);
        $popData = UsdPaymentMethodsService::getPopularityData($conn);

        return self::annotateWallet($result, $activeSystem, $liveCoins, $pinCounts, $popData);
    }

    public static function createWallet($input)
    {
        Response::error('Official crypto catalog wallets cannot be created or deleted. Enable/disable or edit an existing network instead.', 403);
    }

    public static function updateWallet($id, $input)
    {
        $conn = Database::getConnection();

        $findStmt = $conn->prepare("SELECT id, coin, name, network, address, is_enabled, min_amount, arrival_time, pinned_portfolio, pinned_payment_prompt, pinned_portfolio_order, pinned_prompt_order, paymento_coin FROM payment_wallets WHERE id = ? AND sort_order > 0 LIMIT 1");
        if (!$findStmt) {
            Response::error('Failed to locate wallet', 500);
        }
        $findStmt->bind_param("s", $id);
        $findStmt->execute();
        $existing = $findStmt->get_result()->fetch_assoc();
        $findStmt->close();

        if (!$existing) {
            Response::error('Wallet not found', 404);
        }

        $newAddress = array_key_exists('address', $input)
            ? trim((string)$input['address'])
            : (string)($existing['address'] ?? '');

        $newEnabled = array_key_exists('is_enabled', $input)
            ? self::parsePinFlag($input['is_enabled'])
            : (int)$existing['is_enabled'];

        $newMinAmount = array_key_exists('min_amount', $input)
            ? floatval($input['min_amount'])
            : floatval($existing['min_amount']);
        if ($newMinAmount <= 0) {
            Response::error('Minimum amount must be greater than zero.', 422);
        }

        $newArrivalTime = array_key_exists('arrival_time', $input) && trim((string)$input['arrival_time']) !== ''
            ? trim((string)$input['arrival_time'])
            : (string)$existing['arrival_time'];

        $activeSystem = PlatformService::getSetting('crypto_payment_system', 'manual');
        if ($newEnabled === 1 && $activeSystem === 'paymento') {
            $liveCoins = PaymentoService::getSupportedCoins(false);
            $support = PaymentoService::isWalletSupported($existing, $liveCoins);
            if (!$support['supported']) {
                Response::error($support['reason'] ?? 'Network is not supported by active Paymento system.', 400);
            }
        }

        $pinCounts = UsdPaymentMethodsService::getPinnedCounts($conn);
        $coinUpper = strtoupper((string)($existing['coin'] ?? ''));

        $prevPinnedPortfolio = (int)($existing['pinned_portfolio'] ?? 0);
        $newPinnedPortfolio = array_key_exists('pinned_portfolio', $input)
            ? self::parsePinFlag($input['pinned_portfolio'])
            : $prevPinnedPortfolio;
        if ($newPinnedPortfolio !== $prevPinnedPortfolio) {
            if ($newPinnedPortfolio === 1 && $pinCounts['portfolio'] >= UsdPaymentMethodsService::MAX_PORTFOLIO_PINS) {
                Response::error('Maximum of 4 deposit methods can be pinned on Portfolio. Unpin one first.', 422);
            }
            $portfolioOrder = $newPinnedPortfolio === 1
                ? UsdPaymentMethodsService::getNextPinOrder($conn, 'pinned_portfolio_order')
                : 0;
            $pinStmt = $conn->prepare("UPDATE payment_wallets SET pinned_portfolio = ?, pinned_portfolio_order = ? WHERE UPPER(coin) = ? AND sort_order > 0");
            if ($pinStmt) {
                $pinStmt->bind_param("iis", $newPinnedPortfolio, $portfolioOrder, $coinUpper);
                $pinStmt->execute();
                $pinStmt->close();
            }
        }

        $prevPinnedPrompt = (int)($existing['pinned_payment_prompt'] ?? 0);
        $newPinnedPrompt = array_key_exists('pinned_payment_prompt', $input)
            ? self::parsePinFlag($input['pinned_payment_prompt'])
            : $prevPinnedPrompt;
        if ($newPinnedPrompt !== $prevPinnedPrompt) {
            if ($newPinnedPrompt === 1 && $pinCounts['prompt'] >= UsdPaymentMethodsService::MAX_PROMPT_PINS) {
                Response::error('Maximum of 2 deposit methods can be pinned on Payment Prompt. Unpin one first.', 422);
            }
            $promptOrder = $newPinnedPrompt === 1
                ? UsdPaymentMethodsService::getNextPinOrder($conn, 'pinned_prompt_order')
                : 0;
            $promptStmt = $conn->prepare("UPDATE payment_wallets SET pinned_payment_prompt = ?, pinned_prompt_order = ? WHERE UPPER(coin) = ? AND sort_order > 0");
            if ($promptStmt) {
                $promptStmt->bind_param("iis", $newPinnedPrompt, $promptOrder, $coinUpper);
                $promptStmt->execute();
                $promptStmt->close();
            }
        }

        $date = gmdate('Y-m-d H:i:s');
        $stmt = $conn->prepare("UPDATE payment_wallets SET address = ?, is_enabled = ?, min_amount = ?, arrival_time = ?, date = ? WHERE id = ?");
        if (!$stmt) {
            Response::error('Failed to prepare wallet update', 500);
        }
        $stmt->bind_param("sidsss", $newAddress, $newEnabled, $newMinAmount, $newArrivalTime, $date, $id);

        if ($stmt->execute()) {
            $stmt->close();
            self::getAllWallets(false, false);
        } else {
            $stmt->close();
            Response::error('Failed to update wallet', 500);
        }
    }

    public static function deleteWallet($id)
    {
        Response::error('Official crypto catalog wallets cannot be created or deleted. Enable/disable or edit an existing network instead.', 403);
    }
}



?>
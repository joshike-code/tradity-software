<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';

class UsdPaymentMethodsService
{
    public const MAX_PORTFOLIO_PINS = 4;
    public const MAX_PROMPT_PINS = 2;
    public const POPULAR_TOP_LIMIT = 4;

    public static function tableExists($conn): bool
    {
        $res = $conn->query("SHOW TABLES LIKE 'usd_payment_methods'");
        return $res && $res->num_rows > 0;
    }

    public static function usageColumnExists($conn, string $table): bool
    {
        if (!in_array($table, ['payment_wallets', 'usd_payment_methods'], true)) {
            return false;
        }
        $res = $conn->query("SHOW COLUMNS FROM `{$table}` LIKE 'usage_count'");
        return $res && $res->num_rows > 0;
    }

    public static function recordUsage(string $method, ?string $coin = null, ?string $network = null): void
    {
        try {
            $conn = Database::getConnection();
            $methodLower = strtolower(trim($method));
            $coinUpper = strtoupper(trim((string)($coin ?? '')));
            $netTrim = trim((string)($network ?? ''));

            if ($methodLower === 'crypto' || $methodLower === 'paymento' || ($coinUpper !== '' && $methodLower === 'withdrawal')) {
                if ($coinUpper === '' || !self::usageColumnExists($conn, 'payment_wallets')) {
                    return;
                }
                if ($netTrim !== '') {
                    $stmt = $conn->prepare("UPDATE payment_wallets SET usage_count = usage_count + 1 WHERE UPPER(coin) = ? AND LOWER(network) = LOWER(?) AND sort_order > 0 LIMIT 1");
                    if ($stmt) {
                        $stmt->bind_param("ss", $coinUpper, $netTrim);
                        $stmt->execute();
                        $affected = $stmt->affected_rows;
                        $stmt->close();
                        if ($affected > 0) {
                            return;
                        }
                    }
                }
                $stmt = $conn->prepare("UPDATE payment_wallets SET usage_count = usage_count + 1 WHERE UPPER(coin) = ? AND sort_order > 0 ORDER BY sort_order ASC LIMIT 1");
                if ($stmt) {
                    $stmt->bind_param("s", $coinUpper);
                    $stmt->execute();
                    $stmt->close();
                }
                return;
            }

            if ($methodLower === 'bank') {
                $methodLower = 'bank-transfer';
            }
            if ($methodLower === '' || !self::tableExists($conn) || !self::usageColumnExists($conn, 'usd_payment_methods')) {
                return;
            }
            $stmt = $conn->prepare("UPDATE usd_payment_methods SET usage_count = usage_count + 1 WHERE method_id = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param("s", $methodLower);
                $stmt->execute();
                $stmt->close();
            }
        } catch (Throwable $e) {
            error_log('recordUsage warning: ' . $e->getMessage());
        }
    }

    public static function getPopularityData($conn = null): array
    {
        if (!$conn) {
            $conn = Database::getConnection();
        }

        $entries = [];
        $coinUsage = [];
        $usdUsage = [];

        if (self::usageColumnExists($conn, 'payment_wallets')) {
            $res = $conn->query("
                SELECT UPPER(coin) AS coin_code, SUM(usage_count) AS total_usage
                FROM payment_wallets
                WHERE sort_order > 0
                GROUP BY UPPER(coin)
            ");
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $coin = (string)$row['coin_code'];
                    $usage = (int)($row['total_usage'] ?? 0);
                    $coinUsage[$coin] = $usage;
                    if ($usage > 0) {
                        $entries[] = ['kind' => 'crypto', 'key' => $coin, 'usage' => $usage];
                    }
                }
            }
        }

        if (self::tableExists($conn) && self::usageColumnExists($conn, 'usd_payment_methods')) {
            $res = $conn->query("SELECT method_id, usage_count FROM usd_payment_methods");
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $mId = (string)$row['method_id'];
                    $usage = (int)($row['usage_count'] ?? 0);
                    $usdUsage[$mId] = $usage;
                    if ($usage > 0) {
                        $entries[] = ['kind' => 'usd', 'key' => $mId, 'usage' => $usage];
                    }
                }
            }
        }

        usort($entries, function ($a, $b) {
            if ($b['usage'] !== $a['usage']) {
                return $b['usage'] <=> $a['usage'];
            }
            return strcmp($a['key'], $b['key']);
        });

        $popularCrypto = [];
        $popularUsd = [];
        foreach (array_slice($entries, 0, self::POPULAR_TOP_LIMIT) as $top) {
            if ($top['kind'] === 'crypto') {
                $popularCrypto[$top['key']] = true;
            } else {
                $popularUsd[$top['key']] = true;
            }
        }

        return [
            'popular_crypto' => $popularCrypto,
            'popular_usd'    => $popularUsd,
            'coin_usage'     => $coinUsage,
            'usd_usage'      => $usdUsage,
        ];
    }

    public static function walletPinColumnsExist($conn): bool
    {
        $res = $conn->query("SHOW COLUMNS FROM payment_wallets LIKE 'pinned_portfolio'");
        return $res && $res->num_rows > 0;
    }

    public static function getPinnedCounts($conn = null): array
    {
        if (!$conn) {
            $conn = Database::getConnection();
        }

        $portfolioCount = 0;
        $promptCount = 0;

        if (self::walletPinColumnsExist($conn)) {
            $wRes = $conn->query("
                SELECT
                    COUNT(DISTINCT CASE WHEN pinned_portfolio = 1 THEN UPPER(coin) END) AS p_cnt,
                    COUNT(DISTINCT CASE WHEN pinned_payment_prompt = 1 THEN UPPER(coin) END) AS pr_cnt
                FROM payment_wallets
                WHERE sort_order > 0
            ");
            if ($wRes && ($row = $wRes->fetch_assoc())) {
                $portfolioCount += (int)($row['p_cnt'] ?? 0);
                $promptCount += (int)($row['pr_cnt'] ?? 0);
            }
        }

        if (self::tableExists($conn)) {
            $uRes = $conn->query("
                SELECT
                    SUM(CASE WHEN pinned_portfolio = 1 THEN 1 ELSE 0 END) AS p_cnt,
                    SUM(CASE WHEN pinned_payment_prompt = 1 THEN 1 ELSE 0 END) AS pr_cnt
                FROM usd_payment_methods
            ");
            if ($uRes && ($row = $uRes->fetch_assoc())) {
                $portfolioCount += (int)($row['p_cnt'] ?? 0);
                $promptCount += (int)($row['pr_cnt'] ?? 0);
            }
        }

        return [
            'portfolio' => $portfolioCount,
            'prompt'    => $promptCount,
        ];
    }

    public static function getNextPinOrder($conn, string $orderCol): int
    {
        if (!in_array($orderCol, ['pinned_portfolio_order', 'pinned_prompt_order'], true)) {
            return 1;
        }

        $maxVal = 0;
        if (self::walletPinColumnsExist($conn)) {
            $wRes = $conn->query("SELECT COALESCE(MAX(`{$orderCol}`), 0) AS m FROM payment_wallets WHERE sort_order > 0");
            if ($wRes && ($row = $wRes->fetch_assoc())) {
                $maxVal = max($maxVal, (int)($row['m'] ?? 0));
            }
        }

        if (self::tableExists($conn)) {
            $uRes = $conn->query("SELECT COALESCE(MAX(`{$orderCol}`), 0) AS m FROM usd_payment_methods");
            if ($uRes && ($row = $uRes->fetch_assoc())) {
                $maxVal = max($maxVal, (int)($row['m'] ?? 0));
            }
        }

        return $maxVal + 1;
    }

    public static function getKeyConfiguredMap($conn): array
    {
        $keys = require __DIR__ . '/../config/keys.php';

        $keyId = trim((string)($keys['razorpay']['key_id'] ?? ''));
        $keySecret = trim((string)($keys['razorpay']['key_secret'] ?? ''));
        $merchantUpi = trim((string)($keys['razorpay']['merchant_upi'] ?? ''));
        $upiAvailable = ($keyId !== '' && $keySecret !== '') || $merchantUpi !== '';

        $paypalClientId = trim((string)($keys['paypal']['client_id'] ?? ''));
        $paypalClientSecret = trim((string)($keys['paypal']['client_secret'] ?? ''));
        $paypalAvailable = ($paypalClientId !== '' && $paypalClientSecret !== '');

        $bankCountRes = $conn->query("SELECT COUNT(*) AS c FROM bank_accounts");
        $hasBankAccounts = $bankCountRes ? ((int)($bankCountRes->fetch_assoc()['c'] ?? 0) > 0) : false;

        $skrillAvailable = trim((string)($keys['skrill']['merchant_email'] ?? '')) !== '';

        return [
            'bank-transfer' => $hasBankAccounts,
            'paypal'        => $paypalAvailable,
            'upi'           => $upiAvailable,
            'card'          => trim((string)($keys['stripe']['secret_key'] ?? '')) !== '',
            'airtm'         => trim((string)($keys['airtm']['api_key'] ?? '')) !== '' && trim((string)($keys['airtm']['api_secret'] ?? '')) !== '',
            'skrill'        => $skrillAvailable,
            'skrill1tap'    => $skrillAvailable,
            'neteller'      => trim((string)($keys['neteller']['client_id'] ?? '')) !== '' && trim((string)($keys['neteller']['client_secret'] ?? '')) !== '',
            'jeton'         => trim((string)($keys['jeton']['api_key'] ?? '')) !== '',
            'pol'           => trim((string)($keys['polygon']['deposit_address'] ?? '')) !== '',
            'icashone'      => trim((string)($keys['icashone']['merchant_id'] ?? '')) !== '' && trim((string)($keys['icashone']['api_key'] ?? '')) !== '',
            'voucherry'     => trim((string)($keys['voucherry']['merchant_id'] ?? '')) !== '' && trim((string)($keys['voucherry']['api_key'] ?? '')) !== '',
            'paystack'      => trim((string)($keys['paystack']['secret_key'] ?? '')) !== '',
        ];
    }

    public static function getAll(bool $getResult = false)
    {
        $conn = Database::getConnection();
        if (!self::tableExists($conn)) {
            if ($getResult) {
                return [];
            }
            Response::success([]);
        }

        $usageSelect = self::usageColumnExists($conn, 'usd_payment_methods') ? ', usage_count' : ', 0 AS usage_count';
        $sql = "SELECT id, method_id, name, deposit_enabled, withdraw_enabled, supports_withdraw,
                       pinned_portfolio, pinned_payment_prompt, pinned_portfolio_order, pinned_prompt_order{$usageSelect},
                       sort_order, updated_at
                FROM usd_payment_methods
                ORDER BY sort_order ASC, id ASC";
        $res = $conn->query($sql);
        if (!$res) {
            Response::error('Failed to load USD payment methods', 500);
        }

        $keyMap = self::getKeyConfiguredMap($conn);
        $counts = self::getPinnedCounts($conn);
        $popData = self::getPopularityData($conn);
        $items = [];

        while ($row = $res->fetch_assoc()) {
            $methodId = (string)$row['method_id'];
            $items[] = [
                'id'                     => (int)$row['id'],
                'method_id'              => $methodId,
                'name'                   => (string)$row['name'],
                'deposit_enabled'        => (int)$row['deposit_enabled'],
                'withdraw_enabled'       => (int)$row['withdraw_enabled'],
                'supports_withdraw'      => (int)$row['supports_withdraw'],
                'pinned_portfolio'       => (int)$row['pinned_portfolio'],
                'pinned_payment_prompt'  => (int)$row['pinned_payment_prompt'],
                'pinned_portfolio_order' => (int)$row['pinned_portfolio_order'],
                'pinned_prompt_order'    => (int)$row['pinned_prompt_order'],
                'usage_count'            => (int)($row['usage_count'] ?? 0),
                'is_popular'             => (bool)($popData['popular_usd'][$methodId] ?? false),
                'sort_order'             => (int)$row['sort_order'],
                'updated_at'             => $row['updated_at'],
                'key_configured'         => (bool)($keyMap[$methodId] ?? false),
                'pinned_portfolio_count' => $counts['portfolio'],
                'pinned_prompt_count'    => $counts['prompt'],
            ];
        }

        if ($getResult) {
            return $items;
        }
        Response::success($items);
    }

    private static function parseFlag($val): int
    {
        $parsed = filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed !== null) {
            return $parsed ? 1 : 0;
        }
        return ((int)$val === 1) ? 1 : 0;
    }

    public static function updateMethod(string $methodId, array $input)
    {
        $conn = Database::getConnection();
        if (!self::tableExists($conn)) {
            Response::error('USD payment methods table is missing. Run migrations first.', 500);
        }

        $findStmt = $conn->prepare("
            SELECT id, method_id, name, deposit_enabled, withdraw_enabled, supports_withdraw,
                   pinned_portfolio, pinned_payment_prompt, pinned_portfolio_order, pinned_prompt_order
            FROM usd_payment_methods
            WHERE method_id = ?
            LIMIT 1
        ");
        if (!$findStmt) {
            Response::error('Failed to query USD payment method', 500);
        }
        $findStmt->bind_param("s", $methodId);
        $findStmt->execute();
        $existing = $findStmt->get_result()->fetch_assoc();
        $findStmt->close();

        if (!$existing) {
            Response::error('USD payment method not found', 404);
        }

        $supportsWithdraw = (int)($existing['supports_withdraw'] ?? 1);
        $depositEnabled = array_key_exists('deposit_enabled', $input)
            ? self::parseFlag($input['deposit_enabled'])
            : (int)$existing['deposit_enabled'];

        $withdrawEnabled = array_key_exists('withdraw_enabled', $input)
            ? self::parseFlag($input['withdraw_enabled'])
            : (int)$existing['withdraw_enabled'];

        if ($supportsWithdraw === 0) {
            if (array_key_exists('withdraw_enabled', $input) && $withdrawEnabled === 1) {
                Response::error("{$existing['name']} does not support withdrawals.", 422);
            }
            $withdrawEnabled = 0;
        }

        $counts = self::getPinnedCounts($conn);

        $prevPinnedPortfolio = (int)($existing['pinned_portfolio'] ?? 0);
        $newPinnedPortfolio = array_key_exists('pinned_portfolio', $input)
            ? self::parseFlag($input['pinned_portfolio'])
            : $prevPinnedPortfolio;
        $newPortfolioOrder = (int)($existing['pinned_portfolio_order'] ?? 0);

        if ($newPinnedPortfolio !== $prevPinnedPortfolio) {
            if ($newPinnedPortfolio === 1) {
                if ($counts['portfolio'] >= self::MAX_PORTFOLIO_PINS) {
                    Response::error('Maximum of 4 deposit methods can be pinned on Portfolio. Unpin one first.', 422);
                }
                $newPortfolioOrder = self::getNextPinOrder($conn, 'pinned_portfolio_order');
            } else {
                $newPortfolioOrder = 0;
            }
        }

        $prevPinnedPrompt = (int)($existing['pinned_payment_prompt'] ?? 0);
        $newPinnedPrompt = array_key_exists('pinned_payment_prompt', $input)
            ? self::parseFlag($input['pinned_payment_prompt'])
            : $prevPinnedPrompt;
        $newPromptOrder = (int)($existing['pinned_prompt_order'] ?? 0);

        if ($newPinnedPrompt !== $prevPinnedPrompt) {
            if ($newPinnedPrompt === 1) {
                if ($counts['prompt'] >= self::MAX_PROMPT_PINS) {
                    Response::error('Maximum of 2 deposit methods can be pinned on Payment Prompt. Unpin one first.', 422);
                }
                $newPromptOrder = self::getNextPinOrder($conn, 'pinned_prompt_order');
            } else {
                $newPromptOrder = 0;
            }
        }

        $now = gmdate('Y-m-d H:i:s');
        $updStmt = $conn->prepare("
            UPDATE usd_payment_methods
            SET deposit_enabled = ?,
                withdraw_enabled = ?,
                pinned_portfolio = ?,
                pinned_payment_prompt = ?,
                pinned_portfolio_order = ?,
                pinned_prompt_order = ?,
                updated_at = ?
            WHERE method_id = ?
        ");
        if (!$updStmt) {
            Response::error('Failed to prepare USD payment update', 500);
        }
        $updStmt->bind_param(
            "iiiiiiss",
            $depositEnabled,
            $withdrawEnabled,
            $newPinnedPortfolio,
            $newPinnedPrompt,
            $newPortfolioOrder,
            $newPromptOrder,
            $now,
            $methodId
        );

        if ($updStmt->execute()) {
            $updStmt->close();
            self::getAll(false);
        } else {
            $updStmt->close();
            Response::error('Failed to update USD payment method', 500);
        }
    }

    public static function getPinnedMethodsForPlatform($conn = null): array
    {
        if (!$conn) {
            $conn = Database::getConnection();
        }

        $portfolio = [];
        $prompt = [];
        $popData = self::getPopularityData($conn);

        if (self::walletPinColumnsExist($conn)) {
            $wpPortfolioRes = $conn->query("
                SELECT UPPER(coin) AS coin_code,
                       MAX(name) AS name,
                       MAX(is_multi_network) AS is_multi_network,
                       MIN(pinned_portfolio_order) AS pin_order,
                       MIN(sort_order) AS fallback_order
                FROM payment_wallets
                WHERE sort_order > 0 AND is_enabled = 1 AND pinned_portfolio = 1
                GROUP BY UPPER(coin)
                ORDER BY pin_order ASC, fallback_order ASC
            ");
            if ($wpPortfolioRes) {
                while ($row = $wpPortfolioRes->fetch_assoc()) {
                    $coin = (string)$row['coin_code'];
                    $portfolio[] = [
                        'kind'             => 'crypto',
                        'id'               => $coin,
                        'coin'             => $coin,
                        'name'             => (string)($row['name'] ?: $coin),
                        'is_multi_network' => (bool)$row['is_multi_network'],
                        'usage_count'      => (int)($popData['coin_usage'][$coin] ?? 0),
                        'is_popular'       => (bool)($popData['popular_crypto'][$coin] ?? false),
                        'order'            => (int)$row['pin_order'],
                    ];
                }
            }

            $wpPromptRes = $conn->query("
                SELECT UPPER(coin) AS coin_code,
                       MAX(name) AS name,
                       MAX(is_multi_network) AS is_multi_network,
                       MIN(pinned_prompt_order) AS pin_order,
                       MIN(sort_order) AS fallback_order
                FROM payment_wallets
                WHERE sort_order > 0 AND is_enabled = 1 AND pinned_payment_prompt = 1
                GROUP BY UPPER(coin)
                ORDER BY pin_order ASC, fallback_order ASC
            ");
            if ($wpPromptRes) {
                while ($row = $wpPromptRes->fetch_assoc()) {
                    $coin = (string)$row['coin_code'];
                    $prompt[] = [
                        'kind'             => 'crypto',
                        'id'               => $coin,
                        'coin'             => $coin,
                        'name'             => (string)($row['name'] ?: $coin),
                        'is_multi_network' => (bool)$row['is_multi_network'],
                        'usage_count'      => (int)($popData['coin_usage'][$coin] ?? 0),
                        'is_popular'       => (bool)($popData['popular_crypto'][$coin] ?? false),
                        'order'            => (int)$row['pin_order'],
                    ];
                }
            }
        }

        if (self::tableExists($conn)) {
            $uPortfolioRes = $conn->query("
                SELECT method_id, name, pinned_portfolio_order, sort_order
                FROM usd_payment_methods
                WHERE deposit_enabled = 1 AND pinned_portfolio = 1
                ORDER BY pinned_portfolio_order ASC, sort_order ASC
            ");
            if ($uPortfolioRes) {
                while ($row = $uPortfolioRes->fetch_assoc()) {
                    $mId = (string)$row['method_id'];
                    $portfolio[] = [
                        'kind'        => 'usd',
                        'id'          => $mId,
                        'name'        => (string)$row['name'],
                        'usage_count' => (int)($popData['usd_usage'][$mId] ?? 0),
                        'is_popular'  => (bool)($popData['popular_usd'][$mId] ?? false),
                        'order'       => (int)$row['pinned_portfolio_order'],
                    ];
                }
            }

            $uPromptRes = $conn->query("
                SELECT method_id, name, pinned_prompt_order, sort_order
                FROM usd_payment_methods
                WHERE deposit_enabled = 1 AND pinned_payment_prompt = 1
                ORDER BY pinned_prompt_order ASC, sort_order ASC
            ");
            if ($uPromptRes) {
                while ($row = $uPromptRes->fetch_assoc()) {
                    $mId = (string)$row['method_id'];
                    $prompt[] = [
                        'kind'        => 'usd',
                        'id'          => $mId,
                        'name'        => (string)$row['name'],
                        'usage_count' => (int)($popData['usd_usage'][$mId] ?? 0),
                        'is_popular'  => (bool)($popData['popular_usd'][$mId] ?? false),
                        'order'       => (int)$row['pinned_prompt_order'],
                    ];
                }
            }
        }

        usort($portfolio, fn($a, $b) => ($a['order'] <=> $b['order']) ?: strcmp($a['id'], $b['id']));
        usort($prompt, fn($a, $b) => ($a['order'] <=> $b['order']) ?: strcmp($a['id'], $b['id']));

        return [
            'portfolio' => array_slice($portfolio, 0, self::MAX_PORTFOLIO_PINS),
            'prompt'    => array_slice($prompt, 0, self::MAX_PROMPT_PINS),
        ];
    }

    public static function getPublicActiveMethods(): array
    {
        require_once __DIR__ . '/PaymentWalletsService.php';

        $conn = Database::getConnection();

        $usdMeta = [
            'bank-transfer' => [
                'name'          => 'Bank Transfer',
                'category'      => 'Online Banking',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 50000,
                'deposit_time'  => '15 - 60 min',
                'withdraw_time' => '1 - 2 working days',
                'sort_order'    => 1,
            ],
            'paypal' => [
                'name'          => 'PayPal',
                'category'      => 'E-wallets',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 10000,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 2,
            ],
            'upi' => [
                'name'          => 'UPI',
                'category'      => 'Mobile Payments',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 2000,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 3,
            ],
            'card' => [
                'name'          => 'Credit and Debit Cards',
                'category'      => 'Credit & Debit Cards',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 10000,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 4,
            ],
            'airtm' => [
                'name'          => 'AirTM',
                'category'      => 'E-wallets',
                'currencies'    => 'USD',
                'min'           => 5,
                'max'           => 2500,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 5,
            ],
            'skrill' => [
                'name'          => 'Skrill',
                'category'      => 'E-wallets',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 10000,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 6,
            ],
            'skrill1tap' => [
                'name'          => 'Skrill 1-Tap',
                'category'      => 'E-wallets',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 10000,
                'deposit_time'  => 'Instant',
                'withdraw_time' => 'Not available',
                'sort_order'    => 7,
            ],
            'neteller' => [
                'name'          => 'Neteller',
                'category'      => 'E-wallets',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 10000,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 8,
            ],
            'jeton' => [
                'name'          => 'JetonBank',
                'category'      => 'E-wallets',
                'currencies'    => 'USD',
                'min'           => 5,
                'max'           => 1000,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 9,
            ],
            'pol' => [
                'name'          => 'Polygon (POL)',
                'category'      => 'Cryptocurrencies',
                'currencies'    => 'USD / POL',
                'min'           => 15,
                'max'           => 1000,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 10,
            ],
            'icashone' => [
                'name'          => 'iCash.One',
                'category'      => 'Voucher',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 500,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 11,
            ],
            'voucherry' => [
                'name'          => 'Voucherry',
                'category'      => 'Voucher',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 500,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 12,
            ],
            'paystack' => [
                'name'          => 'Paystack',
                'category'      => 'Credit & Debit Cards',
                'currencies'    => 'USD',
                'min'           => 10,
                'max'           => 5000,
                'deposit_time'  => 'Instant',
                'withdraw_time' => '1 working day',
                'sort_order'    => 13,
            ],
        ];

        $usdMethods = [];
        if (self::tableExists($conn)) {
            $rows = self::getAll(true);
            foreach ($rows as $row) {
                $methodId = (string)($row['method_id'] ?? '');
                if ($methodId === '') {
                    continue;
                }
                $depositEnabled = ((int)($row['deposit_enabled'] ?? 0) === 1);
                $withdrawEnabled = ((int)($row['supports_withdraw'] ?? 0) === 1) && ((int)($row['withdraw_enabled'] ?? 0) === 1);

                if (!$depositEnabled && !$withdrawEnabled) {
                    continue;
                }

                $meta = $usdMeta[$methodId] ?? [
                    'name'          => (string)($row['name'] ?? ucfirst($methodId)),
                    'category'      => 'E-wallets',
                    'currencies'    => 'USD',
                    'min'           => 10,
                    'max'           => 10000,
                    'deposit_time'  => 'Instant',
                    'withdraw_time' => '1 working day',
                    'sort_order'    => (int)($row['sort_order'] ?? 99),
                ];

                $usdMethods[] = [
                    'id'                         => $methodId,
                    'type'                       => 'usd',
                    'name'                       => !empty($row['name']) ? (string)$row['name'] : $meta['name'],
                    'category'                   => $meta['category'],
                    'currencies'                 => $meta['currencies'],
                    'deposit_enabled'            => $depositEnabled,
                    'withdraw_enabled'           => $withdrawEnabled,
                    'min_deposit'                => $depositEnabled ? $meta['min'] : null,
                    'max_deposit'                => $depositEnabled ? $meta['max'] : null,
                    'min_withdrawal'             => $withdrawEnabled ? $meta['min'] : null,
                    'max_withdrawal'             => $withdrawEnabled ? $meta['max'] : null,
                    'deposit_processing_time'    => $depositEnabled ? $meta['deposit_time'] : 'Not available',
                    'withdrawal_processing_time' => $withdrawEnabled ? $meta['withdraw_time'] : 'Not available',
                    'sort_order'                 => (int)($row['sort_order'] ?? $meta['sort_order']),
                ];
            }
        } else {
            $keyMap = self::getKeyConfiguredMap($conn);
            foreach ($usdMeta as $methodId => $meta) {
                if (empty($keyMap[$methodId])) {
                    continue;
                }
                $withdrawEnabled = ($methodId !== 'skrill1tap');
                $usdMethods[] = [
                    'id'                         => $methodId,
                    'type'                       => 'usd',
                    'name'                       => $meta['name'],
                    'category'                   => $meta['category'],
                    'currencies'                 => $meta['currencies'],
                    'deposit_enabled'            => true,
                    'withdraw_enabled'           => $withdrawEnabled,
                    'min_deposit'                => $meta['min'],
                    'max_deposit'                => $meta['max'],
                    'min_withdrawal'             => $withdrawEnabled ? $meta['min'] : null,
                    'max_withdrawal'             => $withdrawEnabled ? $meta['max'] : null,
                    'deposit_processing_time'    => $meta['deposit_time'],
                    'withdrawal_processing_time' => $withdrawEnabled ? $meta['withdraw_time'] : 'Not available',
                    'sort_order'                 => $meta['sort_order'],
                ];
            }
        }

        $wallets = PaymentWalletsService::getAllWallets(true, true);
        $cryptoGrouped = [];
        foreach ($wallets as $w) {
            if (empty($w['supported_by_active_system'])) {
                continue;
            }
            $coin = strtoupper(trim((string)($w['coin'] ?? '')));
            if ($coin === '') {
                continue;
            }

            $network = trim((string)($w['network'] ?? ''));
            $minAmt = isset($w['min_amount']) ? (float)$w['min_amount'] : 5.0;
            $arrival = trim((string)($w['arrival_time'] ?? '')) ?: '5 min';
            $baseName = trim((string)($w['name'] ?? '')) ?: $coin;
            $sortOrder = (int)($w['sort_order'] ?? 999);

            if (!isset($cryptoGrouped[$coin])) {
                $cryptoGrouped[$coin] = [
                    'id'                         => 'crypto-' . strtolower($coin),
                    'type'                       => 'crypto',
                    'coin'                       => $coin,
                    'name'                       => "{$baseName} ({$coin})",
                    'category'                   => 'Cryptocurrencies',
                    'currencies'                 => $coin,
                    'networks'                   => [],
                    'deposit_enabled'            => true,
                    'withdraw_enabled'           => true,
                    'min_deposit'                => $minAmt,
                    'max_deposit'                => null,
                    'min_withdrawal'             => $minAmt,
                    'max_withdrawal'             => null,
                    'deposit_processing_time'    => $arrival,
                    'withdrawal_processing_time' => '1 working day',
                    'sort_order'                 => $sortOrder,
                ];
            } else {
                if ($minAmt < $cryptoGrouped[$coin]['min_deposit']) {
                    $cryptoGrouped[$coin]['min_deposit'] = $minAmt;
                    $cryptoGrouped[$coin]['min_withdrawal'] = $minAmt;
                }
                if ($sortOrder < $cryptoGrouped[$coin]['sort_order']) {
                    $cryptoGrouped[$coin]['sort_order'] = $sortOrder;
                }
            }

            if ($network !== '' && !in_array($network, $cryptoGrouped[$coin]['networks'], true)) {
                $cryptoGrouped[$coin]['networks'][] = $network;
            }
        }

        $cryptoMethods = array_values($cryptoGrouped);
        usort($cryptoMethods, fn($a, $b) => ($a['sort_order'] <=> $b['sort_order']) ?: strcmp($a['coin'], $b['coin']));

        $methods = array_merge($usdMethods, $cryptoMethods);
        $categories = array_values(array_unique(array_merge(['All'], array_column($methods, 'category'))));

        return [
            'usd_methods'    => $usdMethods,
            'crypto_methods' => $cryptoMethods,
            'methods'        => $methods,
            'categories'     => $categories,
        ];
    }
}

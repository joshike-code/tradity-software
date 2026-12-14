<?php

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/update_env.php';
require_once __DIR__ . '/../services/TradeService.php';
require_once __DIR__ . '/../services/TradeAccountService.php';
require_once __DIR__ . '/../services/DeepSeekService.php';
require_once __DIR__ . '/../services/PlatformService.php';
require_once __DIR__ . '/../services/WebSocketNotificationQueue.php';

class CrmSuggestionService
{
    // ─────────────────────────────────────────────────
    // Create a new trade suggestion (admin)
    // $input: pair, direction, order_type, entry_price, stop_loss, take_profit, lot,
    //         target_type, target_value, admin_note, expires_in (minutes, optional)
    // ─────────────────────────────────────────────────
    public static function createSuggestion(array $input, int $adminId): array
    {
        try {
            $conn = Database::getConnection();

            $pair        = $input['pair'];
            $direction   = $input['direction'];
            $orderType   = $input['order_type'] ?? 'market';
            $entryPrice  = $input['entry_price'] ?? null;
            $stopLoss    = $input['stop_loss'] ?? null;
            $takeProfit  = $input['take_profit'] ?? null;
            $lot         = $input['lot'] ?? null;
            $targetType  = $input['target_type'] ?? 'all';
            $targetValue = $input['target_value'] ?? null;
            $adminNote   = $input['admin_note'] ?? null;
            $expiresIn   = isset($input['expires_in']) ? (int)$input['expires_in'] : 0; // minutes, 0 = no expiry

            $suggestionRef = 'sig_' . uniqid() . '_' . rand(1000, 9999);

            // Determine expiry timestamp
            $expiresAt = null;
            if ($expiresIn > 0) {
                $expiresAt = gmdate('Y-m-d H:i:s', strtotime("+{$expiresIn} minutes"));
            }

            // Check AI autonomy setting
            $aiAutonomy = PlatformService::getSetting('ai_autonomy', '0');
            $aiEnabled  = PlatformService::getSetting('ai_suggestions_enabled', '1');

            $aiExplanation    = null;
            $aiConfidence     = null;
            $aiRiskAssessment = null;
            $aiMetadata       = null;

            // Enrich with AI if autonomy mode is on OR if admin explicitly requested it
            if ($aiEnabled === '1' && ($aiAutonomy === '1' || !empty($input['enrich_with_ai']))) {
                $enriched = DeepSeekService::enrichTradeSuggestion([
                    'pair'        => $pair,
                    'direction'   => $direction,
                    'order_type'  => $orderType,
                    'entry_price' => $entryPrice,
                    'stop_loss'   => $stopLoss,
                    'take_profit' => $takeProfit,
                    'admin_note'  => $adminNote,
                ]);

                if ($enriched['success'] ?? false) {
                    $aiExplanation    = $enriched['explanation'] ?? null;
                    $aiConfidence     = isset($enriched['confidence']) ? (int)$enriched['confidence'] : null;
                    $aiRiskAssessment = $enriched['risk_assessment'] ?? null;
                    // Store full metadata as JSON string
                    $aiMetadata = json_encode([
                        'key_levels'  => $enriched['key_levels'] ?? null,
                        'suggested_sl' => $enriched['suggested_sl'] ?? null,
                        'suggested_tp' => $enriched['suggested_tp'] ?? null,
                    ]);
                }
            }

            // If admin manually passed AI data (non-autonomy mode, after preview)
            if (!$aiAutonomy && !empty($input['ai_explanation'])) {
                $aiExplanation    = $input['ai_explanation'];
                $aiConfidence     = isset($input['ai_confidence']) ? (int)$input['ai_confidence'] : null;
                $aiRiskAssessment = $input['ai_risk_assessment'] ?? null;
                $aiMetadata       = isset($input['ai_metadata']) ? json_encode($input['ai_metadata']) : null;
            }

            $stmt = $conn->prepare("
                INSERT INTO crm_trade_suggestions
                    (suggestion_ref, created_by, target_type, target_value, pair, direction, order_type,
                     entry_price, stop_loss, take_profit, lot, admin_note,
                     ai_explanation, ai_confidence, ai_risk_assessment, ai_metadata,
                     status, expires_at, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, NOW())
            ");
            $stmt->bind_param(
                "sisssssssssssisss",
                $suggestionRef, $adminId, $targetType, $targetValue,
                $pair, $direction, $orderType,
                $entryPrice, $stopLoss, $takeProfit, $lot, $adminNote,
                $aiExplanation, $aiConfidence, $aiRiskAssessment, $aiMetadata,
                $expiresAt
            );

            if (!$stmt->execute()) {
                error_log("CrmSuggestionService::createSuggestion - DB error: " . $stmt->error);
                return ['success' => false, 'error' => 'Failed to save suggestion'];
            }

            $newId = $conn->insert_id;

            // Fetch the newly created suggestion
            $suggestion = self::getSuggestionById($newId);

            // Queue WebSocket push to target users
            WebSocketNotificationQueue::queueTradeSuggestionNotification($suggestion, $targetType, $targetValue);

            if (class_exists('HookManager')) {
                HookManager::doAction('crm.suggestion.created', [
                    'suggestion'   => $suggestion,
                    'admin_id'     => $adminId,
                    'target_type'  => $targetType,
                    'target_value' => $targetValue,
                ]);
            }

            return ['success' => true, 'data' => $suggestion];
        } catch (Exception $e) {
            error_log("CrmSuggestionService::createSuggestion - " . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    // ─────────────────────────────────────────────────
    // Get suggestions targeted at a specific user
    // ─────────────────────────────────────────────────
    public static function getUserSuggestions(int $userId): array
    {
        try {
            $conn = Database::getConnection();

            // Get user's tier if relevant (future-proofing)
            $stmt = $conn->prepare("SELECT id FROM users WHERE id = ?");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            if ($stmt->get_result()->num_rows === 0) {
                return [];
            }

            $userIdStr = (string)$userId;

            // Get suggestions that target this user: all, specific user, or matching tier
            $stmt = $conn->prepare("
                SELECT s.*, u.fname AS creator_fname, u.lname AS creator_lname
                FROM crm_trade_suggestions s
                LEFT JOIN users u ON s.created_by = u.id
                WHERE s.status = 'active'
                AND (
                    s.target_type = 'all'
                    OR (s.target_type = 'user' AND s.target_value = ?)
                )
                AND (s.expires_at IS NULL OR s.expires_at > NOW())
                ORDER BY s.created_at DESC
            ");
            $stmt->bind_param("s", $userIdStr);
            $stmt->execute();
            $result = $stmt->get_result();

            $suggestions = [];
            while ($row = $result->fetch_assoc()) {
                $suggestions[] = self::formatSuggestion($row, $userId);
            }

            return $suggestions;
        } catch (Exception $e) {
            error_log("CrmSuggestionService::getUserSuggestions - " . $e->getMessage());
            return [];
        }
    }

    // ─────────────────────────────────────────────────
    // Get all suggestions (admin)
    // ─────────────────────────────────────────────────
    public static function getAllSuggestions(string $status = 'all'): array
    {
        try {
            $conn = Database::getConnection();

            $where = '';
            $params = [];
            $types  = '';

            if ($status !== 'all') {
                $where    = "WHERE s.status = ?";
                $params[] = $status;
                $types    = 's';
            }

            $stmt = $conn->prepare("
                SELECT
                    s.*,
                    u.fname AS creator_fname, u.lname AS creator_lname,
                    COUNT(CASE WHEN sa.action = 'activated' THEN 1 END) AS activation_count,
                    COUNT(CASE WHEN sa.action = 'dismissed' THEN 1 END) AS dismissal_count
                FROM crm_trade_suggestions s
                LEFT JOIN users u ON s.created_by = u.id
                LEFT JOIN crm_suggestion_activations sa ON s.id = sa.suggestion_id
                $where
                GROUP BY s.id
                ORDER BY s.created_at DESC
            ");

            if (!empty($params)) {
                $stmt->bind_param($types, ...$params);
            }

            $stmt->execute();
            $result = $stmt->get_result();

            $suggestions = [];
            while ($row = $result->fetch_assoc()) {
                $suggestions[] = $row;
            }

            return $suggestions;
        } catch (Exception $e) {
            error_log("CrmSuggestionService::getAllSuggestions - " . $e->getMessage());
            return [];
        }
    }

    // ─────────────────────────────────────────────────
    // Get a single suggestion by ID
    // ─────────────────────────────────────────────────
    public static function getSuggestionById(int $id): ?array
    {
        try {
            $conn = Database::getConnection();

            $stmt = $conn->prepare("
                SELECT s.*, u.fname AS creator_fname, u.lname AS creator_lname
                FROM crm_trade_suggestions s
                LEFT JOIN users u ON s.created_by = u.id
                WHERE s.id = ?
            ");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $result = $stmt->get_result();

            if ($result->num_rows === 0) {
                return null;
            }

            return $result->fetch_assoc();
        } catch (Exception $e) {
            error_log("CrmSuggestionService::getSuggestionById - " . $e->getMessage());
            return null;
        }
    }

    // ─────────────────────────────────────────────────
    // Activate a suggestion: open the trade on behalf of the user
    // ─────────────────────────────────────────────────
    public static function activateSuggestion(int $suggestionId, int $userId): array
    {
        try {
            $conn = Database::getConnection();

            // Get suggestion
            $suggestion = self::getSuggestionById($suggestionId);
            if (!$suggestion) {
                return ['success' => false, 'message' => 'Suggestion not found', 'code' => 404];
            }

            if ($suggestion['status'] !== 'active') {
                return ['success' => false, 'message' => 'Suggestion is no longer active', 'code' => 400];
            }

            // Check if already activated by this user
            $stmt = $conn->prepare("
                SELECT id FROM crm_suggestion_activations
                WHERE suggestion_id = ? AND user_id = ? AND action = 'activated'
            ");
            $stmt->bind_param("ii", $suggestionId, $userId);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                return ['success' => false, 'message' => 'You have already activated this suggestion', 'code' => 400];
            }

            // Get user's current trade account
            $account = TradeAccountService::getUserCurrentAccount($userId);
            if (!$account) {
                return ['success' => false, 'message' => 'Trade account not found', 'code' => 404];
            }
            $tradeAccountId = $account['id_hash'];

            // Determine if suggestion is pending or market order
            $entryPrice = $suggestion['entry_price'];
            $isPending = !empty($entryPrice) && floatval($entryPrice) > 0;

            if ($isPending) {
                $tradeInput = [
                    'pair'        => $suggestion['pair'],
                    'type'        => $suggestion['direction'], // buy or sell
                    'lot'         => (float)($suggestion['lot'] ?? 0.01),
                    'order_value' => $entryPrice,
                    'stop_loss'   => $suggestion['stop_loss'] ?? '0',
                    'take_profit' => $suggestion['take_profit'] ?? '0',
                ];

                $tradeResult = self::openPendingTradeForUser($userId, $tradeInput, $account);
                
                if (!$tradeResult['success']) {
                    return ['success' => false, 'message' => $tradeResult['message'] ?? 'Failed to open pending order', 'code' => 500];
                }

                $pendingId = $tradeResult['pending_id'];

                // Record the activation
                $stmt = $conn->prepare("
                    INSERT INTO crm_suggestion_activations
                        (suggestion_id, user_id, trade_account_id, action, trade_id, activated_at)
                    VALUES (?, ?, ?, 'activated', NULL, NOW())
                ");
                $stmt->bind_param("iii", $suggestionId, $userId, $tradeAccountId);
                $stmt->execute();

                if (class_exists('HookManager')) {
                    HookManager::doAction('crm.suggestion.activated', [
                        'suggestion_id' => $suggestionId,
                        'user_id'       => $userId,
                        'order_type'    => $tradeResult['order_type'],
                        'pending_id'    => $pendingId,
                    ]);
                }

                return [
                    'success'        => true,
                    'pending_id'     => $pendingId,
                    'order_type'     => $tradeResult['order_type'],
                    'trigger_price'  => $tradeResult['trigger_price'],
                    'pending_trades' => $tradeResult['pending_trades'],
                ];
            } else {
                $tradeInput = [
                    'pair'        => $suggestion['pair'],
                    'type'        => $suggestion['direction'], // buy or sell
                    'lot'         => (float)($suggestion['lot'] ?? 0.01),
                    'stop_loss'   => $suggestion['stop_loss'] ?? '0',
                    'take_profit' => $suggestion['take_profit'] ?? '0',
                ];

                $tradeResult = self::openTradeForUser($userId, $tradeInput, $account);

                if (!$tradeResult['success']) {
                    return ['success' => false, 'message' => $tradeResult['message'] ?? 'Failed to open trade', 'code' => 500];
                }

                $tradeId = $tradeResult['trade_id'];

                // Record the activation
                $stmt = $conn->prepare("
                    INSERT INTO crm_suggestion_activations
                        (suggestion_id, user_id, trade_account_id, action, trade_id, activated_at)
                    VALUES (?, ?, ?, 'activated', ?, NOW())
                ");
                $stmt->bind_param("iiii", $suggestionId, $userId, $tradeAccountId, $tradeId);
                $stmt->execute();

                if (class_exists('HookManager')) {
                    HookManager::doAction('crm.suggestion.activated', [
                        'suggestion_id' => $suggestionId,
                        'user_id'       => $userId,
                        'order_type'    => 'market',
                        'trade_id'      => $tradeId,
                    ]);
                }

                return [
                    'success'      => true,
                    'trade_id'     => $tradeId,
                    'trade_price'  => $tradeResult['trade_price'],
                    'open_trades'  => $tradeResult['open_trades'],
                ];
            }
        } catch (Exception $e) {
            error_log("CrmSuggestionService::activateSuggestion - " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage(), 'code' => 500];
        }
    }

    // ─────────────────────────────────────────────────
    // Internal: open a trade without calling Response::success()
    // Mirrors TradeService::openTrade() logic but returns array instead
    // ─────────────────────────────────────────────────
    private static function openTradeForUser(int $userId, array $input, array $account): array
    {
        try {
            $conn = Database::getConnection();

            require_once __DIR__ . '/../services/ProfitCalculationService.php';
            require_once __DIR__ . '/../services/PriceFormatterService.php';

            $currentAccount = $account['id_hash'];
            $leverage       = intval($account['leverage']);

            // Get pair details
            $pair = $input['pair'];
            $stmt = $conn->prepare("SELECT spread, pip_value, digits, lot_size, margin_percent FROM pairs WHERE name = ?");
            $stmt->bind_param("s", $pair);
            $stmt->execute();
            $pairResult = $stmt->get_result();

            if ($pairResult->num_rows === 0) {
                return ['success' => false, 'message' => 'Pair not found'];
            }
            $pairData = $pairResult->fetch_assoc();

            // Get current price
            $currentPriceRaw = ProfitCalculationService::getCurrentPairPrice($pair);
            if ($currentPriceRaw === null) {
                return ['success' => false, 'message' => 'Unable to get current price'];
            }

            // Calculate spread
            $spreadData = ProfitCalculationService::calculateSpread($pairData, $currentPriceRaw);
            if ($spreadData === null) {
                return ['success' => false, 'message' => 'Failed to get spread data'];
            }

            $type           = $input['type'];
            $tradePriceRaw  = ($type === 'buy') ? $spreadData['buyPrice'] : $spreadData['sellPrice'];
            $price          = PriceFormatterService::formatPriceString($pair, $spreadData['currentPrice']);
            $tradePrice     = PriceFormatterService::formatPriceString($pair, $tradePriceRaw);

            // Calculate required margin
            $requiredMargin = ProfitCalculationService::calculateRequiredMargin($input, $pairData, $leverage, $currentPriceRaw);
            if ($requiredMargin === null) {
                return ['success' => false, 'message' => 'Failed to calculate margin'];
            }
            $margin = $requiredMargin['margin'];

            $ref         = rand(1000000000, 9999999999);
            $lot         = $input['lot'];
            $stopLoss    = $input['stop_loss'] ?? '0';
            $takeProfit  = $input['take_profit'] ?? '0';
            $commission  = PlatformService::getSetting('commission_amount', '0');
            $swap        = PlatformService::getSetting('swap_amount', '0');
            $profit      = '';
            $tradeAcc    = $account['type'];
            $date        = gmdate('Y-m-d H:i:s');
            $closeDate   = null;

            $stmt = $conn->prepare("INSERT INTO trades (userid, account, ref, pair, type, trade_price, price, margin, lot, leverage, stop_loss, take_profit, commission, swap, profit, trade_acc, date, close_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("issssssddissddssss", $userId, $currentAccount, $ref, $pair, $type, $tradePrice, $price, $margin, $lot, $leverage, $stopLoss, $takeProfit, $commission, $swap, $profit, $tradeAcc, $date, $closeDate);

            if (!$stmt->execute()) {
                return ['success' => false, 'message' => 'Failed to insert trade'];
            }

            $tradeId    = $conn->insert_id;
            $openTrades = TradeService::getOpenTrades($userId);

            return [
                'success'     => true,
                'trade_id'    => $tradeId,
                'trade_price' => $tradePrice,
                'open_trades' => $openTrades,
            ];
        } catch (Exception $e) {
            error_log("CrmSuggestionService::openTradeForUser - " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    // ─────────────────────────────────────────────────
    // Internal: open a pending order without calling Response::success()
    // Mirrors PendingTradeService::submitPendingTrade() logic but returns array instead
    // ─────────────────────────────────────────────────
    private static function openPendingTradeForUser(int $userId, array $input, array $account): array
    {
        try {
            $conn = Database::getConnection();

            require_once __DIR__ . '/../services/ProfitCalculationService.php';
            require_once __DIR__ . '/../services/PriceFormatterService.php';

            $current_account = $account['id_hash'];
            $leverage       = intval($account['leverage']);

            // Get pair details
            $pair = $input['pair'];
            $stmt = $conn->prepare("SELECT spread, pip_value, digits, lot_size, margin_percent FROM pairs WHERE name = ?");
            $stmt->bind_param("s", $pair);
            $stmt->execute();
            $pairResult = $stmt->get_result();

            if ($pairResult->num_rows === 0) {
                return ['success' => false, 'message' => 'Pair not found'];
            }
            $pairData = $pairResult->fetch_assoc();

            // Get current market price
            $currentPriceRaw = ProfitCalculationService::getCurrentPairPrice($pair);
            if ($currentPriceRaw === null) {
                return ['success' => false, 'message' => 'Unable to get current price'];
            }

            // Format current price as string
            $current_price = PriceFormatterService::formatPriceString($pair, $currentPriceRaw);
            
            // Format trigger price (order_value) as string
            $triggerPriceRaw = floatval($input['order_value']);
            $trigger_price = PriceFormatterService::formatPriceString($pair, $triggerPriceRaw);

            // Determine order type based on trigger price vs current price
            $type = $input['type']; // 'buy' or 'sell'
            
            // Determine order type using basic logic
            if ($type === 'buy') {
                $order_type = ($triggerPriceRaw > $currentPriceRaw) ? 'buy_stop' : 'buy_limit';
            } else {
                $order_type = ($triggerPriceRaw < $currentPriceRaw) ? 'sell_stop' : 'sell_limit';
            }

            // Calculate required margin (using calculateRequiredMargin)
            $requiredMargin = ProfitCalculationService::calculateRequiredMargin($input, $pairData, $leverage, $currentPriceRaw);
            if ($requiredMargin === null) {
                return ['success' => false, 'message' => 'Failed to calculate required margin'];
            }
            $margin = $requiredMargin['margin'];

            // Generate unique reference
            $ref = rand(1000000000, 9999999999);
            $lot = $input['lot'];
            $stop_loss = $input['stop_loss'] ?? '0';
            $take_profit = $input['take_profit'] ?? '0';
            $expiry_date = null;
            $trade_acc = $account['type'];
            $date = gmdate('Y-m-d H:i:s');
            $status = 'pending';

            $stmt = $conn->prepare("INSERT INTO pending_trades (userid, account, ref, pair, type, order_type, trigger_price, current_price, margin, lot, leverage, stop_loss, take_profit, expiry_date, trade_acc, date, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("isssssssddsssssss", $userId, $current_account, $ref, $pair, $type, $order_type, $trigger_price, $current_price, $margin, $lot, $leverage, $stop_loss, $take_profit, $expiry_date, $trade_acc, $date, $status);
            
            if (!$stmt->execute()) {
                return ['success' => false, 'message' => 'Failed to insert pending trade'];
            }

            $pendingId = $conn->insert_id;
            
            // Fetch updated list of pending trades
            require_once __DIR__ . '/../services/PendingTradeService.php';
            $pendingTrades = PendingTradeService::getPendingTrades($userId);

            return [
                'success'        => true,
                'pending_id'     => $pendingId,
                'order_type'     => $order_type,
                'trigger_price'  => $trigger_price,
                'pending_trades' => $pendingTrades,
            ];
        } catch (Exception $e) {
            error_log("CrmSuggestionService::openPendingTradeForUser - " . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    // ─────────────────────────────────────────────────
    // Dismiss a suggestion
    // ─────────────────────────────────────────────────
    public static function dismissSuggestion(int $suggestionId, int $userId): bool
    {
        try {
            $conn = Database::getConnection();

            // Avoid duplicate dismissal records
            $stmt = $conn->prepare("
                SELECT id FROM crm_suggestion_activations
                WHERE suggestion_id = ? AND user_id = ?
            ");
            $stmt->bind_param("ii", $suggestionId, $userId);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                return true; // Already recorded
            }

            $account    = TradeAccountService::getUserCurrentAccount($userId);
            $accountId  = $account ? (int)$account['id_hash'] : 0;

            $stmt = $conn->prepare("
                INSERT INTO crm_suggestion_activations
                    (suggestion_id, user_id, trade_account_id, action, trade_id, activated_at)
                VALUES (?, ?, ?, 'dismissed', NULL, NOW())
            ");
            $stmt->bind_param("iii", $suggestionId, $userId, $accountId);
            $ok = $stmt->execute();
            if ($ok && class_exists('HookManager')) {
                HookManager::doAction('crm.suggestion.dismissed', [
                    'suggestion_id' => $suggestionId,
                    'user_id'       => $userId,
                ]);
            }
            return $ok;
        } catch (Exception $e) {
            error_log("CrmSuggestionService::dismissSuggestion - " . $e->getMessage());
            return false;
        }
    }

    // ─────────────────────────────────────────────────
    // Cancel a suggestion (admin)
    // ─────────────────────────────────────────────────
    public static function cancelSuggestion(int $suggestionId, int $adminId): bool
    {
        try {
            $conn = Database::getConnection();

            $stmt = $conn->prepare("
                UPDATE crm_trade_suggestions
                SET status = 'cancelled'
                WHERE id = ? AND created_by = ?
            ");
            $stmt->bind_param("ii", $suggestionId, $adminId);
            $ok = $stmt->execute();
            if ($ok && class_exists('HookManager')) {
                HookManager::doAction('crm.suggestion.cancelled', [
                    'suggestion_id' => $suggestionId,
                    'admin_id'      => $adminId,
                ]);
            }
            return $ok;
        } catch (Exception $e) {
            error_log("CrmSuggestionService::cancelSuggestion - " . $e->getMessage());
            return false;
        }
    }

    // ─────────────────────────────────────────────────
    // Enrich suggestion with AI (non-autonomy mode — admin triggers manually)
    // ─────────────────────────────────────────────────
    public static function enrichWithAI(array $suggestionData): array
    {
        return DeepSeekService::enrichTradeSuggestion($suggestionData);
    }

    // ─────────────────────────────────────────────────
    // Read DEEPSEEK_TEMPERATURE directly from .env
    // ─────────────────────────────────────────────────
    private static function readEnvTemperature(): string
    {
        $envPath = __DIR__ . '/../.env';
        if (file_exists($envPath)) {
            $lines = @file($envPath, FILE_IGNORE_NEW_LINES);
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if ($trimmed === '' || strpos($trimmed, '#') === 0) {
                        continue;
                    }
                    if (strpos($trimmed, 'DEEPSEEK_TEMPERATURE=') === 0) {
                        $val = trim(substr($trimmed, strlen('DEEPSEEK_TEMPERATURE=')));
                        $val = trim($val, "\"' \t\r\n");
                        if ($val !== '' && is_numeric($val)) {
                            return (string)$val;
                        }
                    }
                }
            }
        }

        $fallback = $_ENV['DEEPSEEK_TEMPERATURE'] ?? getenv('DEEPSEEK_TEMPERATURE');
        if ($fallback !== false && $fallback !== '' && is_numeric($fallback)) {
            return (string)$fallback;
        }
        return '0.7';
    }

    // ─────────────────────────────────────────────────
    // Get AI/CRM settings (temperature from .env + Andy controls from platform table)
    // ─────────────────────────────────────────────────
    public static function getAISettings(): array
    {
        return [
            'ai_temperature'      => self::readEnvTemperature(),
            'andy_ai_enabled'     => PlatformService::getSetting('andy_ai_enabled', '1'),
            'andy_guest_enabled'  => PlatformService::getSetting('andy_guest_enabled', '1'),
            'andy_nudges_enabled' => PlatformService::getSetting('andy_nudges_enabled', '1'),
        ];
    }

    // ─────────────────────────────────────────────────
    // Update AI/CRM settings (.env for temperature, platform table for Andy controls)
    // ─────────────────────────────────────────────────
    public static function updateAISettings(array $settings): bool
    {
        try {
            if (isset($settings['ai_temperature'])) {
                $rawTemp = trim((string)$settings['ai_temperature']);
                if (!is_numeric($rawTemp)) {
                    return false;
                }
                $tempVal = (float)$rawTemp;
                if ($tempVal < 0.1 || $tempVal > 1.0) {
                    return false;
                }
                $tempStr = (string)round($tempVal, 2);
                $envPath = __DIR__ . '/../.env';
                if (!file_exists($envPath)) {
                    return false;
                }
                updateEnvValue($envPath, 'DEEPSEEK_TEMPERATURE', $tempStr);
                $_ENV['DEEPSEEK_TEMPERATURE'] = $tempStr;
                putenv("DEEPSEEK_TEMPERATURE={$tempStr}");
            }

            $conn = Database::getConnection();
            $allowedDbKeys = ['andy_ai_enabled', 'andy_guest_enabled', 'andy_nudges_enabled'];
            $stmt = $conn->prepare("INSERT INTO platform (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");

            $dbUpdated = false;
            foreach ($settings as $key => $value) {
                if (!in_array($key, $allowedDbKeys, true)) continue;
                $valueStr = (string)$value === '0' ? '0' : '1';
                $stmt->bind_param("ss", $key, $valueStr);
                $stmt->execute();
                $dbUpdated = true;
            }
            $stmt->close();

            if ($dbUpdated) {
                PlatformService::fetchAllSettings(true);
            }

            return true;
        } catch (Exception $e) {
            error_log("CrmSuggestionService::updateAISettings - " . $e->getMessage());
            return false;
        }
    }

    // ─────────────────────────────────────────────────
    // Format suggestion for frontend consumption
    // ─────────────────────────────────────────────────
    private static function formatSuggestion(array $row, int $userId = 0): array
    {
        // Check if this user already acted on this suggestion
        $userAction = null;
        if ($userId > 0) {
            try {
                $conn = Database::getConnection();
                $stmt = $conn->prepare("
                    SELECT action FROM crm_suggestion_activations
                    WHERE suggestion_id = ? AND user_id = ?
                    ORDER BY activated_at DESC LIMIT 1
                ");
                $stmt->bind_param("ii", $row['id'], $userId);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($res->num_rows > 0) {
                    $userAction = $res->fetch_assoc()['action'];
                }
            } catch (Exception $e) {
                // Non-critical
            }
        }

        return array_merge($row, ['user_action' => $userAction]);
    }
}
?>

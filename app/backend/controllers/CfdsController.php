<?php

use Core\SanitizationService;

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../services/CfdsMarketService.php';
require_once __DIR__ . '/../services/CfdsTradeService.php';
require_once __DIR__ . '/../services/CfdsAlterService.php';
require_once __DIR__ . '/../websocket/cfds/CfdsCandleStore.php';

class CfdsController
{
    public static function getMarkets(): void
    {
        $data = CfdsMarketService::getMarketsGrouped(false);
        Response::success($data);
    }

    public static function getHistory(int $userId = 0): void
    {
        $symbol = isset($_GET['symbol']) ? trim((string)$_GET['symbol']) : '';
        $interval = isset($_GET['interval']) ? strtolower(trim((string)$_GET['interval'])) : '1m';
        $count = isset($_GET['count']) ? max(10, min(1500, (int)$_GET['count'])) : 500;
        $accountParam = isset($_GET['account']) ? trim((string)$_GET['account']) : null;

        if ($symbol === '') {
            Response::error('Market symbol is required.', 422);
        }

        $market = CfdsMarketService::getMarketBySymbol($symbol);
        if (!$market) {
            Response::error('Market not found.', 404);
        }

        $resolvedSymbol = $market['symbol'];
        $digits = (int)$market['digits'];
        $intervalSeconds = self::parseIntervalSeconds($interval);

        $accountHash = null;
        $accountType = null;
        if ($userId > 0) {
            $conn = Database::ensureConnection();
            $accRow = CfdsTradeService::resolveUserCfdsAccount($conn, $userId, $accountParam);
            if ($accRow) {
                $accountHash = (string)$accRow['id_hash'];
                $accountType = (string)$accRow['type'];
            }
        }

        if ($intervalSeconds < 60) {
            $cache = CfdsMarketService::getLiveSnapshotCache();
            $ticks = isset($cache[$resolvedSymbol]['recentTicks']) && is_array($cache[$resolvedSymbol]['recentTicks'])
                ? $cache[$resolvedSymbol]['recentTicks']
                : [];
            $candles = self::aggregateTicksToCandles($ticks, $intervalSeconds * 1000, $digits);
            if (count($candles) > $count) {
                $candles = array_slice($candles, -$count);
            }
            Response::success([
                'symbol'   => $resolvedSymbol,
                'interval' => $interval,
                'digits'   => $digits,
                'candles'  => $candles,
            ]);
            return;
        }

        $need1m = min(20000, max(500, $count * max(1, (int)ceil($intervalSeconds / 60))));
        $raw1m = CfdsAlterService::getMerged1mCandles($resolvedSymbol, $need1m, $accountHash, $accountType);
        $stepVol = (float)($market['volatility'] ?? 0);
        $aggregated = self::aggregateCandles($raw1m, $intervalSeconds * 1000, $digits, $stepVol);
        if (count($aggregated) > $count) {
            $aggregated = array_slice($aggregated, -$count);
        }

        Response::success([
            'symbol'   => $resolvedSymbol,
            'interval' => $interval,
            'digits'   => $digits,
            'candles'  => $aggregated,
        ]);
    }

    public static function getPositions(int $userId): void
    {
        $filters = [
            'account' => $_GET['account'] ?? null,
            'status'  => $_GET['status'] ?? 'all',
            'limit'   => isset($_GET['limit']) ? (int)$_GET['limit'] : 150,
        ];

        $data = CfdsTradeService::getUserPositions($userId, $filters);
        Response::success($data);
    }

    public static function placeOrder(int $userId): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];

        $res = CfdsTradeService::placeOrder($userId, $input);
        if (empty($res['ok'])) {
            $code = (int)($res['code'] ?? 400);
            http_response_code($code);
            echo json_encode([
                'status'      => 'error',
                'message'     => $res['message'] ?? 'Order failed.',
                'errorCode'   => $res['errorCode'] ?? null,
                'accountType' => $res['accountType'] ?? null,
                'balance'     => $res['balance'] ?? null,
            ]);
            exit;
        }

        WebSocketNotificationQueue::queueCfdsBalanceUpdate(
            $userId,
            (string)$res['account'],
            (string)$res['accountType'],
            (float)$res['balance']
        );
        WebSocketNotificationQueue::queueCfdsPositionEvent(
            $userId,
            !empty($res['isPending']) ? 'pending_placed' : 'opened',
            $res
        );

        Response::success($res);
    }

    public static function close(int $userId): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];
        $action = strtolower(trim((string)($input['action'] ?? 'close')));

        if ($action === 'close_all') {
            $account = isset($input['account']) ? trim((string)$input['account']) : null;
            $res = CfdsTradeService::closeAllPositions($userId, $account);
            if (empty($res['ok'])) {
                Response::error($res['message'] ?? 'Failed to close all positions.', (int)($res['code'] ?? 400));
            }
            WebSocketNotificationQueue::queueCfdsBalanceUpdate(
                $userId,
                (string)$res['account'],
                (string)$res['accountType'],
                (float)$res['balance']
            );
            foreach ($res['closed'] as $closedPos) {
                WebSocketNotificationQueue::queueCfdsPositionEvent($userId, 'closed', [
                    'position'    => $closedPos,
                    'balance'     => $res['balance'],
                    'account'     => $res['account'],
                    'accountType' => $res['accountType'],
                    'profit'      => $closedPos['profit'] ?? 0,
                ]);
            }
            Response::success($res);
            return;
        }

        $positionId = trim((string)($input['positionId'] ?? ($input['position_id'] ?? ($input['id'] ?? ''))));
        if ($positionId === '') {
            Response::error('Position ID is required.', 422);
        }

        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM cfds_positions WHERE position_id = ? AND user_id = ? LIMIT 1");
        $stmt->bind_param("si", $positionId, $userId);
        $stmt->execute();
        $posRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$posRow || $posRow['status'] !== 'open') {
            Response::error('Open position not found.', 404);
        }

        $market = CfdsMarketService::getMarketBySymbol((string)$posRow['symbol']);
        $live = CfdsTradeService::getLiveMidForSymbol((string)$posRow['symbol']);
        $mid = $live ? $live['price'] : (float)($market['last_price'] ?? $posRow['entry_price']);
        $quote = $market ? CfdsMarketService::buildQuote($market, $mid) : ['bid' => $mid, 'ask' => $mid];
        $exitQuote = ($posRow['side'] === 'buy') ? $quote['bid'] : $quote['ask'];

        if ($action === 'partial' || (isset($input['volume']) && (float)$input['volume'] > 0 && (float)$input['volume'] < (float)$posRow['volume'])) {
            $closeVol = round((float)($input['volume'] ?? 0), 2);
            $res = CfdsTradeService::partialClosePosition($userId, $positionId, $closeVol, $exitQuote);
        } else {
            $res = CfdsTradeService::closePosition($positionId, $exitQuote, 'Manual close', $userId);
        }

        if (empty($res['ok'])) {
            Response::error($res['message'] ?? 'Failed to close position.', (int)($res['code'] ?? 400));
        }

        WebSocketNotificationQueue::queueCfdsBalanceUpdate(
            $userId,
            (string)$res['account'],
            (string)$res['accountType'],
            (float)$res['balance']
        );
        WebSocketNotificationQueue::queueCfdsPositionEvent($userId, 'closed', [
            'position'    => $res['closed'] ?? ($res['position'] ?? null),
            'updatedOpen' => $res['pos'] ?? null,
            'balance'     => $res['balance'],
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
            'profit'      => $res['profit'] ?? 0,
        ]);

        Response::success($res);
    }

    public static function modify(int $userId): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];
        $positionId = trim((string)($input['positionId'] ?? ($input['position_id'] ?? ($input['id'] ?? ''))));
        if ($positionId === '') {
            Response::error('Position ID is required.', 422);
        }

        $res = CfdsTradeService::modifyPosition($userId, $positionId, $input, false);
        if (empty($res['ok'])) {
            Response::error($res['message'] ?? 'Failed to modify position.', (int)($res['code'] ?? 400));
        }

        WebSocketNotificationQueue::queueCfdsPositionEvent($userId, 'modified', $res);
        Response::success($res);
    }

    public static function cancelPending(int $userId): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];
        $positionId = trim((string)($input['positionId'] ?? ($input['position_id'] ?? ($input['id'] ?? ''))));
        if ($positionId === '') {
            Response::error('Order ID is required.', 422);
        }

        $res = CfdsTradeService::cancelPendingOrder($userId, $positionId, false);
        if (empty($res['ok'])) {
            Response::error($res['message'] ?? 'Failed to cancel pending order.', (int)($res['code'] ?? 400));
        }

        WebSocketNotificationQueue::queueCfdsBalanceUpdate(
            $userId,
            (string)$res['account'],
            (string)$res['accountType'],
            (float)$res['balance']
        );
        WebSocketNotificationQueue::queueCfdsPositionEvent($userId, 'cancelled', $res);
        Response::success($res);
    }

    public static function parseIntervalSeconds(string $interval): int
    {
        if (str_ends_with($interval, 'm')) {
            return max(1, (int)$interval) * 60;
        }
        if (str_ends_with($interval, 'h')) {
            return max(1, (int)$interval) * 3600;
        }
        if (str_ends_with($interval, 'd')) {
            return max(1, (int)$interval) * 86400;
        }
        if (str_ends_with($interval, 's')) {
            return max(1, (int)$interval);
        }
        return 60;
    }

    public static function aggregateCandles(array $candles1m, int $intervalMs, int $digits, float $stepVol = 0.0): array
    {
        return CfdsCandleStore::aggregateNormalizedCandles($candles1m, $intervalMs, $digits, $stepVol);
    }

    public static function aggregateTicksToCandles(array $ticks, int $intervalMs, int $digits): array
    {
        return CfdsCandleStore::buildSubMinuteCandlesFromTicks($ticks, $intervalMs, $digits);
    }
}

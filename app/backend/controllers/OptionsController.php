<?php

use Core\SanitizationService;

require_once __DIR__ . '/../core/response.php';
require_once __DIR__ . '/../core/SanitizationService.php';
require_once __DIR__ . '/../services/OptionsMarketService.php';
require_once __DIR__ . '/../services/OptionsTradeService.php';
require_once __DIR__ . '/../services/OptionsAutomationService.php';

class OptionsController
{
    private const CANDLES_CACHE_LOOKBACK_LIMIT = 600;

    public static function getMarkets(): void
    {
        $data = OptionsMarketService::getMarketsGrouped(false);
        Response::success($data);
    }

    public static function getHistory(): void
    {
        $symbol = isset($_GET['symbol']) ? trim((string)$_GET['symbol']) : '';
        $interval = isset($_GET['interval']) ? strtolower(trim((string)$_GET['interval'])) : '1m';
        $count = isset($_GET['count']) ? max(10, min(1500, (int)$_GET['count'])) : 500;

        if ($symbol === '') {
            Response::error('Market symbol is required.', 422);
        }

        $market = OptionsMarketService::getMarketBySymbol($symbol);
        if (!$market) {
            Response::error('Market not found.', 404);
        }

        $resolvedSymbol = $market['symbol'];

        if ($interval === '1t') {
            $cache = OptionsMarketService::getLiveSnapshotCache();
            $ticks = isset($cache[$resolvedSymbol]['recentTicks']) && is_array($cache[$resolvedSymbol]['recentTicks'])
                ? array_slice($cache[$resolvedSymbol]['recentTicks'], -$count)
                : [];

            Response::success([
                'symbol'         => $resolvedSymbol,
                'interval'       => '1t',
                'digits'         => (int)$market['digits'],
                'tickIntervalMs' => (int)$market['tick_interval_ms'],
                'ticks'          => $ticks,
            ]);
            return;
        }

        $intervalSeconds = self::parseIntervalSeconds($interval);
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare(
            "SELECT bucket_ms, open, high, low, close FROM options_candles WHERE symbol = ? ORDER BY bucket_ms DESC LIMIT ?"
        );
        $raw1m = [];
        if ($stmt) {
            $need1m = min(20000, max(500, $count * max(1, (int)ceil($intervalSeconds / 60))));
            $stmt->bind_param("si", $resolvedSymbol, $need1m);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $raw1m[] = [
                    'time'  => (int)$row['bucket_ms'],
                    'open'  => (float)$row['open'],
                    'high'  => (float)$row['high'],
                    'low'   => (float)$row['low'],
                    'close' => (float)$row['close'],
                ];
            }
            $stmt->close();
        }

        $raw1m = array_reverse($raw1m);
        $aggregated = self::aggregateCandles($raw1m, $intervalSeconds * 1000, (int)$market['digits']);
        if (count($aggregated) > $count) {
            $aggregated = array_slice($aggregated, -$count);
        }

        Response::success([
            'symbol'   => $resolvedSymbol,
            'interval' => $interval,
            'digits'   => (int)$market['digits'],
            'candles'  => $aggregated,
        ]);
    }

    public static function getPositions(int $userId): void
    {
        $filters = [
            'account' => $_GET['account'] ?? null,
            'status'  => $_GET['status'] ?? 'open',
            'mode'    => $_GET['mode'] ?? 'all',
            'from'    => $_GET['from'] ?? null,
            'to'      => $_GET['to'] ?? null,
            'limit'   => isset($_GET['limit']) ? (int)$_GET['limit'] : 150,
            'offset'  => isset($_GET['offset']) ? (int)$_GET['offset'] : 0,
        ];

        $data = OptionsTradeService::getUserPositions($userId, $filters);
        Response::success($data);
    }

    public static function buy(int $userId): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];

        $res = OptionsTradeService::buyContract($userId, $input);
        if (empty($res['ok'])) {
            $code = (int)($res['code'] ?? 400);
            http_response_code($code);
            echo json_encode([
                'status'      => 'error',
                'message'     => $res['message'] ?? 'Trade failed.',
                'errorCode'   => $res['errorCode'] ?? null,
                'accountType' => $res['accountType'] ?? null,
                'balance'     => $res['balance'] ?? null,
            ]);
            exit;
        }

        // Notify live WS clients on REST buy as well
        WebSocketNotificationQueue::queueOptionsBalanceUpdate(
            $userId,
            (string)$res['account'],
            (string)$res['accountType'],
            (float)$res['balance']
        );
        if (!empty($res['statementEntry'])) {
            WebSocketNotificationQueue::queueOptionsStatementEntry(
                $userId,
                (string)$res['account'],
                $res['statementEntry']
            );
        }

        Response::success($res);
    }

    public static function sell(int $userId): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];
        $contractId = trim((string)($input['contractId'] ?? ($input['contract_id'] ?? ($input['id'] ?? ''))));

        if ($contractId === '') {
            Response::error('Contract ID is required.', 422);
        }

        $res = OptionsTradeService::earlySellContract($userId, $contractId);
        if (empty($res['ok'])) {
            Response::error($res['message'] ?? 'Unable to close contract.', (int)($res['code'] ?? 400));
        }

        WebSocketNotificationQueue::queueOptionsContractSettled($userId, [
            'contract'       => $res['contract'],
            'balance'        => $res['balance'],
            'statementEntry' => $res['statementEntry'],
        ]);
        WebSocketNotificationQueue::queueOptionsBalanceUpdate(
            $userId,
            (string)$res['account'],
            (string)$res['accountType'],
            (float)$res['balance']
        );
        WebSocketNotificationQueue::queueOptionsStatementEntry(
            $userId,
            (string)$res['account'],
            $res['statementEntry']
        );

        Response::success($res);
    }

    public static function automationStatus(int $userId): void
    {
        $payload = OptionsAutomationService::getStatusPayload($userId);
        Response::success($payload);
    }

    public static function automationStart(int $userId): void
    {
        $raw = json_decode(file_get_contents('php://input'), true);
        $input = is_array($raw) ? SanitizationService::sanitize($raw) : [];
        $maxStake = isset($input['maxStake']) && is_numeric($input['maxStake']) ? (float)$input['maxStake'] : null;

        $res = OptionsAutomationService::startSession($userId, $maxStake);
        if (empty($res['ok'])) {
            $code = (int)($res['code'] ?? 400);
            http_response_code($code);
            echo json_encode([
                'status'    => 'error',
                'errorCode' => $res['errorCode'] ?? null,
                'kycStatus' => $res['kycStatus'] ?? null,
                'message'   => $res['message'] ?? 'Unable to start automation.',
            ]);
            exit;
        }
        Response::success($res);
    }

    public static function automationPause(int $userId): void
    {
        $res = OptionsAutomationService::pauseSession($userId);
        if (empty($res['ok'])) {
            Response::error($res['message'] ?? 'Unable to pause automation.', (int)($res['code'] ?? 400));
        }
        Response::success($res);
    }

    public static function automationResume(int $userId): void
    {
        $res = OptionsAutomationService::resumeSession($userId);
        if (empty($res['ok'])) {
            $code = (int)($res['code'] ?? 400);
            http_response_code($code);
            echo json_encode([
                'status'    => 'error',
                'errorCode' => $res['errorCode'] ?? null,
                'kycStatus' => $res['kycStatus'] ?? null,
                'message'   => $res['message'] ?? 'Unable to resume automation.',
            ]);
            exit;
        }
        Response::success($res);
    }

    public static function automationStop(int $userId): void
    {
        $res = OptionsAutomationService::stopSession($userId);
        if (empty($res['ok'])) {
            Response::error($res['message'] ?? 'Unable to stop automation.', (int)($res['code'] ?? 400));
        }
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

    public static function aggregateCandles(array $candles1m, int $intervalMs, int $digits): array
    {
        if ($intervalMs <= 60000) {
            return $candles1m;
        }

        $buckets = [];
        foreach ($candles1m as $c) {
            $b = (int)(floor($c['time'] / $intervalMs) * $intervalMs);
            if (!isset($buckets[$b])) {
                $buckets[$b] = [
                    'time'  => $b,
                    'open'  => round($c['open'], $digits),
                    'high'  => round($c['high'], $digits),
                    'low'   => round($c['low'], $digits),
                    'close' => round($c['close'], $digits),
                ];
            } else {
                $buckets[$b]['high'] = round(max($buckets[$b]['high'], $c['high']), $digits);
                $buckets[$b]['low'] = round(min($buckets[$b]['low'], $c['low']), $digits);
                $buckets[$b]['close'] = round($c['close'], $digits);
            }
        }
        return array_values($buckets);
    }
}

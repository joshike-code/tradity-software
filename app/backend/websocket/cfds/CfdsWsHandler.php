<?php

use Ratchet\ConnectionInterface;

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../services/CfdsMarketService.php';
require_once __DIR__ . '/../../services/CfdsMarketScheduleService.php';
require_once __DIR__ . '/../../services/CfdsTradeService.php';
require_once __DIR__ . '/../../services/CfdsAlterService.php';
require_once __DIR__ . '/../../utility/Logger.php';
require_once __DIR__ . '/CfdsCandleStore.php';
require_once __DIR__ . '/CfdsAlterEngine.php';
require_once __DIR__ . '/CfdsPriceEngine.php';
require_once __DIR__ . '/CfdsPositionMonitor.php';

class CfdsWsHandler
{
    private $candleStore;
    private $alterEngine;
    private $priceEngine;
    private $positionMonitor;
    private $clients;
    private $globalSettings = [];
    private $lastScheduleStates = [];
    private $lastScheduleSignatures = [];

    private $tickSubsByConn = [];      // resourceId => [symbol => true]
    private $candleSubByConn = [];     // resourceId => ['symbol' => string, 'interval' => string]
    private $marketsSubsByConn = [];   // resourceId => bool
    private $positionsSubsByConn = []; // resourceId => bool
    private $accountByConn = [];       // resourceId => ['hash' => ?string, 'type' => ?string]

    /** @var callable */
    private $getAuthClientsFn;

    public function __construct(\SplObjectStorage $clients, callable $getAuthClientsFn)
    {
        $this->clients = $clients;
        $this->getAuthClientsFn = $getAuthClientsFn;
        $this->candleStore = new CfdsCandleStore();
        $this->alterEngine = new CfdsAlterEngine($this->candleStore);
        $this->priceEngine = new CfdsPriceEngine($this->candleStore);
        $this->positionMonitor = new CfdsPositionMonitor($this->alterEngine);

        $this->reloadConfig(true);
        $this->positionMonitor->reloadFromDb();
    }

    public function attachTimers($loop): void
    {
        $loop->addPeriodicTimer(0.20, function () {
            $this->onFastTimer();
        });

        $loop->addPeriodicTimer(2, function () {
            $this->broadcastMarketSummaries();
            $this->candleStore->writeLiveSnapshotCache(
                $this->priceEngine->getAllMarkets(),
                $this->buildFinnhubFeedStates(),
                $this->priceEngine->getFinnhubGlobalMeta()
            );
        });

        $loop->addPeriodicTimer(10, function () {
            $this->candleStore->flushDirtyToDb($this->priceEngine->getAllMarkets());
        });

        $loop->addPeriodicTimer(15, function () {
            $this->checkMarketScheduleTransitions();
        });
    }

    public function reloadConfig(bool $initialBoot = false): void
    {
        $this->globalSettings = CfdsMarketService::getGlobalSettings();
        $markets = CfdsMarketService::getAllMarkets(false);
        if ($initialBoot) {
            $this->candleStore->bootstrapMarkets($markets);
        }
        $this->priceEngine->setMarkets($markets, $this->globalSettings);

        $nowSec = time();
        foreach ($markets as $m) {
            $sym = $m['symbol'];
            $status = CfdsMarketScheduleService::evaluateMarketStatus(
                $m,
                $this->globalSettings,
                $nowSec,
                $this->priceEngine->getFinnhubFeedState($sym)
            );
            $this->lastScheduleStates[$sym] = !empty($status['isClosed']);
            $this->lastScheduleSignatures[$sym] = (!empty($status['isClosed']) ? '1' : '0')
                . '|' . (string)($status['reopensAtMs'] ?? '')
                . '|' . (string)($status['reopensAtLabel'] ?? '');
        }
        $this->candleStore->writeLiveSnapshotCache(
            $this->priceEngine->getAllMarkets(),
            $this->buildFinnhubFeedStates(),
            $this->priceEngine->getFinnhubGlobalMeta()
        );
    }

    public function getFinnhubProviderSymbols(): array
    {
        return $this->priceEngine->getFinnhubProviderSymbols();
    }

    public function getBinanceProviderSymbols(): array
    {
        return $this->priceEngine->getBinanceProviderSymbols();
    }

    public function handleFinnhubTick(string $finnhubSymbol, float $price, int $tsMs): void
    {
        $this->priceEngine->ingestFinnhubTick($finnhubSymbol, $price, $tsMs);
        $prov = strtoupper(trim($finnhubSymbol));
        foreach ($this->priceEngine->getAllMarkets() as $sym => $m) {
            if (($m['feed_source'] ?? '') === 'finnhub' && strtoupper(trim((string)($m['provider_symbol'] ?? ''))) === $prov) {
                if (!empty($this->lastScheduleStates[$sym])) {
                    $this->checkMarketScheduleTransitions();
                    break;
                }
            }
        }
    }

    public function handleBinanceTick(string $binanceSymbol, float $price, int $tsMs): void
    {
        $this->priceEngine->ingestBinanceTick($binanceSymbol, $price, $tsMs);
    }

    private function connId(ConnectionInterface $conn): int
    {
        return (int)$conn->resourceId;
    }

    public function onOpen(ConnectionInterface $conn): void
    {
        $rid = $this->connId($conn);
        $this->accountByConn[$rid] = ['hash' => null, 'type' => null];
        $this->tickSubsByConn[$rid] = [];
        unset($this->candleSubByConn[$rid], $this->marketsSubsByConn[$rid], $this->positionsSubsByConn[$rid]);
    }

    public function onClose(ConnectionInterface $conn): void
    {
        $rid = $this->connId($conn);
        unset(
            $this->tickSubsByConn[$rid],
            $this->candleSubByConn[$rid],
            $this->marketsSubsByConn[$rid],
            $this->positionsSubsByConn[$rid],
            $this->accountByConn[$rid]
        );
    }

    public function onAuthenticated(ConnectionInterface $conn): void
    {
        if (!$conn->userId || ($conn->userRole ?? 'user') !== 'user') {
            return;
        }
        $db = Database::ensureConnection();
        $acc = CfdsTradeService::resolveUserCfdsAccount($db, (int)$conn->userId);
        if ($acc) {
            $rid = $this->connId($conn);
            $this->accountByConn[$rid] = [
                'hash' => (string)$acc['id_hash'],
                'type' => (string)$acc['type'],
            ];
        }
    }

    public function handlesMessageType(string $type): bool
    {
        return strpos($type, 'cfds_') === 0;
    }

    public function handleMessage(ConnectionInterface $conn, array $data): void
    {
        $type = (string)($data['type'] ?? '');
        if (!$conn->userId) {
            $conn->send(json_encode([
                'type'      => 'cfds_error',
                'requestId' => $data['requestId'] ?? null,
                'code'      => 401,
                'message'   => 'Not authenticated',
            ]));
            return;
        }

        switch ($type) {
            case 'cfds_subscribe_markets':
                $this->handleSubscribeMarkets($conn);
                break;
            case 'cfds_unsubscribe_markets':
                unset($this->marketsSubsByConn[$this->connId($conn)]);
                break;
            case 'cfds_subscribe_ticks':
                $this->handleSubscribeTicks($conn, $data);
                break;
            case 'cfds_unsubscribe_ticks':
                $this->handleUnsubscribeTicks($conn, $data);
                break;
            case 'cfds_subscribe_candles':
                $this->handleSubscribeCandles($conn, $data);
                break;
            case 'cfds_unsubscribe_candles':
                unset($this->candleSubByConn[$this->connId($conn)]);
                break;
            case 'cfds_subscribe_positions':
                $this->handleSubscribePositions($conn, $data);
                break;
            case 'cfds_place_order':
                $this->handlePlaceOrder($conn, $data);
                break;
            case 'cfds_close_position':
                $this->handleClosePosition($conn, $data);
                break;
            case 'cfds_partial_close':
                $this->handlePartialClose($conn, $data);
                break;
            case 'cfds_close_all':
                $this->handleCloseAll($conn, $data);
                break;
            case 'cfds_modify_position':
                $this->handleModifyPosition($conn, $data);
                break;
            case 'cfds_cancel_order':
                $this->handleCancelOrder($conn, $data);
                break;
            case 'cfds_switch_account':
                $this->handleSwitchAccount($conn, $data);
                break;
            default:
                $conn->send(json_encode([
                    'type'    => 'cfds_error',
                    'code'    => 400,
                    'message' => "Unknown CFDs message type: {$type}",
                ]));
                break;
        }
    }

    public function handleQueuedNotification(array $notification): void
    {
        $type = (string)($notification['type'] ?? '');

        if ($type === 'cfds_config_reload') {
            $this->reloadConfig(false);
            $snapshot = $this->buildMarketsSnapshot();
            $json = json_encode($snapshot);
            foreach ($this->clients as $conn) {
                if (!empty($conn->userId)) {
                    $conn->send($json);
                }
            }
            return;
        }

        if ($type === 'cfds_alter_reload') {
            $this->alterEngine->reloadFromDb();
            return;
        }

        $userId = (int)($notification['user_id'] ?? 0);
        if ($userId <= 0) return;

        if ($type === 'cfds_balance_update') {
            $this->sendToUser($userId, $notification);
            return;
        }

        if ($type === 'cfds_position_event') {
            $ev = (string)($notification['event'] ?? '');
            $payload = $notification['payload'] ?? [];
            $pos = $payload['position'] ?? ($payload['order'] ?? ($payload['contract'] ?? null));
            if ($pos && !empty($pos['id'])) {
                $this->positionMonitor->syncFromClientResult((string)$pos['id']);
            }
            if ($ev === 'closed' && $pos) {
                $this->sendToUser($userId, array_merge(['type' => 'cfds_position_closed'], $payload));
            } elseif ($ev === 'opened' && $pos) {
                $this->sendToUser($userId, array_merge(['type' => 'cfds_position_opened'], $payload));
            } elseif ($ev === 'pending_placed' && $pos) {
                $this->sendToUser($userId, array_merge(['type' => 'cfds_pending_placed'], $payload));
            } elseif ($ev === 'modified' && $pos) {
                $this->sendToUser($userId, array_merge(['type' => 'cfds_position_modified'], $payload));
            } elseif ($ev === 'cancelled' && $pos) {
                $this->sendToUser($userId, array_merge(['type' => 'cfds_order_cancelled'], $payload));
            }
        }
    }

    public function cleanOldCandles(int $days = 14): void
    {
        $deleted = $this->candleStore->cleanOldCandles($days);
        if ($deleted > 0) {
            Logger::info("[CFDS] Cleaned {$deleted} old 1m candles (>{$days}d)");
        }
    }

    private function onFastTimer(): void
    {
        $nowMs = (int)round(microtime(true) * 1000);
        $ticks = $this->priceEngine->stepDueTicks($nowMs);
        foreach ($ticks as $tickEvent) {
            $this->processEmittedTick($tickEvent);
        }
    }

    private function processEmittedTick(array $tickEvent): void
    {
        $sym = (string)$tickEvent['symbol'];
        $liveMid = (float)$tickEvent['price'];
        $tsMs = (int)$tickEvent['time'];
        $digits = (int)$tickEvent['digits'];
        $market = $this->priceEngine->getMarket($sym);
        if (!$market) return;

        // 1. Evaluate active alters for this symbol
        $alterResult = $this->alterEngine->evaluateSymbolTick($sym, $liveMid, $market, $tsMs, true);
        $byScopeKey = $alterResult['byScopeKey'];

        foreach ($alterResult['positionsToClose'] as $toClose) {
            $this->positionMonitor->handleAlterAutoClose(
                $toClose['alter'],
                (float)$toClose['closePrice'],
                $market,
                $tsMs,
                function (int $uid, array $payload) {
                    $this->sendToUser($uid, $payload);
                }
            );
        }

        // 2. Evaluate open positions & pending orders using scope-resolved effective price
        $this->positionMonitor->onSymbolTick(
            $sym,
            $liveMid,
            $market,
            $tsMs,
            $byScopeKey,
            function (int $uid, array $payload) {
                $this->sendToUser($uid, $payload);
            }
        );

        // 3. Deliver tick & candle updates to subscribers (base or scope-altered price)
        $baseTickJson = null;
        $scopedTickCache = [];
        $baseCandleCache = [];
        $scopedCandleCache = [];

        foreach ($this->clients as $conn) {
            if (empty($conn->userId)) continue;
            $rid = $this->connId($conn);
            $wantsTicks = !empty($this->tickSubsByConn[$rid][$sym]);
            $candleSub = $this->candleSubByConn[$rid] ?? null;
            $wantsCandles = (!empty($candleSub) && ($candleSub['symbol'] ?? '') === $sym);
            if (!$wantsTicks && !$wantsCandles) continue;

            $accHash = $this->accountByConn[$rid]['hash'] ?? null;
            $accType = $this->accountByConn[$rid]['type'] ?? null;
            $effPrice = empty($byScopeKey)
                ? $liveMid
                : $this->alterEngine->resolveEffectiveMidForTarget($sym, $liveMid, $accHash, $accType, $byScopeKey, null, true);

            if ($wantsTicks) {
                if (abs($effPrice - $liveMid) < 1e-12) {
                    if ($baseTickJson === null) {
                        $baseTickJson = json_encode(['type' => 'cfds_tick', 'symbol' => $sym, 'price' => $liveMid, 'time' => $tsMs]);
                    }
                    $conn->send($baseTickJson);
                } else {
                    $key = (string)$effPrice;
                    if (!isset($scopedTickCache[$key])) {
                        $scopedTickCache[$key] = json_encode(['type' => 'cfds_tick', 'symbol' => $sym, 'price' => $effPrice, 'time' => $tsMs]);
                    }
                    $conn->send($scopedTickCache[$key]);
                }
            }

            if ($wantsCandles) {
                $iv = (string)($candleSub['interval'] ?? '1m');
                $scopeKeys = $this->alterEngine->getMatchingScopeKeysForConnection($sym, $accHash, $accType);
                if (empty($scopeKeys)) {
                    if (!isset($baseCandleCache[$iv])) {
                        $forming = $this->candleStore->buildCandleForBucket($sym, $iv, $tsMs, $digits);
                        $baseCandleCache[$iv] = $forming ? json_encode([
                            'type'     => 'cfds_candle_update',
                            'symbol'   => $sym,
                            'interval' => $iv,
                            'candle'   => $forming,
                            'isClosed' => false,
                        ]) : '';
                    }
                    if ($baseCandleCache[$iv] !== '') $conn->send($baseCandleCache[$iv]);
                } else {
                    $cKey = $iv . '|' . implode(',', $scopeKeys);
                    if (!isset($scopedCandleCache[$cKey])) {
                        $forming = $this->candleStore->buildCandleForBucket($sym, $iv, $tsMs, $digits, $scopeKeys);
                        $scopedCandleCache[$cKey] = $forming ? json_encode([
                            'type'     => 'cfds_candle_update',
                            'symbol'   => $sym,
                            'interval' => $iv,
                            'candle'   => $forming,
                            'isClosed' => false,
                        ]) : '';
                    }
                    if ($scopedCandleCache[$cKey] !== '') $conn->send($scopedCandleCache[$cKey]);
                }
            }
        }
    }

    private function handleSubscribeMarkets(ConnectionInterface $conn): void
    {
        $this->marketsSubsByConn[$this->connId($conn)] = true;
        $conn->send(json_encode($this->buildMarketsSnapshot()));
    }

    private function buildMarketsSnapshot(): array
    {
        $summaries = $this->candleStore->buildAllSummaries(
            $this->priceEngine->getAllMarkets(),
            $this->buildFinnhubFeedStates()
        );
        $data = CfdsMarketService::getMarketsGrouped(
            false,
            $summaries,
            null,
            $this->priceEngine->getFinnhubGlobalMeta()
        );
        return [
            'type'           => 'cfds_markets_snapshot',
            'groups'         => $data['groups'],
            'markets'        => $data['markets'],
            'globalSettings' => $data['globalSettings'],
            'serverTimeMs'   => $data['serverTimeMs'],
        ];
    }

    private function handleSubscribeTicks(ConnectionInterface $conn, array $data): void
    {
        $symbols = $data['symbols'] ?? [];
        if (is_string($symbols)) $symbols = [$symbols];
        if (!is_array($symbols)) return;

        $rid = $this->connId($conn);
        if (!empty($data['replace']) || !isset($this->tickSubsByConn[$rid])) {
            $this->tickSubsByConn[$rid] = [];
        }

        $accHash = $this->accountByConn[$rid]['hash'] ?? null;
        $accType = $this->accountByConn[$rid]['type'] ?? null;
        $historyCount = isset($data['historyCount']) ? max(10, min(600, (int)$data['historyCount'])) : 350;

        foreach ($symbols as $symRaw) {
            $m = $this->resolveMarket((string)$symRaw);
            if (!$m) continue;
            $sym = (string)$m['symbol'];
            $this->tickSubsByConn[$rid][$sym] = true;
            $scopeKeys = $this->alterEngine->getMatchingScopeKeysForConnection($sym, $accHash, $accType);

            $conn->send(json_encode([
                'type'           => 'cfds_tick_history',
                'symbol'         => $sym,
                'digits'         => (int)$m['digits'],
                'tickIntervalMs' => (int)$m['tick_interval_ms'],
                'ticks'          => $this->candleStore->getTicks($sym, $historyCount, $scopeKeys),
            ]));
        }
    }

    private function handleUnsubscribeTicks(ConnectionInterface $conn, array $data): void
    {
        $rid = $this->connId($conn);
        $symbols = $data['symbols'] ?? null;
        if ($symbols === null) {
            $this->tickSubsByConn[$rid] = [];
            return;
        }
        if (is_string($symbols)) $symbols = [$symbols];
        if (!is_array($symbols)) return;
        foreach ($symbols as $symRaw) {
            $m = $this->resolveMarket((string)$symRaw);
            $key = $m ? (string)$m['symbol'] : (string)$symRaw;
            unset($this->tickSubsByConn[$rid][$key]);
        }
    }

    private function handleSubscribeCandles(ConnectionInterface $conn, array $data): void
    {
        $symRaw = trim((string)($data['symbol'] ?? ''));
        $interval = strtolower(trim((string)($data['interval'] ?? '1m')));
        $count = isset($data['count']) ? max(10, min(600, (int)$data['count'])) : 500;

        $m = $this->resolveMarket($symRaw);
        if (!$m) {
            $conn->send(json_encode(['type' => 'cfds_error', 'code' => 404, 'message' => 'Market not found for candle subscription.']));
            return;
        }

        $rid = $this->connId($conn);
        $sym = (string)$m['symbol'];
        $digits = (int)$m['digits'];
        $this->candleSubByConn[$rid] = ['symbol' => $sym, 'interval' => $interval];

        $accHash = $this->accountByConn[$rid]['hash'] ?? null;
        $accType = $this->accountByConn[$rid]['type'] ?? null;
        $scopeKeys = $this->alterEngine->getMatchingScopeKeysForConnection($sym, $accHash, $accType);

        $candles = $this->candleStore->getCandles($sym, $interval, $count, $digits, $scopeKeys);
        $conn->send(json_encode([
            'type'     => 'cfds_candle_history',
            'symbol'   => $sym,
            'interval' => $interval,
            'digits'   => $digits,
            'candles'  => $candles,
        ]));
    }

    private function handleSubscribePositions(ConnectionInterface $conn, array $data): void
    {
        $rid = $this->connId($conn);
        $this->positionsSubsByConn[$rid] = true;
        $accountFilter = isset($data['account']) ? trim((string)$data['account']) : null;
        $snapshot = CfdsTradeService::getUserPositions((int)$conn->userId, [
            'account' => $accountFilter,
            'status'  => 'all',
            'limit'   => 150,
        ]);

        if (!empty($snapshot['account'])) {
            $this->accountByConn[$rid] = [
                'hash' => (string)$snapshot['account'],
                'type' => (string)$snapshot['accountType'],
            ];
        }

        $conn->send(json_encode([
            'type'            => 'cfds_positions_snapshot',
            'account'         => $snapshot['account'],
            'accountType'     => $snapshot['accountType'],
            'balance'         => $snapshot['balance'],
            'openPositions'   => $snapshot['openPositions'],
            'pendingOrders'   => $snapshot['pendingOrders'],
            'closedPositions' => $snapshot['closedPositions'],
        ]));
    }

    private function handlePlaceOrder(ConnectionInterface $conn, array $data): void
    {
        $requestId = $data['requestId'] ?? null;
        $symRaw = trim((string)($data['symbol'] ?? ($data['market'] ?? '')));
        $m = $this->resolveMarket($symRaw);
        $rid = $this->connId($conn);
        $accHash = $this->accountByConn[$rid]['hash'] ?? null;
        $accType = $this->accountByConn[$rid]['type'] ?? null;
        if ($accHash && empty($data['account'])) {
            $data['account'] = $accHash;
        }

        $mid = null;
        $nowMs = (int)round(microtime(true) * 1000);
        if ($m) {
            $sym = (string)$m['symbol'];
            $latest = $this->candleStore->getLatestTick($sym);
            $liveMid = $latest ? (float)$latest['price'] : (float)$m['last_price'];
            $alters = $this->alterEngine->getActiveAltersForSymbol($sym);
            if (!empty($alters)) {
                $eval = $this->alterEngine->evaluateSymbolTick($sym, $liveMid, $m, $nowMs, false, true);
                $mid = $this->alterEngine->resolveEffectiveMidForTarget($sym, $liveMid, $accHash, $accType, $eval['byScopeKey'], null, false);
            } else {
                $mid = $liveMid;
            }
        }

        $res = CfdsTradeService::placeOrder((int)$conn->userId, $data, $mid, $nowMs);
        if (empty($res['ok'])) {
            $conn->send(json_encode([
                'type'        => 'cfds_order_response',
                'requestId'   => $requestId,
                'ok'          => false,
                'code'        => $res['code'] ?? 400,
                'errorCode'   => $res['errorCode'] ?? null,
                'accountType' => $res['accountType'] ?? null,
                'balance'     => $res['balance'] ?? null,
                'error'       => $res['message'] ?? 'Unable to place CFD order.',
            ]));
            return;
        }

        $item = !empty($res['isPending']) ? $res['order'] : $res['position'];
        if ($item && !empty($item['id'])) {
            $this->positionMonitor->syncFromClientResult((string)$item['id']);
        }

        $conn->send(json_encode([
            'type'        => 'cfds_order_response',
            'requestId'   => $requestId,
            'ok'          => true,
            'isPending'   => !empty($res['isPending']),
            'order'       => $res['order'] ?? null,
            'position'    => $res['position'] ?? null,
            'contract'    => $res['contract'] ?? null,
            'balance'     => $res['balance'],
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
        ]));

        $this->sendToUser((int)$conn->userId, [
            'type'        => 'cfds_balance_update',
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
            'balance'     => $res['balance'],
        ]);
    }

    private function handleClosePosition(ConnectionInterface $conn, array $data): void
    {
        $requestId = $data['requestId'] ?? null;
        $pid = trim((string)($data['positionId'] ?? ($data['id'] ?? '')));
        if ($pid === '') {
            $conn->send(json_encode(['type' => 'cfds_close_response', 'requestId' => $requestId, 'ok' => false, 'error' => 'Position ID required.']));
            return;
        }

        $db = Database::ensureConnection();
        $stmt = $db->prepare("SELECT * FROM cfds_positions WHERE position_id = ? AND user_id = ? LIMIT 1");
        $stmt->bind_param("si", $pid, $conn->userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row || $row['status'] !== 'open') {
            $conn->send(json_encode(['type' => 'cfds_close_response', 'requestId' => $requestId, 'ok' => false, 'error' => 'Open position not found.']));
            return;
        }

        $exitQuote = $this->resolveExitQuoteForRow($row);
        $nowMs = (int)round(microtime(true) * 1000);
        $res = CfdsTradeService::closePosition($pid, $exitQuote, 'Manual close', (int)$conn->userId, $nowMs);
        if (empty($res['ok'])) {
            $conn->send(json_encode(['type' => 'cfds_close_response', 'requestId' => $requestId, 'ok' => false, 'errorCode' => $res['errorCode'] ?? null, 'error' => $res['message'] ?? 'Close failed.']));
            return;
        }

        $this->positionMonitor->unregisterPosition((string)$row['symbol'], $pid);
        $conn->send(json_encode([
            'type'        => 'cfds_close_response',
            'requestId'   => $requestId,
            'ok'          => true,
            'position'    => $res['position'],
            'contract'    => $res['contract'],
            'balance'     => $res['balance'],
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
        ]));
        $this->sendToUser((int)$conn->userId, [
            'type'        => 'cfds_position_closed',
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
            'position'    => $res['position'],
            'contract'    => $res['position'],
            'balance'     => $res['balance'],
            'profit'      => $res['profit'],
            'closeReason' => 'Manual close',
        ]);
        $this->sendToUser((int)$conn->userId, [
            'type'        => 'cfds_balance_update',
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
            'balance'     => $res['balance'],
        ]);
    }

    private function handlePartialClose(ConnectionInterface $conn, array $data): void
    {
        $requestId = $data['requestId'] ?? null;
        $pid = trim((string)($data['positionId'] ?? ($data['id'] ?? '')));
        $closeVol = round((float)($data['volume'] ?? 0), 2);
        $db = Database::ensureConnection();
        $stmt = $db->prepare("SELECT * FROM cfds_positions WHERE position_id = ? AND user_id = ? LIMIT 1");
        $stmt->bind_param("si", $pid, $conn->userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row || $row['status'] !== 'open') {
            $conn->send(json_encode(['type' => 'cfds_close_response', 'requestId' => $requestId, 'ok' => false, 'error' => 'Open position not found.']));
            return;
        }

        $exitQuote = $this->resolveExitQuoteForRow($row);
        $res = CfdsTradeService::partialClosePosition((int)$conn->userId, $pid, $closeVol, $exitQuote);
        if (empty($res['ok'])) {
            $conn->send(json_encode(['type' => 'cfds_close_response', 'requestId' => $requestId, 'ok' => false, 'errorCode' => $res['errorCode'] ?? null, 'error' => $res['message'] ?? 'Partial close failed.']));
            return;
        }

        $this->positionMonitor->syncFromClientResult($pid);
        $conn->send(json_encode([
            'type'        => 'cfds_close_response',
            'requestId'   => $requestId,
            'ok'          => true,
            'pos'         => $res['pos'] ?? null,
            'closed'      => $res['closed'] ?? ($res['position'] ?? null),
            'contract'    => $res['contract'] ?? ($res['closed'] ?? null),
            'balance'     => $res['balance'],
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
        ]));
        $this->sendToUser((int)$conn->userId, [
            'type'        => 'cfds_balance_update',
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
            'balance'     => $res['balance'],
        ]);
    }

    private function handleCloseAll(ConnectionInterface $conn, array $data): void
    {
        $requestId = $data['requestId'] ?? null;
        $rid = $this->connId($conn);
        $accFilter = isset($data['account']) ? trim((string)$data['account']) : ($this->accountByConn[$rid]['hash'] ?? null);
        $res = CfdsTradeService::closeAllPositions((int)$conn->userId, $accFilter);
        if (empty($res['ok'])) {
            $conn->send(json_encode([
                'type'               => 'cfds_close_response',
                'requestId'          => $requestId,
                'ok'                 => false,
                'errorCode'          => $res['errorCode'] ?? null,
                'skippedClosedCount' => (int)($res['skippedClosedCount'] ?? 0),
                'error'              => $res['message'] ?? 'Close all failed.',
            ]));
            return;
        }
        $this->positionMonitor->reloadFromDb();
        $conn->send(json_encode([
            'type'               => 'cfds_close_response',
            'requestId'          => $requestId,
            'ok'                 => true,
            'closed'             => $res['closed'],
            'count'              => $res['count'],
            'skippedClosedCount' => (int)($res['skippedClosedCount'] ?? 0),
            'balance'            => $res['balance'],
            'account'            => $res['account'],
            'accountType'        => $res['accountType'],
        ]));
        $this->sendToUser((int)$conn->userId, [
            'type'        => 'cfds_balance_update',
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
            'balance'     => $res['balance'],
        ]);
    }

    private function handleModifyPosition(ConnectionInterface $conn, array $data): void
    {
        $requestId = $data['requestId'] ?? null;
        $pid = trim((string)($data['positionId'] ?? ($data['id'] ?? '')));
        $res = CfdsTradeService::modifyPosition((int)$conn->userId, $pid, $data, false);
        if (empty($res['ok'])) {
            $conn->send(json_encode(['type' => 'cfds_modify_response', 'requestId' => $requestId, 'ok' => false, 'errorCode' => $res['errorCode'] ?? null, 'error' => $res['message'] ?? 'Modify failed.']));
            return;
        }
        $this->positionMonitor->syncFromClientResult($pid);
        $conn->send(json_encode([
            'type'      => 'cfds_modify_response',
            'requestId' => $requestId,
            'ok'        => true,
            'position'  => $res['position'],
            'isPending' => $res['isPending'],
        ]));
    }

    private function handleCancelOrder(ConnectionInterface $conn, array $data): void
    {
        $requestId = $data['requestId'] ?? null;
        $pid = trim((string)($data['positionId'] ?? ($data['id'] ?? '')));
        $res = CfdsTradeService::cancelPendingOrder((int)$conn->userId, $pid, false);
        if (empty($res['ok'])) {
            $conn->send(json_encode(['type' => 'cfds_cancel_response', 'requestId' => $requestId, 'ok' => false, 'errorCode' => $res['errorCode'] ?? null, 'error' => $res['message'] ?? 'Cancel failed.']));
            return;
        }
        $sym = (string)($res['order']['symbol'] ?? '');
        if ($sym !== '') $this->positionMonitor->unregisterPosition($sym, $pid);
        $conn->send(json_encode([
            'type'        => 'cfds_cancel_response',
            'requestId'   => $requestId,
            'ok'          => true,
            'order'       => $res['order'],
            'balance'     => $res['balance'],
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
        ]));
        $this->sendToUser((int)$conn->userId, [
            'type'        => 'cfds_balance_update',
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
            'balance'     => $res['balance'],
        ]);
    }

    private function handleSwitchAccount(ConnectionInterface $conn, array $data): void
    {
        $db = Database::ensureConnection();
        $filter = isset($data['account']) ? trim((string)$data['account']) : (isset($data['type']) ? trim((string)$data['type']) : null);
        $acc = CfdsTradeService::resolveUserCfdsAccount($db, (int)$conn->userId, $filter);
        $rid = $this->connId($conn);
        if ($acc) {
            $this->accountByConn[$rid] = [
                'hash' => (string)$acc['id_hash'],
                'type' => (string)$acc['type'],
            ];
        }
        $this->handleSubscribePositions($conn, ['account' => $this->accountByConn[$rid]['hash'] ?? null]);
    }

    private function resolveExitQuoteForRow(array $row): float
    {
        $sym = (string)$row['symbol'];
        $m = $this->priceEngine->getMarket($sym);
        $latest = $this->candleStore->getLatestTick($sym);
        $liveMid = $latest ? (float)$latest['price'] : (float)($m['last_price'] ?? $row['entry_price']);
        $nowMs = (int)round(microtime(true) * 1000);
        if ($m && !empty($this->alterEngine->getActiveAltersForSymbol($sym))) {
            $eval = $this->alterEngine->evaluateSymbolTick($sym, $liveMid, $m, $nowMs, false, true);
            $liveMid = $this->alterEngine->resolveEffectiveMidForTarget(
                $sym,
                $liveMid,
                (string)$row['account'],
                (string)$row['account_type'],
                $eval['byScopeKey'],
                (string)$row['position_id'],
                false
            );
        }
        $quote = $m ? CfdsMarketService::buildQuote($m, $liveMid) : ['bid' => $liveMid, 'ask' => $liveMid];
        return strtolower((string)$row['side']) === 'buy' ? $quote['bid'] : $quote['ask'];
    }

    private function broadcastMarketSummaries(): void
    {
        $hasSubscribers = false;
        foreach ($this->clients as $conn) {
            if (!empty($conn->userId) && !empty($this->marketsSubsByConn[$this->connId($conn)])) {
                $hasSubscribers = true;
                break;
            }
        }
        if (!$hasSubscribers) return;

        $summaries = $this->candleStore->buildAllSummaries(
            $this->priceEngine->getAllMarkets(),
            $this->buildFinnhubFeedStates()
        );
        $json = json_encode([
            'type'            => 'cfds_market_summary_update',
            'intervalChanges' => $summaries,
            'ts'              => (int)round(microtime(true) * 1000),
        ]);

        foreach ($this->clients as $conn) {
            if (!empty($conn->userId) && !empty($this->marketsSubsByConn[$this->connId($conn)])) {
                $conn->send($json);
            }
        }
    }

    private function checkMarketScheduleTransitions(): void
    {
        $nowSec = time();
        $markets = $this->priceEngine->getAllMarkets();
        $updates = [];

        foreach ($markets as $sym => $m) {
            $eval = CfdsMarketScheduleService::evaluateMarketStatus(
                $m,
                $this->globalSettings,
                $nowSec,
                $this->priceEngine->getFinnhubFeedState($sym)
            );
            $sig = (!empty($eval['isClosed']) ? '1' : '0')
                . '|' . (string)($eval['reopensAtMs'] ?? '')
                . '|' . (string)($eval['reopensAtLabel'] ?? '');
            $prevSig = $this->lastScheduleSignatures[$sym] ?? null;
            if ($prevSig !== $sig) {
                $this->lastScheduleStates[$sym] = !empty($eval['isClosed']);
                $this->lastScheduleSignatures[$sym] = $sig;
                $updates[$sym] = [
                    'isClosed'               => $eval['isClosed'],
                    'isOpen'                 => $eval['isOpen'],
                    'reopensAtMs'            => $eval['reopensAtMs'],
                    'reopensAtLabel'         => $eval['reopensAtLabel'],
                    'remainingSecondsToOpen' => $eval['remainingSeconds'],
                    'availabilityText'       => $eval['availabilityText'],
                ];
            }
        }

        if (empty($updates)) return;

        $json = json_encode([
            'type'    => 'cfds_market_status_update',
            'updates' => $updates,
            'ts'      => $nowSec * 1000,
        ]);
        foreach ($this->clients as $conn) {
            if (!empty($conn->userId)) {
                $conn->send($json);
            }
        }
    }

    private function buildFinnhubFeedStates(): array
    {
        $states = [];
        foreach ($this->priceEngine->getAllMarkets() as $sym => $m) {
            $states[$sym] = $this->priceEngine->getFinnhubFeedState($sym);
        }
        return $states;
    }

    private function resolveMarket(string $symbolOrName): ?array
    {
        $all = $this->priceEngine->getAllMarkets();
        if (isset($all[$symbolOrName])) return $all[$symbolOrName];
        $target = strtolower(trim($symbolOrName));
        foreach ($all as $m) {
            if (strtolower((string)$m['symbol']) === $target || strtolower((string)$m['name']) === $target) {
                return $m;
            }
        }
        return null;
    }

    private function sendToUser(int $userId, array $payload): void
    {
        $authMap = ($this->getAuthClientsFn)();
        if (empty($authMap[$userId])) return;

        $type = (string)($payload['type'] ?? '');
        $accountScopedTypes = [
            'cfds_positions_update',
            'cfds_position_opened',
            'cfds_pending_placed',
            'cfds_position_activated',
            'cfds_position_modified',
            'cfds_position_closed',
            'cfds_order_cancelled',
        ];
        $targetAccount = in_array($type, $accountScopedTypes, true)
            ? (string)($payload['account'] ?? ($payload['position']['account'] ?? ''))
            : '';

        $json = json_encode($payload);
        foreach ($authMap[$userId] as $conn) {
            if ($targetAccount !== '') {
                $connAcc = (string)($this->accountByConn[$this->connId($conn)]['hash'] ?? '');
                if ($connAcc !== '' && $connAcc !== $targetAccount) {
                    continue;
                }
            }
            try {
                $conn->send($json);
            } catch (\Throwable $e) {
                error_log("CfdsWsHandler::sendToUser error: " . $e->getMessage());
            }
        }
    }
}

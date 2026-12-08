<?php

use Ratchet\ConnectionInterface;

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../services/OptionsMarketService.php';
require_once __DIR__ . '/../../services/OptionsMarketScheduleService.php';
require_once __DIR__ . '/../../services/OptionsTradeService.php';
require_once __DIR__ . '/../../services/TradeAccountService.php';
require_once __DIR__ . '/../../utility/Logger.php';
require_once __DIR__ . '/OptionsCandleStore.php';
require_once __DIR__ . '/SyntheticPriceEngine.php';
require_once __DIR__ . '/OptionsContractManager.php';
require_once __DIR__ . '/OptionsAutomationEngine.php';

class OptionsWsHandler
{
    private $candleStore;
    private $priceEngine;
    private $contractManager;
    private $automationEngine;
    private $clients;
    private $globalSettings = [];
    private $lastScheduleStates = []; // symbol => bool isClosed
    private $lastScheduleSignatures = [];

    // Server-side per-connection maps keyed by $conn->resourceId
    // (avoids Ratchet AbstractConnectionDecorator::__get() by-value array copy bug)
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
        $this->candleStore = new OptionsCandleStore();
        $this->priceEngine = new SyntheticPriceEngine($this->candleStore);
        $this->contractManager = new OptionsContractManager($this->candleStore);
        $this->automationEngine = new OptionsAutomationEngine(
            $this->candleStore,
            $this->contractManager,
            function (int $userId, array $payload) {
                $this->sendToUser($userId, $payload);
            }
        );

        $this->reloadConfig(true);
        $this->contractManager->bootstrapOpenContracts(function (array $settled) {
            $this->emitSettled($settled);
        });
        $this->automationEngine->bootstrap();
    }

    public function attachTimers($loop): void
    {
        // High-frequency tick + time-expiry loop (250ms resolution so 1s, 2s & expiry timers stay accurate)
        $loop->addPeriodicTimer(0.25, function () {
            $this->onFastTimer();
        });

        // Options automation execution loop (1s interval)
        $loop->addPeriodicTimer(1, function () {
            $this->automationEngine->onTimerTick((int)round(microtime(true) * 1000));
        });

        // Market summary & snapshot cache flush every 2 seconds
        $loop->addPeriodicTimer(2, function () {
            $this->broadcastMarketSummaries();
            $this->candleStore->writeLiveSnapshotCache(
                $this->priceEngine->getAllMarkets(),
                $this->buildFinnhubFeedStates(),
                $this->priceEngine->getFinnhubGlobalMeta()
            );
        });

        // Periodic batched DB persistence for dirty 1m candles & last_prices every 10 seconds
        $loop->addPeriodicTimer(10, function () {
            $this->candleStore->flushDirtyToDb($this->priceEngine->getAllMarkets());
        });

        // Market schedule transition check every 15 seconds
        $loop->addPeriodicTimer(15, function () {
            $this->checkMarketScheduleTransitions();
        });
    }

    public function reloadConfig(bool $initialBoot = false): void
    {
        $this->globalSettings = OptionsMarketService::getGlobalSettings();
        $markets = OptionsMarketService::getAllMarkets(false);
        if ($initialBoot) {
            $this->candleStore->bootstrapMarkets($markets);
        }
        $this->priceEngine->setMarkets($markets, $this->globalSettings);

        $nowSec = time();
        foreach ($markets as $m) {
            $sym = $m['symbol'];
            $status = OptionsMarketScheduleService::evaluateMarketStatus(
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

    private function buildFinnhubFeedStates(): array
    {
        $states = [];
        foreach ($this->priceEngine->getAllMarkets() as $sym => $m) {
            $states[$sym] = $this->priceEngine->getFinnhubFeedState($sym);
        }
        return $states;
    }

    public function getFinnhubProviderSymbols(): array
    {
        return $this->priceEngine->getFinnhubProviderSymbols();
    }

    public function handleFinnhubTick(string $finnhubSymbol, float $price, int $tsMs): void
    {
        $ticks = $this->priceEngine->ingestFinnhubTick($finnhubSymbol, $price, $tsMs);
        foreach ($ticks as $tickEvent) {
            $this->processEmittedTick($tickEvent);
        }

        // If any market mapped to this Finnhub symbol was marked closed, flip it open immediately
        $prov = strtoupper(trim($finnhubSymbol));
        foreach ($this->priceEngine->getAllMarkets() as $sym => $m) {
            if (strtoupper(trim((string)($m['provider_symbol'] ?? ''))) === $prov) {
                if (!empty($this->lastScheduleStates[$sym])) {
                    $this->checkMarketScheduleTransitions();
                    break;
                }
            }
        }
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
        unset($this->candleSubByConn[$rid]);
        unset($this->marketsSubsByConn[$rid]);
        unset($this->positionsSubsByConn[$rid]);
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
        $acc = OptionsTradeService::resolveUserOptionsAccount($db, (int)$conn->userId);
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
        return strpos($type, 'options_') === 0;
    }

    public function handleMessage(ConnectionInterface $conn, array $data): void
    {
        $type = (string)($data['type'] ?? '');
        if (!$conn->userId) {
            $conn->send(json_encode([
                'type'      => 'options_error',
                'requestId' => $data['requestId'] ?? null,
                'code'      => 401,
                'message'   => 'Not authenticated',
            ]));
            return;
        }

        switch ($type) {
            case 'options_subscribe_markets':
                $this->handleSubscribeMarkets($conn);
                break;

            case 'options_unsubscribe_markets':
                unset($this->marketsSubsByConn[$this->connId($conn)]);
                break;

            case 'options_subscribe_ticks':
                $this->handleSubscribeTicks($conn, $data);
                break;

            case 'options_unsubscribe_ticks':
                $this->handleUnsubscribeTicks($conn, $data);
                break;

            case 'options_subscribe_candles':
                $this->handleSubscribeCandles($conn, $data);
                break;

            case 'options_unsubscribe_candles':
                unset($this->candleSubByConn[$this->connId($conn)]);
                break;

            case 'options_subscribe_positions':
                $this->handleSubscribePositions($conn, $data);
                break;

            case 'options_buy':
                $this->handleBuy($conn, $data);
                break;

            case 'options_sell':
                $this->handleSell($conn, $data);
                break;

            case 'options_switch_account':
                $this->handleSwitchAccount($conn, $data);
                break;

            default:
                $conn->send(json_encode([
                    'type'    => 'options_error',
                    'code'    => 400,
                    'message' => "Unknown options message type: {$type}",
                ]));
                break;
        }
    }

    public function handleQueuedNotification(array $notification): void
    {
        $type = (string)($notification['type'] ?? '');
        if ($type === 'options_config_reload') {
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

        $userId = (int)($notification['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }

        if ($type === 'options_contract_settled') {
            $payload = $notification['payload'] ?? [];
            $contract = $payload['contract'] ?? null;
            if ($contract && !empty($contract['contractId'])) {
                $this->contractManager->unregisterContract((string)$contract['contractId']);
            }
            $this->sendToUser($userId, array_merge(['type' => 'options_contract_settled'], $payload));
            return;
        }

        if ($type === 'options_automation_reload') {
            $this->automationEngine->reloadForUser($userId);
            return;
        }

        if ($type === 'options_balance_update' || $type === 'options_statement_entry') {
            $this->sendToUser($userId, $notification);
        }
    }

    public function cleanOldCandles(int $days = 14): void
    {
        $deleted = $this->candleStore->cleanOldCandles($days);
        if ($deleted > 0) {
            Logger::info("[OPTIONS] Cleaned {$deleted} old 1m candles (>{$days}d)");
        }
    }

    private function onFastTimer(): void
    {
        $nowMs = (int)round(microtime(true) * 1000);
        $ticks = $this->priceEngine->stepDueTicks($nowMs);
        foreach ($ticks as $tickEvent) {
            $this->processEmittedTick($tickEvent);
        }

        $earlySellEnabled = ((int)($this->globalSettings['early_sell_enabled'] ?? 0) === 1);
        $this->contractManager->checkExpiredTimeContracts(
            $nowMs,
            $earlySellEnabled,
            function (int $userId, array $payload) {
                $this->sendToUser($userId, $payload);
            },
            function (array $settled) {
                $this->emitSettled($settled);
            }
        );
    }

    private function processEmittedTick(array $tickEvent): void
    {
        $sym = (string)$tickEvent['symbol'];
        $price = (float)$tickEvent['price'];
        $tsMs = (int)$tickEvent['time'];
        $digits = (int)$tickEvent['digits'];
        $tickResult = $tickEvent['tickResult'];

        // 1. Evaluate open contracts on this symbol (0 DB queries unless settled)
        $earlySellEnabled = ((int)($this->globalSettings['early_sell_enabled'] ?? 0) === 1);
        $this->contractManager->onTick(
            $sym,
            $price,
            $tsMs,
            $digits,
            $earlySellEnabled,
            function (int $userId, array $payload) {
                $this->sendToUser($userId, $payload);
            },
            function (array $settled) {
                $this->emitSettled($settled);
            }
        );

        // 2. Broadcast tick + candle updates ONLY to subscribed connections
        $tickJson = null;
        $candleCache = [];

        foreach ($this->clients as $conn) {
            if (empty($conn->userId)) {
                continue;
            }
            $rid = $this->connId($conn);
            if (!empty($this->tickSubsByConn[$rid][$sym])) {
                if ($tickJson === null) {
                    $tickJson = json_encode([
                        'type'   => 'options_tick',
                        'symbol' => $sym,
                        'price'  => $price,
                        'time'   => $tsMs,
                    ]);
                }
                $conn->send($tickJson);
            }

            $candleSub = $this->candleSubByConn[$rid] ?? null;
            if (!empty($candleSub) && ($candleSub['symbol'] ?? '') === $sym) {
                $iv = (string)$candleSub['interval'];
                if ($iv !== '' && $iv !== '1t') {
                    if (!isset($candleCache[$iv])) {
                        $forming = $this->candleStore->buildCandleForBucket($sym, $iv, $tsMs, $digits);
                        $candleCache[$iv] = $forming ? json_encode([
                            'type'     => 'options_candle_update',
                            'symbol'   => $sym,
                            'interval' => $iv,
                            'candle'   => $forming,
                            'isClosed' => false,
                        ]) : '';
                    }
                    if ($candleCache[$iv] !== '') {
                        $conn->send($candleCache[$iv]);
                    }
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
        $data = OptionsMarketService::getMarketsGrouped(
            false,
            $summaries,
            null,
            $this->priceEngine->getFinnhubGlobalMeta()
        );
        return [
            'type'           => 'options_markets_snapshot',
            'groups'         => $data['groups'],
            'markets'        => $data['markets'],
            'globalSettings' => $data['globalSettings'],
            'serverTimeMs'   => $data['serverTimeMs'],
        ];
    }

    private function handleSubscribeTicks(ConnectionInterface $conn, array $data): void
    {
        $symbols = $data['symbols'] ?? [];
        if (is_string($symbols)) {
            $symbols = [$symbols];
        }
        if (!is_array($symbols)) {
            return;
        }
        $rid = $this->connId($conn);
        $replace = !empty($data['replace']);
        if ($replace || !isset($this->tickSubsByConn[$rid])) {
            $this->tickSubsByConn[$rid] = [];
        }

        $historyCount = isset($data['historyCount']) ? max(10, min(600, (int)$data['historyCount'])) : 350;
        foreach ($symbols as $symRaw) {
            $m = $this->resolveMarket((string)$symRaw);
            if (!$m) continue;
            $sym = (string)$m['symbol'];
            $this->tickSubsByConn[$rid][$sym] = true;

            $conn->send(json_encode([
                'type'           => 'options_tick_history',
                'symbol'         => $sym,
                'digits'         => (int)$m['digits'],
                'tickIntervalMs' => (int)$m['tick_interval_ms'],
                'ticks'          => $this->candleStore->getTicks($sym, $historyCount),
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
            $conn->send(json_encode([
                'type'    => 'options_error',
                'code'    => 404,
                'message' => 'Market not found for candle subscription.',
            ]));
            return;
        }

        $sym = (string)$m['symbol'];
        $digits = (int)$m['digits'];
        $this->candleSubByConn[$this->connId($conn)] = ['symbol' => $sym, 'interval' => $interval];

        $candles = $this->candleStore->getCandles($sym, $interval, $count, $digits);
        $conn->send(json_encode([
            'type'     => 'options_candle_history',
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
        $snapshot = OptionsTradeService::getUserPositions((int)$conn->userId, [
            'account' => $accountFilter,
            'status'  => 'open',
            'limit'   => 100,
        ]);

        if (!empty($snapshot['account'])) {
            $this->accountByConn[$rid] = [
                'hash' => (string)$snapshot['account'],
                'type' => (string)$snapshot['accountType'],
            ];
        }

        $conn->send(json_encode([
            'type'        => 'options_positions_snapshot',
            'account'     => $snapshot['account'],
            'accountType' => $snapshot['accountType'],
            'balance'     => $snapshot['balance'],
            'openPositions' => $snapshot['positions'],
        ]));
    }

    private function handleBuy(ConnectionInterface $conn, array $data): void
    {
        $requestId = $data['requestId'] ?? null;
        $symRaw = trim((string)($data['symbol'] ?? ($data['market'] ?? '')));
        $m = $this->resolveMarket($symRaw);
        $latest = $m ? $this->candleStore->getLatestTick((string)$m['symbol']) : null;
        $price = $latest ? (float)$latest['price'] : ($m ? (float)$m['last_price'] : null);
        $nowMs = (int)round(microtime(true) * 1000);

        $rid = $this->connId($conn);
        $accHash = $this->accountByConn[$rid]['hash'] ?? null;
        if ($accHash && empty($data['account'])) {
            $data['account'] = $accHash;
        }

        $res = OptionsTradeService::buyContract((int)$conn->userId, $data, $price, $nowMs);
        if (empty($res['ok'])) {
            $conn->send(json_encode([
                'type'        => 'options_buy_response',
                'requestId'   => $requestId,
                'ok'          => false,
                'code'        => $res['code'] ?? 400,
                'errorCode'   => $res['errorCode'] ?? null,
                'accountType' => $res['accountType'] ?? null,
                'balance'     => $res['balance'] ?? null,
                'error'       => $res['message'] ?? 'Unable to buy contract.',
            ]));
            return;
        }

        $this->contractManager->registerOpenContractFromClient($res['contract']);

        $conn->send(json_encode([
            'type'           => 'options_buy_response',
            'requestId'      => $requestId,
            'ok'             => true,
            'contract'       => $res['contract'],
            'balance'        => $res['balance'],
            'statementEntry' => $res['statementEntry'],
            'account'        => $res['account'],
            'accountType'    => $res['accountType'],
        ]));

        // Sync balance & statement across any other open tabs/windows of the same user
        $this->sendToUser((int)$conn->userId, [
            'type'        => 'options_balance_update',
            'account'     => $res['account'],
            'accountType' => $res['accountType'],
            'balance'     => $res['balance'],
        ]);
        $this->sendToUser((int)$conn->userId, [
            'type'    => 'options_statement_entry',
            'account' => $res['account'],
            'entry'   => $res['statementEntry'],
        ]);
    }

    private function handleSell(ConnectionInterface $conn, array $data): void
    {
        $requestId = $data['requestId'] ?? null;
        $contractId = trim((string)($data['contractId'] ?? ($data['id'] ?? '')));
        if ($contractId === '') {
            $conn->send(json_encode([
                'type'      => 'options_sell_response',
                'requestId' => $requestId,
                'ok'        => false,
                'error'     => 'Contract ID required.',
            ]));
            return;
        }

        $nowMs = (int)round(microtime(true) * 1000);
        $res = OptionsTradeService::earlySellContract((int)$conn->userId, $contractId, null, $nowMs);
        if (empty($res['ok'])) {
            $conn->send(json_encode([
                'type'       => 'options_sell_response',
                'requestId'  => $requestId,
                'ok'         => false,
                'code'       => $res['code'] ?? 403,
                'contractId' => $contractId,
                'error'      => $res['message'] ?? 'Early closing is disabled.',
            ]));
            return;
        }

        $this->contractManager->unregisterContract($contractId);
        $conn->send(json_encode([
            'type'       => 'options_sell_response',
            'requestId'  => $requestId,
            'ok'         => true,
            'contractId' => $contractId,
            'balance'    => $res['balance'],
        ]));
        $this->emitSettled($res);
    }

    private function handleSwitchAccount(ConnectionInterface $conn, array $data): void
    {
        $db = Database::ensureConnection();
        $filter = isset($data['account']) ? trim((string)$data['account']) : (isset($data['type']) ? trim((string)$data['type']) : null);
        $acc = OptionsTradeService::resolveUserOptionsAccount($db, (int)$conn->userId, $filter);
        $rid = $this->connId($conn);
        if ($acc) {
            $this->accountByConn[$rid] = [
                'hash' => (string)$acc['id_hash'],
                'type' => (string)$acc['type'],
            ];
        }
        $this->handleSubscribePositions($conn, ['account' => $this->accountByConn[$rid]['hash'] ?? null]);
    }

    private function emitSettled(array $settled): void
    {
        $userId = (int)$settled['userId'];
        $this->sendToUser($userId, [
            'type'           => 'options_contract_settled',
            'account'        => $settled['account'] ?? ($settled['contract']['account'] ?? null),
            'contract'       => $settled['contract'],
            'balance'        => $settled['balance'],
            'statementEntry' => $settled['statementEntry'],
        ]);
        $this->sendToUser($userId, [
            'type'        => 'options_balance_update',
            'account'     => $settled['account'],
            'accountType' => $settled['accountType'],
            'balance'     => $settled['balance'],
        ]);
        $this->sendToUser($userId, [
            'type'    => 'options_statement_entry',
            'account' => $settled['account'],
            'entry'   => $settled['statementEntry'],
        ]);

        if (!empty($settled['automationSessionId']) && $this->automationEngine) {
            $this->automationEngine->onAutoContractSettled($settled);
        }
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
        if (!$hasSubscribers) {
            return;
        }

        $summaries = $this->candleStore->buildAllSummaries(
            $this->priceEngine->getAllMarkets(),
            $this->buildFinnhubFeedStates()
        );
        $json = json_encode([
            'type'            => 'options_market_summary_update',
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
            $eval = OptionsMarketScheduleService::evaluateMarketStatus(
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

        if (empty($updates)) {
            return;
        }

        $json = json_encode([
            'type'    => 'options_market_status_update',
            'updates' => $updates,
            'ts'      => $nowSec * 1000,
        ]);

        foreach ($this->clients as $conn) {
            if (!empty($conn->userId)) {
                $conn->send($json);
            }
        }
    }

    private function resolveMarket(string $symbolOrName): ?array
    {
        $all = $this->priceEngine->getAllMarkets();
        if (isset($all[$symbolOrName])) {
            return $all[$symbolOrName];
        }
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
        if (empty($authMap[$userId])) {
            return;
        }
        $type = (string)($payload['type'] ?? '');
        $accountScopedTypes = [
            'options_contract_opened',
            'options_contract_update',
            'options_contract_settled',
            'options_statement_entry',
        ];
        $targetAccount = in_array($type, $accountScopedTypes, true)
            ? (string)($payload['account'] ?? ($payload['contract']['account'] ?? ''))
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
                error_log("OptionsWsHandler::sendToUser error: " . $e->getMessage());
            }
        }
    }
}

<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/OptionsMarketScheduleService.php';
require_once __DIR__ . '/WebSocketNotificationQueue.php';

class OptionsMarketService
{
    private const LIVE_SNAPSHOT_FILE = __DIR__ . '/../cache/options_live_snapshot.json';

    public static function getGlobalSettings(): array
    {
        $conn = Database::ensureConnection();
        $res = $conn->query("SELECT * FROM options_settings WHERE id = 1 LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row) {
            return [
                'id'                             => 1,
                'options_enabled'                => 1,
                'default_payout_rate'            => 0.95,
                'default_allow_equals_payout_rate' => 0.90,
                'default_min_stake'              => 0.35,
                'default_max_stake'              => 5000.00,
                'default_max_payout'             => 10000.00,
                'max_open_contracts_per_user'    => 25,
                'early_sell_enabled'             => 0,
                'respect_market_hours'           => 1,
                'global_volatility_multiplier'   => 1.0,
                'tick_speed_multiplier'          => 1.0,
            ];
        }

        return [
            'id'                               => (int)$row['id'],
            'options_enabled'                  => (int)$row['options_enabled'],
            'default_payout_rate'              => round((float)$row['default_payout_rate'], 4),
            'default_allow_equals_payout_rate' => round((float)$row['default_allow_equals_payout_rate'], 4),
            'default_min_stake'                => round((float)$row['default_min_stake'], 2),
            'default_max_stake'                => round((float)$row['default_max_stake'], 2),
            'default_max_payout'               => round((float)$row['default_max_payout'], 2),
            'max_open_contracts_per_user'      => (int)$row['max_open_contracts_per_user'],
            'early_sell_enabled'               => (int)$row['early_sell_enabled'],
            'respect_market_hours'             => (int)$row['respect_market_hours'],
            'global_volatility_multiplier'     => round((float)$row['global_volatility_multiplier'], 4),
            'tick_speed_multiplier'            => round((float)$row['tick_speed_multiplier'], 4),
            'updated_at'                       => $row['updated_at'] ?? null,
        ];
    }

    public static function updateGlobalSettings(array $input): array
    {
        $conn = Database::ensureConnection();
        $current = self::getGlobalSettings();

        $optionsEnabled = isset($input['options_enabled']) ? ((int)$input['options_enabled'] ? 1 : 0) : $current['options_enabled'];
        $defaultPayout = isset($input['default_payout_rate']) ? max(0.01, min(5.0, (float)$input['default_payout_rate'])) : $current['default_payout_rate'];
        $defaultAllowEqualsPayout = isset($input['default_allow_equals_payout_rate']) ? max(0.01, min(5.0, (float)$input['default_allow_equals_payout_rate'])) : $current['default_allow_equals_payout_rate'];
        $defaultMinStake = isset($input['default_min_stake']) ? max(0.10, (float)$input['default_min_stake']) : $current['default_min_stake'];
        $defaultMaxStake = isset($input['default_max_stake']) ? max($defaultMinStake, (float)$input['default_max_stake']) : $current['default_max_stake'];
        $defaultMaxPayout = isset($input['default_max_payout']) ? max($defaultMaxStake, (float)$input['default_max_payout']) : $current['default_max_payout'];
        $maxOpen = isset($input['max_open_contracts_per_user']) ? max(1, min(500, (int)$input['max_open_contracts_per_user'])) : $current['max_open_contracts_per_user'];
        $earlySell = isset($input['early_sell_enabled']) ? ((int)$input['early_sell_enabled'] ? 1 : 0) : $current['early_sell_enabled'];
        $respectHours = isset($input['respect_market_hours']) ? ((int)$input['respect_market_hours'] ? 1 : 0) : $current['respect_market_hours'];
        $volMult = isset($input['global_volatility_multiplier']) ? max(0.05, min(10.0, (float)$input['global_volatility_multiplier'])) : $current['global_volatility_multiplier'];
        $tickSpeedMult = isset($input['tick_speed_multiplier']) ? max(0.25, min(5.0, (float)$input['tick_speed_multiplier'])) : $current['tick_speed_multiplier'];

        $stmt = $conn->prepare(
            "UPDATE options_settings SET
                options_enabled = ?,
                default_payout_rate = ?,
                default_allow_equals_payout_rate = ?,
                default_min_stake = ?,
                default_max_stake = ?,
                default_max_payout = ?,
                max_open_contracts_per_user = ?,
                early_sell_enabled = ?,
                respect_market_hours = ?,
                global_volatility_multiplier = ?,
                tick_speed_multiplier = ?
             WHERE id = 1"
        );
        if (!$stmt) {
            throw new \RuntimeException('Failed to prepare options_settings update.');
        }

        $stmt->bind_param(
            "idddddiiidd",
            $optionsEnabled,
            $defaultPayout,
            $defaultAllowEqualsPayout,
            $defaultMinStake,
            $defaultMaxStake,
            $defaultMaxPayout,
            $maxOpen,
            $earlySell,
            $respectHours,
            $volMult,
            $tickSpeedMult
        );
        $stmt->execute();
        $stmt->close();

        // Keep platform.options_enabled flag synchronized for router/featureFlags
        $flagStr = $optionsEnabled === 1 ? '1' : '0';
        $pStmt = $conn->prepare("INSERT INTO platform (`key`, `value`) VALUES ('options_enabled', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
        if ($pStmt) {
            $pStmt->bind_param("s", $flagStr);
            $pStmt->execute();
            $pStmt->close();
        }

        if (!empty($input['apply_defaults_to_all_markets'])) {
            $syncStmt = $conn->prepare(
                "UPDATE options_markets SET
                    payout_rate = ?,
                    allow_equals_payout_rate = ?,
                    min_stake = ?,
                    max_stake = ?,
                    max_payout = ?"
            );
            if ($syncStmt) {
                $syncStmt->bind_param("ddddd", $defaultPayout, $defaultAllowEqualsPayout, $defaultMinStake, $defaultMaxStake, $defaultMaxPayout);
                $syncStmt->execute();
                $syncStmt->close();
            }
        }

        WebSocketNotificationQueue::queueOptionsConfigReload();
        return self::getGlobalSettings();
    }

    public static function syncOptionsEnabledFlagFromPlatform(int $enabled): void
    {
        $conn = Database::ensureConnection();
        try {
            $stmt = $conn->prepare("UPDATE options_settings SET options_enabled = ? WHERE id = 1");
            if ($stmt) {
                $val = $enabled ? 1 : 0;
                $stmt->bind_param("i", $val);
                $stmt->execute();
                $stmt->close();
            }
            WebSocketNotificationQueue::queueOptionsConfigReload();
        } catch (\Throwable $e) {
            // options_settings table may not exist yet
        }
    }

    public static function getAllMarkets(bool $includeInactive = false): array
    {
        $conn = Database::ensureConnection();
        $sql = $includeInactive
            ? "SELECT * FROM options_markets ORDER BY sort_order ASC, id ASC"
            : "SELECT * FROM options_markets WHERE is_active = 1 ORDER BY sort_order ASC, id ASC";
        $res = $conn->query($sql);
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = self::normalizeMarketRow($row);
            }
        }
        return $rows;
    }

    public static function getMarketBySymbol(string $symbolOrName): ?array
    {
        $conn = Database::ensureConnection();
        $target = trim($symbolOrName);
        if ($target === '') {
            return null;
        }

        $stmt = $conn->prepare(
            "SELECT * FROM options_markets WHERE LOWER(symbol) = LOWER(?) OR LOWER(name) = LOWER(?) LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("ss", $target, $target);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? self::normalizeMarketRow($row) : null;
    }

    public static function getMarketById(int $id): ?array
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("SELECT * FROM options_markets WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row ? self::normalizeMarketRow($row) : null;
    }

    public static function getLiveSnapshotCache(): array
    {
        if (!file_exists(self::LIVE_SNAPSHOT_FILE)) {
            return [];
        }
        $raw = @file_get_contents(self::LIVE_SNAPSHOT_FILE);
        if (!$raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['markets'])) {
            return [];
        }
        return $decoded['markets'];
    }

    public static function getLiveSnapshotMeta(): array
    {
        if (!file_exists(self::LIVE_SNAPSHOT_FILE)) {
            return [];
        }
        $raw = @file_get_contents(self::LIVE_SNAPSHOT_FILE);
        if (!$raw) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $ts = (int)($decoded['timestamp'] ?? 0);
        if ($ts <= 0 || (time() - $ts) > 60) {
            return [];
        }
        return is_array($decoded['finnhubMeta'] ?? null) ? $decoded['finnhubMeta'] : [];
    }

    public static function getMarketsGrouped(
        bool $includeInactive = false,
        ?array $liveSummaries = null,
        ?int $nowSec = null,
        ?array $finnhubMeta = null
    ): array {
        $globalSettings = self::getGlobalSettings();
        $markets = self::getAllMarkets($includeInactive);
        $summaries = $liveSummaries !== null ? $liveSummaries : self::getLiveSnapshotCache();
        $meta = $finnhubMeta !== null ? $finnhubMeta : self::getLiveSnapshotMeta();
        $now = $nowSec ?? time();

        $tradeCounts = [];
        $conn = Database::ensureConnection();
        $cntRes = $conn->query("SELECT symbol, COUNT(*) AS cnt FROM options_contracts GROUP BY symbol");
        if ($cntRes) {
            while ($cntRow = $cntRes->fetch_assoc()) {
                $tradeCounts[(string)$cntRow['symbol']] = (int)$cntRow['cnt'];
            }
        }

        $groupsMap = [];
        $flat = [];

        foreach ($markets as $m) {
            $sym = $m['symbol'];
            $summary = $summaries[$sym] ?? [];
            $feedState = [
                'lastFinnhubTickMs'       => (int)($summary['lastFinnhubTickMs'] ?? 0),
                'finnhubGlobalLastTickMs' => (int)($meta['finnhubGlobalLastTickMs'] ?? 0),
                'finnhubAliveSinceMs'     => (int)($meta['finnhubAliveSinceMs'] ?? 0),
            ];
            $schedule = OptionsMarketScheduleService::evaluateMarketStatus($m, $globalSettings, $now, $feedState);

            $livePrice = isset($summary['price']) ? (float)$summary['price'] : (float)$m['last_price'];
            $digits = (int)$m['digits'];
            $formattedPrice = round($livePrice, $digits);

            $enriched = array_merge($m, [
                'id'                     => $sym,
                'dbId'                   => (int)$m['id'],
                'price'                  => $formattedPrice,
                'currentPrice'           => $formattedPrice,
                'open'                   => isset($summary['open']) ? round((float)$summary['open'], $digits) : $formattedPrice,
                'high'                   => isset($summary['high']) ? round((float)$summary['high'], $digits) : $formattedPrice,
                'low'                    => isset($summary['low']) ? round((float)$summary['low'], $digits) : $formattedPrice,
                'change'                 => isset($summary['change5m']) ? round((float)$summary['change5m'], 2) : 0.0,
                'change1m'               => isset($summary['change1m']) ? round((float)$summary['change1m'], 2) : 0.0,
                'change5m'               => isset($summary['change5m']) ? round((float)$summary['change5m'], 2) : 0.0,
                'change15m'              => isset($summary['change15m']) ? round((float)$summary['change15m'], 2) : 0.0,
                'change1h'               => isset($summary['change1h']) ? round((float)$summary['change1h'], 2) : 0.0,
                'sparkline'              => isset($summary['sparkline']) && is_array($summary['sparkline']) ? $summary['sparkline'] : [],
                'hasLiveFeed'            => !empty($summary['hasLiveFeed']),
                'tradeCount'             => $tradeCounts[$sym] ?? 0,
                'isClosed'               => $schedule['isClosed'],
                'isOpen'                 => $schedule['isOpen'],
                'reopensAtMs'            => $schedule['reopensAtMs'],
                'reopensAtLabel'         => $schedule['reopensAtLabel'],
                'remainingSecondsToOpen' => $schedule['remainingSeconds'],
                'availabilityText'       => $schedule['availabilityText'],
                'closeReason'            => $schedule['reason'],
            ]);

            $flat[] = $enriched;

            $gKey = $m['category'] . '||' . $m['group_name'];
            if (!isset($groupsMap[$gKey])) {
                $groupsMap[$gKey] = [
                    'groupName' => $m['group_name'],
                    'category'  => $m['category'],
                    'equals'    => (bool)$m['allow_equals'],
                    'durations' => $m['durations'],
                    'items'     => [],
                ];
            }
            $groupsMap[$gKey]['items'][] = $enriched;
        }

        return [
            'groups'         => array_values($groupsMap),
            'markets'        => $flat,
            'globalSettings' => $globalSettings,
            'serverTimeMs'   => (int)round(microtime(true) * 1000),
        ];
    }

    public static function createMarket(array $input): array
    {
        $conn = Database::ensureConnection();
        $settings = self::getGlobalSettings();

        $symbol = trim((string)($input['symbol'] ?? ''));
        $name = trim((string)($input['name'] ?? ''));
        $groupName = trim((string)($input['group_name'] ?? 'Volatility Indices'));
        $category = trim((string)($input['category'] ?? 'Derived'));

        if ($symbol === '' || $name === '') {
            throw new \InvalidArgumentException('Market symbol and name are required.');
        }

        $feedSource = in_array(($input['feed_source'] ?? 'synthetic'), ['synthetic', 'finnhub', 'derived_basket'], true)
            ? (string)$input['feed_source']
            : 'synthetic';
        $providerSymbol = !empty($input['provider_symbol']) ? trim((string)$input['provider_symbol']) : null;
        $basePrice = max(0.0001, (float)($input['base_price'] ?? 1000.0));
        $lastPrice = isset($input['last_price']) ? max(0.0001, (float)$input['last_price']) : $basePrice;
        $digits = max(0, min(6, (int)($input['digits'] ?? 2)));
        $volatility = max(0.00001, (float)($input['volatility'] ?? 0.25));
        $annualizedVol = max(0.001, (float)($input['annualized_vol'] ?? 0.25));
        $tickIntervalMs = max(250, min(60000, (int)($input['tick_interval_ms'] ?? 2000)));
        $payoutRate = isset($input['payout_rate']) ? max(0.01, min(5.0, (float)$input['payout_rate'])) : $settings['default_payout_rate'];
        $allowEquals = isset($input['allow_equals']) ? ((int)$input['allow_equals'] ? 1 : 0) : 1;
        $allowEqualsPayout = isset($input['allow_equals_payout_rate']) ? max(0.01, min(5.0, (float)$input['allow_equals_payout_rate'])) : $settings['default_allow_equals_payout_rate'];
        $minStake = isset($input['min_stake']) ? max(0.10, (float)$input['min_stake']) : $settings['default_min_stake'];
        $maxStake = isset($input['max_stake']) ? max($minStake, (float)$input['max_stake']) : $settings['default_max_stake'];
        $maxPayout = isset($input['max_payout']) ? max($maxStake, (float)$input['max_payout']) : $settings['default_max_payout'];

        $durationsJson = self::encodeDurations($input['durations'] ?? ($input['durations_json'] ?? null));
        $is247 = isset($input['is_24_7']) ? ((int)$input['is_24_7'] ? 1 : 0) : ($feedSource === 'finnhub' ? 0 : 1);
        $profile = !empty($input['market_hours_profile']) ? trim((string)$input['market_hours_profile']) : ($is247 ? '24_7' : 'forex');
        $customHours = !empty($input['custom_hours_json'])
            ? (is_string($input['custom_hours_json']) ? $input['custom_hours_json'] : json_encode($input['custom_hours_json']))
            : null;
        $scheduleOverride = in_array(($input['schedule_override'] ?? 'auto'), ['auto', 'force_open', 'force_closed'], true)
            ? (string)$input['schedule_override']
            : 'auto';
        $isActive = isset($input['is_active']) ? ((int)$input['is_active'] ? 1 : 0) : 1;
        $sortOrder = isset($input['sort_order']) ? (int)$input['sort_order'] : 100;

        $stmt = $conn->prepare(
            "INSERT INTO options_markets
                (symbol, name, group_name, category, feed_source, provider_symbol, base_price, last_price, digits, volatility, annualized_vol, tick_interval_ms, payout_rate, allow_equals, allow_equals_payout_rate, min_stake, max_stake, max_payout, durations_json, is_24_7, market_hours_profile, custom_hours_json, schedule_override, is_active, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        if (!$stmt) {
            throw new \RuntimeException('Failed to prepare market insert.');
        }

        $stmt->bind_param(
            "ssssssddiddididdddssisssi",
            $symbol,
            $name,
            $groupName,
            $category,
            $feedSource,
            $providerSymbol,
            $basePrice,
            $lastPrice,
            $digits,
            $volatility,
            $annualizedVol,
            $tickIntervalMs,
            $payoutRate,
            $allowEquals,
            $allowEqualsPayout,
            $minStake,
            $maxStake,
            $maxPayout,
            $durationsJson,
            $is247,
            $profile,
            $customHours,
            $scheduleOverride,
            $isActive,
            $sortOrder
        );

        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new \RuntimeException('Failed to create market: ' . $err);
        }
        $newId = (int)$conn->insert_id;
        $stmt->close();

        WebSocketNotificationQueue::queueOptionsConfigReload();
        return self::getMarketById($newId);
    }

    public static function updateMarket(int $id, array $input): array
    {
        $conn = Database::ensureConnection();
        $existing = self::getMarketById($id);
        if (!$existing) {
            throw new \RuntimeException('Options market not found.', 404);
        }

        $name = isset($input['name']) && trim((string)$input['name']) !== '' ? trim((string)$input['name']) : $existing['name'];
        $groupName = isset($input['group_name']) && trim((string)$input['group_name']) !== '' ? trim((string)$input['group_name']) : $existing['group_name'];
        $category = isset($input['category']) && trim((string)$input['category']) !== '' ? trim((string)$input['category']) : $existing['category'];
        $feedSource = isset($input['feed_source']) && in_array($input['feed_source'], ['synthetic', 'finnhub', 'derived_basket'], true)
            ? (string)$input['feed_source']
            : $existing['feed_source'];
        $providerSymbol = array_key_exists('provider_symbol', $input)
            ? (!empty($input['provider_symbol']) ? trim((string)$input['provider_symbol']) : null)
            : $existing['provider_symbol'];
        $basePrice = isset($input['base_price']) ? max(0.0001, (float)$input['base_price']) : (float)$existing['base_price'];
        $digits = isset($input['digits']) ? max(0, min(6, (int)$input['digits'])) : (int)$existing['digits'];
        $volatility = isset($input['volatility']) ? max(0.00001, (float)$input['volatility']) : (float)$existing['volatility'];
        $annualizedVol = isset($input['annualized_vol']) ? max(0.001, (float)$input['annualized_vol']) : (float)$existing['annualized_vol'];
        $tickIntervalMs = isset($input['tick_interval_ms']) ? max(250, min(60000, (int)$input['tick_interval_ms'])) : (int)$existing['tick_interval_ms'];
        $payoutRate = isset($input['payout_rate']) ? max(0.01, min(5.0, (float)$input['payout_rate'])) : (float)$existing['payout_rate'];
        $allowEquals = isset($input['allow_equals']) ? ((int)$input['allow_equals'] ? 1 : 0) : ((int)$existing['allow_equals']);
        $allowEqualsPayout = isset($input['allow_equals_payout_rate']) ? max(0.01, min(5.0, (float)$input['allow_equals_payout_rate'])) : (float)$existing['allow_equals_payout_rate'];
        $minStake = isset($input['min_stake']) ? max(0.10, (float)$input['min_stake']) : (float)$existing['min_stake'];
        $maxStake = isset($input['max_stake']) ? max($minStake, (float)$input['max_stake']) : (float)$existing['max_stake'];
        $maxPayout = isset($input['max_payout']) ? max($maxStake, (float)$input['max_payout']) : (float)$existing['max_payout'];

        $durationsJson = (isset($input['durations']) || isset($input['durations_json']))
            ? self::encodeDurations($input['durations'] ?? $input['durations_json'])
            : json_encode($existing['durations']);

        $is247 = isset($input['is_24_7']) ? ((int)$input['is_24_7'] ? 1 : 0) : ((int)$existing['is_24_7']);
        $profile = isset($input['market_hours_profile']) && trim((string)$input['market_hours_profile']) !== ''
            ? trim((string)$input['market_hours_profile'])
            : $existing['market_hours_profile'];
        $customHours = array_key_exists('custom_hours_json', $input)
            ? (!empty($input['custom_hours_json']) ? (is_string($input['custom_hours_json']) ? $input['custom_hours_json'] : json_encode($input['custom_hours_json'])) : null)
            : ($existing['custom_hours_json'] ? json_encode($existing['custom_hours_json']) : null);
        $scheduleOverride = isset($input['schedule_override']) && in_array($input['schedule_override'], ['auto', 'force_open', 'force_closed'], true)
            ? (string)$input['schedule_override']
            : $existing['schedule_override'];
        $isActive = isset($input['is_active']) ? ((int)$input['is_active'] ? 1 : 0) : ((int)$existing['is_active']);
        $sortOrder = isset($input['sort_order']) ? (int)$input['sort_order'] : (int)$existing['sort_order'];

        $stmt = $conn->prepare(
            "UPDATE options_markets SET
                name = ?,
                group_name = ?,
                category = ?,
                feed_source = ?,
                provider_symbol = ?,
                base_price = ?,
                digits = ?,
                volatility = ?,
                annualized_vol = ?,
                tick_interval_ms = ?,
                payout_rate = ?,
                allow_equals = ?,
                allow_equals_payout_rate = ?,
                min_stake = ?,
                max_stake = ?,
                max_payout = ?,
                durations_json = ?,
                is_24_7 = ?,
                market_hours_profile = ?,
                custom_hours_json = ?,
                schedule_override = ?,
                is_active = ?,
                sort_order = ?
             WHERE id = ?"
        );
        if (!$stmt) {
            throw new \RuntimeException('Failed to prepare market update.');
        }

        $stmt->bind_param(
            "sssssdiddididdddssisssii",
            $name,
            $groupName,
            $category,
            $feedSource,
            $providerSymbol,
            $basePrice,
            $digits,
            $volatility,
            $annualizedVol,
            $tickIntervalMs,
            $payoutRate,
            $allowEquals,
            $allowEqualsPayout,
            $minStake,
            $maxStake,
            $maxPayout,
            $durationsJson,
            $is247,
            $profile,
            $customHours,
            $scheduleOverride,
            $isActive,
            $sortOrder,
            $id
        );
        $stmt->execute();
        $stmt->close();

        WebSocketNotificationQueue::queueOptionsConfigReload();
        return self::getMarketById($id);
    }

    public static function deleteMarket(int $id): bool
    {
        $conn = Database::ensureConnection();
        $stmt = $conn->prepare("DELETE FROM options_markets WHERE id = ? LIMIT 1");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $ok = $stmt->affected_rows > 0;
        $stmt->close();

        if ($ok) {
            WebSocketNotificationQueue::queueOptionsConfigReload();
        }
        return $ok;
    }

    public static function normalizeMarketRow(array $row): array
    {
        $durations = json_decode((string)$row['durations_json'], true);
        if (!is_array($durations) || empty($durations)) {
            $durations = [
                ['rangeStart' => 15, 'rangeEnd' => 60, 'unit' => 'minutes', 'quickPicks' => ['15 min', '20 min', '30 min', '45 min']],
                ['rangeStart' => 1, 'rangeEnd' => 24, 'unit' => 'hours', 'quickPicks' => ['1 hr', '2 hr', '4 hr', '8 hr']],
            ];
        }

        $customHours = null;
        if (!empty($row['custom_hours_json'])) {
            $decodedCustom = json_decode((string)$row['custom_hours_json'], true);
            if (is_array($decodedCustom)) {
                $customHours = $decodedCustom;
            }
        }

        return [
            'id'                       => (int)$row['id'],
            'symbol'                   => (string)$row['symbol'],
            'name'                     => (string)$row['name'],
            'group_name'               => (string)$row['group_name'],
            'category'                 => (string)$row['category'],
            'feed_source'              => (string)$row['feed_source'],
            'provider_symbol'          => $row['provider_symbol'] ? (string)$row['provider_symbol'] : null,
            'base_price'               => (float)$row['base_price'],
            'last_price'               => (float)$row['last_price'],
            'digits'                   => (int)$row['digits'],
            'volatility'               => (float)$row['volatility'],
            'annualized_vol'           => (float)$row['annualized_vol'],
            'tick_interval_ms'         => (int)$row['tick_interval_ms'],
            'tickIntervalMs'           => (int)$row['tick_interval_ms'],
            'payout_rate'              => (float)$row['payout_rate'],
            'payoutRate'               => (float)$row['payout_rate'],
            'allow_equals'             => (int)$row['allow_equals'],
            'equals'                   => ((int)$row['allow_equals'] === 1),
            'allow_equals_payout_rate' => (float)$row['allow_equals_payout_rate'],
            'allowEqualsPayoutRate'    => (float)$row['allow_equals_payout_rate'],
            'min_stake'                => (float)$row['min_stake'],
            'minStake'                 => (float)$row['min_stake'],
            'max_stake'                => (float)$row['max_stake'],
            'maxStake'                 => (float)$row['max_stake'],
            'max_payout'               => (float)$row['max_payout'],
            'maxPayout'                => (float)$row['max_payout'],
            'durations'                => $durations,
            'is_24_7'                  => (int)$row['is_24_7'],
            'market_hours_profile'     => (string)$row['market_hours_profile'],
            'custom_hours_json'        => $customHours,
            'schedule_override'        => (string)$row['schedule_override'],
            'is_active'                => (int)$row['is_active'],
            'sort_order'               => (int)$row['sort_order'],
            'updated_at'               => $row['updated_at'] ?? null,
        ];
    }

    private static function encodeDurations($raw): string
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && !empty($decoded)) {
                return json_encode($decoded);
            }
        } elseif (is_array($raw) && !empty($raw)) {
            return json_encode($raw);
        }

        return json_encode([
            ['rangeStart' => 15, 'rangeEnd' => 60, 'unit' => 'minutes', 'quickPicks' => ['15 min', '20 min', '30 min', '45 min']],
            ['rangeStart' => 1, 'rangeEnd' => 24, 'unit' => 'hours', 'quickPicks' => ['1 hr', '2 hr', '4 hr', '8 hr']],
        ]);
    }
}

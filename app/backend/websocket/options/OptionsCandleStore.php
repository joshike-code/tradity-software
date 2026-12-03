<?php

require_once __DIR__ . '/../../config/db.php';

class OptionsCandleStore
{
    private const MAX_TICKS = 600;
    private const MAX_1M_CANDLES = 1500;
    private const LIVE_SNAPSHOT_FILE = __DIR__ . '/../../cache/options_live_snapshot.json';

    /** @var array<string, array<int, array{time:int, price:float}>> */
    private $ticksBySymbol = [];

    /** @var array<string, array<int, array{time:int, open:float, high:float, low:float, close:float, tick_count:int}>> */
    private $candles1mBySymbol = [];

    /** @var array<string, int> symbol => last tick ts ms */
    private $lastLiveTickMs = [];

    /** @var array<string, bool> */
    private $dirtyPrices = [];

    /** @var array<string, array<int, array{time:int, open:float, high:float, low:float, close:float, tick_count:int}>> */
    private $dirtyCandles = [];

    public function bootstrapMarkets(array $markets): void
    {
        $conn = Database::ensureConnection();
        $nowMs = (int)round(microtime(true) * 1000);
        $currentMinuteBucket = (int)(floor($nowMs / 60000) * 60000);

        foreach ($markets as $market) {
            $symbol = (string)$market['symbol'];
            $digits = (int)($market['digits'] ?? 2);
            $lastPrice = (float)($market['last_price'] ?? $market['base_price'] ?? 100.0);
            $vol = max(0.00001, (float)($market['volatility'] ?? 0.15));
            $tickMs = max(500, (int)($market['tick_interval_ms'] ?? 2000));

            $loaded = [];
            $stmt = $conn->prepare(
                "SELECT bucket_ms, open, high, low, close, tick_count
                 FROM options_candles
                 WHERE symbol = ?
                 ORDER BY bucket_ms DESC
                 LIMIT " . self::MAX_1M_CANDLES
            );
            if ($stmt) {
                $stmt->bind_param("s", $symbol);
                $stmt->execute();
                $res = $stmt->get_result();
                while ($row = $res->fetch_assoc()) {
                    $loaded[] = [
                        'time'       => (int)$row['bucket_ms'],
                        'open'       => round((float)$row['open'], $digits),
                        'high'       => round((float)$row['high'], $digits),
                        'low'        => round((float)$row['low'], $digits),
                        'close'      => round((float)$row['close'], $digits),
                        'tick_count' => (int)$row['tick_count'],
                    ];
                }
                $stmt->close();
            }

            if (count($loaded) < 500) {
                $loaded = $this->seedDeterministicCandles($conn, $symbol, $lastPrice, $digits, $vol, $currentMinuteBucket);
            } else {
                $loaded = array_reverse($loaded);
                // Ensure continuity up to currentMinuteBucket if server was offline
                $lastStored = end($loaded);
                if ($lastStored && $lastStored['time'] < $currentMinuteBucket) {
                    $gapMinutes = (int)min(120, floor(($currentMinuteBucket - $lastStored['time']) / 60000));
                    $prevClose = (float)$lastStored['close'];
                    for ($i = 1; $i <= $gapMinutes; $i++) {
                        $b = $lastStored['time'] + ($i * 60000);
                        $loaded[] = [
                            'time'       => $b,
                            'open'       => $prevClose,
                            'high'       => $prevClose,
                            'low'        => $prevClose,
                            'close'      => $prevClose,
                            'tick_count' => 0,
                        ];
                    }
                    if (count($loaded) > self::MAX_1M_CANDLES) {
                        $loaded = array_slice($loaded, -self::MAX_1M_CANDLES);
                    }
                }
            }

            $this->candles1mBySymbol[$symbol] = $loaded;

            if (($market['feed_source'] ?? '') === 'finnhub' && $lastPrice > 0) {
                $this->reanchorSymbolIfDiverged($symbol, $lastPrice, $digits, $vol, $tickMs, $nowMs);
                $loaded = $this->candles1mBySymbol[$symbol];
            }

            // Seed recent tick ring buffer from last closed candle seamlessly
            $latestClose = !empty($loaded) ? (float)end($loaded)['close'] : $lastPrice;
            if (empty($this->ticksBySymbol[$symbol])) {
                $this->ticksBySymbol[$symbol] = $this->seedInitialTicks($symbol, $latestClose, $digits, $vol, $tickMs, $nowMs);
            }
        }
    }

    /**
     * Detect large cliffs between seeded historical candles and live Finnhub spot prices
     * (e.g. XAU seeded at 2748 vs live 3453) and re-anchor cleanly around livePrice.
     */
    public function reanchorSymbolIfDiverged(
        string $symbol,
        float $livePrice,
        int $digits,
        float $stepVol,
        int $tickMs,
        int $nowMs
    ): bool {
        if ($livePrice <= 0) {
            return false;
        }

        $candles = $this->candles1mBySymbol[$symbol] ?? [];
        $needsReanchor = false;

        if (empty($candles)) {
            $needsReanchor = true;
        } else {
            $sample = count($candles) > 300 ? array_slice($candles, -300) : $candles;
            $minLow = PHP_FLOAT_MAX;
            $maxHigh = -PHP_FLOAT_MAX;
            foreach ($sample as $c) {
                $minLow = min($minLow, (float)$c['low']);
                $maxHigh = max($maxHigh, (float)$c['high']);
            }
            $spreadRatio = ($maxHigh - $minLow) / max(0.0001, $livePrice);
            $prevIdx = max(0, count($candles) - 2);
            $prevClose = (float)$candles[$prevIdx]['close'];
            $gapRatio = abs($livePrice - $prevClose) / max(0.0001, $livePrice);

            if ($spreadRatio > 0.12 || $gapRatio > 0.04) {
                $needsReanchor = true;
            }
        }

        if (!$needsReanchor) {
            return false;
        }

        $conn = Database::ensureConnection();
        $del = $conn->prepare("DELETE FROM options_candles WHERE symbol = ?");
        if ($del) {
            $del->bind_param("s", $symbol);
            $del->execute();
            $del->close();
        }
        $upd = $conn->prepare("UPDATE options_markets SET base_price = ?, last_price = ? WHERE symbol = ?");
        if ($upd) {
            $upd->bind_param("dds", $livePrice, $livePrice, $symbol);
            $upd->execute();
            $upd->close();
        }
        unset($this->dirtyCandles[$symbol], $this->dirtyPrices[$symbol]);

        $currentMinuteBucket = (int)(floor($nowMs / 60000) * 60000);
        $this->candles1mBySymbol[$symbol] = $this->seedDeterministicCandles(
            $conn,
            $symbol,
            $livePrice,
            $digits,
            max(0.00001, $stepVol),
            $currentMinuteBucket
        );
        $this->ticksBySymbol[$symbol] = $this->seedInitialTicks(
            $symbol,
            $livePrice,
            $digits,
            max(0.00001, $stepVol),
            max(500, $tickMs),
            $nowMs
        );
        return true;
    }

    private function seedDeterministicCandles(
        mysqli $conn,
        string $symbol,
        float $targetEndPrice,
        int $digits,
        float $stepVol,
        int $currentBucketMs
    ): array {
        $count = self::MAX_1M_CANDLES;
        $seed = abs(crc32($symbol));
        $candles = [];

        // Deterministic LCG PRNG so every boot builds the exact same initial seed for a symbol
        $nextRand = static function () use (&$seed): float {
            $seed = (int)(($seed * 1103515245 + 12345) & 0x7fffffff);
            return ($seed % 100000) / 100000.0;
        };

        $deltas = [];
        $cum = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $u1 = max(1e-7, $nextRand());
            $u2 = $nextRand();
            $z = sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);
            $delta = $z * $stepVol * 1.45;
            $deltas[] = $delta;
            $cum += $delta;
        }

        $simOpen = max(0.0001, $targetEndPrice - $cum);
        for ($i = $count - 1; $i >= 0; $i--) {
            $idx = $count - 1 - $i;
            $bucket = $currentBucketMs - ($i * 60000);
            $open = round($simOpen, $digits);
            $close = round(max(0.0001, $simOpen + $deltas[$idx]), $digits);
            $wickUp = abs($nextRand()) * $stepVol * 1.1;
            $wickDn = abs($nextRand()) * $stepVol * 1.1;
            $high = round(max($open, $close) + $wickUp, $digits);
            $low = round(max(0.0001, min($open, $close) - $wickDn), $digits);

            $candles[] = [
                'time'       => $bucket,
                'open'       => $open,
                'high'       => $high,
                'low'        => $low,
                'close'      => $close,
                'tick_count' => 30,
            ];
            $simOpen = $close;
        }

        if (!empty($candles)) {
            $lastIdx = count($candles) - 1;
            $candles[$lastIdx]['close'] = round($targetEndPrice, $digits);
            $candles[$lastIdx]['high'] = max($candles[$lastIdx]['high'], $candles[$lastIdx]['close']);
            $candles[$lastIdx]['low'] = min($candles[$lastIdx]['low'], $candles[$lastIdx]['close']);
        }

        $this->persistCandlesBatch($conn, $symbol, $candles);
        return $candles;
    }

    private function seedInitialTicks(
        string $symbol,
        float $targetEndPrice,
        int $digits,
        float $stepVol,
        int $tickMs,
        int $nowMs
    ): array {
        $count = 350;
        $seed = abs(crc32($symbol . '_ticks'));
        $nextRand = static function () use (&$seed): float {
            $seed = (int)(($seed * 1103515245 + 12345) & 0x7fffffff);
            return ($seed % 100000) / 100000.0;
        };

        $deltas = [];
        $cum = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $d = ($nextRand() - 0.5) * $stepVol * 0.9;
            $deltas[] = $d;
            $cum += $d;
        }

        $price = max(0.0001, $targetEndPrice - $cum);
        $ticks = [];
        for ($i = $count; $i >= 1; $i--) {
            $ts = $nowMs - ($i * $tickMs);
            $price = round(max(0.0001, $price + $deltas[$count - $i]), $digits);
            $ticks[] = ['time' => $ts, 'price' => $price];
        }
        $ticks[] = ['time' => $nowMs, 'price' => round($targetEndPrice, $digits)];
        return $ticks;
    }

    public function recordTick(string $symbol, float $price, int $tsMs, int $digits, bool $isLiveFeed = true): array
    {
        $rounded = round($price, $digits);
        if (!isset($this->ticksBySymbol[$symbol])) {
            $this->ticksBySymbol[$symbol] = [];
        }
        $this->ticksBySymbol[$symbol][] = ['time' => $tsMs, 'price' => $rounded];
        if (count($this->ticksBySymbol[$symbol]) > self::MAX_TICKS) {
            array_shift($this->ticksBySymbol[$symbol]);
        }

        if ($isLiveFeed) {
            $this->lastLiveTickMs[$symbol] = $tsMs;
        }
        $this->dirtyPrices[$symbol] = true;

        $bucketMs = (int)(floor($tsMs / 60000) * 60000);
        if (!isset($this->candles1mBySymbol[$symbol])) {
            $this->candles1mBySymbol[$symbol] = [];
        }

        $candles = &$this->candles1mBySymbol[$symbol];
        $lastIdx = count($candles) - 1;
        $closedCandle = null;

        if ($lastIdx < 0 || $candles[$lastIdx]['time'] < $bucketMs) {
            if ($lastIdx >= 0) {
                $closedCandle = $candles[$lastIdx];
                $this->dirtyCandles[$symbol][$closedCandle['time']] = $closedCandle;
            }
            $newCandle = [
                'time'       => $bucketMs,
                'open'       => $rounded,
                'high'       => $rounded,
                'low'        => $rounded,
                'close'      => $rounded,
                'tick_count' => 1,
            ];
            $candles[] = $newCandle;
            if (count($candles) > self::MAX_1M_CANDLES) {
                array_shift($candles);
            }
            $this->dirtyCandles[$symbol][$bucketMs] = $newCandle;
            $forming = $newCandle;
        } else {
            $c = &$candles[$lastIdx];
            $c['high'] = max($c['high'], $rounded);
            $c['low'] = min($c['low'], $rounded);
            $c['close'] = $rounded;
            $c['tick_count'] = ($c['tick_count'] ?? 0) + 1;
            $this->dirtyCandles[$symbol][$bucketMs] = $c;
            $forming = $c;
        }

        return [
            'tick'         => ['time' => $tsMs, 'price' => $rounded],
            'forming1m'    => $forming,
            'closedCandle' => $closedCandle,
        ];
    }

    public function getLatestTick(string $symbol): ?array
    {
        if (empty($this->ticksBySymbol[$symbol])) {
            return null;
        }
        return end($this->ticksBySymbol[$symbol]) ?: null;
    }

    public function getTicks(string $symbol, int $limit = 350): array
    {
        $all = $this->ticksBySymbol[$symbol] ?? [];
        if ($limit > 0 && count($all) > $limit) {
            return array_slice($all, -$limit);
        }
        return $all;
    }

    public function getCandles(string $symbol, string $interval = '1m', int $count = 500, int $digits = 2): array
    {
        $interval = strtolower(trim($interval));
        $intervalSec = $this->parseIntervalSeconds($interval);
        $base = $this->candles1mBySymbol[$symbol] ?? [];

        if ($intervalSec <= 60) {
            $res = array_map(static function ($c) use ($digits) {
                return [
                    'time'  => $c['time'],
                    'open'  => round($c['open'], $digits),
                    'high'  => round($c['high'], $digits),
                    'low'   => round($c['low'], $digits),
                    'close' => round($c['close'], $digits),
                ];
            }, $base);
            return count($res) > $count ? array_slice($res, -$count) : $res;
        }

        $intervalMs = $intervalSec * 1000;
        $buckets = [];
        foreach ($base as $c) {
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
        $agg = array_values($buckets);
        return count($agg) > $count ? array_slice($agg, -$count) : $agg;
    }

    public function buildCandleForBucket(string $symbol, string $interval, int $tsMs, int $digits): ?array
    {
        $candles = $this->getCandles($symbol, $interval, 2, $digits);
        return !empty($candles) ? end($candles) : null;
    }

    public function getMarketSummary(string $symbol, array $market, array $feedState = []): array
    {
        $digits = (int)($market['digits'] ?? 2);
        $latest = $this->getLatestTick($symbol);
        $currentPrice = $latest ? (float)$latest['price'] : (float)($market['last_price'] ?? 100.0);
        $nowMs = (int)round(microtime(true) * 1000);
        $tsMs = $latest ? (int)$latest['time'] : $nowMs;

        $candles = $this->candles1mBySymbol[$symbol] ?? [];
        $n = count($candles);

        $calcChange = static function (int $barsBack) use ($candles, $n, $currentPrice): float {
            if ($n === 0) return 0.0;
            $idx = max(0, $n - 1 - $barsBack);
            $ref = (float)($candles[$idx]['open'] ?? $currentPrice);
            if ($ref <= 0) return 0.0;
            return round((($currentPrice - $ref) / $ref) * 100, 2);
        };

        $recentBars = $n > 60 ? array_slice($candles, -60) : $candles;
        $open = !empty($recentBars) ? (float)$recentBars[0]['open'] : $currentPrice;
        $high = $currentPrice;
        $low = $currentPrice;
        foreach ($recentBars as $b) {
            if ($b['high'] > $high) $high = (float)$b['high'];
            if ($b['low'] < $low) $low = (float)$b['low'];
        }

        // Downsampled 16-point sparkline from last ~32 1m closes
        $sparkSource = $n > 32 ? array_slice($candles, -32) : $candles;
        $sparkline = [];
        $sn = count($sparkSource);
        if ($sn > 0) {
            $step = max(1, (int)floor($sn / 16));
            for ($i = 0; $i < $sn; $i += $step) {
                $sparkline[] = round((float)$sparkSource[$i]['close'], $digits);
            }
            $lastSpark = round($currentPrice, $digits);
            if (empty($sparkline) || end($sparkline) !== $lastSpark) {
                $sparkline[] = $lastSpark;
            }
        }

        $feedSource = (string)($market['feed_source'] ?? 'synthetic');
        $lastLiveMs = ($feedSource === 'finnhub')
            ? (int)($feedState['lastFinnhubTickMs'] ?? 0)
            : (int)($this->lastLiveTickMs[$symbol] ?? 0);
        $hasLiveFeed = $lastLiveMs > 0 && (($nowMs - $lastLiveMs) <= 180000);

        return [
            'price'             => round($currentPrice, $digits),
            'tsMs'              => $tsMs,
            'open'              => round($open, $digits),
            'high'              => round($high, $digits),
            'low'               => round($low, $digits),
            'change1m'          => $calcChange(1),
            'change5m'          => $calcChange(5),
            'change15m'         => $calcChange(15),
            'change1h'          => $calcChange(60),
            'sparkline'         => $sparkline,
            'hasLiveFeed'       => $hasLiveFeed,
            'lastFinnhubTickMs' => (int)($feedState['lastFinnhubTickMs'] ?? 0),
        ];
    }

    public function buildAllSummaries(array $markets, array $finnhubFeedStates = []): array
    {
        $summaries = [];
        foreach ($markets as $symbol => $market) {
            $summaries[$symbol] = $this->getMarketSummary($symbol, $market, $finnhubFeedStates[$symbol] ?? []);
        }
        return $summaries;
    }

    public function writeLiveSnapshotCache(array $markets, array $finnhubFeedStates = [], array $finnhubMeta = []): void
    {
        $payload = [];
        foreach ($markets as $symbol => $market) {
            $summary = $this->getMarketSummary($symbol, $market, $finnhubFeedStates[$symbol] ?? []);
            $ticks = $this->ticksBySymbol[$symbol] ?? [];
            $summary['recentTicks'] = count($ticks) > 120 ? array_slice($ticks, -120) : $ticks;
            $payload[$symbol] = $summary;
        }

        $dir = dirname(self::LIVE_SNAPSHOT_FILE);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents(
            self::LIVE_SNAPSHOT_FILE,
            json_encode([
                'timestamp'   => time(),
                'finnhubMeta' => $finnhubMeta,
                'markets'     => $payload,
            ])
        );
    }

    public function flushDirtyToDb(array $markets): void
    {
        if (empty($this->dirtyPrices) && empty($this->dirtyCandles)) {
            return;
        }

        $conn = Database::ensureConnection();

        if (!empty($this->dirtyPrices)) {
            $upd = $conn->prepare("UPDATE options_markets SET last_price = ? WHERE symbol = ?");
            if ($upd) {
                foreach (array_keys($this->dirtyPrices) as $sym) {
                    $tick = $this->getLatestTick($sym);
                    if ($tick && isset($tick['price'])) {
                        $p = (float)$tick['price'];
                        $upd->bind_param("ds", $p, $sym);
                        $upd->execute();
                    }
                }
                $upd->close();
            }
            $this->dirtyPrices = [];
        }

        if (!empty($this->dirtyCandles)) {
            foreach ($this->dirtyCandles as $sym => $bucketMap) {
                $this->persistCandlesBatch($conn, $sym, array_values($bucketMap));
            }
            $this->dirtyCandles = [];
        }
    }

    private function persistCandlesBatch(mysqli $conn, string $symbol, array $candles): void
    {
        if (empty($candles)) {
            return;
        }
        $chunks = array_chunk($candles, 150);
        foreach ($chunks as $chunk) {
            $values = [];
            $escSym = $conn->real_escape_string($symbol);
            foreach ($chunk as $c) {
                $b = (int)$c['time'];
                $o = (float)$c['open'];
                $h = (float)$c['high'];
                $l = (float)$c['low'];
                $cl = (float)$c['close'];
                $tc = (int)($c['tick_count'] ?? 0);
                $values[] = "('{$escSym}', {$b}, {$o}, {$h}, {$l}, {$cl}, {$tc})";
            }
            $sql = "INSERT INTO options_candles (symbol, bucket_ms, open, high, low, close, tick_count)
                    VALUES " . implode(',', $values) . "
                    ON DUPLICATE KEY UPDATE
                        high = GREATEST(high, VALUES(high)),
                        low = LEAST(low, VALUES(low)),
                        close = VALUES(close),
                        tick_count = GREATEST(tick_count, VALUES(tick_count))";
            @$conn->query($sql);
        }
    }

    public function cleanOldCandles(int $retentionDays = 14): int
    {
        $conn = Database::ensureConnection();
        $cutoffMs = (int)((time() - ($retentionDays * 86400)) * 1000);
        $cutoffStr = (string)$cutoffMs;
        $stmt = $conn->prepare("DELETE FROM options_candles WHERE bucket_ms < ?");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param("s", $cutoffStr);
        $stmt->execute();
        $deleted = $stmt->affected_rows;
        $stmt->close();
        return max(0, $deleted);
    }

    public function parseIntervalSeconds(string $interval): int
    {
        if (str_ends_with($interval, 'm')) return max(1, (int)$interval) * 60;
        if (str_ends_with($interval, 'h')) return max(1, (int)$interval) * 3600;
        if (str_ends_with($interval, 'd')) return max(1, (int)$interval) * 86400;
        if (str_ends_with($interval, 's')) return max(1, (int)$interval);
        return 60;
    }
}

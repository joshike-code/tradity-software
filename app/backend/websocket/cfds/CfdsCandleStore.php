<?php

require_once __DIR__ . '/../../config/db.php';

class CfdsCandleStore
{
    private const MAX_TICKS = 2400;
    private const MAX_1M_CANDLES = 1500;
    private const LIVE_SNAPSHOT_FILE = __DIR__ . '/../../cache/cfds_live_snapshot.json';

    /** @var array<string, array<int, array{time:int, price:float}>> */
    private $ticksBySymbol = [];

    /** @var array<string, array<int, array{time:int, open:float, high:float, low:float, close:float, tick_count:int}>> */
    private $candles1mBySymbol = [];

    /** @var array<string, array<string, array<int, array{time:int, price:float}>>> scopeKey => symbol => ticks */
    private $scopedTicks = [];

    /** @var array<string, array<string, array<int, array{time:int, open:float, high:float, low:float, close:float, tick_count:int}>>> scopeKey => symbol => bucketMs => candle */
    private $scopedCandles1m = [];

    /** @var array<string, int> symbol => last tick ts ms */
    private $lastLiveTickMs = [];

    /** @var array<string, bool> */
    private $dirtyPrices = [];

    /** @var array<string, array<int, array{time:int, open:float, high:float, low:float, close:float, tick_count:int}>> */
    private $dirtyCandles = [];

    /** @var array<string, array<string, array<int, array{time:int, open:float, high:float, low:float, close:float, tick_count:int}>>> scopeKey => symbol => bucketMs => candle */
    private $dirtyAlteredCandles = [];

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
            $tickMs = max(500, (int)($market['tick_interval_ms'] ?? 1000));

            $loaded = [];
            $stmt = $conn->prepare(
                "SELECT bucket_ms, open, high, low, close, tick_count
                 FROM cfds_candles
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
                $lastStored = end($loaded);
                if ($lastStored && $lastStored['time'] < $currentMinuteBucket) {
                    $gapMinutes = (int)min(120, floor(($currentMinuteBucket - $lastStored['time']) / 60000));
                    $prevClose = (float)$lastStored['close'];
                    $targetEnd = $lastPrice > 0 ? $lastPrice : $prevClose;
                    $curPrice = $prevClose;
                    $bridgeSeed = abs(crc32('bridge_' . $symbol . '_' . $lastStored['time']));
                    $nextRand = static function () use (&$bridgeSeed): float {
                        $bridgeSeed = (int)(($bridgeSeed * 1103515245 + 12345) & 0x7fffffff);
                        return ($bridgeSeed % 100000) / 100000.0;
                    };
                    for ($i = 1; $i <= $gapMinutes; $i++) {
                        $b = $lastStored['time'] + ($i * 60000);
                        $rem = max(1, $gapMinutes - $i + 1);
                        $u1 = max(1e-7, $nextRand());
                        $u2 = $nextRand();
                        $z = sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);
                        $pull = ($targetEnd - $curPrice) / $rem;
                        $stepClose = ($i === $gapMinutes)
                            ? round($targetEnd, $digits)
                            : round(max(0.0001, $curPrice + $pull + ($z * $vol * 0.75)), $digits);
                        $wickUp = max(1 / pow(10, $digits), abs($nextRand()) * $vol * 0.65);
                        $wickDn = max(1 / pow(10, $digits), abs($nextRand()) * $vol * 0.65);
                        $loaded[] = [
                            'time'       => $b,
                            'open'       => round($curPrice, $digits),
                            'high'       => round(max($curPrice, $stepClose) + $wickUp, $digits),
                            'low'        => round(max(0.0001, min($curPrice, $stepClose) - $wickDn), $digits),
                            'close'      => $stepClose,
                            'tick_count' => 12,
                        ];
                        $curPrice = $stepClose;
                    }
                    if (count($loaded) > self::MAX_1M_CANDLES) {
                        $loaded = array_slice($loaded, -self::MAX_1M_CANDLES);
                    }
                }
            }

            $loaded = self::normalizeCandleSeries($loaded, $digits, $vol, 60000);
            $this->candles1mBySymbol[$symbol] = $loaded;

            if (in_array(($market['feed_source'] ?? ''), ['finnhub', 'binance'], true) && $lastPrice > 0) {
                $this->reanchorSymbolIfDiverged($symbol, $lastPrice, $digits, $vol, $tickMs, $nowMs);
                $loaded = $this->candles1mBySymbol[$symbol];
            }

            $latestClose = !empty($loaded) ? (float)end($loaded)['close'] : $lastPrice;
            if (empty($this->ticksBySymbol[$symbol])) {
                $this->ticksBySymbol[$symbol] = $this->seedInitialTicks($symbol, $latestClose, $digits, $vol, $tickMs, $nowMs);
            }
        }
    }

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

            if ($spreadRatio > 0.14 || $gapRatio > 0.05) {
                $needsReanchor = true;
            }
        }

        if (!$needsReanchor) {
            return false;
        }

        $conn = Database::ensureConnection();
        $del = $conn->prepare("DELETE FROM cfds_candles WHERE symbol = ?");
        if ($del) {
            $del->bind_param("s", $symbol);
            $del->execute();
            $del->close();
        }
        $upd = $conn->prepare("UPDATE cfds_markets SET base_price = ?, last_price = ? WHERE symbol = ?");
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
        $seed = abs(crc32('cfds_' . $symbol));
        $candles = [];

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
        $count = 600;
        $effectiveTickMs = max(200, min(250, (int)round($tickMs / 4)));
        $seed = abs(crc32('cfds_' . $symbol . '_ticks'));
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
            $ts = $nowMs - ($i * $effectiveTickMs);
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
            $open = $rounded;
            if ($lastIdx >= 0) {
                $closedCandle = $candles[$lastIdx];
                $this->dirtyCandles[$symbol][$closedCandle['time']] = $closedCandle;
                $open = round((float)$closedCandle['close'], $digits);
            }
            $newCandle = [
                'time'       => $bucketMs,
                'open'       => $open,
                'high'       => round(max($open, $rounded), $digits),
                'low'        => round(min($open, $rounded), $digits),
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

    public function recordAlteredTick(string $scopeKey, string $symbol, float $price, int $tsMs, int $digits): void
    {
        $rounded = round($price, $digits);

        if (!isset($this->scopedTicks[$scopeKey][$symbol])) {
            $this->scopedTicks[$scopeKey][$symbol] = [];
        }
        $this->scopedTicks[$scopeKey][$symbol][] = ['time' => $tsMs, 'price' => $rounded];
        if (count($this->scopedTicks[$scopeKey][$symbol]) > self::MAX_TICKS) {
            array_shift($this->scopedTicks[$scopeKey][$symbol]);
        }

        $bucketMs = (int)(floor($tsMs / 60000) * 60000);
        if (!isset($this->scopedCandles1m[$scopeKey][$symbol][$bucketMs])) {
            $baseCur = $this->findBase1mCandle($symbol, $bucketMs);
            $open = $rounded;
            if (!empty($this->scopedCandles1m[$scopeKey][$symbol])) {
                $prev = end($this->scopedCandles1m[$scopeKey][$symbol]);
                if ($prev) $open = (float)$prev['close'];
            } elseif ($baseCur) {
                $open = (float)$baseCur['open'];
            }
            $candle = [
                'time'       => $bucketMs,
                'open'       => round($open, $digits),
                'high'       => round(max($open, $rounded), $digits),
                'low'        => round(min($open, $rounded), $digits),
                'close'      => $rounded,
                'tick_count' => 1,
            ];
            $this->scopedCandles1m[$scopeKey][$symbol][$bucketMs] = $candle;
            if (count($this->scopedCandles1m[$scopeKey][$symbol]) > self::MAX_1M_CANDLES) {
                array_shift($this->scopedCandles1m[$scopeKey][$symbol]);
            }
        } else {
            $c = &$this->scopedCandles1m[$scopeKey][$symbol][$bucketMs];
            $c['high'] = round(max($c['high'], $rounded), $digits);
            $c['low'] = round(min($c['low'], $rounded), $digits);
            $c['close'] = $rounded;
            $c['tick_count'] = ($c['tick_count'] ?? 0) + 1;
        }

        $this->dirtyAlteredCandles[$scopeKey][$symbol][$bucketMs] = $this->scopedCandles1m[$scopeKey][$symbol][$bucketMs];
    }

    private function findBase1mCandle(string $symbol, int $bucketMs): ?array
    {
        $base = $this->candles1mBySymbol[$symbol] ?? [];
        for ($i = count($base) - 1; $i >= 0; $i--) {
            if ($base[$i]['time'] === $bucketMs) {
                return $base[$i];
            }
            if ($base[$i]['time'] < $bucketMs) {
                break;
            }
        }
        return null;
    }

    public function getLatestTick(string $symbol): ?array
    {
        if (empty($this->ticksBySymbol[$symbol])) {
            return null;
        }
        return end($this->ticksBySymbol[$symbol]) ?: null;
    }

    public function getTicks(string $symbol, int $limit = 350, array $scopeKeys = []): array
    {
        $base = $this->ticksBySymbol[$symbol] ?? [];
        if (!empty($scopeKeys)) {
            $altByTime = [];
            foreach ($scopeKeys as $sk) {
                foreach ($this->scopedTicks[$sk][$symbol] ?? [] as $t) {
                    $altByTime[(int)$t['time']] = $t;
                }
            }
            if (!empty($altByTime)) {
                $merged = [];
                foreach ($base as $t) {
                    $ts = (int)$t['time'];
                    $merged[$ts] = $altByTime[$ts] ?? $t;
                }
                foreach ($altByTime as $ts => $t) {
                    if (!isset($merged[$ts])) {
                        $merged[$ts] = $t;
                    }
                }
                ksort($merged);
                $base = array_values($merged);
            }
        }
        if ($limit > 0 && count($base) > $limit) {
            return array_slice($base, -$limit);
        }
        return $base;
    }

    public function getCandles(string $symbol, string $interval = '1m', int $count = 500, int $digits = 2, array $scopeKeys = []): array
    {
        $interval = strtolower(trim($interval));
        $intervalSec = $this->parseIntervalSeconds($interval);

        if ($intervalSec < 60) {
            $ticks = $this->getTicks($symbol, self::MAX_TICKS, $scopeKeys);
            $agg = self::buildSubMinuteCandlesFromTicks($ticks, $intervalSec * 1000, $digits);
            return count($agg) > $count ? array_slice($agg, -$count) : $agg;
        }

        $baseList = $this->candles1mBySymbol[$symbol] ?? [];
        if (!empty($scopeKeys)) {
            $mergedMap = [];
            foreach ($baseList as $c) {
                $mergedMap[(int)$c['time']] = $c;
            }
            foreach ($scopeKeys as $sk) {
                foreach ($this->scopedCandles1m[$sk][$symbol] ?? [] as $b => $ac) {
                    $mergedMap[(int)$b] = $ac;
                }
            }
            ksort($mergedMap);
            $baseList = array_values($mergedMap);
        }

        if ($intervalSec === 60) {
            $res = array_map(static function ($c) use ($digits) {
                return [
                    'time'  => $c['time'],
                    'open'  => round($c['open'], $digits),
                    'high'  => round($c['high'], $digits),
                    'low'   => round($c['low'], $digits),
                    'close' => round($c['close'], $digits),
                ];
            }, $baseList);
            $res = self::normalizeCandleSeries($res, $digits, 0.0, 60000);
            return count($res) > $count ? array_slice($res, -$count) : $res;
        }

        $intervalMs = $intervalSec * 1000;
        $agg = self::aggregateNormalizedCandles($baseList, $intervalMs, $digits);
        return count($agg) > $count ? array_slice($agg, -$count) : $agg;
    }

    public static function buildSubMinuteCandlesFromTicks(array $ticks, int $intervalMs, int $digits): array
    {
        $stepMs = max(1000, $intervalMs);
        $buckets = [];
        $prevBucketMs = null;
        $prevClose = null;

        foreach ($ticks as $t) {
            $ts = (int)($t['time'] ?? 0);
            $p = round((float)($t['price'] ?? 0), $digits);
            if ($ts <= 0 || $p <= 0) continue;

            $b = (int)(floor($ts / $stepMs) * $stepMs);
            if (!isset($buckets[$b])) {
                if ($prevBucketMs !== null && $b > ($prevBucketMs + $stepMs)) {
                    $gapCount = (int)floor(($b - $prevBucketMs) / $stepMs) - 1;
                    if ($gapCount > 0 && $gapCount <= 15) {
                        $cur = (float)$prevClose;
                        for ($g = 1; $g <= $gapCount; $g++) {
                            $gb = $prevBucketMs + ($g * $stepMs);
                            $frac = $g / ($gapCount + 1);
                            $midClose = round($prevClose + ($p - $prevClose) * $frac, $digits);
                            $buckets[$gb] = [
                                'time'  => $gb,
                                'open'  => round($cur, $digits),
                                'high'  => round(max($cur, $midClose), $digits),
                                'low'   => round(min($cur, $midClose), $digits),
                                'close' => $midClose,
                            ];
                            $cur = $midClose;
                        }
                        $prevClose = $cur;
                    }
                }
                $open = $prevClose !== null ? round((float)$prevClose, $digits) : $p;
                $buckets[$b] = [
                    'time'  => $b,
                    'open'  => $open,
                    'high'  => round(max($open, $p), $digits),
                    'low'   => round(min($open, $p), $digits),
                    'close' => $p,
                ];
                $prevBucketMs = $b;
                $prevClose = $p;
            } else {
                $buckets[$b]['high'] = round(max($buckets[$b]['high'], $p), $digits);
                $buckets[$b]['low'] = round(min($buckets[$b]['low'], $p), $digits);
                $buckets[$b]['close'] = $p;
                $prevClose = $p;
            }
        }

        return self::normalizeCandleSeries(array_values($buckets), $digits, 0.0, $stepMs);
    }

    public static function aggregateNormalizedCandles(array $candles1m, int $intervalMs, int $digits, float $stepVol = 0.0): array
    {
        if ($intervalMs <= 60000) {
            return self::normalizeCandleSeries($candles1m, $digits, $stepVol, max(1000, $intervalMs));
        }

        $buckets = [];
        $prevClose = null;
        foreach ($candles1m as $c) {
            $b = (int)(floor($c['time'] / $intervalMs) * $intervalMs);
            $cOpen = round((float)$c['open'], $digits);
            $cHigh = round((float)$c['high'], $digits);
            $cLow = round((float)$c['low'], $digits);
            $cClose = round((float)$c['close'], $digits);

            if (!isset($buckets[$b])) {
                $open = $prevClose !== null ? $prevClose : $cOpen;
                $buckets[$b] = [
                    'time'  => $b,
                    'open'  => $open,
                    'high'  => round(max($open, $cHigh, $cClose), $digits),
                    'low'   => round(min($open, $cLow, $cClose), $digits),
                    'close' => $cClose,
                ];
            } else {
                $buckets[$b]['high'] = round(max($buckets[$b]['high'], $cHigh), $digits);
                $buckets[$b]['low'] = round(min($buckets[$b]['low'], $cLow), $digits);
                $buckets[$b]['close'] = $cClose;
            }
            $prevClose = $buckets[$b]['close'];
        }

        return self::normalizeCandleSeries(array_values($buckets), $digits, $stepVol, $intervalMs);
    }

    public static function normalizeCandleSeries(array $candles, int $digits, float $stepVol = 0.0, int $intervalMs = 60000): array
    {
        $n = count($candles);
        if ($n === 0) return [];

        $pipSize = 1.0 / pow(10, max(0, $digits));

        // Infer typical candle body/range from non-flat bars if stepVol is not supplied
        $scale = $stepVol > 0 ? $stepVol * sqrt(max(1.0, $intervalMs / 1000.0) / 60.0) : 0.0;
        if ($scale <= 0) {
            $ranges = [];
            foreach ($candles as $c) {
                $r = (float)($c['high'] ?? 0) - (float)($c['low'] ?? 0);
                if ($r >= $pipSize * 1.5) {
                    $ranges[] = $r;
                }
            }
            if (!empty($ranges)) {
                sort($ranges);
                $medianRange = $ranges[(int)floor(count($ranges) / 2)];
                $scale = $medianRange * 0.35;
            } else {
                $refPrice = max(0.0001, (float)($candles[0]['close'] ?? 100.0));
                $scale = max($pipSize * 2.5, $refPrice * 0.00012);
            }
        }
        $microStep = max($pipSize * 2.0, min($pipSize * 25.0, $scale));

        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $c = $candles[$i];
            $o = $i > 0 ? round((float)$out[$i - 1]['close'], $digits) : round((float)$c['open'], $digits);
            $cl = round((float)$c['close'], $digits);
            $h = round(max($o, $cl, (float)$c['high']), $digits);
            $l = round(max($pipSize, min($o, $cl, (float)$c['low'])), $digits);
            $row = [
                'time'  => (int)$c['time'],
                'open'  => $o,
                'high'  => $h,
                'low'   => $l,
                'close' => $cl,
            ];
            if (isset($c['tick_count'])) {
                $row['tick_count'] = (int)$c['tick_count'];
            }
            $out[] = $row;
        }

        // Heal any flat zero-range candles or flat streaks while keeping streak endpoints intact
        $i = 0;
        while ($i < $n) {
            $range = (float)$out[$i]['high'] - (float)$out[$i]['low'];
            $body = abs((float)$out[$i]['close'] - (float)$out[$i]['open']);
            if ($range >= ($pipSize * 0.5) && ($range >= ($pipSize * 1.5) || $body >= ($pipSize * 0.5))) {
                $i++;
                continue;
            }

            $start = $i;
            while ($i < $n) {
                $r = (float)$out[$i]['high'] - (float)$out[$i]['low'];
                $b = abs((float)$out[$i]['close'] - (float)$out[$i]['open']);
                if ($r >= ($pipSize * 1.5) || ($r >= ($pipSize * 0.5) && $b >= ($pipSize * 0.5))) {
                    break;
                }
                $i++;
            }
            $end = $i - 1;
            $len = $end - $start + 1;
            $targetEnd = (float)$out[$end]['close'];
            $curOpen = $start > 0 ? (float)$out[$start - 1]['close'] : (float)$out[$start]['open'];
            $seed = abs(crc32('flat_' . $out[$start]['time'] . '_' . $len));

            $nextRand = static function () use (&$seed): float {
                $seed = (int)(($seed * 1103515245 + 12345) & 0x7fffffff);
                return ($seed % 100000) / 100000.0;
            };

            if ($len === 1) {
                $w1 = round(max($pipSize, $microStep * (0.4 + 0.4 * $nextRand())), $digits);
                $w2 = round(max($pipSize, $microStep * (0.4 + 0.4 * $nextRand())), $digits);
                $out[$start]['open'] = round($curOpen, $digits);
                $out[$start]['high'] = round(max($curOpen, $targetEnd) + $w1, $digits);
                $out[$start]['low'] = round(max($pipSize, min($curOpen, $targetEnd) - $w2), $digits);
                continue;
            }

            for ($k = $start; $k <= $end; $k++) {
                $posInRun = $k - $start;
                $o = round($curOpen, $digits);
                if ($k === $end) {
                    $cl = round($targetEnd, $digits);
                    if (abs($cl - $o) < ($pipSize * 0.5)) {
                        $cl = round(max($pipSize, $o + ($posInRun % 2 === 0 ? $pipSize : -$pipSize)), $digits);
                    }
                } else {
                    $pull = ($targetEnd - $o) * 0.35;
                    $dirSign = ($nextRand() >= 0.45 ? 1.0 : -1.0);
                    $bodyMag = max($pipSize, $microStep * (0.35 + 0.65 * $nextRand()));
                    $cl = round(max($pipSize, $o + $pull + ($dirSign * $bodyMag)), $digits);
                    if ($k === $end - 1 && abs($cl - $targetEnd) < ($pipSize * 0.5)) {
                        $cl = round(max($pipSize, $targetEnd + ($dirSign * max($pipSize, $microStep * 0.5))), $digits);
                    }
                }
                $wickUp = max($pipSize, $microStep * (0.25 + 0.55 * $nextRand()));
                $wickDn = max($pipSize, $microStep * (0.25 + 0.55 * $nextRand()));
                $out[$k]['open'] = $o;
                $out[$k]['close'] = $cl;
                $out[$k]['high'] = round(max($o, $cl) + $wickUp, $digits);
                $out[$k]['low'] = round(max($pipSize, min($o, $cl) - $wickDn), $digits);
                $curOpen = $cl;
            }
        }

        return $out;
    }

    public function buildCandleForBucket(string $symbol, string $interval, int $tsMs, int $digits, array $scopeKeys = []): ?array
    {
        $candles = $this->getCandles($symbol, $interval, 2, $digits, $scopeKeys);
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

        $feedSource = (string)($market['feed_source'] ?? 'finnhub');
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
            $summary['recentTicks'] = count($ticks) > 600 ? array_slice($ticks, -600) : $ticks;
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
        if (empty($this->dirtyPrices) && empty($this->dirtyCandles) && empty($this->dirtyAlteredCandles)) {
            return;
        }

        $conn = Database::ensureConnection();

        if (!empty($this->dirtyPrices)) {
            $upd = $conn->prepare("UPDATE cfds_markets SET last_price = ? WHERE symbol = ?");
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

        if (!empty($this->dirtyAlteredCandles)) {
            foreach ($this->dirtyAlteredCandles as $scopeKey => $symMap) {
                foreach ($symMap as $sym => $bucketMap) {
                    $this->persistAlteredCandlesBatch($conn, (string)$scopeKey, (string)$sym, array_values($bucketMap));
                }
            }
            $this->dirtyAlteredCandles = [];
        }
    }

    private function persistCandlesBatch(mysqli $conn, string $symbol, array $candles): void
    {
        if (empty($candles)) return;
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
            $sql = "INSERT INTO cfds_candles (symbol, bucket_ms, open, high, low, close, tick_count)
                    VALUES " . implode(',', $values) . "
                    ON DUPLICATE KEY UPDATE
                        high = GREATEST(high, VALUES(high)),
                        low = LEAST(low, VALUES(low)),
                        close = VALUES(close),
                        tick_count = GREATEST(tick_count, VALUES(tick_count))";
            @$conn->query($sql);
        }
    }

    private function persistAlteredCandlesBatch(mysqli $conn, string $scopeKey, string $symbol, array $candles): void
    {
        if (empty($candles)) return;
        $chunks = array_chunk($candles, 150);
        $escScope = $conn->real_escape_string($scopeKey);
        $escSym = $conn->real_escape_string($symbol);
        foreach ($chunks as $chunk) {
            $values = [];
            foreach ($chunk as $c) {
                $b = (int)$c['time'];
                $o = (float)$c['open'];
                $h = (float)$c['high'];
                $l = (float)$c['low'];
                $cl = (float)$c['close'];
                $tc = (int)($c['tick_count'] ?? 0);
                $values[] = "('{$escScope}', '{$escSym}', {$b}, {$o}, {$h}, {$l}, {$cl}, {$tc})";
            }
            $sql = "INSERT INTO cfds_altered_candles (scope_key, symbol, bucket_ms, open, high, low, close, tick_count)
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
        $deleted = 0;
        foreach (['cfds_candles', 'cfds_altered_candles'] as $tbl) {
            $stmt = $conn->prepare("DELETE FROM {$tbl} WHERE bucket_ms < ?");
            if ($stmt) {
                $stmt->bind_param("s", $cutoffStr);
                $stmt->execute();
                $deleted += max(0, $stmt->affected_rows);
                $stmt->close();
            }
        }
        return $deleted;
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

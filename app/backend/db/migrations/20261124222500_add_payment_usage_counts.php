<?php

use Phinx\Migration\AbstractMigration;

class AddPaymentUsageCounts extends AbstractMigration
{
    public function up()
    {
        if ($this->hasTable('payment_wallets')) {
            $wallets = $this->table('payment_wallets');
            if (!$wallets->hasColumn('usage_count')) {
                $wallets->addColumn('usage_count', 'integer', [
                    'null'    => false,
                    'default' => 0,
                    'after'   => 'pinned_prompt_order',
                ])->update();
            }
        }

        if ($this->hasTable('usd_payment_methods')) {
            $usd = $this->table('usd_payment_methods');
            if (!$usd->hasColumn('usage_count')) {
                $usd->addColumn('usage_count', 'integer', [
                    'null'    => false,
                    'default' => 0,
                    'after'   => 'pinned_prompt_order',
                ])->update();
            }
        }

        if ($this->hasTable('payments')) {
            $usdCounts = [];
            $walletCounts = [];
            $primaryByCoin = [];
            $byCoinNet = [];

            if ($this->hasTable('payment_wallets')) {
                $walletRows = $this->fetchAll("SELECT id, coin, network FROM payment_wallets WHERE sort_order > 0 ORDER BY sort_order ASC");
                foreach ($walletRows as $wr) {
                    $cUp = strtoupper(trim((string)($wr['coin'] ?? '')));
                    $nLo = strtolower(trim((string)($wr['network'] ?? '')));
                    $wId = (int)$wr['id'];
                    if ($cUp === '') {
                        continue;
                    }
                    if (!isset($primaryByCoin[$cUp])) {
                        $primaryByCoin[$cUp] = $wId;
                    }
                    if ($nLo !== '') {
                        $byCoinNet[$cUp][$nLo] = $wId;
                    }
                }
            }

            $payRows = $this->fetchAll("SELECT method, coin, network, bank_name, upi_id FROM payments");
            foreach ($payRows as $pr) {
                $method = strtolower(trim((string)($pr['method'] ?? '')));
                $coin = strtoupper(trim((string)($pr['coin'] ?? '')));
                $network = strtolower(trim((string)($pr['network'] ?? '')));
                $bankName = trim((string)($pr['bank_name'] ?? ''));
                $upiId = trim((string)($pr['upi_id'] ?? ''));

                if ($method === 'crypto' || $method === 'paymento' || ($method === 'withdrawal' && $coin !== '')) {
                    if ($coin !== '') {
                        $targetId = $byCoinNet[$coin][$network] ?? ($primaryByCoin[$coin] ?? null);
                        if ($targetId !== null) {
                            $walletCounts[$targetId] = ($walletCounts[$targetId] ?? 0) + 1;
                        }
                    }
                } elseif ($method === 'bank' || $method === 'bank-transfer' || ($method === 'withdrawal' && $coin === '' && $bankName !== '')) {
                    $usdCounts['bank-transfer'] = ($usdCounts['bank-transfer'] ?? 0) + 1;
                } elseif ($method === 'upi' || ($method === 'withdrawal' && $coin === '' && $upiId !== '')) {
                    $usdCounts['upi'] = ($usdCounts['upi'] ?? 0) + 1;
                } elseif ($method !== '') {
                    $usdCounts[$method] = ($usdCounts[$method] ?? 0) + 1;
                }
            }

            if ($this->hasTable('usd_payment_methods')) {
                $this->execute("UPDATE usd_payment_methods SET usage_count = 0");
                foreach ($usdCounts as $mId => $cnt) {
                    $safeId = preg_replace('/[^a-z0-9_-]/', '', $mId);
                    $safeCnt = (int)$cnt;
                    if ($safeId !== '' && $safeCnt > 0) {
                        $this->execute("UPDATE usd_payment_methods SET usage_count = {$safeCnt} WHERE method_id = '{$safeId}'");
                    }
                }
            }

            if ($this->hasTable('payment_wallets')) {
                $this->execute("UPDATE payment_wallets SET usage_count = 0 WHERE sort_order > 0");
                foreach ($walletCounts as $wId => $cnt) {
                    $safeId = (int)$wId;
                    $safeCnt = (int)$cnt;
                    if ($safeId > 0 && $safeCnt > 0) {
                        $this->execute("UPDATE payment_wallets SET usage_count = {$safeCnt} WHERE id = {$safeId}");
                    }
                }
            }
        }
    }

    public function down()
    {
        if ($this->hasTable('payment_wallets')) {
            $wallets = $this->table('payment_wallets');
            if ($wallets->hasColumn('usage_count')) {
                $wallets->removeColumn('usage_count')->update();
            }
        }

        if ($this->hasTable('usd_payment_methods')) {
            $usd = $this->table('usd_payment_methods');
            if ($usd->hasColumn('usage_count')) {
                $usd->removeColumn('usage_count')->update();
            }
        }
    }
}

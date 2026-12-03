<?php

use Phinx\Migration\AbstractMigration;

class V2CentralWalletAndPaymentSystem extends AbstractMigration
{
    public function up()
    {
        // 1. Central wallet balance on users table
        if ($this->hasTable('users')) {
            $users = $this->table('users');
            if (!$users->hasColumn('wallet_balance')) {
                $users->addColumn('wallet_balance', 'decimal', [
                    'precision' => 15,
                    'scale' => 2,
                    'default' => '0.00',
                    'null' => false,
                    'after' => 'current_account'
                ])->update();
            }
        }

        // 2. Service tag on accounts table ('cfds' | 'options')
        if ($this->hasTable('accounts')) {
            $accounts = $this->table('accounts');
            if (!$accounts->hasColumn('service')) {
                $accounts->addColumn('service', 'enum', [
                    'values' => ['cfds', 'options'],
                    'default' => 'cfds',
                    'null' => false,
                    'after' => 'type'
                ])->update();
            }
        }

        // 3. Extend transactions.trx enum to support internal transfers
        if ($this->hasTable('transactions')) {
            $transactions = $this->table('transactions');
            $transactions->changeColumn('trx', 'enum', [
                'values' => ['buy', 'sell', 'deposit', 'withdraw', 'invest-in', 'invest-out', 'transfer-in', 'transfer-out'],
                'null' => true,
                'default' => null
            ])->update();
        }

        // 4. Extend payments table with network, tx_hash (unique), and gateway_token
        if ($this->hasTable('payments')) {
            $payments = $this->table('payments');
            $changed = false;

            if (!$payments->hasColumn('network')) {
                $payments->addColumn('network', 'string', [
                    'limit' => 100,
                    'null' => true,
                    'default' => null,
                    'after' => 'coin'
                ]);
                $changed = true;
            }
            if (!$payments->hasColumn('gateway_token')) {
                $payments->addColumn('gateway_token', 'string', [
                    'limit' => 255,
                    'null' => true,
                    'default' => null,
                    'after' => 'payment_id'
                ]);
                $changed = true;
            }
            if (!$payments->hasColumn('tx_hash')) {
                $payments->addColumn('tx_hash', 'string', [
                    'limit' => 255,
                    'null' => true,
                    'default' => null,
                    'after' => 'tx_ref'
                ]);
                $changed = true;
            }
            if ($changed) {
                $payments->update();
            }

            if (!$payments->hasIndex(['tx_hash'])) {
                $payments->addIndex(['tx_hash'], ['unique' => true, 'name' => 'idx_payments_tx_hash'])->update();
            }
        }

        // 5. Extend payment_wallets catalog & seed the official 12-coin / 28-network list
        if ($this->hasTable('payment_wallets')) {
            $wallets = $this->table('payment_wallets');
            $walletChanged = false;

            $wallets->changeColumn('address', 'string', [
                'limit' => 255,
                'null' => true,
                'default' => ''
            ])->update();

            $columns = [
                'name'             => ['type' => 'string',  'options' => ['limit' => 100, 'null' => true, 'default' => null, 'after' => 'coin']],
                'is_enabled'       => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 1, 'after' => 'address']],
                'min_amount'       => ['type' => 'decimal', 'options' => ['precision' => 10, 'scale' => 2, 'null' => false, 'default' => '5.00', 'after' => 'is_enabled']],
                'arrival_time'     => ['type' => 'string',  'options' => ['limit' => 50, 'null' => false, 'default' => '5 min', 'after' => 'min_amount']],
                'recommended'      => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0, 'after' => 'arrival_time']],
                'cheapest'         => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0, 'after' => 'recommended']],
                'is_multi_network' => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0, 'after' => 'cheapest']],
                'sort_order'       => ['type' => 'integer', 'options' => ['null' => false, 'default' => 0, 'after' => 'is_multi_network']],
                'paymento_coin'    => ['type' => 'string',  'options' => ['limit' => 50, 'null' => true, 'default' => null, 'after' => 'sort_order']],
            ];

            foreach ($columns as $col => $spec) {
                if (!$wallets->hasColumn($col)) {
                    $wallets->addColumn($col, $spec['type'], $spec['options']);
                    $walletChanged = true;
                }
            }
            if ($walletChanged) {
                $wallets->update();
            }

            // Reset sort_order on any pre-existing rows before seeding catalog
            $this->execute("UPDATE payment_wallets SET sort_order = 0");

            $catalog = [
                // USDT (9 networks)
                ['coin' => 'USDT', 'name' => 'Tether', 'network' => 'Tron',      'min' => 10, 'time' => '1 min',  'rec' => 1, 'cheap' => 0, 'multi' => 1, 'sort' => 1,  'pcoin' => 'USDT_TRC20',   'aliases' => ['tron', 'trc20', 'trc-20']],
                ['coin' => 'USDT', 'name' => 'Tether', 'network' => 'BSC',       'min' => 5,  'time' => '5 min',  'rec' => 1, 'cheap' => 1, 'multi' => 1, 'sort' => 2,  'pcoin' => 'USDT_BEP20',   'aliases' => ['bsc', 'bep20', 'bep-20', 'bnb smart chain']],
                ['coin' => 'USDT', 'name' => 'Tether', 'network' => 'Aptos',     'min' => 5,  'time' => '5 min',  'rec' => 1, 'cheap' => 1, 'multi' => 1, 'sort' => 3,  'pcoin' => null,           'aliases' => ['aptos']],
                ['coin' => 'USDT', 'name' => 'Tether', 'network' => 'Ethereum',  'min' => 20, 'time' => '10 min', 'rec' => 1, 'cheap' => 0, 'multi' => 1, 'sort' => 4,  'pcoin' => 'USDT_ERC20',   'aliases' => ['ethereum', 'erc20', 'erc-20', 'eth']],
                ['coin' => 'USDT', 'name' => 'Tether', 'network' => 'Polygon',   'min' => 5,  'time' => '10 min', 'rec' => 1, 'cheap' => 1, 'multi' => 1, 'sort' => 5,  'pcoin' => 'USDT_POLYGON', 'aliases' => ['polygon', 'matic', 'pol']],
                ['coin' => 'USDT', 'name' => 'Tether', 'network' => 'Solana',    'min' => 5,  'time' => '1 min',  'rec' => 1, 'cheap' => 0, 'multi' => 1, 'sort' => 6,  'pcoin' => 'USDT_SOL',     'aliases' => ['solana', 'sol', 'spl']],
                ['coin' => 'USDT', 'name' => 'Tether', 'network' => 'Avalanche', 'min' => 5,  'time' => '2 min',  'rec' => 1, 'cheap' => 0, 'multi' => 1, 'sort' => 7,  'pcoin' => 'USDT_AVAX',    'aliases' => ['avalanche', 'avax', 'c-chain']],
                ['coin' => 'USDT', 'name' => 'Tether', 'network' => 'Arbitrum',  'min' => 5,  'time' => '5 min',  'rec' => 1, 'cheap' => 1, 'multi' => 1, 'sort' => 8,  'pcoin' => null,           'aliases' => ['arbitrum', 'arb']],
                ['coin' => 'USDT', 'name' => 'Tether', 'network' => 'opBNB',     'min' => 5,  'time' => '2 min',  'rec' => 1, 'cheap' => 0, 'multi' => 1, 'sort' => 9,  'pcoin' => null,           'aliases' => ['opbnb']],

                // USDC (9 networks)
                ['coin' => 'USDC', 'name' => 'USD Coin', 'network' => 'Solana',    'min' => 5,  'time' => '1 min',  'rec' => 1, 'cheap' => 0, 'multi' => 1, 'sort' => 10, 'pcoin' => 'USDC_SOL',     'aliases' => ['solana', 'sol', 'spl']],
                ['coin' => 'USDC', 'name' => 'USD Coin', 'network' => 'Ethereum',  'min' => 20, 'time' => '10 min', 'rec' => 1, 'cheap' => 0, 'multi' => 1, 'sort' => 11, 'pcoin' => 'USDC_ERC20',   'aliases' => ['ethereum', 'erc20', 'erc-20', 'eth']],
                ['coin' => 'USDC', 'name' => 'USD Coin', 'network' => 'BSC',       'min' => 5,  'time' => '10 min', 'rec' => 1, 'cheap' => 1, 'multi' => 1, 'sort' => 12, 'pcoin' => 'USDC_BEP20',   'aliases' => ['bsc', 'bep20', 'bep-20']],
                ['coin' => 'USDC', 'name' => 'USD Coin', 'network' => 'Base',      'min' => 5,  'time' => '10 min', 'rec' => 1, 'cheap' => 0, 'multi' => 1, 'sort' => 13, 'pcoin' => null,           'aliases' => ['base']],
                ['coin' => 'USDC', 'name' => 'USD Coin', 'network' => 'Polygon',   'min' => 5,  'time' => '10 min', 'rec' => 1, 'cheap' => 1, 'multi' => 1, 'sort' => 14, 'pcoin' => 'USDC_POLYGON', 'aliases' => ['polygon', 'matic', 'pol']],
                ['coin' => 'USDC', 'name' => 'USD Coin', 'network' => 'Avalanche', 'min' => 5,  'time' => '2 min',  'rec' => 1, 'cheap' => 0, 'multi' => 1, 'sort' => 15, 'pcoin' => 'USDC_AVAX',    'aliases' => ['avalanche', 'avax', 'c-chain']],
                ['coin' => 'USDC', 'name' => 'USD Coin', 'network' => 'Arbitrum',  'min' => 5,  'time' => '10 min', 'rec' => 1, 'cheap' => 1, 'multi' => 1, 'sort' => 16, 'pcoin' => null,           'aliases' => ['arbitrum', 'arb']],
                ['coin' => 'USDC', 'name' => 'USD Coin', 'network' => 'Aptos',     'min' => 5,  'time' => '5 min',  'rec' => 1, 'cheap' => 1, 'multi' => 1, 'sort' => 17, 'pcoin' => null,           'aliases' => ['aptos']],
                ['coin' => 'USDC', 'name' => 'USD Coin', 'network' => 'Optimism',  'min' => 5,  'time' => '10 min', 'rec' => 1, 'cheap' => 1, 'multi' => 1, 'sort' => 18, 'pcoin' => null,           'aliases' => ['optimism', 'op']],

                // Single-network coins (10 coins)
                ['coin' => 'LTC',  'name' => 'Litecoin',              'network' => 'Litecoin',  'min' => 5,  'time' => '5 min',  'rec' => 0, 'cheap' => 1, 'multi' => 0, 'sort' => 19, 'pcoin' => 'LTC',  'aliases' => ['litecoin', 'ltc']],
                ['coin' => 'BTC',  'name' => 'Bitcoin',               'network' => 'Bitcoin',   'min' => 10, 'time' => '10 min', 'rec' => 0, 'cheap' => 0, 'multi' => 0, 'sort' => 20, 'pcoin' => 'BTC',  'aliases' => ['bitcoin', 'btc']],
                ['coin' => 'SOL',  'name' => 'Solana',                'network' => 'Solana',    'min' => 5,  'time' => '1 min',  'rec' => 0, 'cheap' => 1, 'multi' => 0, 'sort' => 21, 'pcoin' => 'SOL',  'aliases' => ['solana', 'sol']],
                ['coin' => 'TRX',  'name' => 'TRX',                   'network' => 'Tron',      'min' => 5,  'time' => '1 min',  'rec' => 0, 'cheap' => 0, 'multi' => 0, 'sort' => 22, 'pcoin' => 'TRX',  'aliases' => ['tron', 'trx', 'trc20']],
                ['coin' => 'ETH',  'name' => 'Ethereum',              'network' => 'Ethereum',  'min' => 20, 'time' => '10 min', 'rec' => 0, 'cheap' => 0, 'multi' => 0, 'sort' => 23, 'pcoin' => 'ETH',  'aliases' => ['ethereum', 'eth', 'erc20']],
                ['coin' => 'BNB',  'name' => 'BNB',                   'network' => 'BSC',       'min' => 5,  'time' => '5 min',  'rec' => 0, 'cheap' => 0, 'multi' => 0, 'sort' => 24, 'pcoin' => 'BNB',  'aliases' => ['bsc', 'bnb', 'bep20']],
                ['coin' => 'DOGE', 'name' => 'Dogecoin',              'network' => 'Dogecoin',  'min' => 5,  'time' => '5 min',  'rec' => 0, 'cheap' => 1, 'multi' => 0, 'sort' => 25, 'pcoin' => 'DOGE', 'aliases' => ['dogecoin', 'doge']],
                ['coin' => 'ADA',  'name' => 'Cardano',               'network' => 'Cardano',   'min' => 5,  'time' => '5 min',  'rec' => 0, 'cheap' => 1, 'multi' => 0, 'sort' => 26, 'pcoin' => null,   'aliases' => ['cardano', 'ada']],
                ['coin' => 'AVAX', 'name' => 'Avalanche C-Chain',     'network' => 'Avalanche', 'min' => 5,  'time' => '2 min',  'rec' => 0, 'cheap' => 0, 'multi' => 0, 'sort' => 27, 'pcoin' => 'AVAX', 'aliases' => ['avalanche', 'avax', 'c-chain', 'avalanche c-chain']],
                ['coin' => 'POL',  'name' => 'POL (Polygon Network)', 'network' => 'Polygon',   'min' => 5,  'time' => '5 min',  'rec' => 0, 'cheap' => 0, 'multi' => 0, 'sort' => 28, 'pcoin' => 'POL',  'aliases' => ['polygon', 'pol', 'matic']],
            ];

            $existingRows = $this->fetchAll("SELECT id, coin, network, address FROM payment_wallets");
            $usedIds = [];

            foreach ($catalog as $entry) {
                $matched = null;
                foreach ($existingRows as $row) {
                    if (in_array($row['id'], $usedIds, true)) {
                        continue;
                    }
                    $rowCoin = strtoupper(trim((string)$row['coin']));
                    $rowNet = strtolower(trim((string)$row['network']));
                    if ($rowCoin === $entry['coin'] && (in_array($rowNet, $entry['aliases'], true) || $rowNet === strtolower($entry['network']))) {
                        $matched = $row;
                        $usedIds[] = $row['id'];
                        break;
                    }
                }

                $coinSql = addslashes($entry['coin']);
                $nameSql = addslashes($entry['name']);
                $netSql = addslashes($entry['network']);
                $minSql = number_format((float)$entry['min'], 2, '.', '');
                $timeSql = addslashes($entry['time']);
                $recSql = (int)$entry['rec'];
                $cheapSql = (int)$entry['cheap'];
                $multiSql = (int)$entry['multi'];
                $sortSql = (int)$entry['sort'];
                $pcoinSql = $entry['pcoin'] !== null ? "'" . addslashes($entry['pcoin']) . "'" : "NULL";

                if ($matched) {
                    $idInt = (int)$matched['id'];
                    $this->execute("
                        UPDATE payment_wallets
                        SET coin = '{$coinSql}',
                            name = '{$nameSql}',
                            network = '{$netSql}',
                            min_amount = '{$minSql}',
                            arrival_time = '{$timeSql}',
                            recommended = {$recSql},
                            cheapest = {$cheapSql},
                            is_multi_network = {$multiSql},
                            sort_order = {$sortSql},
                            paymento_coin = {$pcoinSql}
                        WHERE id = {$idInt}
                    ");
                } else {
                    $this->execute("
                        INSERT INTO payment_wallets
                            (coin, name, network, address, is_enabled, min_amount, arrival_time, recommended, cheapest, is_multi_network, sort_order, paymento_coin)
                        VALUES
                            ('{$coinSql}', '{$nameSql}', '{$netSql}', '', 1, '{$minSql}', '{$timeSql}', {$recSql}, {$cheapSql}, {$multiSql}, {$sortSql}, {$pcoinSql})
                    ");
                }
            }

            // Disable any leftover legacy non-catalog rows so they never leak into the official 28 catalog
            $this->execute("UPDATE payment_wallets SET is_enabled = 0 WHERE sort_order = 0");
        }

        // 6. Add crypto_payment_system setting ('manual' | 'paymento') to platform table
        if ($this->hasTable('platform')) {
            $exists = $this->fetchRow("SELECT `key` FROM platform WHERE `key` = 'crypto_payment_system'");
            if (!$exists) {
                $this->execute("INSERT INTO platform (`key`, `value`) VALUES ('crypto_payment_system', 'manual')");
            }
        }
    }

    public function down()
    {
        if ($this->hasTable('platform')) {
            $this->execute("DELETE FROM platform WHERE `key` = 'crypto_payment_system'");
        }
        if ($this->hasTable('users') && $this->table('users')->hasColumn('wallet_balance')) {
            $this->table('users')->removeColumn('wallet_balance')->update();
        }
        if ($this->hasTable('accounts') && $this->table('accounts')->hasColumn('service')) {
            $this->table('accounts')->removeColumn('service')->update();
        }
    }
}

<?php

use Phinx\Migration\AbstractMigration;

class AddUsdPaymentsAndPinnedMethods extends AbstractMigration
{
    public function up()
    {
        if ($this->hasTable('payment_wallets')) {
            $wallets = $this->table('payment_wallets');
            $changed = false;

            $columns = [
                'pinned_portfolio'       => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0, 'after' => 'sort_order']],
                'pinned_payment_prompt'  => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0, 'after' => 'pinned_portfolio']],
                'pinned_portfolio_order' => ['type' => 'integer', 'options' => ['null' => false, 'default' => 0, 'after' => 'pinned_payment_prompt']],
                'pinned_prompt_order'    => ['type' => 'integer', 'options' => ['null' => false, 'default' => 0, 'after' => 'pinned_portfolio_order']],
            ];

            foreach ($columns as $col => $spec) {
                if (!$wallets->hasColumn($col)) {
                    $wallets->addColumn($col, $spec['type'], $spec['options']);
                    $changed = true;
                }
            }

            if ($changed) {
                $wallets->update();
            }

            $this->execute("
                UPDATE payment_wallets
                SET pinned_portfolio = 1,
                    pinned_portfolio_order = 1,
                    pinned_payment_prompt = 1,
                    pinned_prompt_order = 1
                WHERE UPPER(coin) = 'USDT' AND sort_order > 0
            ");
            $this->execute("
                UPDATE payment_wallets
                SET pinned_portfolio = 1,
                    pinned_portfolio_order = 2,
                    pinned_payment_prompt = 1,
                    pinned_prompt_order = 2
                WHERE UPPER(coin) = 'USDC' AND sort_order > 0
            ");
        }

        if (!$this->hasTable('usd_payment_methods')) {
            $usdMethods = $this->table('usd_payment_methods');
            $usdMethods
                ->addColumn('method_id', 'string', ['limit' => 50, 'null' => false])
                ->addColumn('name', 'string', ['limit' => 100, 'null' => false])
                ->addColumn('deposit_enabled', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('withdraw_enabled', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('supports_withdraw', 'boolean', ['null' => false, 'default' => 1])
                ->addColumn('pinned_portfolio', 'boolean', ['null' => false, 'default' => 0])
                ->addColumn('pinned_payment_prompt', 'boolean', ['null' => false, 'default' => 0])
                ->addColumn('pinned_portfolio_order', 'integer', ['null' => false, 'default' => 0])
                ->addColumn('pinned_prompt_order', 'integer', ['null' => false, 'default' => 0])
                ->addColumn('sort_order', 'integer', ['null' => false, 'default' => 0])
                ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null])
                ->addIndex(['method_id'], ['unique' => true, 'name' => 'idx_usd_payment_methods_method_id'])
                ->create();

            $now = gmdate('Y-m-d H:i:s');
            $this->execute("
                INSERT IGNORE INTO usd_payment_methods
                    (method_id, name, deposit_enabled, withdraw_enabled, supports_withdraw, pinned_portfolio, pinned_payment_prompt, pinned_portfolio_order, pinned_prompt_order, sort_order, updated_at)
                VALUES
                    ('bank-transfer', 'Bank Transfer', 1, 1, 1, 1, 0, 4, 0, 1, '{$now}'),
                    ('paypal', 'PayPal', 1, 1, 1, 0, 0, 0, 0, 2, '{$now}'),
                    ('upi', 'UPI', 1, 1, 1, 1, 0, 3, 0, 3, '{$now}'),
                    ('card', 'Credit and Debit Cards', 1, 1, 1, 0, 0, 0, 0, 4, '{$now}'),
                    ('airtm', 'AirTM', 1, 1, 1, 0, 0, 0, 0, 5, '{$now}'),
                    ('skrill', 'Skrill', 1, 1, 1, 0, 0, 0, 0, 6, '{$now}'),
                    ('skrill1tap', 'Skrill 1-Tap', 1, 0, 0, 0, 0, 0, 0, 7, '{$now}'),
                    ('neteller', 'Neteller', 1, 1, 1, 0, 0, 0, 0, 8, '{$now}'),
                    ('jeton', 'JetonBank', 1, 1, 1, 0, 0, 0, 0, 9, '{$now}'),
                    ('pol', 'Polygon (POL)', 1, 1, 1, 0, 0, 0, 0, 10, '{$now}'),
                    ('icashone', 'iCash.One', 1, 1, 1, 0, 0, 0, 0, 11, '{$now}'),
                    ('voucherry', 'Voucherry', 1, 1, 1, 0, 0, 0, 0, 12, '{$now}'),
                    ('paystack', 'Paystack', 1, 1, 1, 0, 0, 0, 0, 13, '{$now}')
            ");
        }
    }

    public function down()
    {
        if ($this->hasTable('usd_payment_methods')) {
            $this->table('usd_payment_methods')->drop()->save();
        }

        if ($this->hasTable('payment_wallets')) {
            $wallets = $this->table('payment_wallets');
            $changed = false;
            foreach (['pinned_portfolio', 'pinned_payment_prompt', 'pinned_portfolio_order', 'pinned_prompt_order'] as $col) {
                if ($wallets->hasColumn($col)) {
                    $wallets->removeColumn($col);
                    $changed = true;
                }
            }
            if ($changed) {
                $wallets->update();
            }
        }
    }
}

<?php

use Phinx\Migration\AbstractMigration;

class AddFirstDepositToUsers extends AbstractMigration
{
    public function up()
    {
        if ($this->hasTable('users')) {
            $users = $this->table('users');
            if (!$users->hasColumn('first_deposit')) {
                $users->addColumn('first_deposit', 'enum', [
                    'values'  => ['yes', 'no'],
                    'default' => 'no',
                    'null'    => false,
                    'after'   => 'wallet_balance',
                ])->update();
            }

            $this->execute("
                UPDATE users u
                SET u.first_deposit = 'yes'
                WHERE COALESCE(u.wallet_balance, 0) > 0
                   OR EXISTS (
                       SELECT 1 FROM payments p
                       WHERE p.user_id = u.id
                         AND p.type = 'credit'
                         AND p.status = 'success'
                         AND p.method NOT IN ('transfer_in', 'transfer_out')
                   )
                   OR EXISTS (
                       SELECT 1 FROM accounts a
                       WHERE a.user_id = u.id
                         AND a.type = 'real'
                         AND a.first_deposit = 'yes'
                   )
            ");
        }
    }

    public function down()
    {
        if ($this->hasTable('users')) {
            $users = $this->table('users');
            if ($users->hasColumn('first_deposit')) {
                $users->removeColumn('first_deposit')->update();
            }
        }
    }
}

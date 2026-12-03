<?php

use Phinx\Migration\AbstractMigration;

class CreatePasskeysTables extends AbstractMigration
{
    public function change()
    {
        if (!$this->hasTable('user_passkeys')) {
            $this->table('user_passkeys')
                ->addColumn('user_id', 'integer', ['null' => false])
                ->addColumn('credential_id', 'string', ['limit' => 512, 'null' => false])
                ->addColumn('public_key', 'text', ['null' => false])
                ->addColumn('alg', 'integer', ['default' => -7, 'null' => false])
                ->addColumn('sign_count', 'integer', ['signed' => false, 'default' => 0, 'null' => false])
                ->addColumn('transports', 'string', ['limit' => 255, 'null' => true, 'default' => null])
                ->addColumn('device_name', 'string', ['limit' => 255, 'null' => true, 'default' => 'Passkey'])
                ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                ->addColumn('last_used_at', 'timestamp', ['null' => true, 'default' => null])
                ->addIndex(['user_id'])
                ->addIndex(['credential_id'], ['unique' => true])
                ->create();
        }

        if (!$this->hasTable('passkey_challenges')) {
            $this->table('passkey_challenges')
                ->addColumn('challenge', 'string', ['limit' => 255, 'null' => false])
                ->addColumn('user_id', 'integer', ['null' => true, 'default' => null])
                ->addColumn('email', 'string', ['limit' => 255, 'null' => true, 'default' => null])
                ->addColumn('type', 'enum', ['values' => ['register', 'login'], 'null' => false])
                ->addColumn('expires_at', 'datetime', ['null' => false])
                ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['challenge'], ['unique' => true])
                ->create();
        }
    }
}

<?php

use Phinx\Migration\AbstractMigration;

class CreateCrmSuggestionActivationsTable extends AbstractMigration
{
    public function change()
    {
        $table = $this->table('crm_suggestion_activations');
        $table->addColumn('suggestion_id', 'integer')
              ->addColumn('user_id', 'integer')
              ->addColumn('trade_account_id', 'integer')
              ->addColumn('action', 'enum', ['values' => ['activated', 'pending', 'dismissed', 'expired']])
              ->addColumn('trade_id', 'integer', ['null' => true])
              ->addColumn('activated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
              ->addIndex(['suggestion_id'])
              ->addIndex(['user_id'])
              ->create();
    }
}

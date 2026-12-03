<?php

use Phinx\Migration\AbstractMigration;

class CreateCrmTradeSuggestionsTable extends AbstractMigration
{
    public function change()
    {
        $table = $this->table('crm_trade_suggestions');
        $table->addColumn('suggestion_ref', 'string', ['limit' => 64])
              ->addColumn('created_by', 'integer')
              ->addColumn('target_type', 'enum', ['values' => ['all', 'user', 'tier']])
              ->addColumn('target_value', 'string', ['limit' => 255, 'null' => true])
              ->addColumn('pair', 'string', ['limit' => 20])
              ->addColumn('direction', 'enum', ['values' => ['buy', 'sell']])
              ->addColumn('order_type', 'enum', ['values' => ['market', 'pending'], 'default' => 'market'])
              ->addColumn('entry_price', 'string', ['limit' => 30, 'null' => true])
              ->addColumn('stop_loss', 'string', ['limit' => 30, 'null' => true])
              ->addColumn('take_profit', 'string', ['limit' => 30, 'null' => true])
              ->addColumn('lot', 'string', ['limit' => 20, 'null' => true])
              ->addColumn('admin_note', 'text', ['null' => true])
              ->addColumn('ai_explanation', 'text', ['null' => true])
              ->addColumn('ai_confidence', 'integer', ['null' => true])
              ->addColumn('ai_risk_assessment', 'string', ['limit' => 20, 'null' => true])
              ->addColumn('ai_metadata', 'text', ['null' => true])
              ->addColumn('status', 'enum', ['values' => ['active', 'expired', 'cancelled'], 'default' => 'active'])
              ->addColumn('expires_at', 'datetime', ['null' => true])
              ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
              ->addIndex(['suggestion_ref'], ['unique' => true])
              ->addIndex(['target_type', 'target_value'])
              ->addIndex(['status'])
              ->addIndex(['created_by'])
              ->create();
    }
}

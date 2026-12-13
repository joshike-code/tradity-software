<?php

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

class CreateExtensionsSystem extends AbstractMigration
{
    public function change()
    {
        if (!$this->hasTable('extensions')) {
            $this->table('extensions')
                ->addColumn('slug', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('name', 'string', ['limit' => 120, 'null' => false])
                ->addColumn('description', 'text', ['null' => true, 'default' => null])
                ->addColumn('prompt', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
                ->addColumn('status', 'enum', [
                    'values' => ['draft', 'enabled', 'disabled', 'error'],
                    'null' => false,
                    'default' => 'draft',
                ])
                ->addColumn('frontend_js', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
                ->addColumn('style_css', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
                ->addColumn('backend_php', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
                ->addColumn('version', 'integer', ['null' => false, 'default' => 1])
                ->addColumn('last_error', 'text', ['null' => true, 'default' => null])
                ->addColumn('created_by', 'integer', ['null' => true, 'default' => null])
                ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['slug'], ['unique' => true])
                ->addIndex(['status'])
                ->create();
        }

        if (!$this->hasTable('extension_versions')) {
            $this->table('extension_versions')
                ->addColumn('extension_id', 'integer', ['null' => false])
                ->addColumn('version', 'integer', ['null' => false])
                ->addColumn('prompt', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
                ->addColumn('frontend_js', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
                ->addColumn('style_css', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
                ->addColumn('backend_php', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
                ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['extension_id'])
                ->addIndex(['extension_id', 'version'], ['unique' => true])
                ->create();
        }

        if (!$this->hasTable('ext_storage')) {
            $this->table('ext_storage')
                ->addColumn('extension_slug', 'string', ['limit' => 64, 'null' => false])
                ->addColumn('storage_key', 'string', ['limit' => 120, 'null' => false])
                ->addColumn('storage_value', 'text', ['limit' => MysqlAdapter::TEXT_MEDIUM, 'null' => true, 'default' => null])
                ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['extension_slug', 'storage_key'], ['unique' => true])
                ->create();
        }
    }
}

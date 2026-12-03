<?php

use Phinx\Migration\AbstractMigration;

class CreateChatSystemTables extends AbstractMigration
{
    public function up()
    {
        // 1. Create chat_personas table
        $personas = $this->table('chat_personas');
        $personas->addColumn('name', 'string', ['limit' => 100])
                 ->addColumn('role', 'string', ['limit' => 100])
                 ->addColumn('is_default', 'boolean', ['default' => false])
                 ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                 ->create();

        // 2. Create chat_messages table
        $messages = $this->table('chat_messages');
        $messages->addColumn('user_id', 'integer')
                 ->addColumn('persona_id', 'integer')
                 ->addColumn('sender', 'enum', ['values' => ['user', 'admin']])
                 ->addColumn('message', 'text')
                 ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
                 ->addColumn('is_read', 'boolean', ['default' => false])
                 ->addIndex(['user_id', 'persona_id'])
                 ->addIndex(['created_at'])
                 ->create();

        // 3. Seed default persona
        $this->execute("INSERT INTO chat_personas (name, role, is_default) VALUES ('Sarah', 'Financial Advisor', 1)");
    }

    public function down()
    {
        $this->table('chat_messages')->drop()->save();
        $this->table('chat_personas')->drop()->save();
    }
}

<?php

use Phinx\Migration\AbstractMigration;

class CreateSupportMailSystemTables extends AbstractMigration
{
    public function up()
    {
        if (!$this->hasTable('support_mail_config')) {
            $cfg = $this->table('support_mail_config', ['id' => false, 'primary_key' => ['id']]);
            $cfg->addColumn('id', 'integer', ['signed' => false])
                ->addColumn('support_email', 'string', ['limit' => 190, 'null' => true, 'default' => null])
                ->addColumn('from_name', 'string', ['limit' => 120, 'null' => true, 'default' => null])
                ->addColumn('incoming_protocol', 'enum', ['values' => ['imap', 'pop3'], 'default' => 'imap'])
                ->addColumn('incoming_host', 'string', ['limit' => 190, 'null' => true, 'default' => null])
                ->addColumn('incoming_port', 'integer', ['default' => 993])
                ->addColumn('incoming_encryption', 'enum', ['values' => ['ssl', 'tls', 'none'], 'default' => 'ssl'])
                ->addColumn('incoming_username', 'string', ['limit' => 190, 'null' => true, 'default' => null])
                ->addColumn('incoming_password_enc', 'text', ['null' => true])
                ->addColumn('incoming_folder', 'string', ['limit' => 100, 'default' => 'INBOX'])
                ->addColumn('smtp_host', 'string', ['limit' => 190, 'null' => true, 'default' => null])
                ->addColumn('smtp_port', 'integer', ['default' => 465])
                ->addColumn('smtp_encryption', 'enum', ['values' => ['ssl', 'tls', 'none'], 'default' => 'ssl'])
                ->addColumn('smtp_username', 'string', ['limit' => 190, 'null' => true, 'default' => null])
                ->addColumn('smtp_password_enc', 'text', ['null' => true])
                ->addColumn('smtp_auth', 'boolean', ['default' => 1])
                ->addColumn('anti_spam_enabled', 'boolean', ['default' => 1])
                ->addColumn('ai_spam_enabled', 'boolean', ['default' => 1])
                ->addColumn('sync_enabled', 'boolean', ['default' => 1])
                ->addColumn('last_sync_at', 'datetime', ['null' => true])
                ->addColumn('last_sync_error', 'text', ['null' => true])
                ->addColumn('last_uid', 'biginteger', ['signed' => false, 'default' => 0])
                ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
                ->create();
        }

        if (!$this->hasTable('support_mail_contacts')) {
            $contacts = $this->table('support_mail_contacts');
            $contacts->addColumn('email', 'string', ['limit' => 190])
                ->addColumn('display_name', 'string', ['limit' => 150, 'null' => true])
                ->addColumn('user_id', 'integer', ['null' => true])
                ->addColumn('is_whitelisted', 'boolean', ['default' => 0])
                ->addColumn('is_blocked', 'boolean', ['default' => 0])
                ->addColumn('notes', 'text', ['null' => true])
                ->addColumn('linked_by_admin_id', 'integer', ['null' => true])
                ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
                ->addColumn('updated_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['email'], ['unique' => true, 'name' => 'uniq_sm_contact_email'])
                ->addIndex(['user_id'], ['name' => 'idx_sm_contact_user'])
                ->create();
        }

        if (!$this->hasTable('support_mail_messages')) {
            $msgs = $this->table('support_mail_messages', ['id' => false, 'primary_key' => ['id']]);
            $msgs->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
                ->addColumn('folder', 'enum', ['values' => ['inbox', 'sent', 'spam', 'trash'], 'default' => 'inbox'])
                ->addColumn('direction', 'enum', ['values' => ['inbound', 'outbound'], 'default' => 'inbound'])
                ->addColumn('remote_uid', 'string', ['limit' => 128, 'null' => true])
                ->addColumn('message_id_header', 'string', ['limit' => 255, 'null' => true])
                ->addColumn('in_reply_to', 'string', ['limit' => 255, 'null' => true])
                ->addColumn('references_header', 'text', ['null' => true])
                ->addColumn('thread_key', 'string', ['limit' => 190])
                ->addColumn('from_email', 'string', ['limit' => 190])
                ->addColumn('from_name', 'string', ['limit' => 150, 'null' => true])
                ->addColumn('to_email', 'string', ['limit' => 190])
                ->addColumn('to_name', 'string', ['limit' => 150, 'null' => true])
                ->addColumn('reply_to_email', 'string', ['limit' => 190, 'null' => true])
                ->addColumn('subject', 'string', ['limit' => 500, 'default' => '(No Subject)'])
                ->addColumn('snippet', 'string', ['limit' => 300, 'null' => true])
                ->addColumn('body_text', 'text', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM, 'null' => true])
                ->addColumn('body_html', 'text', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::TEXT_MEDIUM, 'null' => true])
                ->addColumn('attachments_json', 'text', ['null' => true])
                ->addColumn('is_read', 'boolean', ['default' => 0])
                ->addColumn('is_starred', 'boolean', ['default' => 0])
                ->addColumn('spam_score', 'integer', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::INT_TINY, 'signed' => false, 'default' => 0])
                ->addColumn('spam_verdict', 'enum', ['values' => ['ham', 'spam', 'whitelisted'], 'default' => 'ham'])
                ->addColumn('spam_reason', 'string', ['limit' => 255, 'null' => true])
                ->addColumn('relevance_topic', 'string', ['limit' => 80, 'null' => true])
                ->addColumn('linked_user_id', 'integer', ['null' => true])
                ->addColumn('suggested_user_id', 'integer', ['null' => true])
                ->addColumn('suggested_match_confidence', 'integer', ['limit' => \Phinx\Db\Adapter\MysqlAdapter::INT_TINY, 'signed' => false, 'default' => 0])
                ->addColumn('suggested_match_reason', 'string', ['limit' => 255, 'null' => true])
                ->addColumn('sent_by_admin_id', 'integer', ['null' => true])
                ->addColumn('in_app_sent', 'boolean', ['default' => 0])
                ->addColumn('telegram_notified', 'boolean', ['default' => 0])
                ->addColumn('mail_date', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
                ->addColumn('created_at', 'datetime', ['default' => 'CURRENT_TIMESTAMP'])
                ->addIndex(['folder', 'is_read', 'mail_date'], ['name' => 'idx_folder_read_date'])
                ->addIndex(['thread_key'], ['name' => 'idx_thread'])
                ->addIndex(['linked_user_id'], ['name' => 'idx_linked_user'])
                ->addIndex(['suggested_user_id'], ['name' => 'idx_suggested_user'])
                ->addIndex(['from_email'], ['name' => 'idx_from_email'])
                ->addIndex(['remote_uid'], ['name' => 'idx_remote_uid'])
                ->create();

            // Prefix index for message_id_header to stay safely under InnoDB index length limits
            $this->execute("ALTER TABLE support_mail_messages ADD INDEX idx_msg_hdr (direction, message_id_header(190))");
        }
    }

    public function down()
    {
        if ($this->hasTable('support_mail_messages')) {
            $this->table('support_mail_messages')->drop()->save();
        }
        if ($this->hasTable('support_mail_contacts')) {
            $this->table('support_mail_contacts')->drop()->save();
        }
        if ($this->hasTable('support_mail_config')) {
            $this->table('support_mail_config')->drop()->save();
        }
    }
}

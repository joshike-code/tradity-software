<?php

use Phinx\Migration\AbstractMigration;

class CreateAdminCopilotTables extends AbstractMigration
{
    public function up()
    {
        if (!$this->hasTable('crm_copilot_conversations')) {
            $this->execute("
                CREATE TABLE crm_copilot_conversations (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    admin_id INT UNSIGNED NOT NULL,
                    title VARCHAR(220) NOT NULL DEFAULT 'New Conversation',
                    last_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_cc_conv_admin_updated (admin_id, updated_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }

        if (!$this->hasTable('crm_copilot_messages')) {
            $this->execute("
                CREATE TABLE crm_copilot_messages (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    conversation_id BIGINT UNSIGNED NOT NULL,
                    role ENUM('user','assistant','system') NOT NULL,
                    content LONGTEXT NOT NULL,
                    tool_traces_json LONGTEXT NULL DEFAULT NULL,
                    mentioned_users_json LONGTEXT NULL DEFAULT NULL,
                    data_tables_json LONGTEXT NULL DEFAULT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_cc_msg_conv_id (conversation_id, id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }

        if (!$this->hasTable('crm_copilot_actions')) {
            $this->execute("
                CREATE TABLE crm_copilot_actions (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    conversation_id BIGINT UNSIGNED NOT NULL,
                    message_id BIGINT UNSIGNED NULL DEFAULT NULL,
                    admin_id INT UNSIGNED NOT NULL,
                    tool_name VARCHAR(100) NOT NULL,
                    category VARCHAR(50) NOT NULL DEFAULT 'general',
                    risk_level ENUM('low','medium','high','destructive') NOT NULL DEFAULT 'medium',
                    title VARCHAR(255) NOT NULL,
                    summary TEXT NOT NULL,
                    required_permission VARCHAR(80) NOT NULL DEFAULT '',
                    arguments_json LONGTEXT NOT NULL,
                    before_json LONGTEXT NULL DEFAULT NULL,
                    changes_json LONGTEXT NULL DEFAULT NULL,
                    editable_fields_json LONGTEXT NULL DEFAULT NULL,
                    status ENUM('pending','executed','failed','cancelled','expired') NOT NULL DEFAULT 'pending',
                    result_json LONGTEXT NULL DEFAULT NULL,
                    error_message TEXT NULL DEFAULT NULL,
                    expires_at DATETIME NOT NULL,
                    executed_at DATETIME NULL DEFAULT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_cc_act_conv_id (conversation_id, id),
                    KEY idx_cc_act_admin_status (admin_id, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        }
    }

    public function down()
    {
        if ($this->hasTable('crm_copilot_actions')) {
            $this->table('crm_copilot_actions')->drop()->save();
        }
        if ($this->hasTable('crm_copilot_messages')) {
            $this->table('crm_copilot_messages')->drop()->save();
        }
        if ($this->hasTable('crm_copilot_conversations')) {
            $this->table('crm_copilot_conversations')->drop()->save();
        }
    }
}

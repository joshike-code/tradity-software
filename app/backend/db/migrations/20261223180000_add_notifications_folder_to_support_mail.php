<?php

use Phinx\Migration\AbstractMigration;

class AddNotificationsFolderToSupportMail extends AbstractMigration
{
    public function up()
    {
        if (!$this->hasTable('support_mail_messages')) {
            return;
        }

        $this->execute(
            "ALTER TABLE support_mail_messages
             MODIFY COLUMN folder ENUM('inbox','notifications','sent','spam','trash') NOT NULL DEFAULT 'inbox'"
        );

        // Move existing automated platform admin notification emails out of inbox/spam into notifications
        $this->execute(
            "UPDATE support_mail_messages
             SET folder = 'notifications',
                 spam_verdict = 'whitelisted',
                 spam_score = 0,
                 spam_reason = 'Platform admin notification',
                 relevance_topic = 'admin_notification',
                 linked_user_id = NULL,
                 suggested_user_id = NULL,
                 suggested_match_confidence = 0,
                 suggested_match_reason = NULL
             WHERE direction = 'inbound'
               AND folder IN ('inbox', 'spam')
               AND (
                   subject REGEXP '\\\\[(success|warning|alert|info)\\\\] .+ - User #[0-9]+'
                   OR subject REGEXP '^\\\\[(LOW|NORMAL|HIGH|URGENT|CRITICAL)\\\\] Support Escalation from Andy AI'
                   OR (
                       body_text LIKE '%Admin Notification =====%'
                       AND (
                           body_text LIKE '%NOTIFICATION TYPE:%'
                           OR body_text LIKE '%This is an automated notification. Do not reply.%'
                       )
                   )
                   OR (
                       body_text LIKE '%Andy (AI Support)%'
                       AND body_text LIKE '%has escalated a conversation requiring human follow-up%'
                   )
               )"
        );
    }

    public function down()
    {
        if (!$this->hasTable('support_mail_messages')) {
            return;
        }

        $this->execute(
            "UPDATE support_mail_messages
             SET folder = 'inbox'
             WHERE folder = 'notifications'"
        );

        $this->execute(
            "ALTER TABLE support_mail_messages
             MODIFY COLUMN folder ENUM('inbox','sent','spam','trash') NOT NULL DEFAULT 'inbox'"
        );
    }
}

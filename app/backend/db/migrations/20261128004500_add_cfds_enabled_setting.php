<?php

use Phinx\Migration\AbstractMigration;

class AddCfdsEnabledSetting extends AbstractMigration
{
    public function up()
    {
        $exists = $this->fetchRow("SELECT `key` FROM platform WHERE `key` = 'cfds_enabled'");
        if (!$exists) {
            $this->execute("INSERT INTO platform (`key`, `value`) VALUES ('cfds_enabled', '0')");
        } else {
            $this->execute("UPDATE platform SET `value` = '0' WHERE `key` = 'cfds_enabled'");
        }
    }

    public function down()
    {
        $this->execute("DELETE FROM platform WHERE `key` = 'cfds_enabled'");
    }
}

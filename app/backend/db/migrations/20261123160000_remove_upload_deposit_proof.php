<?php

use Phinx\Migration\AbstractMigration;

class RemoveUploadDepositProof extends AbstractMigration
{
    public function up()
    {
        $this->execute("DELETE FROM platform WHERE `key` = 'upload_deposit_proof'");
    }

    public function down()
    {
        $exists = $this->fetchRow("SELECT `key` FROM platform WHERE `key` = 'upload_deposit_proof'");
        if (!$exists) {
            $this->execute("INSERT INTO platform (`key`, `value`) VALUES ('upload_deposit_proof', 'disabled')");
        }
    }
}

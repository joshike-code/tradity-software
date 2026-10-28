<?php

use Phinx\Migration\AbstractMigration;

class AddUploadDepositProof extends AbstractMigration
{
    public function up()
    {
        // 1. Add upload_deposit_proof setting to platform table
        $key = 'upload_deposit_proof';
        $value = 'disabled';

        $exists = $this->fetchRow("SELECT * FROM platform WHERE `key` = '$key'");
        if (!$exists) {
            $this->execute("INSERT INTO platform (`key`, `value`) VALUES ('$key', '$value')");
        }

        // 2. Add proof column to payments table
        $payments = $this->table('payments');
        if (!$payments->hasColumn('proof')) {
            $payments
                ->addColumn('proof', 'string', [
                    'limit' => 255,
                    'null' => true,
                    'default' => null,
                    'after' => 'status'
                ])
                ->update();
        }
    }

    public function down()
    {
        $this->execute("DELETE FROM platform WHERE `key` = 'upload_deposit_proof'");

        $payments = $this->table('payments');
        if ($payments->hasColumn('proof')) {
            $payments->removeColumn('proof')->update();
        }
    }
}

<?php

use Phinx\Migration\AbstractMigration;

class UpgradeKycV2Schema extends AbstractMigration
{
    public function up()
    {
        $users = $this->table('users');

        $columns = [
            'country_of_birth' => ['type' => 'string', 'options' => ['limit' => 100, 'null' => true, 'default' => null]],
            'citizenship' => ['type' => 'string', 'options' => ['limit' => 100, 'null' => true, 'default' => null]],
            'account_opening_reason' => ['type' => 'string', 'options' => ['limit' => 100, 'null' => true, 'default' => null]],
            'terms_accepted' => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0]],
            'terms_accepted_at' => ['type' => 'datetime', 'options' => ['null' => true, 'default' => null]],
            'basic_kyc_completed' => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0]],
            'basic_kyc_completed_at' => ['type' => 'datetime', 'options' => ['null' => true, 'default' => null]],

            'poi_country' => ['type' => 'string', 'options' => ['limit' => 100, 'null' => true, 'default' => null]],
            'poi_type' => ['type' => 'string', 'options' => ['limit' => 100, 'null' => true, 'default' => null]],
            'poi_front_image' => ['type' => 'string', 'options' => ['limit' => 255, 'null' => true, 'default' => null]],
            'poi_back_image' => ['type' => 'string', 'options' => ['limit' => 255, 'null' => true, 'default' => null]],
            'poi_selfie_image' => ['type' => 'string', 'options' => ['limit' => 255, 'null' => true, 'default' => null]],
            'poi_status' => ['type' => 'enum', 'options' => ['values' => ['unverified', 'reverification', 'verified'], 'null' => false, 'default' => 'unverified']],
            'poi_submitted_at' => ['type' => 'datetime', 'options' => ['null' => true, 'default' => null]],
            'poi_reject_reason' => ['type' => 'text', 'options' => ['null' => true, 'default' => null]],

            'poa_method' => ['type' => 'string', 'options' => ['limit' => 50, 'null' => true, 'default' => null]],
            'poa_address' => ['type' => 'text', 'options' => ['null' => true, 'default' => null]],
            'poa_latitude' => ['type' => 'string', 'options' => ['limit' => 50, 'null' => true, 'default' => null]],
            'poa_longitude' => ['type' => 'string', 'options' => ['limit' => 50, 'null' => true, 'default' => null]],
            'poa_status' => ['type' => 'enum', 'options' => ['values' => ['unverified', 'reverification', 'verified'], 'null' => false, 'default' => 'unverified']],
            'poa_submitted_at' => ['type' => 'datetime', 'options' => ['null' => true, 'default' => null]],
            'poa_reject_reason' => ['type' => 'text', 'options' => ['null' => true, 'default' => null]],

            'occupation' => ['type' => 'string', 'options' => ['limit' => 150, 'null' => true, 'default' => null]],
            'industry' => ['type' => 'string', 'options' => ['limit' => 150, 'null' => true, 'default' => null]],
            'source_of_funds' => ['type' => 'string', 'options' => ['limit' => 150, 'null' => true, 'default' => null]],
            'source_of_wealth' => ['type' => 'string', 'options' => ['limit' => 150, 'null' => true, 'default' => null]],
            'annual_investment' => ['type' => 'string', 'options' => ['limit' => 100, 'null' => true, 'default' => null]],
            'financial_assessment_completed' => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0]],

            'has_tax' => ['type' => 'string', 'options' => ['limit' => 10, 'null' => true, 'default' => null]],
            'no_tin_reason' => ['type' => 'string', 'options' => ['limit' => 100, 'null' => true, 'default' => null]],
            'tax_info_filled' => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0]],
            'tax_info_required' => ['type' => 'boolean', 'options' => ['null' => false, 'default' => 0]],
            'tax_info_requested_at' => ['type' => 'datetime', 'options' => ['null' => true, 'default' => null]],
        ];

        $needsSave = false;
        foreach ($columns as $name => $spec) {
            if (!$users->hasColumn($name)) {
                $users->addColumn($name, $spec['type'], $spec['options']);
                $needsSave = true;
            }
        }
        if ($needsSave) {
            $users->update();
        }

        // Non-destructive backfill of shared fields
        if ($users->hasColumn('dob_place')) {
            $this->execute("UPDATE users SET country_of_birth = dob_place WHERE (country_of_birth IS NULL OR country_of_birth = '') AND dob_place IS NOT NULL AND dob_place != ''");
        }
        if ($users->hasColumn('tax_country') && $users->hasColumn('tax_id')) {
            $this->execute("UPDATE users SET has_tax = 'yes', tax_info_filled = 1 WHERE tax_info_filled = 0 AND tax_country IS NOT NULL AND tax_country != '' AND tax_id IS NOT NULL AND tax_id != ''");
        }
        $this->execute("UPDATE users SET basic_kyc_completed = 1 WHERE basic_kyc_completed = 0 AND fname IS NOT NULL AND fname != '' AND lname IS NOT NULL AND lname != '' AND dob IS NOT NULL AND dob != '' AND street IS NOT NULL AND street != '' AND city IS NOT NULL AND city != ''");

        // Upgrade kyc_data rows to v2 config keys
        if ($this->hasTable('kyc_data')) {
            $obsoleteKeys = [
                'personal_details_isRequired',
                'trading_assessment_isRequired',
                'financial_assessment_isRequired',
                'identity_verification_isRequired',
                'income_verification_isRequired',
                'address_verification_isRequired',
                'deposit_requiresKyc',
                'trade_requiresKyc',
                'withdrawal_requiresKyc',
            ];
            $inList = "'" . implode("','", $obsoleteKeys) . "'";
            $this->execute("DELETE FROM kyc_data WHERE `key` IN ($inList)");

            $v2Defaults = [
                'basic_kyc_requires_deposit' => 'false',
                'basic_kyc_requires_trade' => 'true',
                'basic_kyc_requires_withdrawal' => 'true',
                'full_kyc_requires_deposit' => 'false',
                'full_kyc_requires_trade' => 'false',
                'full_kyc_requires_withdrawal' => 'true',
            ];

            foreach ($v2Defaults as $key => $val) {
                $exists = $this->fetchRow("SELECT `key` FROM kyc_data WHERE `key` = '$key'");
                if (!$exists) {
                    $this->execute("INSERT INTO kyc_data (`key`, `value`) VALUES ('$key', '$val')");
                }
            }
        }
    }

    public function down()
    {
        // Non-destructive: retain v2 columns and data
    }
}

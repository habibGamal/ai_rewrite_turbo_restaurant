<?php

namespace Database\Seeders;

use App\Enums\SettingKey;
use App\Models\Setting;
use Illuminate\Database\Seeder;

class NewSettingsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $newSettings = [
            SettingKey::RESTAURANT_NAME->value => SettingKey::RESTAURANT_NAME->defaultValue(),
            SettingKey::RESTAURANT_PRINT_LOGO->value => SettingKey::RESTAURANT_PRINT_LOGO->defaultValue(),
            SettingKey::RESTAURANT_OFFICIAL_LOGO->value => SettingKey::RESTAURANT_OFFICIAL_LOGO->defaultValue(),
            SettingKey::NODE_TYPE->value => SettingKey::NODE_TYPE->defaultValue(),
            SettingKey::MASTER_NODE_LINK->value => SettingKey::MASTER_NODE_LINK->defaultValue(),
            SettingKey::COSTING_METHOD->value => SettingKey::COSTING_METHOD->defaultValue(),
            SettingKey::SHOW_PAYMENT_METHODS_ON_RECEIPT->value => SettingKey::SHOW_PAYMENT_METHODS_ON_RECEIPT->defaultValue(),
            SettingKey::RECEIPT_SHOW_ORDER_WORD->value => SettingKey::RECEIPT_SHOW_ORDER_WORD->defaultValue(),
        ];

        foreach ($newSettings as $key => $value) {
            Setting::firstOrCreate(
                ['key' => $key],
                ['value' => $value]
            );
        }

        $this->command->info('New settings have been seeded successfully.');
    }
}

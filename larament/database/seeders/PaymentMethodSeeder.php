<?php

namespace Database\Seeders;

use App\Models\PaymentMethod;
use App\Modules\BusinessType;
use App\Orders\PaymentMethodCatalog;
use App\Services\FeatureService;
use Illuminate\Database\Seeder;

class PaymentMethodSeeder extends Seeder
{
    public function run(): void
    {
        self::seedForBusinessType(app(FeatureService::class)->businessType(), pruneUnusedTalabat: false);
    }

    public static function seedForBusinessType(BusinessType $type, bool $pruneUnusedTalabat = true): void
    {
        $cash = PaymentMethod::query()->firstOrCreate(
            ['code' => PaymentMethod::CODE_CASH],
            [
                'label' => 'كاش',
                'sort_order' => 1,
                'is_active' => true,
                'is_protected' => true,
            ],
        );

        if (! $cash->is_protected || ! $cash->is_active) {
            $cash->forceFill([
                'is_protected' => true,
                'is_active' => true,
            ])->save();
        }

        $card = PaymentMethod::query()->firstOrCreate(
            ['code' => PaymentMethod::CODE_CARD],
            [
                'label' => 'فيزا',
                'sort_order' => 2,
                'is_active' => true,
                'is_protected' => true,
            ],
        );

        if (! $card->is_protected || ! $card->is_active) {
            $card->forceFill([
                'is_protected' => true,
                'is_active' => true,
            ])->save();
        }

        $needsTalabat = $type === BusinessType::RESTAURANT
            || PaymentMethod::codeHasHistoricalUsage(PaymentMethod::CODE_TALABAT_CARD);

        if ($needsTalabat) {
            PaymentMethod::query()->firstOrCreate(
                ['code' => PaymentMethod::CODE_TALABAT_CARD],
                [
                    'label' => 'فيزا طلبات',
                    'sort_order' => 3,
                    'is_active' => true,
                    'is_protected' => false,
                ],
            );
        } elseif ($pruneUnusedTalabat) {
            $talabat = PaymentMethod::query()->where('code', PaymentMethod::CODE_TALABAT_CARD)->first();

            if ($talabat instanceof PaymentMethod && $talabat->canBeDeleted()) {
                $talabat->delete();
            }
        }

        app(PaymentMethodCatalog::class)->flush();
    }
}

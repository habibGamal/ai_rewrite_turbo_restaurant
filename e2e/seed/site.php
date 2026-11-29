<?php

/**
 * Links the website's e2e tenant to the POS and adds richer e2e fixtures.
 * Run inside the site container after the tenant exists, is migrated and has
 * E2eSeeder fixtures:
 *   php /e2e-seed/site.php
 * Env: E2E_WEB_API_KEY, E2E_POS_URL, E2E_TENANT_DOMAINS (comma list),
 *      E2E_PAYMOB_* (optional; Paymob test credentials).
 */
declare(strict_types=1);

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Enums\SettingKey;
use App\Models\Tenant;
use App\Models\User;
use App\Plugins\CatalogProducts\src\Models\Category;
use App\Plugins\CatalogProducts\src\Models\ExtraOption;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CatalogProducts\src\Models\Section;
use App\Plugins\ComboPackages\src\Models\Package;
use App\Plugins\CouponsPromotions\src\Models\Coupon;
use App\Plugins\LocationsDelivery\src\Models\Address;
use App\Plugins\LocationsDelivery\src\Models\Area;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\LocationsDelivery\src\Models\Governorate;
use App\Plugins\OrderManagement\src\Settings\OrderSettingKey;
use App\Plugins\PaymentProcessing\src\Settings\PaymentSettingKey;
use App\Plugins\PosIntegration\src\Models\ProductPosMapping;
use App\Plugins\PosIntegration\src\Settings\PosSettingKey;
use App\Plugins\StoreSettings\src\Services\SettingService;
use Illuminate\Support\Facades\DB;

if (config('database.connections.mysql.database') !== 'site_e2e' || DB::connection('mysql')->getDatabaseName() !== 'site_e2e') {
    fwrite(STDERR, "Refusing to seed: central database is not site_e2e\n");
    exit(2);
}

$tenant = Tenant::find('e2e');
if (! $tenant) {
    fwrite(STDERR, "Tenant e2e does not exist\n");
    exit(2);
}

foreach (array_filter(array_map('trim', explode(',', (string) getenv('E2E_TENANT_DOMAINS')))) as $domain) {
    $tenant->domains()->firstOrCreate(['domain' => $domain]);
}

$summary = [];

$tenant->run(function () use (&$summary, $tenant): void {
    $apiKey = (string) getenv('E2E_WEB_API_KEY');
    $posUrl = (string) getenv('E2E_POS_URL');
    $settings = app(SettingService::class);

    // Every branch of the e2e tenant points at the dockerised POS.
    $mainBranch = Branch::where('name', 'E2E Main Branch')->firstOrFail();
    $mainBranch->forceFill(['link' => $posUrl, 'pos_api_key' => $apiKey, 'is_active' => true])->save();

    $secondBranch = Branch::updateOrCreate(['name' => 'E2E Second Branch'], [
        'link' => $posUrl,
        'pos_api_key' => $apiKey,
        'is_active' => true,
    ]);

    $governorate = Governorate::where('name', 'E2E Cairo')->firstOrFail();
    $downtownArea = Area::where('name', 'E2E Downtown')->firstOrFail();
    $nasrCityArea = Area::updateOrCreate(['name' => 'E2E Nasr City'], [
        'name_ar' => 'مدينة نصر',
        'governorate_id' => $governorate->id,
        'branch_id' => $secondBranch->id,
        'shipping_cost' => 30,
        'is_active' => true,
        'sort_order' => 2,
    ]);

    $customer = User::where('email', 'admin@example.com')->firstOrFail();
    $mainAddress = Address::where('user_id', $customer->id)->where('area_id', $downtownArea->id)->firstOrFail();
    $secondAddress = Address::updateOrCreate(['user_id' => $customer->id, 'street' => 'E2E Nasr City Street'], [
        'area_id' => $nasrCityArea->id,
        'phone_number' => '01098765432',
        'building' => '12',
        'floor' => '3',
        'apartment' => '7',
        'is_default' => false,
    ]);

    $settings->set(PosSettingKey::PRODUCTS_REPO_LINK->value, $posUrl);
    $settings->set(PosSettingKey::PRODUCTS_REPO_API_KEY->value, $apiKey);

    // Deterministic baseline store/order/payment settings for Phase 2 scenarios (O3, O4, O7, P5).
    $settings->set(SettingKey::WORK_TIMES->value, []);
    $settings->set(SettingKey::ACCEPT_ORDERS_AFTER_WORK_TIMES->value, true);
    $settings->set(PaymentSettingKey::COD_FEE->value, 0);
    $settings->set(OrderSettingKey::SIMPLIFIED_ADDRESS_ENABLED->value, false);
    DB::connection('mysql')
        ->table('tenant_plugins')
        ->where('tenant_id', 'e2e')
        ->where('plugin_id', 'guest-checkout')
        ->update(['status' => 'active']);

    // Base product mappings for E2eSeeder products 5 (weighted), 15, 16.
    $simpleCoffee = Product::with(['variants', 'weightOption.values'])->findOrFail(5);
    $espresso = Product::findOrFail(15);
    $latte = Product::findOrFail(16);

    foreach ([5 => 'E2E-SIMPLE-COFFEE', 15 => 'E2E-ESPRESSO', 16 => 'E2E-LATTE'] as $productId => $ref) {
        ProductPosMapping::updateOrCreate(
            ['product_id' => $productId, 'variant_id' => null, 'extra_option_item_id' => null, 'branch_id' => null],
            ['pos_item_id' => $ref],
        );
    }

    // Extras on product 5: map "Extra milk" to POS ref; leave "Gensing 1 g" unmapped.
    $extrasGroup = ExtraOption::where('name', 'E2E Extras')->firstOrFail();
    $extraMilk = $extrasGroup->items()->where('name', 'Extra milk')->firstOrFail();
    $gensing = $extrasGroup->items()->where('name', 'Gensing 1 g')->firstOrFail();

    ProductPosMapping::updateOrCreate(
        ['product_id' => null, 'variant_id' => null, 'extra_option_item_id' => $extraMilk->id, 'branch_id' => null],
        ['pos_item_id' => 'E2E-EXTRA-MILK'],
    );
    ProductPosMapping::where('extra_option_item_id', $gensing->id)->delete();

    // Variant product: "E2E Juice" with Small (no variant mapping -> falls back to E2E-JUICE)
    // and Large (mapped to E2E-JUICE-L).
    $juicesCategory = Category::updateOrCreate(['name' => 'E2E Juices'], ['is_active' => true, 'sort_order' => 4]);
    $juice = Product::updateOrCreate(['name' => 'E2E Juice'], [
        'name_ar' => 'عصير اختبار',
        'description' => 'E2E juice with Small and Large variants',
        'image' => '/images/placeholder-food.svg',
        'base_price' => 40,
        'category_id' => $juicesCategory->id,
        'extra_option_id' => $extrasGroup->id,
        'is_active' => true,
        'sell_by_weight' => false,
    ]);
    $section = Section::where('title', 'E2E Featured')->first();
    if ($section) {
        $section->products()->syncWithoutDetaching([$juice->id => ['sort_order' => 4]]);
    }

    $smallVariant = $juice->variants()->updateOrCreate(['name' => 'Small'], [
        'name_ar' => 'صغير',
        'price' => 40,
        'is_available' => true,
        'sort_order' => 1,
    ]);
    $largeVariant = $juice->variants()->updateOrCreate(['name' => 'Large'], [
        'name_ar' => 'كبير',
        'price' => 60,
        'is_available' => true,
        'sort_order' => 2,
    ]);

    ProductPosMapping::updateOrCreate(
        ['product_id' => $juice->id, 'variant_id' => null, 'extra_option_item_id' => null, 'branch_id' => null],
        ['pos_item_id' => 'E2E-JUICE'],
    );
    ProductPosMapping::updateOrCreate(
        ['product_id' => $juice->id, 'variant_id' => $largeVariant->id, 'extra_option_item_id' => null, 'branch_id' => null],
        ['pos_item_id' => 'E2E-JUICE-L'],
    );
    ProductPosMapping::where('product_id', $juice->id)->where('variant_id', $smallVariant->id)->delete();

    // Cheap product (< 20 EGP) for fixed-coupon floor-at-zero checks (P2).
    $water = Product::updateOrCreate(['name' => 'E2E Water'], [
        'name_ar' => 'مياه اختبار',
        'description' => 'Cheap E2E water bottle',
        'image' => '/images/placeholder-food.svg',
        'base_price' => 10,
        'category_id' => $juicesCategory->id,
        'is_active' => true,
        'sell_by_weight' => false,
    ]);
    if ($section) {
        $section->products()->syncWithoutDetaching([$water->id => ['sort_order' => 5]]);
    }
    ProductPosMapping::updateOrCreate(
        ['product_id' => $water->id, 'variant_id' => null, 'extra_option_item_id' => null, 'branch_id' => null],
        ['pos_item_id' => 'E2E-WATER'],
    );

    // Combo/package with one choose_one group and two mapped choices.
    $package = Package::updateOrCreate(['name' => 'E2E Combo'], [
        'name_ar' => 'باقة اختبار',
        'description' => 'E2E combo package with drink choice',
        'description_ar' => 'باقة اختبار مع اختيار المشروب',
        'image' => '/images/placeholder-food.svg',
        'price' => 200,
        'allow_coupons' => true,
        'original_price' => 250,
        'is_active' => true,
        'is_featured' => true,
        'sort_order' => 1,
    ]);
    $packageGroup = $package->groups()->updateOrCreate(['name' => 'E2E Drink Choice'], [
        'name_ar' => 'اختيار المشروب',
        'selection_type' => 'choose_one',
        'allow_repeats' => false,
        'min_selections' => 1,
        'max_selections' => 1,
        'sort_order' => 1,
    ]);
    $comboEspresso = $packageGroup->items()->updateOrCreate(['product_id' => $espresso->id], [
        'variant_id' => null,
        'variant_mode' => 'fixed',
        'allow_extras' => false,
        'quantity' => 1,
        'price_adjustment' => 0,
        'is_default' => true,
        'sort_order' => 1,
    ]);
    $comboLatte = $packageGroup->items()->updateOrCreate(['product_id' => $latte->id], [
        'variant_id' => null,
        'variant_mode' => 'fixed',
        'allow_extras' => false,
        'quantity' => 1,
        'price_adjustment' => 0,
        'is_default' => false,
        'sort_order' => 2,
    ]);

    // Coupons
    $espressoCategory = Category::where('name', 'E2E Espresso')->firstOrFail();
    $couponsData = [
        'E2E-PCT10' => [
            'name' => 'E2E 10% Off',
            'description' => '10% off all items',
            'type' => 'percentage',
            'value' => 10,
            'expiry_date' => now()->addYear(),
            'is_active' => true,
            'conditions' => ['applicable_to' => ['type' => 'all']],
        ],
        'E2E-FIX20' => [
            'name' => 'E2E 20 EGP Off',
            'description' => '20 EGP fixed discount',
            'type' => 'fixed',
            'value' => 20,
            'expiry_date' => now()->addYear(),
            'is_active' => true,
            'conditions' => ['applicable_to' => ['type' => 'all']],
        ],
        'E2E-CAT' => [
            'name' => 'E2E Espresso Category Coupon',
            'description' => '15% off E2E Espresso category',
            'type' => 'percentage',
            'value' => 15,
            'expiry_date' => now()->addYear(),
            'is_active' => true,
            'conditions' => [
                'applicable_to' => [
                    'type' => 'categories',
                    'category_ids' => [(int) $espressoCategory->id],
                ],
            ],
        ],
        'E2E-OLD' => [
            'name' => 'E2E Expired Coupon',
            'description' => 'Expired coupon',
            'type' => 'percentage',
            'value' => 10,
            'expiry_date' => now()->subDay(),
            'is_active' => true,
            'conditions' => ['applicable_to' => ['type' => 'all']],
        ],
        'E2E-USED' => [
            'name' => 'E2E Used-Up Coupon',
            'description' => 'Max usage already reached',
            'type' => 'fixed',
            'value' => 10,
            'expiry_date' => now()->addYear(),
            'is_active' => true,
            'max_usage' => 1,
            'usage_count' => 1,
            'conditions' => ['applicable_to' => ['type' => 'all']],
        ],
        'E2E-MIN500' => [
            'name' => 'E2E Min 500 Coupon',
            'description' => 'Requires minimum order subtotal 500 EGP',
            'type' => 'fixed',
            'value' => 50,
            'expiry_date' => now()->addYear(),
            'is_active' => true,
            'conditions' => [
                'applicable_to' => ['type' => 'all'],
                'min_order_total' => 500,
            ],
        ],
    ];
    $coupons = [];
    foreach ($couponsData as $code => $attrs) {
        $usageCount = $attrs['usage_count'] ?? 0;
        $maxUsage = $attrs['max_usage'] ?? null;
        unset($attrs['usage_count'], $attrs['max_usage']);
        $coupon = Coupon::updateOrCreate(['code' => $code], $attrs);
        $coupon->forceFill(['max_usage' => $maxUsage, 'usage_count' => $usageCount])->save();
        $coupons[$code] = [
            'id' => (int) $coupon->id,
            'code' => $coupon->code,
            'type' => $attrs['type'],
            'value' => $attrs['value'],
        ];
    }

    // Paymob test mode, only when credentials were provided in .env.e2e.
    $secret = (string) getenv('E2E_PAYMOB_SECRET_KEY');
    if ($secret !== '') {
        $settings->set(PaymentSettingKey::ONLINE_PAYMENTS_ENABLED->value, true);
        $settings->set(PaymentSettingKey::ACTIVE_PAYMENT_GATEWAY->value, 'paymob');
        $settings->set(PaymentSettingKey::PAYMOB_MODE->value, 'test');
        $settings->set(PaymentSettingKey::PAYMOB_SECRET_KEY->value, $secret);
        $settings->set(PaymentSettingKey::PAYMOB_PUBLIC_KEY->value, (string) getenv('E2E_PAYMOB_PUBLIC_KEY'));
        $settings->set(PaymentSettingKey::PAYMOB_INTEGRATION_IDS->value, (string) getenv('E2E_PAYMOB_INTEGRATION_IDS'));
        $settings->set(PaymentSettingKey::PAYMOB_HMAC_SECRET->value, (string) getenv('E2E_PAYMOB_HMAC_SECRET'));
    }

    $summary = [
        'tenant' => 'e2e',
        'domains' => $tenant->domains()->pluck('domain')->values()->all(),
        'products' => [
            'simple_coffee' => [
                'id' => (int) $simpleCoffee->id,
                'name' => $simpleCoffee->name,
                'pos_ref' => 'E2E-SIMPLE-COFFEE',
                'sell_by_weight' => true,
                'variants' => $simpleCoffee->variants
                    ->mapWithKeys(fn ($v): array => [$v->name => ['id' => (int) $v->id, 'name' => $v->name, 'price' => (float) $v->price]])
                    ->all(),
                'weight_options' => $simpleCoffee->weightOption
                    ? $simpleCoffee->weightOption->values
                        ->mapWithKeys(fn ($wv): array => [(string) $wv->value => ['id' => (int) $wv->id, 'value' => (float) $wv->value, 'label' => $wv->label]])
                        ->all()
                    : [],
            ],
            'espresso' => [
                'id' => (int) $espresso->id,
                'name' => $espresso->name,
                'pos_ref' => 'E2E-ESPRESSO',
                'category_id' => (int) $espressoCategory->id,
            ],
            'latte' => [
                'id' => (int) $latte->id,
                'name' => $latte->name,
                'pos_ref' => 'E2E-LATTE',
                'category_id' => (int) $espressoCategory->id,
            ],
            'juice' => [
                'id' => (int) $juice->id,
                'name' => $juice->name,
                'pos_ref' => 'E2E-JUICE',
                'category_id' => (int) $juicesCategory->id,
                'extra_option_id' => (int) $extrasGroup->id,
                'variants' => [
                    'small' => ['id' => (int) $smallVariant->id, 'name' => $smallVariant->name, 'pos_ref' => null, 'effective_pos_ref' => 'E2E-JUICE'],
                    'large' => ['id' => (int) $largeVariant->id, 'name' => $largeVariant->name, 'pos_ref' => 'E2E-JUICE-L'],
                ],
            ],
            'water' => [
                'id' => (int) $water->id,
                'name' => $water->name,
                'name_ar' => $water->name_ar,
                'price' => (float) $water->base_price,
                'pos_ref' => 'E2E-WATER',
                'category_id' => (int) $juicesCategory->id,
            ],
        ],
        'guest_checkout' => true,
        'extras' => [
            'extra_milk' => ['id' => (int) $extraMilk->id, 'name' => $extraMilk->name, 'pos_ref' => 'E2E-EXTRA-MILK'],
            'gensing' => ['id' => (int) $gensing->id, 'name' => $gensing->name, 'pos_ref' => null],
        ],
        'package' => [
            'id' => (int) $package->id,
            'name' => $package->name,
            'price' => (float) $package->price,
            'groups' => [
                [
                    'id' => (int) $packageGroup->id,
                    'name' => $packageGroup->name,
                    'items' => [
                        ['id' => (int) $comboEspresso->id, 'product_id' => (int) $espresso->id, 'pos_ref' => 'E2E-ESPRESSO'],
                        ['id' => (int) $comboLatte->id, 'product_id' => (int) $latte->id, 'pos_ref' => 'E2E-LATTE'],
                    ],
                ],
            ],
        ],
        'coupons' => $coupons,
        'branches' => [
            'main' => ['id' => (int) $mainBranch->id, 'name' => $mainBranch->name],
            'second' => ['id' => (int) $secondBranch->id, 'name' => $secondBranch->name],
        ],
        'areas' => [
            'downtown' => ['id' => (int) $downtownArea->id, 'name' => $downtownArea->name, 'branch_id' => (int) $mainBranch->id, 'shipping_cost' => (float) $downtownArea->shipping_cost],
            'nasr_city' => ['id' => (int) $nasrCityArea->id, 'name' => $nasrCityArea->name, 'branch_id' => (int) $secondBranch->id, 'shipping_cost' => (float) $nasrCityArea->shipping_cost],
        ],
        'addresses' => [
            'main' => ['id' => (int) $mainAddress->id, 'area_id' => (int) $downtownArea->id],
            'second' => ['id' => (int) $secondAddress->id, 'area_id' => (int) $nasrCityArea->id],
        ],
    ];
});

echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL;

<?php

use App\Enums\AuditAction;
use App\Enums\OptionalFeature;
use App\Filament\Pages\Settings;
use App\Filament\Pages\TaxRules;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Models\User;
use App\Modules\Module;
use App\Orders\OrderTypeCatalog;
use App\Services\FeatureService;
use App\Services\Tax\TaxRuleResolver;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);

    $this->admin = User::factory()->admin()->create();
    actingAs($this->admin);
});

it('registers navigation next to settings with Arabic labels and slug', function () {
    expect(TaxRules::getSlug())->toBe('tax-rules')
        ->and(TaxRules::getNavigationLabel())->toBe('قواعد الضرائب')
        ->and(TaxRules::getNavigationGroup())->toBe(Settings::getNavigationGroup())
        ->and(TaxRules::getNavigationSort())->toBe(99)
        ->and(TaxRules::canAccess())->toBeTrue();
});

it('returns 404 and hides from navigation when the tax rules feature is off', function () {
    app(FeatureService::class)->disable(OptionalFeature::TAX_RULES);

    expect(TaxRules::canAccess())->toBeFalse();

    $panel = Filament::getPanel('admin');
    $registeredLabels = collect($panel->getNavigation())
        ->flatMap(fn ($group) => $group->getItems())
        ->map(fn (NavigationItem $item): string => $item->getLabel())
        ->all();

    expect($registeredLabels)->not->toContain('قواعد الضرائب');

    get(TaxRules::getUrl())->assertNotFound();
});

it('returns 403 when the user lacks manage_tax_rules permission', function () {
    $viewer = User::factory()->viewer()->create();
    actingAs($viewer);

    expect(TaxRules::canAccess())->toBeFalse();

    get(TaxRules::getUrl())->assertForbidden();
    livewire(TaxRules::class)->assertForbidden();
});

it('does not offer web order types or disabled module order types in the picker or preview', function () {
    $features = app(FeatureService::class);
    $features->setModules([Module::RESTAURANT->value, Module::WEB_ORDERS->value]);
    app(OrderTypeCatalog::class)->flush();

    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();
    $webDelivery = OrderTypeRow::query()->where('code', 'web_delivery')->firstOrFail();
    $webTakeaway = OrderTypeRow::query()->where('code', 'web_takeaway')->firstOrFail();
    $delivery = OrderTypeRow::query()->where('code', 'delivery')->firstOrFail();

    $bakery = Category::factory()->create(['name' => 'مخبوزات']);
    $pastries = Category::factory()->create(['name' => 'معجنات', 'parent_id' => $bakery->id]);

    $component = livewire(TaxRules::class)->assertSuccessful();

    $schema = $component->instance()->form;
    $repeater = $schema->getComponent('rules');
    $childSchema = $repeater->getChildSchema();

    /** @var Select $categorySelect */
    $categorySelect = $childSchema->getComponent('categories');
    /** @var Select $orderTypeSelect */
    $orderTypeSelect = $childSchema->getComponent('order_types');

    expect($categorySelect->getOptions())
        ->toHaveKey($bakery->id, 'مخبوزات')
        ->toHaveKey($pastries->id, 'مخبوزات › معجنات');

    $orderTypeOptions = $orderTypeSelect->getOptions();
    expect($orderTypeOptions)
        ->toHaveKey($dineIn->id, $dineIn->label)
        ->toHaveKey($takeaway->id, $takeaway->label)
        ->not->toHaveKey($webDelivery->id)
        ->not->toHaveKey($webTakeaway->id)
        ->not->toHaveKey($delivery->id);

    $previewOrderTypeIds = array_column($component->instance()->previewMatrix()['orderTypes'], 'id');
    expect($previewOrderTypeIds)
        ->toContain($dineIn->id, $takeaway->id)
        ->not->toContain($webDelivery->id, $webTakeaway->id, $delivery->id);
});

it('creates two rules with category and order type pivots and writes audit entries', function () {
    $bakery = Category::factory()->create(['name' => 'مخبوزات']);
    $pastries = Category::factory()->create(['name' => 'معجنات', 'parent_id' => $bakery->id]);
    $drinks = Category::factory()->create(['name' => 'مشروبات']);

    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();

    livewire(TaxRules::class)
        ->fillForm([
            'rules' => [
                [
                    'name' => 'ضريبة المعجنات',
                    'all_categories' => false,
                    'categories' => [$pastries->id],
                    'order_types' => [$dineIn->id],
                    'rate' => 14,
                    'is_active' => true,
                ],
                [
                    'name' => 'ضريبة عامة',
                    'all_categories' => true,
                    'order_types' => [$takeaway->id],
                    'rate' => 5.5,
                    'is_active' => true,
                ],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $rules = TaxRule::query()->with(['categories', 'orderTypes'])->orderBy('id')->get();
    expect($rules)->toHaveCount(2);

    expect($rules[0]->name)->toBe('ضريبة المعجنات')
        ->and((float) $rules[0]->rate)->toBe(14.0)
        ->and($rules[0]->all_categories)->toBeFalse()
        ->and($rules[0]->is_active)->toBeTrue()
        ->and($rules[0]->categories->pluck('id')->all())->toBe([$pastries->id])
        ->and($rules[0]->orderTypes->pluck('id')->all())->toBe([$dineIn->id]);

    expect($rules[1]->name)->toBe('ضريبة عامة')
        ->and((float) $rules[1]->rate)->toBe(5.5)
        ->and($rules[1]->all_categories)->toBeTrue()
        ->and($rules[1]->categories->pluck('id')->all())->toBe([])
        ->and($rules[1]->orderTypes->pluck('id')->all())->toBe([$takeaway->id]);

    $audits = AuditLog::query()->where('context', 'tax_rule')->orderBy('id')->get();
    expect($audits)->toHaveCount(2)
        ->and($audits[0]->action)->toBe(AuditAction::CREATED)
        ->and($audits[0]->auditable_id)->toBe($rules[0]->id)
        ->and($audits[0]->old_values)->toBeNull()
        ->and($audits[0]->new_values['name'])->toBe('ضريبة المعجنات')
        ->and((float) $audits[0]->new_values['rate'])->toBe(14.0)
        ->and($audits[0]->new_values['category_ids'])->toBe([$pastries->id])
        ->and($audits[0]->new_values['order_type_ids'])->toBe([$dineIn->id])
        ->and($audits[1]->action)->toBe(AuditAction::CREATED)
        ->and($audits[1]->new_values['all_categories'])->toBeTrue();

    expect($drinks)->not->toBeNull();
});

it('refuses conflicting active rules naming each pair and saves nothing', function () {
    $pastries = Category::factory()->create(['name' => 'معجنات']);
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();

    $existing = TaxRule::query()->create([
        'name' => 'قاعدة أصلية',
        'rate' => 10,
        'all_categories' => false,
        'is_active' => true,
    ]);
    $existing->categories()->sync([$pastries->id]);
    $existing->orderTypes()->sync([$dineIn->id]);

    livewire(TaxRules::class)
        ->fillForm([
            'rules' => [
                [
                    'id' => $existing->id,
                    'name' => 'قاعدة معدلة',
                    'all_categories' => false,
                    'categories' => [$pastries->id],
                    'order_types' => [$dineIn->id],
                    'rate' => 14,
                    'is_active' => true,
                ],
                [
                    'name' => 'قاعدة متعارضة',
                    'all_categories' => false,
                    'categories' => [$pastries->id],
                    'order_types' => [$dineIn->id],
                    'rate' => 12,
                    'is_active' => true,
                ],
                [
                    'name' => 'شامل 1',
                    'all_categories' => true,
                    'order_types' => [$takeaway->id],
                    'rate' => 5,
                    'is_active' => true,
                ],
                [
                    'name' => 'شامل 2',
                    'all_categories' => true,
                    'order_types' => [$takeaway->id],
                    'rate' => 8,
                    'is_active' => true,
                ],
            ],
        ])
        ->call('save')
        ->assertHasFormErrors(['rules'])
        ->assertSee("الفئة «معجنات» مع نوع الطلب «{$dineIn->label}» موجودة في أكثر من قاعدة مفعّلة.")
        ->assertSee("الفئة «كل الفئات» مع نوع الطلب «{$takeaway->label}» موجودة في أكثر من قاعدة مفعّلة.");

    expect(TaxRule::query()->count())->toBe(1)
        ->and((float) $existing->fresh()->rate)->toBe(10.0)
        ->and($existing->fresh()->name)->toBe('قاعدة أصلية')
        ->and(AuditLog::query()->where('context', 'tax_rule')->count())->toBe(0);
});

it('updates existing rules, soft-deletes removed items, audits both, and clears the resolver memo', function () {
    $pastries = Category::factory()->create(['name' => 'معجنات']);
    $drinks = Category::factory()->create(['name' => 'مشروبات']);
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();

    $kept = TaxRule::query()->create([
        'name' => 'قاعدة باقية',
        'rate' => 14,
        'all_categories' => false,
        'is_active' => true,
    ]);
    $kept->categories()->sync([$pastries->id]);
    $kept->orderTypes()->sync([$dineIn->id]);

    $removed = TaxRule::query()->create([
        'name' => 'قاعدة محذوفة',
        'rate' => 10,
        'all_categories' => false,
        'is_active' => true,
    ]);
    $removed->categories()->sync([$drinks->id]);
    $removed->orderTypes()->sync([$takeaway->id]);

    // Warm the resolver memo before saving changes via the page.
    $resolver = app(TaxRuleResolver::class);
    $resolver->clearMemo();
    expect($resolver->rateFor($pastries->id, 'dine_in')['rate'])->toBe(14.0)
        ->and($resolver->rateFor($drinks->id, 'takeaway')['rate'])->toBe(10.0)
        ->and($resolver->rateFor($drinks->id, 'dine_in')['rate'])->toBe(0.0);

    // Move $kept's pivot to $drinks as well, raise rate to 15%, and drop $removed.
    livewire(TaxRules::class)
        ->fillForm([
            'rules' => [
                [
                    'id' => $kept->id,
                    'name' => 'قاعدة باقية',
                    'all_categories' => false,
                    'categories' => [$pastries->id, $drinks->id],
                    'order_types' => [$dineIn->id],
                    'rate' => 15,
                    'is_active' => true,
                ],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(TaxRule::query()->count())->toBe(1)
        ->and(TaxRule::withTrashed()->find($removed->id)?->trashed())->toBeTrue();

    // Resolver memo was cleared in the same request, reflecting both rate and pivot updates.
    expect($resolver->rateFor($pastries->id, 'dine_in')['rate'])->toBe(15.0)
        ->and($resolver->rateFor($drinks->id, 'dine_in')['rate'])->toBe(15.0)
        ->and($resolver->rateFor($drinks->id, 'takeaway')['rate'])->toBe(0.0);

    $updatedAudit = AuditLog::query()
        ->where('context', 'tax_rule')
        ->where('action', AuditAction::UPDATED)
        ->firstOrFail();

    expect($updatedAudit->auditable_id)->toBe($kept->id)
        ->and((float) $updatedAudit->old_values['rate'])->toBe(14.0)
        ->and((float) $updatedAudit->new_values['rate'])->toBe(15.0)
        ->and($updatedAudit->old_values['category_ids'])->toBe([$pastries->id])
        ->and($updatedAudit->new_values['category_ids'])->toContain($pastries->id, $drinks->id);

    $deletedAudit = AuditLog::query()
        ->where('context', 'tax_rule')
        ->where('action', AuditAction::DELETED)
        ->firstOrFail();

    expect($deletedAudit->auditable_id)->toBe($removed->id)
        ->and($deletedAudit->old_values['name'])->toBe('قاعدة محذوفة')
        ->and($deletedAudit->old_values['category_ids'])->toBe([$drinks->id])
        ->and($deletedAudit->old_values['order_type_ids'])->toBe([$takeaway->id])
        ->and($deletedAudit->new_values)->toBeNull();
});

it('shows the live effective rate preview from unsaved form state using resolver matching rules', function () {
    $bakery = Category::factory()->create(['name' => 'مخبوزات']);
    $pastries = Category::factory()->create(['name' => 'معجنات', 'parent_id' => $bakery->id]);
    $drinks = Category::factory()->create(['name' => 'مشروبات']);
    $water = Category::factory()->create(['name' => 'مياه', 'parent_id' => $drinks->id]);

    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();

    $component = livewire(TaxRules::class)
        ->fillForm([
            'rules' => [
                [
                    'name' => 'ضريبة عامة',
                    'all_categories' => true,
                    'order_types' => [$dineIn->id],
                    'rate' => 5,
                    'is_active' => true,
                ],
                [
                    'name' => 'ضريبة المخبوزات',
                    'all_categories' => false,
                    'categories' => [$bakery->id],
                    'order_types' => [$dineIn->id],
                    'rate' => 10,
                    'is_active' => true,
                ],
                [
                    'name' => 'ضريبة المعجنات',
                    'all_categories' => false,
                    'categories' => [$pastries->id],
                    'order_types' => [$dineIn->id],
                    'rate' => 14,
                    'is_active' => true,
                ],
                [
                    'name' => 'إعفاء المياه',
                    'all_categories' => false,
                    'categories' => [$water->id],
                    'order_types' => [$dineIn->id],
                    'rate' => 0,
                    'is_active' => true,
                ],
                [
                    'name' => 'ضريبة معطلة',
                    'all_categories' => false,
                    'categories' => [$drinks->id],
                    'order_types' => [$takeaway->id],
                    'rate' => 25,
                    'is_active' => false,
                ],
            ],
        ]);

    // Nothing saved to database yet.
    expect(TaxRule::query()->count())->toBe(0);

    $matrix = $component->instance()->previewMatrix();
    $rowsById = collect($matrix['rows'])->keyBy('id');

    expect($rowsById[$bakery->id]['rates'][$dineIn->id])->toBe(['rate' => 10.0, 'matched' => true])
        ->and($rowsById[$pastries->id]['rates'][$dineIn->id])->toBe(['rate' => 14.0, 'matched' => true])
        ->and($rowsById[$drinks->id]['rates'][$dineIn->id])->toBe(['rate' => 5.0, 'matched' => true])
        ->and($rowsById[$water->id]['rates'][$dineIn->id])->toBe(['rate' => 0.0, 'matched' => true])
        ->and($rowsById[$drinks->id]['rates'][$takeaway->id])->toBe(['rate' => 0.0, 'matched' => false])
        ->and($rowsById[$pastries->id]['rates'][$takeaway->id])->toBe(['rate' => 0.0, 'matched' => false]);

    $component
        ->assertSee('معاينة الضرائب الفعلية')
        ->assertSee('مخبوزات › معجنات')
        ->assertSee('14%')
        ->assertSee('10%')
        ->assertSee('5%')
        ->assertSee('0%')
        ->assertDontSee('25%');
});

it('preserves links to deactivated or disabled-module order types when saving rules', function () {
    $features = app(FeatureService::class);
    $features->setModules([Module::RESTAURANT->value, Module::DELIVERY->value]);
    app(OrderTypeCatalog::class)->flush();

    $pastries = Category::factory()->create(['name' => 'معجنات']);
    $drinks = Category::factory()->create(['name' => 'مشروبات']);
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();
    $delivery = OrderTypeRow::query()->where('code', 'delivery')->firstOrFail();

    // Rule 1 has both an offered type (dine_in) and a soon-to-be deactivated type (takeaway).
    $mixedRule = TaxRule::query()->create([
        'name' => 'قاعدة مختلطة',
        'rate' => 14,
        'all_categories' => false,
        'is_active' => true,
    ]);
    $mixedRule->categories()->sync([$pastries->id]);
    $mixedRule->orderTypes()->sync([$dineIn->id, $takeaway->id]);

    // Rule 2 points ONLY to delivery, whose module will be turned off.
    $deliveryOnlyRule = TaxRule::query()->create([
        'name' => 'قاعدة التوصيل فقط',
        'rate' => 10,
        'all_categories' => false,
        'is_active' => true,
    ]);
    $deliveryOnlyRule->categories()->sync([$drinks->id]);
    $deliveryOnlyRule->orderTypes()->sync([$delivery->id]);

    // Deactivate takeaway and disable the Delivery module.
    $takeaway->update(['is_active' => false]);
    $features->setModules([Module::RESTAURANT->value]);
    app(OrderTypeCatalog::class)->flush();

    // Opening the page and saving must succeed without errors or audit churn, preserving hidden links.
    livewire(TaxRules::class)
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    expect($mixedRule->fresh()->orderTypes->pluck('id')->sort()->values()->all())
        ->toBe(collect([$dineIn->id, $takeaway->id])->sort()->values()->all())
        ->and($deliveryOnlyRule->fresh()->orderTypes->pluck('id')->all())
        ->toBe([$delivery->id])
        ->and(AuditLog::query()->where('context', 'tax_rule')->count())->toBe(0);

    // Re-enable the Delivery module and reactivate takeaway; resolver sees the preserved rules immediately.
    $takeaway->update(['is_active' => true]);
    $features->setModules([Module::RESTAURANT->value, Module::DELIVERY->value]);
    app(OrderTypeCatalog::class)->flush();
    app(TaxRuleResolver::class)->clearMemo();

    expect(app(TaxRuleResolver::class)->rateFor($pastries->id, 'takeaway')['rate'])->toBe(14.0)
        ->and(app(TaxRuleResolver::class)->rateFor($drinks->id, 'delivery')['rate'])->toBe(10.0);
});

it('validates required fields and rate bounds on save', function () {
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();

    livewire(TaxRules::class)
        ->fillForm([
            'rules' => [
                [
                    'name' => 'ناقصة',
                    'all_categories' => false,
                    'categories' => [],
                    'order_types' => [],
                    'rate' => 120,
                    'is_active' => true,
                ],
            ],
        ])
        ->call('save')
        ->assertHasFormErrors([
            'rules.0.categories' => 'required',
            'rules.0.order_types' => 'required',
            'rules.0.rate' => 'max',
        ]);

    livewire(TaxRules::class)
        ->fillForm([
            'rules' => [
                [
                    'name' => 'سالب',
                    'all_categories' => true,
                    'order_types' => [$dineIn->id],
                    'rate' => -1,
                    'is_active' => true,
                ],
            ],
        ])
        ->call('save')
        ->assertHasFormErrors([
            'rules.0.rate' => 'min',
        ]);

    expect(TaxRule::query()->count())->toBe(0);
});

it('does not write duplicate audit entries when saving unchanged rules and allows clearing all rules', function () {
    $pastries = Category::factory()->create(['name' => 'معجنات']);
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();

    $rule = TaxRule::query()->create([
        'name' => 'ثابتة',
        'rate' => 14,
        'all_categories' => false,
        'is_active' => true,
    ]);
    $rule->categories()->sync([$pastries->id]);
    $rule->orderTypes()->sync([$dineIn->id]);

    livewire(TaxRules::class)
        ->call('save')
        ->assertHasNoFormErrors();

    expect(AuditLog::query()->where('context', 'tax_rule')->count())->toBe(0);

    livewire(TaxRules::class)
        ->fillForm(['rules' => []])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(TaxRule::query()->count())->toBe(0)
        ->and(TaxRule::withTrashed()->find($rule->id)?->trashed())->toBeTrue()
        ->and(AuditLog::query()->where('context', 'tax_rule')->where('action', AuditAction::DELETED)->count())->toBe(1);
});

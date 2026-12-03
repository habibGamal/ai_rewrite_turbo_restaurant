<?php

namespace App\Filament\Pages;

use App\Core\Audit\AuditLogger;
use App\Enums\AuditAction;
use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Modules\Module;
use App\Modules\ModuleScreens;
use App\Orders\OrderBehaviorRegistry;
use App\Orders\OrderTypeCatalog;
use App\Services\Tax\TaxRuleResolver;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «قواعد الضرائب»: single-form editor for custom tax rules by category and
 * order type, with conflict validation, audit logging, and a live preview.
 *
 * @property Schema $form
 */
class TaxRules extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $slug = 'tax-rules';

    protected static ?string $navigationLabel = 'قواعد الضرائب';

    protected static ?string $title = 'قواعد الضرائب';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة النظام';

    protected static ?int $navigationSort = 99;

    protected string $view = 'filament.pages.tax-rules';

    public ?array $data = [];

    /**
     * Request-scoped category hierarchy cache so options and preview share one query.
     *
     * @var array{
     *     parents: array<int, int|null>,
     *     options: array<int, string>,
     *     rows: list<array{id: int, label: string, depth: int}>
     * }|null
     */
    private ?array $cachedCategoryData = null;

    /**
     * Request-scoped eligible order types cache.
     *
     * @var list<OrderTypeRow>|null
     */
    private ?array $cachedOrderTypes = null;

    public static function canAccess(): bool
    {
        return ModuleScreens::allows(static::class)
            && (auth()->user()?->can('manage_tax_rules') ?? false);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->fillFormFromDatabase();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Repeater::make('rules')
                    ->hiddenLabel()
                    ->addActionLabel('إضافة قاعدة')
                    ->reorderable(false)
                    ->deletable()
                    ->defaultItems(0)
                    ->showAllValidationMessages()
                    ->itemLabel(function (array $state): ?string {
                        $name = trim((string) ($state['name'] ?? ''));
                        if ($name !== '') {
                            return $name;
                        }

                        $rate = $state['rate'] ?? null;

                        return is_numeric($rate) ? 'ضريبة '.self::formatRate((float) $rate) : null;
                    })
                    ->schema([
                        Hidden::make('id'),
                        Hidden::make('preserved_order_types')->default([]),

                        Grid::make(12)
                            ->schema([
                                TextInput::make('name')
                                    ->label('اسم القاعدة')
                                    ->placeholder('ضريبة 14%')
                                    ->maxLength(255)
                                    ->columnSpan(['default' => 12, 'md' => 5]),

                                TextInput::make('rate')
                                    ->label('نسبة الضريبة %')
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->step(0.01)
                                    ->suffix('%')
                                    ->required()
                                    ->live(onBlur: true)
                                    ->columnSpan(['default' => 12, 'md' => 3]),

                                Toggle::make('all_categories')
                                    ->label('كل الفئات')
                                    ->default(false)
                                    ->inline(false)
                                    ->live()
                                    ->columnSpan(['default' => 6, 'md' => 2]),

                                Toggle::make('is_active')
                                    ->label('مفعّلة')
                                    ->default(true)
                                    ->inline(false)
                                    ->live()
                                    ->columnSpan(['default' => 6, 'md' => 2]),

                                Select::make('categories')
                                    ->label('الفئات')
                                    ->multiple()
                                    ->searchable()
                                    ->preload()
                                    ->options(fn (): array => $this->categoryData()['options'])
                                    ->visible(fn (Get $get): bool => ! (bool) $get('all_categories'))
                                    ->required(fn (Get $get): bool => ! (bool) $get('all_categories'))
                                    ->live()
                                    ->columnSpan(['default' => 12, 'md' => 6]),

                                Select::make('order_types')
                                    ->label('أنواع الطلبات')
                                    ->multiple()
                                    ->searchable()
                                    ->preload()
                                    ->options(fn (): array => $this->orderTypeOptions())
                                    ->required(fn (Get $get): bool => self::normalizeIdList((array) ($get('preserved_order_types') ?? [])) === [])
                                    ->helperText(fn (Get $get): ?string => self::normalizeIdList((array) ($get('preserved_order_types') ?? [])) !== []
                                        ? 'تحتفظ هذه القاعدة أيضاً بأنواع طلبات متوقفة أو تابعة لوحدات غير مفعّلة حالياً.'
                                        : null)
                                    ->live()
                                    ->columnSpan(fn (Get $get): array => (bool) $get('all_categories')
                                        ? ['default' => 12]
                                        : ['default' => 12, 'md' => 6]),
                            ]),
                    ])
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $data = $this->form->getState();
        $rulesInput = is_array($data['rules'] ?? null) ? array_values($data['rules']) : [];

        $rulesForSave = array_map(function (array $row): array {
            $row['order_types'] = self::normalizeIdList(array_merge(
                (array) ($row['order_types'] ?? []),
                (array) ($row['preserved_order_types'] ?? []),
            ));

            return $row;
        }, $rulesInput);

        $resolver = app(TaxRuleResolver::class);
        $conflicts = $resolver->conflicts($rulesForSave);

        if ($conflicts !== []) {
            $messages = array_map(
                fn (array $conflict): string => "الفئة «{$conflict['category']}» مع نوع الطلب «{$conflict['order_type']}» موجودة في أكثر من قاعدة مفعّلة.",
                $conflicts,
            );

            throw ValidationException::withMessages([
                'data.rules' => $messages,
            ]);
        }

        DB::transaction(function () use ($rulesForSave): void {
            /** @var Collection<int, TaxRule> $existing */
            $existing = TaxRule::query()
                ->with(['categories:id', 'orderTypes:id'])
                ->get()
                ->keyBy('id');

            $keptIds = [];

            foreach ($rulesForSave as $row) {
                $id = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null;
                $name = isset($row['name']) && trim((string) $row['name']) !== ''
                    ? trim((string) $row['name'])
                    : null;
                $allCategories = (bool) ($row['all_categories'] ?? false);
                $categoryIds = $allCategories
                    ? []
                    : self::normalizeIdList((array) ($row['categories'] ?? []));
                $orderTypeIds = $row['order_types'];
                $rate = round((float) $row['rate'], 2);
                $isActive = (bool) ($row['is_active'] ?? true);

                if ($id !== null && $existing->has($id)) {
                    /** @var TaxRule $rule */
                    $rule = $existing->get($id);
                    $keptIds[$id] = true;

                    $before = self::auditSnapshot(
                        $rule,
                        $rule->categories->pluck('id')->all(),
                        $rule->orderTypes->pluck('id')->all(),
                    );

                    $rule->forceFill([
                        'name' => $name,
                        'rate' => $rate,
                        'all_categories' => $allCategories,
                        'is_active' => $isActive,
                    ])->save();

                    $rule->categories()->sync($categoryIds);
                    $rule->orderTypes()->sync($orderTypeIds);

                    $after = self::auditSnapshot($rule, $categoryIds, $orderTypeIds);
                    $this->auditDiff($rule, $before, $after);

                    continue;
                }

                $rule = TaxRule::query()->create([
                    'name' => $name,
                    'rate' => $rate,
                    'all_categories' => $allCategories,
                    'is_active' => $isActive,
                ]);

                $rule->categories()->sync($categoryIds);
                $rule->orderTypes()->sync($orderTypeIds);

                AuditLogger::record(
                    $rule,
                    AuditAction::CREATED,
                    [],
                    self::auditSnapshot($rule, $categoryIds, $orderTypeIds),
                    context: 'tax_rule',
                );
            }

            foreach ($existing as $id => $removedRule) {
                if (isset($keptIds[$id])) {
                    continue;
                }

                AuditLogger::record(
                    $removedRule,
                    AuditAction::DELETED,
                    self::auditSnapshot(
                        $removedRule,
                        $removedRule->categories->pluck('id')->all(),
                        $removedRule->orderTypes->pluck('id')->all(),
                    ),
                    [],
                    context: 'tax_rule',
                );

                $removedRule->delete();
            }
        });

        $resolver->clearMemo();
        $this->fillFormFromDatabase();

        Notification::make()
            ->title('تم حفظ قواعد الضرائب بنجاح')
            ->success()
            ->send();
    }

    /**
     * Compute the effective category × order-type tax rate matrix from the
     * current unsaved form state using TaxRuleResolver's shared matching logic.
     *
     * @return array{
     *     orderTypes: list<array{id: int, code: string, label: string}>,
     *     rows: list<array{id: int, label: string, depth: int, rates: array<int, array{rate: float, matched: bool}>}>
     * }
     */
    public function previewMatrix(): array
    {
        $categories = $this->categoryData();
        $orderTypes = $this->eligibleOrderTypes();
        $orderTypeIds = array_map(fn (OrderTypeRow $row): int => (int) $row->id, $orderTypes);

        $unsavedRules = is_array($this->data['rules'] ?? null) ? $this->data['rules'] : [];
        $ratesByType = app(TaxRuleResolver::class)->previewRates(
            $unsavedRules,
            $orderTypeIds,
            $categories['parents'],
        );

        $rows = [];
        foreach ($categories['rows'] as $categoryRow) {
            $rates = [];
            foreach ($orderTypeIds as $typeId) {
                $cell = $ratesByType[$typeId][$categoryRow['id']] ?? ['rate' => 0.0, 'matched' => false];
                $rates[$typeId] = [
                    'rate' => $cell['rate'],
                    'matched' => $cell['matched'],
                ];
            }

            $rows[] = [
                'id' => $categoryRow['id'],
                'label' => $categoryRow['label'],
                'depth' => $categoryRow['depth'],
                'rates' => $rates,
            ];
        }

        return [
            'orderTypes' => array_map(fn (OrderTypeRow $row): array => [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'label' => (string) $row->label,
            ], $orderTypes),
            'rows' => $rows,
        ];
    }

    public static function formatRate(float $rate, bool $matched = true): string
    {
        if (! $matched) {
            return '—';
        }

        return rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.').'%';
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('حفظ')
                ->icon('heroicon-m-check')
                ->color('primary')
                ->action('save'),
        ];
    }

    private function fillFormFromDatabase(): void
    {
        $rules = TaxRule::query()
            ->with(['categories:id', 'orderTypes:id'])
            ->orderBy('id')
            ->get();

        $offeredOrderTypeIds = array_keys($this->orderTypeOptions());

        $this->data = [
            'rules' => $rules->map(function (TaxRule $rule) use ($offeredOrderTypeIds): array {
                $ruleOrderTypeIds = $rule->orderTypes->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();

                return [
                    'id' => $rule->id,
                    'name' => $rule->name,
                    'all_categories' => (bool) $rule->all_categories,
                    'categories' => $rule->all_categories
                        ? []
                        : $rule->categories->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all(),
                    'order_types' => array_values(array_intersect($ruleOrderTypeIds, $offeredOrderTypeIds)),
                    'preserved_order_types' => array_values(array_diff($ruleOrderTypeIds, $offeredOrderTypeIds)),
                    'rate' => (float) $rule->rate,
                    'is_active' => (bool) $rule->is_active,
                ];
            })->all(),
        ];

        $this->form->fill($this->data);
    }

    /**
     * Load categories once per request and build parent map, full-path options,
     * and depth-first ordered rows for the preview table.
     *
     * @return array{
     *     parents: array<int, int|null>,
     *     options: array<int, string>,
     *     rows: list<array{id: int, label: string, depth: int}>
     * }
     */
    private function categoryData(): array
    {
        if ($this->cachedCategoryData !== null) {
            return $this->cachedCategoryData;
        }

        $categories = Category::query()
            ->select(['id', 'name', 'parent_id'])
            ->orderBy('name')
            ->get();

        $parents = [];
        $byId = [];
        foreach ($categories as $category) {
            $id = (int) $category->id;
            $parents[$id] = $category->parent_id !== null ? (int) $category->parent_id : null;
            $byId[$id] = $category;
        }

        /** @var array<int, list<Category>> $childrenByParent */
        $childrenByParent = [];
        foreach ($categories as $category) {
            $parentId = $category->parent_id !== null ? (int) $category->parent_id : 0;
            $rootKey = ($parentId !== 0 && isset($byId[$parentId])) ? $parentId : 0;
            $childrenByParent[$rootKey][] = $category;
        }

        $options = [];
        $rows = [];
        $visited = [];

        $walk = function (int $parentKey, string $prefix, int $depth) use (&$walk, $childrenByParent, &$options, &$rows, &$visited): void {
            foreach ($childrenByParent[$parentKey] ?? [] as $category) {
                $id = (int) $category->id;
                if (isset($visited[$id])) {
                    continue;
                }
                $visited[$id] = true;

                $label = $prefix !== '' ? "{$prefix} › {$category->name}" : (string) $category->name;
                $options[$id] = $label;
                $rows[] = [
                    'id' => $id,
                    'label' => $label,
                    'depth' => $depth,
                ];

                $walk($id, $label, $depth + 1);
            }
        };

        $walk(0, '', 0);

        return $this->cachedCategoryData = [
            'parents' => $parents,
            'options' => $options,
            'rows' => $rows,
        ];
    }

    /**
     * Active order types belonging to enabled modules, excluding WebOrders types.
     *
     * @return list<OrderTypeRow>
     */
    private function eligibleOrderTypes(): array
    {
        if ($this->cachedOrderTypes !== null) {
            return $this->cachedOrderTypes;
        }

        $behaviors = app(OrderBehaviorRegistry::class);

        return $this->cachedOrderTypes = app(OrderTypeCatalog::class)
            ->active()
            ->filter(fn (OrderTypeRow $row): bool => $behaviors->moduleFor($row->behavior) !== Module::WEB_ORDERS)
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function orderTypeOptions(): array
    {
        $options = [];
        foreach ($this->eligibleOrderTypes() as $row) {
            $options[(int) $row->id] = (string) $row->label;
        }

        return $options;
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return list<int>
     */
    private static function normalizeIdList(array $values): array
    {
        $ids = array_values(array_unique(array_map(
            'intval',
            array_filter($values, 'is_numeric'),
        )));

        sort($ids);

        return $ids;
    }

    /**
     * @param  list<int|string>  $categoryIds
     * @param  list<int|string>  $orderTypeIds
     * @return array<string, mixed>
     */
    private static function auditSnapshot(TaxRule $rule, array $categoryIds, array $orderTypeIds): array
    {
        return [
            'uuid' => $rule->uuid,
            'name' => $rule->name,
            'rate' => (float) $rule->rate,
            'all_categories' => (bool) $rule->all_categories,
            'is_active' => (bool) $rule->is_active,
            'category_ids' => self::normalizeIdList($categoryIds),
            'order_type_ids' => self::normalizeIdList($orderTypeIds),
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function auditDiff(TaxRule $rule, array $before, array $after): void
    {
        $old = [];
        $new = [];

        foreach ($after as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $old[$key] = $before[$key] ?? null;
                $new[$key] = $value;
            }
        }

        if ($old !== [] || $new !== []) {
            AuditLogger::record($rule, AuditAction::UPDATED, $old, $new, context: 'tax_rule');
        }
    }
}

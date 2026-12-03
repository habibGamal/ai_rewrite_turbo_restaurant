<?php

namespace App\Services\Tax;

use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Modules\Module;
use App\Orders\OrderBehaviorRegistry;
use App\Orders\OrderTypeCatalog;
use App\Services\FeatureService;
use InvalidArgumentException;

class TaxRuleResolver
{
    private const ALL_CATEGORIES_LABEL = 'كل الفئات';

    /**
     * Active rules indexed by order type code, ordered by rule id ascending.
     *
     * @var array<string, list<array{id: int, rate: float, all_categories: bool, category_ids: array<int, true>}>>|null
     */
    private ?array $rulesByOrderType = null;

    /**
     * Map of category_id => parent_id|null for walking the category tree in memory.
     *
     * @var array<int, int|null>|null
     */
    private ?array $categoryParents = null;

    public function __construct(
        private readonly FeatureService $features,
        private readonly OrderTypeCatalog $catalog,
        private readonly OrderBehaviorRegistry $behaviors,
    ) {}

    /**
     * Resolve the applicable tax rate and rule ID for a product category and order type code.
     *
     * @return array{rate: float, rule_id: int|null}
     */
    public function rateFor(?int $categoryId, string $orderTypeCode): array
    {
        if (! $this->features->taxRulesEnabled() || $this->isWebOrderType($orderTypeCode)) {
            return ['rate' => 0.0, 'rule_id' => null];
        }

        $this->ensureLoaded();

        return $this->resolveLoaded($categoryId, $orderTypeCode);
    }

    /**
     * Map every category ID to its effective tax rate for the given order type code.
     *
     * @return array<int, float>
     */
    public function ratesForOrderType(string $code): array
    {
        if (! $this->features->taxRulesEnabled() || $this->isWebOrderType($code)) {
            return [];
        }

        $this->ensureLoaded();

        $rates = [];
        foreach (array_keys($this->categoryParents ?? []) as $categoryId) {
            $rates[(int) $categoryId] = $this->resolveLoaded((int) $categoryId, $code)['rate'];
        }

        return $rates;
    }

    /**
     * Match the effective tax rate, rule ID, and whether any rule matched for a
     * category against normalized active rules for one order type, walking the
     * category ancestor chain from closest to root.
     *
     * @param  list<array{id: int|null, rate: float, all_categories: bool, category_ids: array<int, true>}>  $rulesForOrderType
     * @param  array<int, int|null>  $categoryParents
     * @return array{rate: float, rule_id: int|null, matched: bool}
     */
    public function matchCategory(?int $categoryId, array $rulesForOrderType, array $categoryParents): array
    {
        if ($rulesForOrderType === []) {
            return ['rate' => 0.0, 'rule_id' => null, 'matched' => false];
        }

        $current = $categoryId;
        $visited = [];

        while ($current !== null && ! isset($visited[$current])) {
            $visited[$current] = true;

            foreach ($rulesForOrderType as $rule) {
                if (! $rule['all_categories'] && isset($rule['category_ids'][$current])) {
                    return [
                        'rate' => $rule['rate'],
                        'rule_id' => $rule['id'],
                        'matched' => true,
                    ];
                }
            }

            $current = $categoryParents[$current] ?? null;
        }

        foreach ($rulesForOrderType as $rule) {
            if ($rule['all_categories']) {
                return [
                    'rate' => $rule['rate'],
                    'rule_id' => $rule['id'],
                    'matched' => true,
                ];
            }
        }

        return ['rate' => 0.0, 'rule_id' => null, 'matched' => false];
    }

    /**
     * Compute effective tax rates and match flags per order type ID and category ID
     * from unsaved rule arrays, using the exact same matching logic as rateFor().
     *
     * @param  array<int|string, array<string, mixed>>  $rules
     * @param  list<int>  $orderTypeIds
     * @param  array<int, int|null>  $categoryParents
     * @return array<int, array<int, array{rate: float, rule_id: int|null, matched: bool}>>
     */
    public function previewRates(array $rules, array $orderTypeIds, array $categoryParents): array
    {
        ['by_id' => $typesById, 'by_code' => $typesByCode] = $this->orderTypeLookup();

        $rulesByOrderTypeId = [];

        foreach ($rules as $rule) {
            $normalized = $this->normalizeRule($rule, $typesById, $typesByCode);
            if ($normalized === null || $normalized['entry']['rate'] === null) {
                continue;
            }

            /** @var array{id: int|null, rate: float, all_categories: bool, category_ids: array<int, true>} $entry */
            $entry = $normalized['entry'];

            foreach ($normalized['order_types'] as $orderType) {
                if ($orderType['id'] !== null) {
                    $rulesByOrderTypeId[$orderType['id']][] = $entry;
                }
            }
        }

        $result = [];
        $categoryIds = array_map('intval', array_keys($categoryParents));

        foreach ($orderTypeIds as $typeId) {
            $typeId = (int) $typeId;
            $row = $typesById[$typeId] ?? null;
            $isWeb = $row instanceof OrderTypeRow
                && $this->behaviors->moduleFor($row->behavior) === Module::WEB_ORDERS;

            $result[$typeId] = [];
            foreach ($categoryIds as $categoryId) {
                $result[$typeId][$categoryId] = $isWeb
                    ? ['rate' => 0.0, 'rule_id' => null, 'matched' => false]
                    : $this->matchCategory($categoryId, $rulesByOrderTypeId[$typeId] ?? [], $categoryParents);
            }
        }

        return $result;
    }

    /**
     * Detect active rule conflicts on unsaved form/rule arrays.
     *
     * Two active rules conflict when they apply to the same order type and either
     * name the same category or both target all categories.
     *
     * @param  array<int|string, array<string, mixed>>  $rules
     * @return list<array{category: string, order_type: string}>
     */
    public function conflicts(array $rules): array
    {
        ['by_id' => $typesById, 'by_code' => $typesByCode] = $this->orderTypeLookup();

        $seen = [];
        $conflicts = [];
        $neededCategoryIds = [];

        foreach ($rules as $rule) {
            $normalized = $this->normalizeRule($rule, $typesById, $typesByCode);
            if ($normalized === null || $normalized['order_types'] === []) {
                continue;
            }

            $categoryTargets = $normalized['entry']['all_categories']
                ? ['all']
                : array_keys($normalized['entry']['category_ids']);

            foreach ($normalized['order_types'] as $orderType) {
                foreach ($categoryTargets as $categoryTarget) {
                    $pairKey = "{$categoryTarget}|{$orderType['key']}";

                    if (isset($seen[$pairKey])) {
                        if (! isset($conflicts[$pairKey])) {
                            $conflicts[$pairKey] = [
                                'category_target' => $categoryTarget,
                                'order_type' => $orderType['label'],
                            ];

                            if (is_int($categoryTarget)) {
                                $neededCategoryIds[$categoryTarget] = true;
                            }
                        }
                    } else {
                        $seen[$pairKey] = true;
                    }
                }
            }
        }

        if ($conflicts === []) {
            return [];
        }

        $categoryNames = $neededCategoryIds !== []
            ? Category::query()->whereIn('id', array_keys($neededCategoryIds))->pluck('name', 'id')->all()
            : [];

        $result = [];
        foreach ($conflicts as $conflict) {
            $target = $conflict['category_target'];
            $categoryLabel = $target === 'all'
                ? self::ALL_CATEGORIES_LABEL
                : (string) ($categoryNames[$target] ?? $target);

            $result[] = [
                'category' => $categoryLabel,
                'order_type' => $conflict['order_type'],
            ];
        }

        return $result;
    }

    /** Clear the in-memory rules and category map; code that syncs rule pivots must call this because Eloquent model events do not fire on pivot changes. */
    public function clearMemo(): void
    {
        $this->rulesByOrderType = null;
        $this->categoryParents = null;
    }

    private function isWebOrderType(string $orderTypeCode): bool
    {
        try {
            $row = $this->catalog->find($orderTypeCode);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $this->behaviors->moduleFor($row->behavior) === Module::WEB_ORDERS;
    }

    private function ensureLoaded(): void
    {
        if ($this->rulesByOrderType === null) {
            $this->rulesByOrderType = $this->loadActiveRules();
        }

        if ($this->categoryParents === null) {
            $this->categoryParents = $this->loadCategoryParents();
        }
    }

    /**
     * @return array<string, list<array{id: int, rate: float, all_categories: bool, category_ids: array<int, true>}>>
     */
    private function loadActiveRules(): array
    {
        ['by_id' => $typesById, 'by_code' => $typesByCode] = $this->orderTypeLookup();

        $rules = TaxRule::query()
            ->active()
            ->with(['categories:id', 'orderTypes:id,code,label'])
            ->orderBy('id')
            ->get();

        $byOrderType = [];

        foreach ($rules as $rule) {
            $normalized = $this->normalizeRule($rule, $typesById, $typesByCode);
            if ($normalized === null || $normalized['entry']['rate'] === null || $normalized['entry']['id'] === null) {
                continue;
            }

            /** @var array{id: int, rate: float, all_categories: bool, category_ids: array<int, true>} $entry */
            $entry = $normalized['entry'];

            foreach ($normalized['order_types'] as $orderType) {
                if ($orderType['code'] !== null) {
                    $byOrderType[$orderType['code']][] = $entry;
                }
            }
        }

        return $byOrderType;
    }

    /**
     * @return array<int, int|null>
     */
    private function loadCategoryParents(): array
    {
        $parents = [];

        foreach (Category::query()->pluck('parent_id', 'id') as $id => $parentId) {
            $parents[(int) $id] = $parentId !== null ? (int) $parentId : null;
        }

        return $parents;
    }

    /**
     * @return array{rate: float, rule_id: int|null}
     */
    private function resolveLoaded(?int $categoryId, string $orderTypeCode): array
    {
        $match = $this->matchCategory(
            $categoryId,
            $this->rulesByOrderType[$orderTypeCode] ?? [],
            $this->categoryParents ?? [],
        );

        return [
            'rate' => $match['rate'],
            'rule_id' => $match['rule_id'],
        ];
    }

    /**
     * @return array{by_id: array<int, OrderTypeRow>, by_code: array<string, OrderTypeRow>}
     */
    private function orderTypeLookup(): array
    {
        $byId = [];
        $byCode = [];

        foreach ($this->catalog->all() as $row) {
            $byId[(int) $row->id] = $row;
            $byCode[$row->code] = $row;
        }

        return ['by_id' => $byId, 'by_code' => $byCode];
    }

    /**
     * Normalize either an Eloquent TaxRule model or an unsaved rule array into
     * the entry shape consumed by matchCategory() plus resolved order types.
     * Returns null when the rule is inactive.
     *
     * @param  TaxRule|array<string, mixed>  $rule
     * @param  array<int, OrderTypeRow>  $typesById
     * @param  array<string, OrderTypeRow>  $typesByCode
     * @return array{
     *     entry: array{id: int|null, rate: float|null, all_categories: bool, category_ids: array<int, true>},
     *     order_types: list<array{key: string, id: int|null, code: string|null, label: string}>
     * }|null
     */
    private function normalizeRule(TaxRule|array $rule, array $typesById, array $typesByCode): ?array
    {
        if ($rule instanceof TaxRule) {
            if (! (bool) $rule->is_active) {
                return null;
            }

            $id = (int) $rule->id;
            $rate = (float) $rule->rate;
            $allCategories = (bool) $rule->all_categories;
            $rawCategories = $allCategories ? [] : $rule->categories->pluck('id')->all();
            $rawOrderTypes = $rule->orderTypes->all();
        } else {
            if (! (bool) ($rule['is_active'] ?? true)) {
                return null;
            }

            $id = isset($rule['id']) && is_numeric($rule['id']) ? (int) $rule['id'] : null;
            $rawRate = $rule['rate'] ?? null;
            $rate = ($rawRate !== null && $rawRate !== '' && is_numeric($rawRate))
                ? (float) $rawRate
                : null;
            $allCategories = (bool) ($rule['all_categories'] ?? false);
            $rawCategories = $allCategories ? [] : (array) ($rule['categories'] ?? $rule['category_ids'] ?? []);
            $rawOrderTypes = (array) ($rule['order_types'] ?? $rule['order_type_ids'] ?? []);
        }

        $categoryIds = [];
        if (! $allCategories) {
            foreach ($rawCategories as $categoryId) {
                if (is_numeric($categoryId)) {
                    $categoryIds[(int) $categoryId] = true;
                }
            }
        }

        return [
            'entry' => [
                'id' => $id,
                'rate' => $rate,
                'all_categories' => $allCategories,
                'category_ids' => $categoryIds,
            ],
            'order_types' => $this->resolveOrderTypes($rawOrderTypes, $typesById, $typesByCode),
        ];
    }

    /**
     * @param  array<int|string, mixed>  $inputs
     * @param  array<int, OrderTypeRow>  $typesById
     * @param  array<string, OrderTypeRow>  $typesByCode
     * @return list<array{key: string, id: int|null, code: string|null, label: string}>
     */
    private function resolveOrderTypes(array $inputs, array $typesById, array $typesByCode): array
    {
        $resolved = [];

        foreach ($inputs as $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if ($value instanceof OrderTypeRow) {
                $key = 'id:'.$value->id;
                $resolved[$key] ??= [
                    'key' => $key,
                    'id' => (int) $value->id,
                    'code' => (string) $value->code,
                    'label' => (string) $value->label,
                ];

                continue;
            }

            if (is_numeric($value) && isset($typesById[(int) $value])) {
                $row = $typesById[(int) $value];
                $key = 'id:'.$row->id;
                $resolved[$key] ??= [
                    'key' => $key,
                    'id' => (int) $row->id,
                    'code' => (string) $row->code,
                    'label' => (string) $row->label,
                ];

                continue;
            }

            $code = (string) $value;
            if (isset($typesByCode[$code])) {
                $row = $typesByCode[$code];
                $key = 'id:'.$row->id;
                $resolved[$key] ??= [
                    'key' => $key,
                    'id' => (int) $row->id,
                    'code' => (string) $row->code,
                    'label' => (string) $row->label,
                ];

                continue;
            }

            $key = 'raw:'.$code;
            $resolved[$key] ??= [
                'key' => $key,
                'id' => null,
                'code' => null,
                'label' => $code,
            ];
        }

        return array_values($resolved);
    }
}

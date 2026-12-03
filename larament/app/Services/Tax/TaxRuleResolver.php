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
     * Match the effective tax rate and rule ID for a category against normalized active rules
     * for one order type, walking the category ancestor chain from closest to root.
     *
     * @param  list<array{id: int|null, rate: float, all_categories: bool, category_ids: array<int, true>}>  $rulesForOrderType
     * @param  array<int, int|null>  $categoryParents
     * @return array{rate: float, rule_id: int|null}
     */
    public function matchCategory(?int $categoryId, array $rulesForOrderType, array $categoryParents): array
    {
        if ($rulesForOrderType === []) {
            return ['rate' => 0.0, 'rule_id' => null];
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
                ];
            }
        }

        return ['rate' => 0.0, 'rule_id' => null];
    }

    /**
     * Compute effective tax rates per order type ID and category ID from unsaved rule arrays,
     * using the exact same matching logic as rateFor().
     *
     * @param  array<int|string, array<string, mixed>>  $rules
     * @param  list<int>  $orderTypeIds
     * @param  array<int, int|null>  $categoryParents
     * @return array<int, array<int, float>>
     */
    public function previewRates(array $rules, array $orderTypeIds, array $categoryParents): array
    {
        $typesById = [];
        $typesByCode = [];
        foreach ($this->catalog->all() as $row) {
            $typesById[(int) $row->id] = $row;
            $typesByCode[$row->code] = $row;
        }

        $rulesByOrderTypeId = [];

        foreach ($rules as $rule) {
            if (! (bool) ($rule['is_active'] ?? true)) {
                continue;
            }

            $rawRate = $rule['rate'] ?? null;
            if ($rawRate === null || $rawRate === '' || ! is_numeric($rawRate)) {
                continue;
            }

            $allCategories = (bool) ($rule['all_categories'] ?? false);
            $categoryIds = [];
            if (! $allCategories) {
                foreach ((array) ($rule['categories'] ?? $rule['category_ids'] ?? []) as $categoryId) {
                    if (is_numeric($categoryId)) {
                        $categoryIds[(int) $categoryId] = true;
                    }
                }
            }

            $entry = [
                'id' => isset($rule['id']) && is_numeric($rule['id']) ? (int) $rule['id'] : null,
                'rate' => (float) $rawRate,
                'all_categories' => $allCategories,
                'category_ids' => $categoryIds,
            ];

            $seenTypeIds = [];
            foreach ((array) ($rule['order_types'] ?? $rule['order_type_ids'] ?? []) as $value) {
                $typeId = null;
                if (is_numeric($value) && isset($typesById[(int) $value])) {
                    $typeId = (int) $value;
                } elseif (is_string($value) && isset($typesByCode[$value])) {
                    $typeId = (int) $typesByCode[$value]->id;
                }

                if ($typeId !== null && ! isset($seenTypeIds[$typeId])) {
                    $seenTypeIds[$typeId] = true;
                    $rulesByOrderTypeId[$typeId][] = $entry;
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
                    ? 0.0
                    : $this->matchCategory($categoryId, $rulesByOrderTypeId[$typeId] ?? [], $categoryParents)['rate'];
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
        $allOrderTypes = $this->catalog->all();
        $typesById = [];
        $typesByCode = [];
        foreach ($allOrderTypes as $row) {
            $typesById[(int) $row->id] = $row;
            $typesByCode[$row->code] = $row;
        }

        $seen = [];
        $conflicts = [];
        $neededCategoryIds = [];

        foreach ($rules as $rule) {
            if (! (bool) ($rule['is_active'] ?? true)) {
                continue;
            }

            $allCategories = (bool) ($rule['all_categories'] ?? false);
            $orderTypes = $this->normalizeOrderTypes(
                (array) ($rule['order_types'] ?? $rule['order_type_ids'] ?? []),
                $typesById,
                $typesByCode,
            );

            if ($orderTypes === []) {
                continue;
            }

            $categoryTargets = $allCategories
                ? ['all']
                : array_values(array_unique(array_map(
                    'intval',
                    array_filter((array) ($rule['categories'] ?? $rule['category_ids'] ?? []), 'is_numeric'),
                )));

            foreach ($orderTypes as $typeKey => $typeLabel) {
                foreach ($categoryTargets as $categoryTarget) {
                    $pairKey = "{$categoryTarget}|{$typeKey}";

                    if (isset($seen[$pairKey])) {
                        if (! isset($conflicts[$pairKey])) {
                            $conflicts[$pairKey] = [
                                'category_target' => $categoryTarget,
                                'order_type' => $typeLabel,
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
        $rules = TaxRule::query()
            ->active()
            ->with(['categories:id', 'orderTypes:id,code'])
            ->orderBy('id')
            ->get();

        $byOrderType = [];

        foreach ($rules as $rule) {
            $categoryIds = [];
            foreach ($rule->categories as $category) {
                $categoryIds[(int) $category->id] = true;
            }

            $entry = [
                'id' => (int) $rule->id,
                'rate' => (float) $rule->rate,
                'all_categories' => (bool) $rule->all_categories,
                'category_ids' => $categoryIds,
            ];

            foreach ($rule->orderTypes as $orderType) {
                $byOrderType[(string) $orderType->code][] = $entry;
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
        return $this->matchCategory(
            $categoryId,
            $this->rulesByOrderType[$orderTypeCode] ?? [],
            $this->categoryParents ?? [],
        );
    }

    /**
     * @param  array<int|string, mixed>  $inputs
     * @param  array<int, OrderTypeRow>  $typesById
     * @param  array<string, OrderTypeRow>  $typesByCode
     * @return array<string, string>
     */
    private function normalizeOrderTypes(array $inputs, array $typesById, array $typesByCode): array
    {
        $normalized = [];

        foreach ($inputs as $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if (is_numeric($value) && isset($typesById[(int) $value])) {
                $row = $typesById[(int) $value];
                $normalized['id:'.$row->id] = $row->label;

                continue;
            }

            $code = (string) $value;
            if (isset($typesByCode[$code])) {
                $row = $typesByCode[$code];
                $normalized['id:'.$row->id] = $row->label;

                continue;
            }

            $normalized['raw:'.$code] = $code;
        }

        return $normalized;
    }
}

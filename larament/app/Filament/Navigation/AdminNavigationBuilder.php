<?php

namespace App\Filament\Navigation;

use App\Models\User;
use App\Support\AdminUi;
use Devletes\FilamentPinnableNavigation\Support\Navigation\PanelNavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;

/**
 * The pinnable sidebar's navigation builder, with the new admin UI applied on
 * top for users who have it (AdminUi::usesNewUi).
 *
 * Everything the parent does (permissions, module and feature gating, pins) runs
 * first and unchanged. For a user on the new UI this then only moves, renames and
 * hides the items that survived, using NewAdminNavigation. For everyone else it
 * returns exactly what the parent returns.
 */
class AdminNavigationBuilder extends PanelNavigationBuilder
{
    private ?User $viewer = null;

    private bool $newUi = false;

    /** While true, items the new UI hides stay in the result (see findItemByKey). */
    private bool $keepHidden = false;

    /** Marks an item the new UI keeps out of its group but still lets the user pin. */
    public const HIDDEN_ATTRIBUTE = 'data-new-ui-hidden';

    /**
     * @return array<NavigationGroup>
     */
    public function build(Panel $panel, Authenticatable $user): array
    {
        $this->viewer = $user instanceof User ? $user : null;
        $this->newUi = $this->viewer !== null && AdminUi::usesNewUi($this->viewer);

        $groups = parent::build($panel, $user);

        if (! $this->newUi || $this->keepHidden) {
            return $groups;
        }

        // Hidden screens (reports behind the hub, per-type product lists) were kept
        // until now so their pins still show in the pinned group. Drop them from
        // every other group.
        $visible = [];

        foreach ($groups as $group) {
            $items = array_values(array_filter(
                $group->getItems(),
                fn (NavigationItem $item): bool => Arr::get($item->getExtraAttributes(), 'data-pinned-clone') === '1'
                    || Arr::get($item->getExtraAttributes(), self::HIDDEN_ATTRIBUTE) !== '1',
            ));

            if ($items === []) {
                continue;
            }

            $visible[] = $group->items($items);
        }

        return $visible;
    }

    /**
     * The page-header pin button looks the current page up here. Hidden screens
     * must be found too, so a report opened from the hub can still be pinned.
     */
    public function findItemByKey(Panel $panel, Authenticatable $user, string $navigationKey): ?NavigationItem
    {
        $this->keepHidden = true;

        try {
            return parent::findItemByKey($panel, $user, $navigationKey);
        } finally {
            $this->keepHidden = false;
        }
    }

    /**
     * @return array<NavigationItem>
     */
    protected function getSourceItems(Panel $panel): array
    {
        $items = parent::getSourceItems($panel);

        if (! $this->newUi) {
            return $items;
        }

        $classes = NewAdminNavigation::keyedClasses();
        $vendorOnly = NewAdminNavigation::vendorOnlyGroups();
        $isVendor = $this->viewer?->isVendor() ?? false;
        $mapped = [];

        foreach ($items as $item) {
            $key = Arr::get($item->getExtraAttributes(), 'data-navigation-key');
            $entry = is_string($key) && isset($classes[$key]) ? NewAdminNavigation::entry($classes[$key]) : null;

            if ($entry === null) {
                $mapped[] = $item;

                continue;
            }

            if (! $isVendor && in_array($entry['group'], $vendorOnly, true)) {
                continue;
            }

            $item->group($entry['group'])->sort($entry['sort']);

            if ($entry['hidden']) {
                $item->extraAttributes([...$item->getExtraAttributes(), self::HIDDEN_ATTRIBUTE => '1']);
            }

            if ($entry['label'] !== null) {
                $item->label($entry['label']);
            }

            $mapped[] = $item;
        }

        return $mapped;
    }

    /**
     * @param  array<NavigationItem>  $items
     * @return array<NavigationGroup>
     */
    protected function groupItems(Panel $panel, array $items): array
    {
        $groups = parent::groupItems($panel, $items);

        if (! $this->newUi) {
            return $groups;
        }

        $definitions = [];
        foreach (NewAdminNavigation::groups() as $position => $definition) {
            $definitions[$definition['label']] = ['position' => $position] + $definition;
        }

        $rebuilt = [];
        foreach ($groups as $index => $group) {
            $label = (string) $group->getLabel();
            $definition = $definitions[$label] ?? null;

            if ($definition !== null) {
                // A fresh group: the panel's registered groups are shared objects.
                $group = NavigationGroup::make($label)
                    ->icon($definition['icon'])
                    ->collapsed(! $definition['open'])
                    ->collapsible()
                    ->items($group->getItems());
            }

            // Items without a label (no group) stay first, mapped groups follow the
            // map order, anything unmapped goes last in its old order.
            $rank = $label === '' ? -1 : ($definition['position'] ?? count($definitions));
            $rebuilt[] = [$rank, $index, $group];
        }

        usort($rebuilt, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(fn (array $row): NavigationGroup => $row[2], $rebuilt);
    }
}

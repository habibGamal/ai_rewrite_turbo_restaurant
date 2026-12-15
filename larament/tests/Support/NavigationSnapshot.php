<?php

namespace Tests\Support;

use App\Enums\OptionalFeature;
use App\Models\User;
use App\Modules\Module;
use App\Services\FeatureService;
use Devletes\FilamentPinnableNavigation\Support\Navigation\PanelNavigationBuilder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Support\Arr;

/**
 * Builds the admin sidebar exactly as the pinnable sidebar does and reduces it
 * to plain rows, so tests can pin the navigation of both admin UIs.
 */
final class NavigationSnapshot
{
    /** Every module and every optional feature on. */
    public static function enableEverything(): void
    {
        $features = app(FeatureService::class);
        $features->setModules(array_map(fn (Module $module): string => $module->value, Module::cases()));

        $states = [];
        foreach (OptionalFeature::standalone() as $feature) {
            $states[$feature->value] = true;
        }
        $features->updateFeatures($states);
    }

    /**
     * @return list<array{group: ?string, items: list<array{key: ?string, label: string, sort: ?int, url: ?string}>}>
     */
    public static function of(User $user): array
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);
        auth()->setUser($user);

        $groups = app(PanelNavigationBuilder::class)->build($panel, $user);

        return array_map(fn (NavigationGroup $group): array => [
            'group' => $group->getLabel() === null ? null : (string) $group->getLabel(),
            'items' => array_map(fn ($item): array => [
                'key' => Arr::get($item->getExtraAttributes(), 'data-navigation-key'),
                'label' => (string) $item->getLabel(),
                'sort' => $item->getSort(),
                'url' => $item->getUrl(),
            ], array_values($group->getItems())),
        ], $groups);
    }
}

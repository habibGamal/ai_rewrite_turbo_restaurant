<?php

use Devletes\FilamentPinnableNavigation\Models\PinnableNavigationPin;

/*
| Pinned sidebar pages (devletes/filament-pinnable-navigation).
| Pins are saved per user in the database so they follow the user to any device.
*/

return [
    'database_enabled' => true,

    'table_name' => 'pinned_navigation_items',

    'model' => PinnableNavigationPin::class,

    'group_title' => 'المثبتة',

    'group_icon' => 'heroicon-o-star',

    'pin_icon' => 'heroicon-o-star',

    'unpin_icon' => 'heroicon-s-star',

    // Star button in each page header.
    'show_in_resource' => true,

    // Off: keep Filament's normal group collapsing (and our collapse all / expand all).
    'accordion_mode' => false,
];

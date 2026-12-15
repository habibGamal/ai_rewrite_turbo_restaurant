<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Tests\Support\NavigationSnapshot;

/*
| Pins today's admin navigation (group, label, sort, order of every item) for
| an admin and for the vendor with every module and feature on. The new admin
| UI must never change this. Regenerate the fixture only on purpose:
| UPDATE_NAV_FIXTURE=1 php vendor/bin/pest tests/Feature/Filament/AdminNavigationOldUiTest.php
*/

function oldNavigationFixturePath(): string
{
    return base_path('tests/fixtures/admin-navigation-old.json');
}

function oldNavigationRows(array $snapshot): array
{
    return array_map(fn (array $group): array => [
        'group' => $group['group'],
        'items' => array_map(fn (array $item): array => [
            'key' => $item['key'],
            'label' => $item['label'],
            'sort' => $item['sort'],
        ], $group['items']),
    ], $snapshot);
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    NavigationSnapshot::enableEverything();
});

it('keeps the old navigation exactly as pinned for admin and vendor', function () {
    $admin = User::factory()->admin()->create();
    $vendor = User::factory()->vendor()->create();

    $actual = [
        'admin' => oldNavigationRows(NavigationSnapshot::of($admin)),
        'vendor' => oldNavigationRows(NavigationSnapshot::of($vendor)),
    ];

    if (getenv('UPDATE_NAV_FIXTURE') === '1') {
        file_put_contents(oldNavigationFixturePath(), json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    }

    $expected = json_decode(file_get_contents(oldNavigationFixturePath()), true);

    expect($actual)->toBe($expected);
});

it('pins a non-trivial navigation', function () {
    $expected = json_decode(file_get_contents(oldNavigationFixturePath()), true);

    expect(count($expected['vendor']))->toBeGreaterThan(5)
        ->and(collect($expected['vendor'])->sum(fn (array $group): int => count($group['items'])))->toBeGreaterThan(60);
});

<?php

use App\Filament\Resources\Categories\CategoryResource;
use App\Models\User;
use Devletes\FilamentPinnableNavigation\Livewire\PinnableSidebar;
use Devletes\FilamentPinnableNavigation\Models\PinnableNavigationPin;
use Devletes\FilamentPinnableNavigation\Support\Navigation\NavigationKeyResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    actingAs($this->admin);
});

it('shows the Arabic pin button in the page header', function () {
    get(CategoryResource::getUrl('index'))
        ->assertSuccessful()
        ->assertSee('تثبيت في القائمة الجانبية');
});

it('pins a page per user and shows it in the pinned group', function () {
    $key = app(NavigationKeyResolver::class)->forResource(CategoryResource::class);

    livewire(PinnableSidebar::class)->call('togglePin', $key);

    expect(PinnableNavigationPin::query()->where('user_id', $this->admin->id)->count())->toBe(1);

    livewire(PinnableSidebar::class)->assertSee('المثبتة');

    actingAs(User::factory()->admin()->create());
    livewire(PinnableSidebar::class)->assertDontSee('المثبتة');
});

<?php

use App\Models\User;

use function Pest\Laravel\actingAs;

it('renders sidebar collapse and expand all controls on the admin panel', function () {
    $admin = User::factory()->admin()->create();

    actingAs($admin);

    $this->followingRedirects()
        ->get('/admin')
        ->assertOk()
        ->assertSee('طي الكل')
        ->assertSee('توسيع الكل')
        ->assertSee('aria-label="طي جميع مجموعات القائمة"', false)
        ->assertSee('aria-label="توسيع جميع مجموعات القائمة"', false)
        ->assertSee('type="button"', false);
});

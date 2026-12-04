<?php

use App\Http\Middleware\AdminAccessDenied;
use App\Models\User;
use Spatie\Permission\Models\Permission;

use function Pest\Laravel\actingAs;

it('sends a cashier without admin access back to the cashier screen with a message', function () {
    actingAs(User::factory()->cashier()->create());

    $this->get('/admin')
        ->assertRedirect(route('orders.index'))
        ->assertSessionHasErrors(['error' => AdminAccessDenied::MESSAGE]);
});

it('does not loop when the user can open the panel but no screen in it', function () {
    $user = User::factory()->cashier()->create();
    Permission::findOrCreate('access_admin_panel', 'web');
    $user->givePermissionTo('access_admin_panel');
    actingAs($user);

    $this->get('/admin')
        ->assertRedirect(route('orders.index'))
        ->assertSessionHasErrors(['error' => AdminAccessDenied::MESSAGE]);
});

it('still answers 403 to a user who cannot open the cashier screen either', function () {
    actingAs(User::factory()->kitchen()->create());

    $this->get('/admin')->assertForbidden();
});

it('keeps the 403 for Livewire requests', function () {
    actingAs(User::factory()->cashier()->create());

    $this->get('/admin', ['X-Livewire' => 'true'])->assertForbidden();
});

it('still opens the panel for an admin', function () {
    actingAs(User::factory()->admin()->create());

    $response = $this->get('/admin');

    $response->assertRedirect();
    expect(rtrim($response->headers->get('Location'), '/'))->not->toBe(rtrim(url('/admin'), '/'))
        ->and($response->headers->get('Location'))->not->toBe(route('orders.index'));
});

it('returns the cashier to the POS page they came from', function () {
    actingAs(User::factory()->cashier()->create());

    $this->from('/orders/manage/5')->get('/admin')
        ->assertRedirect('/orders/manage/5')
        ->assertSessionHasErrors(['error' => AdminAccessDenied::MESSAGE]);
});

it('never sends the cashier back into the panel', function () {
    actingAs(User::factory()->cashier()->create());

    $this->from('/admin/orders')->get('/admin')->assertRedirect(route('orders.index'));
});

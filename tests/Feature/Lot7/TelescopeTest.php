<?php

use App\Enums\Role;
use App\Models\User;
use App\Providers\TelescopeServiceProvider;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->seed(RoleSeeder::class);

    // Telescope est coupé pour la suite (phpunit.xml) : on l'active ici, routes comprises.
    config(['telescope.enabled' => true]);
    (new Laravel\Telescope\TelescopeServiceProvider(app()))->boot();
    app('router')->getRoutes()->refreshNameLookups();
});

test("Telescope répond à l'adresse personnalisée, pas à /telescope", function () {
    expect(route('telescope'))->toEndWith('/yvhswoflipjxgzvlfbwefcbd')
        ->and(collect(Route::getRoutes())->contains(fn ($r) => $r->uri() === 'telescope'))->toBeFalse();
});

test("seul l'administrateur ouvre Telescope, même en local", function () {
    app()->detectEnvironment(fn () => 'local');

    $this->get(route('telescope'))->assertRedirect(route('login'));

    $coordination = tap(User::factory()->create())->assignRole(Role::Coordination->value);
    $this->actingAs($coordination)->get(route('telescope'))->assertForbidden();
    $this->actingAs($coordination)->get(route('dashboard'))->assertDontSee('Supervision technique');

    $admin = tap(User::factory()->create())->assignRole(Role::Admin->value);
    $this->actingAs($admin)->get(route('telescope'))->assertOk();
    $this->actingAs($admin)->get(route('dashboard'))->assertSee('Supervision technique')->assertSee(route('telescope'), false);
});

test('les mots de passe ne sont pas enregistrés, même imbriqués dans un échange Livewire', function () {
    $provider = app()->getProvider(TelescopeServiceProvider::class);
    $scrub = (fn (array $data) => $this->scrub($data))->call($provider, [
        'components' => [['updates' => ['purge_password' => 'secret', 'name' => 'Bouaké']]],
        'password' => 'x',
    ]);

    expect($scrub)->toBe([
        'components' => [['updates' => ['purge_password' => '********', 'name' => 'Bouaké']]],
        'password' => '********',
    ]);
});

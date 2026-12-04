<?php

use App\Enums\Permission;
use App\Enums\Role;
use App\Imports\Ptba\PtbaAnalyzer;
use App\Imports\Ptba\PtbaImporter;
use App\Models\Direction;
use App\Models\Exercice;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Gate;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Role as RoleModel;
use Tests\Support\PtbaFixtures;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->dspa = Direction::factory()->create(['code' => 'DSPA']);
    Direction::factory()->create(['code' => 'DAF']);
    $this->exercice = Exercice::factory()->current()->create(['year' => 2025, 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
    app(PtbaImporter::class)->import(app(PtbaAnalyzer::class)->analyze(PtbaFixtures::legacyProjet(), $this->exercice), $this->exercice);

    $this->admin = tap(User::factory()->create())->assignRole(Role::Admin->value);
    $this->as = fn (Role $role, array $attributes = []) => tap(User::factory()->create($attributes))->assignRole($role->value);
});

test('par défaut, seuls les rôles transverses voient les finances', function () {
    foreach ([Role::Coordination, Role::DirecteurExecutif, Role::Lecteur, Role::Admin] as $role) {
        expect(Gate::forUser(($this->as)($role))->allows('view-finance'))->toBeTrue($role->value);
    }
    foreach ([Role::PointFocal, Role::DirecteurCentral, Role::GestionnaireParc] as $role) {
        expect(Gate::forUser(($this->as)($role))->allows('view-finance'))->toBeFalse($role->value);
    }
});

test("l'administrateur donne le droit au point focal, qui voit alors toutes les directions", function () {
    $focal = ($this->as)(Role::PointFocal, ['direction_id' => $this->dspa->id]);
    $this->actingAs($focal)->get(route('finance.index'))->assertForbidden();

    $this->actingAs($this->admin);
    Volt::test('admin.roles')
        ->assertSee('Voir les finances')
        ->call('toggle', Role::PointFocal->value, Permission::VoirFinances->value);

    $focal = $focal->fresh();
    $this->actingAs($focal)->get(route('finance.index'))
        ->assertOk()
        ->assertSee('Organiser deux ateliers')
        ->assertSee('Assurer la rémunération du personnel');
    $this->actingAs($focal)->get(route('dashboard'))->assertSee(route('finance.index'), false);
    expect(Gate::forUser($focal)->allows('manage-finance'))->toBeFalse();

    // Retrait du droit : l'accès se referme.
    $this->actingAs($this->admin);
    Volt::test('admin.roles')->call('toggle', Role::PointFocal->value, Permission::VoirFinances->value);
    $this->actingAs($focal->fresh())->get(route('finance.index'))->assertForbidden();
});

test('sans le droit, le tableau de bord reste ouvert mais sans chiffres financiers', function () {
    RoleModel::findByName(Role::Lecteur->value)->revokePermissionTo(Permission::VoirFinances->value);
    $lecteur = ($this->as)(Role::Lecteur);

    $this->actingAs($lecteur)->get(route('pilotage'))
        ->assertOk()
        ->assertSee('TDR en validation')
        ->assertDontSee("Taux d'engagement", false)
        ->assertDontSee('Suivi financier détaillé');
    $this->actingAs($lecteur)->get(route('finance.index'))->assertForbidden();
    $this->actingAs($lecteur)->get(route('finance.export', ['volet' => 'projet']))->assertForbidden();
    $this->actingAs($lecteur)->get(route('dashboard'))->assertDontSee(route('finance.index'), false);
});

test('la coordination sans le droit ne peut plus saisir non plus', function () {
    RoleModel::findByName(Role::Coordination->value)->revokePermissionTo(Permission::VoirFinances->value);

    expect(Gate::forUser(($this->as)(Role::Coordination))->allows('manage-finance'))->toBeFalse();
});

test("l'écran des droits est réservé à l'administrateur, dont les droits ne se retirent pas", function () {
    $this->actingAs(($this->as)(Role::Coordination))->get(route('admin.roles'))->assertForbidden();

    $this->actingAs($this->admin);
    Volt::test('admin.roles')->call('toggle', Role::Admin->value, Permission::VoirFinances->value)->assertStatus(422);
});

test('un nouveau passage du seeder ne réécrit pas les réglages', function () {
    RoleModel::findByName(Role::Lecteur->value)->revokePermissionTo(Permission::VoirFinances->value);

    $this->seed(RoleSeeder::class);

    expect(RoleModel::findByName(Role::Lecteur->value)->hasPermissionTo(Permission::VoirFinances->value))->toBeFalse();
});

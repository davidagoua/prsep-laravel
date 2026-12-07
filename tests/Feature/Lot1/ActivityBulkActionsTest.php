<?php

use App\Enums\Role;
use App\Models\Activity;
use App\Models\Direction;
use App\Models\Exercice;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->dspa = Direction::factory()->create(['code' => 'DSPA']);
    $this->daf = Direction::factory()->create(['code' => 'DAF']);
    $this->exercice = Exercice::factory()->current()->create(['year' => 2025, 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
    $this->admin = tap(User::factory()->create())->assignRole(Role::Admin->value);
    $this->focal = tap(User::factory()->create(['direction_id' => $this->dspa->id]))->assignRole(Role::PointFocal->value);
    $make = fn (int $n, array $attributes = []) => Activity::factory()->count($n)->create($attributes + ['exercice_id' => $this->exercice->id, 'direction_id' => $this->dspa->id]);
    $this->activities = $make(3, ['focal_user_id' => $this->focal->id]);
    $this->others = $make(2, ['label' => 'Activité hors sélection']);
});

test("l'administrateur assigne les activités sélectionnées à une direction", function () {
    $this->actingAs($this->admin);
    $ids = $this->activities->take(2)->pluck('id')->map(fn ($id) => (string) $id)->all();

    Volt::test('activities.index')
        ->set('selected', $ids)
        ->assertSee('2 activité(s) sélectionnée(s)')
        ->call('confirmAssign')
        ->call('assignDirection')->assertHasErrors('targetDirection')
        ->set('targetDirection', $this->daf->id)
        ->call('assignDirection')
        ->assertHasNoErrors()
        ->assertSet('selected', []);

    $moved = Activity::whereIn('id', $ids)->get();
    expect($moved->pluck('direction_id')->unique()->all())->toBe([$this->daf->id])
        // Le point focal de la DSPA n'est plus celui des activités passées à la DAF.
        ->and($moved->pluck('focal_user_id')->filter()->all())->toBe([])
        ->and(Activity::where('direction_id', $this->dspa->id)->count())->toBe(3);
});

test('tout le filtre peut être sélectionné, au-delà de la page', function () {
    $this->actingAs($this->admin);

    Volt::test('activities.index')
        ->set('search', 'hors sélection')
        ->set('selected', $this->others->pluck('id')->map(fn ($id) => (string) $id)->all())
        ->call('selectAllMatching')
        ->set('targetDirection', $this->daf->id)
        ->call('assignDirection');

    expect(Activity::where('direction_id', $this->daf->id)->pluck('id')->sort()->values()->all())
        ->toBe($this->others->pluck('id')->sort()->values()->all());
});

test('changer un filtre vide la sélection', function () {
    $this->actingAs($this->admin);

    Volt::test('activities.index')
        ->set('selected', [(string) $this->activities->first()->id])
        ->set('volet', 'programme')
        ->assertSet('selected', []);
});

test("les autres rôles n'ont ni cases à cocher ni action groupée", function () {
    $coordination = tap(User::factory()->create())->assignRole(Role::Coordination->value);
    $this->actingAs($coordination);

    Volt::test('activities.index')
        ->assertDontSee('Sélectionner les activités de la page')
        ->set('selected', [(string) $this->activities->first()->id])
        ->set('targetDirection', $this->daf->id)
        ->call('assignDirection')
        ->assertForbidden();

    expect(Activity::where('direction_id', $this->daf->id)->count())->toBe(0);
});

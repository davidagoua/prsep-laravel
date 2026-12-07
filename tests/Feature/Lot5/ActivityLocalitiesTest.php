<?php

use App\Enums\ExerciceStatus;
use App\Enums\Role;
use App\Models\Activity;
use App\Models\Direction;
use App\Models\Exercice;
use App\Models\Locality;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->dspa = Direction::factory()->create(['code' => 'DSPA']);
    $this->exercice = Exercice::factory()->current()->create(['year' => 2025, 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
    $this->activity = Activity::factory()->create(['exercice_id' => $this->exercice->id, 'direction_id' => $this->dspa->id]);
    $this->focal = tap(User::factory()->create(['direction_id' => $this->dspa->id]))->assignRole(Role::PointFocal->value);
});

test("le point focal crée une localité et l'ajoute à l'activité", function () {
    $this->actingAs($this->focal);

    Volt::test('activities.localities', ['activityId' => $this->activity->id])
        ->call('open')
        ->set('name', '  Bouaké ')
        ->set('drena', 'DRENA Bouaké 1')
        ->set('latitude', '7.6899')
        ->set('longitude', '-5.0303')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSee('Bouaké')
        ->assertSee('7.6899, -5.0303');

    $locality = Locality::sole();
    expect($locality->name)->toBe('Bouaké')
        ->and($this->activity->localities()->pluck('localities.id')->all())->toBe([$locality->id])
        ->and($this->activity->localities()->first()->pivot->added_by)->toBe($this->focal->id);

    // La page de l'activité affiche la carte des localités.
    $this->get(route('activities.show', $this->activity))->assertOk()->assertSee("Localités d'exécution", false)->assertSee('Bouaké');
});

test('une localité connue est retrouvée sans accent, puis réutilisée sans doublon', function () {
    $known = Locality::create(['name' => 'Bouaké', 'drena' => 'DRENA Bouaké 1']);
    $other = Activity::factory()->create(['exercice_id' => $this->exercice->id, 'direction_id' => $this->dspa->id]);
    $this->actingAs($this->focal);

    Volt::test('activities.localities', ['activityId' => $other->id])
        ->set('search', 'bouake')
        ->assertSee('DRENA Bouaké 1')
        ->call('attach', $known->id);

    // Créer « bouaké » dans la même DRENA reprend la localité existante.
    Volt::test('activities.localities', ['activityId' => $this->activity->id])
        ->set('name', 'bouaké')->set('drena', 'drena bouaké 1')
        ->call('create');

    expect(Locality::count())->toBe(1)
        ->and($known->activities()->count())->toBe(2);
});

test('les coordonnées vont par paire et restent dans les bornes', function () {
    $this->actingAs($this->focal);

    Volt::test('activities.localities', ['activityId' => $this->activity->id])
        ->set('name', 'Korhogo')->set('latitude', '95')
        ->call('create')
        ->assertHasErrors(['latitude', 'longitude']);
    expect(Locality::count())->toBe(0);
});

test('retirer une localité ne la supprime pas du référentiel', function () {
    $locality = Locality::create(['name' => 'Man']);
    $this->activity->localities()->attach($locality);
    $this->actingAs($this->focal);

    Volt::test('activities.localities', ['activityId' => $this->activity->id])->call('detach', $locality->id);

    expect($this->activity->localities()->count())->toBe(0)->and(Locality::count())->toBe(1);
});

test('hors de sa direction ou sur un exercice clos, on ne modifie pas les localités', function () {
    $lecteur = tap(User::factory()->create())->assignRole(Role::Lecteur->value);
    $this->actingAs($lecteur);
    Volt::test('activities.localities', ['activityId' => $this->activity->id])
        ->assertDontSee('Ajouter')
        ->call('open')->assertForbidden();

    $this->exercice->update(['status' => ExerciceStatus::Clos]);
    $this->actingAs($this->focal);
    Volt::test('activities.localities', ['activityId' => $this->activity->id])->call('open')->assertForbidden();
});

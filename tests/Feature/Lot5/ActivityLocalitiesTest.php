<?php

use App\Enums\ExerciceStatus;
use App\Enums\Role;
use App\Models\Activity;
use App\Models\Direction;
use App\Models\Exercice;
use App\Models\Locality;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Http;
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

test('modifier une localité place sur la carte une localité saisie sans position', function () {
    $locality = Locality::create(['name' => 'Man']);
    $this->activity->localities()->attach($locality);
    $this->actingAs($this->focal);

    Volt::test('activities.localities', ['activityId' => $this->activity->id])
        ->assertSee('Sans position : absente de la carte.')
        ->call('edit', $locality->id)
        ->assertSet('name', 'Man')
        ->assertSee('Modifier la localité')
        ->set('latitude', '7.412')->set('longitude', '-7.553')
        ->call('create')
        ->assertHasNoErrors()
        ->assertDontSee('Sans position : absente de la carte.')
        ->assertSee(route('map', ['localite' => $locality->id]), false);

    expect(Locality::count())->toBe(1)
        ->and($locality->fresh())->latitude->toBe(7.412)->longitude->toBe(-7.553);
});

test("on ne modifie que les localités de l'activité", function () {
    $foreign = Locality::create(['name' => 'Odienné']);
    $this->actingAs($this->focal);

    Volt::test('activities.localities', ['activityId' => $this->activity->id])->call('edit', $foreign->id)->assertNotFound();
});

test("la carte affiche les localités placées des activités visibles de l'exercice", function () {
    Http::fake(['*' => Http::response('', 500)]);
    $daf = Direction::factory()->create(['code' => 'DAF']);
    $hidden = Activity::factory()->create(['exercice_id' => $this->exercice->id, 'direction_id' => $daf->id, 'label' => 'Activité DAF']);

    $placed = Locality::create(['name' => 'Bouaké', 'latitude' => 7.6899, 'longitude' => -5.0303]);
    $unplaced = Locality::create(['name' => 'Sans coordonnées']);
    $other = Locality::create(['name' => 'Korhogo', 'latitude' => 9.45, 'longitude' => -5.63]);
    $this->activity->localities()->attach([$placed->id, $unplaced->id]);
    $hidden->localities()->attach($other);

    // Le point focal de la DSPA ne voit que les localités de ses activités.
    $this->actingAs($this->focal)->get(route('map', ['localite' => $placed->id]))->assertOk();
    $map = Volt::test('map', ['focus' => $placed->id]);
    expect($map->instance()->localities)->toHaveCount(1)
        ->and($map->instance()->localities[0])->toMatchArray(['name' => 'Bouaké', 'lat' => 7.6899, 'lng' => -5.0303])
        ->and($map->instance()->localities[0]['activities'])->toBe([[
            'code' => $this->activity->code, 'label' => $this->activity->label, 'direction' => 'DSPA', 'url' => route('activities.show', $this->activity),
        ]])
        ->and($map->instance()->config()['focus'])->toBe($placed->id);

    $coordination = tap(User::factory()->create())->assignRole(Role::Coordination->value);
    $this->actingAs($coordination);
    expect(collect(Volt::test('map')->instance()->localities)->pluck('name')->all())->toBe(['Bouaké', 'Korhogo']);
});

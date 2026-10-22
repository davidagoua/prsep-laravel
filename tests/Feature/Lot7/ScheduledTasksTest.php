<?php

use App\Enums\ReportType;
use App\Enums\Role;
use App\Models\Direction;
use App\Models\Exercice;
use App\Models\Fleet\Vehicle;
use App\Models\PtbaImport;
use App\Models\ReportObligation;
use App\Models\User;
use App\Notifications\RemindersDigest;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Notification::fake();

    $this->dspa = Direction::factory()->create(['code' => 'DSPA']);
    $this->exercice = Exercice::factory()->current()->create(['year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
    $this->exercice->generatePeriodes();

    $role = fn (Role $r, array $attributes = []) => tap(User::factory()->create($attributes))->assignRole($r->value);
    $this->manager = $role(Role::GestionnaireParc);
    $this->focal = $role(Role::PointFocal, ['direction_id' => $this->dspa->id]);
    $this->idle = $role(Role::Lecteur);
});

describe('relances', function () {
    test('un résumé par utilisateur concerné, rien pour les autres', function () {
        Vehicle::create(['plate' => 'A', 'brand' => 'X', 'model' => 'Y', 'mileage' => 10_000, 'next_service_km' => 10_200]);
        ReportObligation::create([
            'exercice_id' => $this->exercice->id, 'type' => ReportType::MensuelProjet, 'direction_id' => $this->dspa->id,
            'periode_id' => $this->exercice->periodes()->where('type', 'mois')->where('number', 3)->value('id'), 'due_on' => today()->subDays(2),
        ]);

        $this->artisan('sigpro:relances')->expectsOutputToContain('2 relance(s) envoyée(s)')->assertSuccessful();

        Notification::assertSentTo($this->manager, RemindersDigest::class, fn ($n) => $n->total() === 1
            && $n->sections[0]['title'] === 'Entretiens à prévoir');
        Notification::assertSentTo($this->focal, RemindersDigest::class, fn ($n) => $n->sections[0]['title'] === 'Rapports à remettre');
        Notification::assertNotSentTo($this->idle, RemindersDigest::class);
    });

    test('ni compte désactivé ni envoi en simulation', function () {
        Vehicle::create(['plate' => 'A', 'brand' => 'X', 'model' => 'Y', 'mileage' => 10_000, 'next_service_km' => 10_200]);
        $this->manager->update(['is_active' => false]);

        $this->artisan('sigpro:relances')->expectsOutputToContain('0 relance(s)')->assertSuccessful();

        $this->manager->update(['is_active' => true]);
        $this->artisan('sigpro:relances --dry-run')->expectsOutputToContain('1 relance(s) à envoyer')->assertSuccessful();

        Notification::assertNothingSent();
    });

    test("l'e-mail résume chaque section et renvoie vers « À traiter »", function () {
        $mail = (new RemindersDigest([
            ['title' => 'À valider', 'description' => 'TDR qui attendent votre décision.', 'count' => 3],
            ['title' => 'Entretiens à prévoir', 'description' => 'Kilométrage proche.', 'count' => 1],
        ]))->toMail($this->manager);

        expect($mail->subject)->toBe('[SIGPRO] 4 éléments en attente')
            ->and(implode("\n", $mail->introLines))->toContain('**À valider** : 3')
            ->and($mail->actionUrl)->toBe(route('inbox'));
    });
});

test('les analyses abandonnées sont annulées et leurs fichiers supprimés', function () {
    Storage::fake('local');
    $make = function (string $status, int $daysAgo) {
        $import = PtbaImport::create([
            'exercice_id' => $this->exercice->id, 'user_id' => $this->focal->id, 'volet' => 'projet', 'format' => 'sigpro',
            'original_name' => 'ptba.xlsx', 'path' => "imports/{$status}-{$daysAgo}.xlsx", 'status' => $status,
        ]);
        Storage::disk('local')->put($import->path, 'xlsx');
        Storage::disk('local')->put($import->parsedPath(), '{}');
        PtbaImport::whereKey($import->id)->update(['updated_at' => now()->subDays($daysAgo)]);

        return $import;
    };
    $abandoned = $make(PtbaImport::ANALYSED, 3);
    $recent = $make(PtbaImport::ANALYSED, 0);
    $done = $make(PtbaImport::DONE, 3);

    $this->artisan('sigpro:purger-imports')->assertSuccessful();

    expect($abandoned->fresh()->status)->toBe(PtbaImport::CANCELLED)
        ->and(Storage::disk('local')->exists($abandoned->path))->toBeFalse()
        ->and($recent->fresh()->status)->toBe(PtbaImport::ANALYSED)
        ->and(Storage::disk('local')->exists($recent->path))->toBeTrue()
        ->and(Storage::disk('local')->exists($done->path))->toBeTrue()
        ->and(Storage::disk('local')->exists($done->parsedPath()))->toBeFalse();
});

test('les relances et le nettoyage sont planifiés', function () {
    $commands = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command)->implode("\n");

    expect($commands)->toContain('sigpro:relances')->toContain('sigpro:purger-imports');
});

<?php

use App\Enums\ReportType;
use App\Enums\Role;
use App\Finance\EngagementCarryOver;
use App\Finance\FinanceService;
use App\Imports\Ptba\PtbaAnalyzer;
use App\Imports\Ptba\PtbaImporter;
use App\Models\Activity;
use App\Models\Direction;
use App\Models\Drf;
use App\Models\Engagement;
use App\Models\Exercice;
use App\Models\Payment;
use App\Models\Report;
use App\Models\Tdr;
use App\Models\User;
use App\Models\WorkflowTransition;
use App\Notifications\ReportNotification;
use App\Notifications\TdrNotification;
use App\Reporting\ReportWorkflow;
use App\Support\ExercicePurge;
use App\Workflow\TdrWorkflow;
use Database\Seeders\RoleSeeder;
use Database\Seeders\Support\DemoDocx;
use Database\Seeders\WorkflowCircuitSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Volt\Volt;
use Tests\Support\PtbaFixtures;

beforeEach(function () {
    Storage::fake(TdrWorkflow::DISK);
    Storage::fake(ReportWorkflow::DISK);
    Storage::fake('local');
    Notification::fake();
    $this->seed([RoleSeeder::class, WorkflowCircuitSeeder::class]);

    $this->dspa = Direction::factory()->create(['code' => 'DSPA']);
    Direction::factory()->create(['code' => 'DAF']);
    $user = fn (Role $r, ?Direction $d = null) => tap(User::factory()->create(['direction_id' => $d?->id]))->assignRole($r->value);
    $this->admin = $user(Role::Admin);
    $this->coordination = $user(Role::Coordination);
    $this->focal = $user(Role::PointFocal, $this->dspa);

    // Deux exercices avec le même PTBA ; 2025 est celui qu'on vide.
    $this->old = Exercice::factory()->create(['year' => 2025, 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
    $this->new = Exercice::factory()->current()->create(['year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
    foreach ([$this->old, $this->new] as $exercice) {
        $exercice->generatePeriodes();
        app(PtbaImporter::class)->import(app(PtbaAnalyzer::class)->analyze(PtbaFixtures::legacyProjet(), $exercice), $exercice);
    }
    $this->a2025 = Activity::where('exercice_id', $this->old->id)->where('label', 'Organiser deux ateliers')->first();
    $this->a2026 = Activity::where('exercice_id', $this->new->id)->where('import_key', $this->a2025->import_key)->first();

    $this->finance = app(FinanceService::class);
});

/** Données de 2025 (et un peu de 2026) dans chaque module. */
function seedExercices(): void
{
    $t = test();
    $f = $t->finance;

    $tdr = app(TdrWorkflow::class)->create($t->a2025, $t->focal, 'TDR atelier', UploadedFile::fake()->create('tdr.docx', 20, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
    $t->tdrPath = $tdr->document->path;
    $mars = $t->old->periodes()->where('type', 'mois')->where('number', 3)->first();
    $report = app(ReportWorkflow::class)->create($t->old, ReportType::MensuelProjet, $mars, $t->dspa, false, $t->focal, DemoDocx::make('Fiche', ['Mars']));
    $t->reportPath = $report->documents()->first()->path;

    // Engagement 2025 en partie payé, puis report du solde sur 2026.
    $e = $f->saveEngagement($t->a2025, $t->coordination, ['amount' => 500_000, 'engaged_on' => '2025-03-01']);
    $p2025 = $f->savePayment($t->a2025, $t->coordination, ['amount' => 200_000, 'paid_on' => '2025-03-15', 'engagement_id' => $e->id]);
    $p2025b = $f->savePayment($t->a2025, $t->coordination, ['amount' => 50_000, 'paid_on' => '2025-12-20', 'engagement_id' => $e->id]);
    app(EngagementCarryOver::class)->run($t->old, $t->new, $t->coordination);
    $carried = Engagement::where('exercice_id', $t->new->id)->sole();
    $p2026 = $f->savePayment($t->a2026, $t->coordination, ['amount' => 100_000, 'paid_on' => '2026-02-01', 'engagement_id' => $carried->id]);

    // Une DRF ne portant que du 2025 (supprimée), une DRF mixte (conservée).
    $f->attachPayments($t->drf2025 = $f->createDrf($t->coordination, 1, '2025-04-01', null), $t->coordination, [$p2025->id]);
    $f->attachPayments($t->mixed = $f->createDrf($t->coordination, 2, '2026-02-10', null), $t->coordination, [$p2025b->id, $p2026->id]);

    // Import de PTBA avec son fichier, notifications liées au TDR et au rapport.
    Storage::disk('local')->put('imports/ptba-2025.xlsx', 'xlsx');
    DB::table('ptba_imports')->insert(['exercice_id' => $t->old->id, 'volet' => 'projet', 'format' => 'legacy', 'original_name' => 'ptba.xlsx', 'path' => 'imports/ptba-2025.xlsx', 'status' => 'imported', 'created_at' => now(), 'updated_at' => now()]);
    foreach ([['tdr_id' => $tdr->id], ['report_id' => $report->id], ['tdr_id' => 999_999]] as $i => $data) {
        DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => isset($data['report_id']) ? ReportNotification::class : TdrNotification::class,
            'notifiable_type' => User::class, 'notifiable_id' => $t->focal->id, 'data' => json_encode($data), 'created_at' => now(), 'updated_at' => now()]);
    }
}

test("l'aperçu compte ce qui sera supprimé", function () {
    seedExercices();

    expect(app(ExercicePurge::class)->preview($this->old))->toMatchArray([
        'activities' => Activity::where('exercice_id', $this->old->id)->count(),
        'tdrs' => 1, 'reports' => 1, 'engagements' => 1, 'payments' => 2, 'drfs' => 1, 'imports' => 1,
    ]);
});

test("la suppression vide l'exercice, ses fichiers et ses notifications, sans toucher aux autres", function () {
    seedExercices();
    $before2026 = Activity::where('exercice_id', $this->new->id)->count();

    app(ExercicePurge::class)->run($this->old, $this->admin);

    expect(Activity::where('exercice_id', $this->old->id)->count())->toBe(0)
        ->and(DB::table('budget_lines')->where('exercice_id', $this->old->id)->count())->toBe(0)
        ->and(Tdr::count())->toBe(0)
        ->and(Report::count())->toBe(0)
        ->and(WorkflowTransition::count())->toBe(0)
        ->and(DB::table('ptba_imports')->count())->toBe(0)
        ->and(Payment::where('exercice_id', $this->old->id)->count())->toBe(0)
        ->and(DB::table('notifications')->pluck('data')->all())->toBe([json_encode(['tdr_id' => 999_999])]);
    Storage::disk(TdrWorkflow::DISK)->assertMissing($this->tdrPath);
    Storage::disk(ReportWorkflow::DISK)->assertMissing($this->reportPath);
    Storage::disk('local')->assertMissing('imports/ptba-2025.xlsx');

    // 2026 intact : activités, engagement reporté devenu ordinaire, DRF mixte gardée avec son paiement 2026.
    expect(Activity::where('exercice_id', $this->new->id)->count())->toBe($before2026)
        ->and(Engagement::where('exercice_id', $this->new->id)->sole())->carried_from_id->toBeNull()->amount->toBe(250_000)
        ->and(Drf::find($this->drf2025->id))->toBeNull()
        ->and($this->mixed->fresh()->payments()->count())->toBe(1);

    // L'exercice et ses périodes restent : on peut réimporter.
    expect($this->old->fresh())->not->toBeNull()->and($this->old->periodes()->count())->toBeGreaterThan(0);
});

test("vider l'exercice qui a reçu un report rend le solde à l'engagement d'origine", function () {
    seedExercices();
    $origin = Engagement::where('exercice_id', $this->old->id)->sole();
    expect($origin->carried_amount)->toBe(250_000);

    app(ExercicePurge::class)->run($this->new, $this->admin);

    expect($origin->fresh()->carried_amount)->toBe(0)
        ->and(Activity::where('exercice_id', $this->old->id)->count())->toBeGreaterThan(0)
        ->and($this->mixed->fresh()->payments()->count())->toBe(1);
});

test('la suppression exige le mot de passe de l\'administrateur', function () {
    seedExercices();
    $this->actingAs($this->admin);

    Volt::test('admin.exercices')
        ->call('confirmPurge', $this->old->id)
        ->assertSee('Supprimer les données')
        ->set('purge_password', 'mauvais')
        ->call('purge')
        ->assertHasErrors('purge_password');
    expect(Activity::where('exercice_id', $this->old->id)->count())->toBeGreaterThan(0);

    Volt::test('admin.exercices')
        ->call('confirmPurge', $this->old->id)
        ->set('purge_password', 'password')
        ->call('purge')
        ->assertHasNoErrors();
    expect(Activity::where('exercice_id', $this->old->id)->count())->toBe(0);
});

test("seul l'administrateur peut vider un exercice", function () {
    $this->actingAs($this->coordination);

    Volt::test('admin.exercices')->assertForbidden();
});

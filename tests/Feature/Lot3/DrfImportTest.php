<?php

use App\Enums\DrfStatus;
use App\Enums\Role;
use App\Finance\FinanceException;
use App\Finance\FinanceService;
use App\Imports\Drf\DrfTrackingAnalyzer;
use App\Imports\Drf\DrfTrackingImporter;
use App\Imports\Ptba\PtbaAnalyzer;
use App\Imports\Ptba\PtbaImporter;
use App\Models\Activity;
use App\Models\Drf;
use App\Models\Engagement;
use App\Models\Exercice;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\DirectionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

/*
 * Vrai fichier de suivi des DRF du projet (« Suivi DRF 18 au 14/06/2025 »), copié dans tests/fixtures/drf.
 * Il comporte trois lignes payées au-delà de l'engagement (lignes 37, 44 et 179) : corrigées dans une copie
 * pour les tests d'import, comme l'utilisateur le ferait dans Excel.
 */

beforeEach(function () {
    $this->seed([RoleSeeder::class, DirectionSeeder::class]);
    $this->exercice = Exercice::factory()->current()->create(['year' => 2025, 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
    $this->coordination = tap(User::factory()->create())->assignRole(Role::Coordination->value);
    $this->analyzer = app(DrfTrackingAnalyzer::class);
    $this->importer = app(DrfTrackingImporter::class);
});

function trackingFile(): string
{
    return base_path('tests/fixtures/drf/suivi-drf-18.xlsx');
}

/** Copie du suivi où les paiements des lignes 37, 44 et 179 sont couverts par leur engagement. */
function correctedTrackingFile(): string
{
    static $path;
    if ($path && is_file($path)) {
        return $path;
    }

    // Modification directe des cellules dans le XML : réenregistrer le classeur avec PhpSpreadsheet
    // recalculerait toutes les formules et l'étendrait à des milliers de colonnes.
    $path = tempnam(sys_get_temp_dir(), 'drf').'.xlsx';
    copy(trackingFile(), $path);
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
    foreach (['E37' => 13_395_000, 'E44' => 128_000, 'E179' => 16_450_000] as $cell => $amount) {
        $xml = preg_replace('#<c r="'.$cell.'"( s="\d+")?(?:/>|>.*?</c>)#s', '<c r="'.$cell.'"$1><v>'.$amount.'</v></c>', $xml, 1, $count);
        expect($count)->toBe(1);
    }
    $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
    $zip->close();

    return $path;
}

function importPtbaFrom(string $path, Exercice $exercice): void
{
    app(PtbaImporter::class)->import(app(PtbaAnalyzer::class)->analyze($path, $exercice), $exercice);
}

/** @return array<string, string> une date par nouvelle DRF : le 1er du mois, DRF 7 en janvier 2025… */
function drfDates($tracking): array
{
    return collect($tracking->newDrfs())->map(fn ($d) => sprintf('2025-%02d-01', min(12, max(1, $d['number'] - 6))))->all();
}

test('lecture du fichier réel : engagements, DRF et anomalies', function () {
    importPtbaFrom(trackingFile(), $this->exercice);

    $tracking = $this->analyzer->analyze(trackingFile(), $this->exercice);
    $messages = collect($tracking->issues)->groupBy('level')->map->pluck('message');

    expect($tracking->summary())->toMatchArray([
        'activities' => 86,
        'entries' => 105,
        'engaged' => 4_702_535_211, // ligne « TOTAL PROJET » : 4 702 535 210,6
        'paid' => 3_461_912_152,
        'drfs' => 12,
    ])
        ->and(collect($tracking->drfs)->pluck('name')->all())->toBe(['DRF 2 à 6', 'DRF 7', 'DRF 8', 'DRF 9', 'DRF 10', 'DRF 11', 'DRF 12', 'DRF 13', 'DRF 14', 'DRF 16', 'DRF 17', 'DRF 18'])
        ->and($tracking->drfs['18']['total'])->toBe(176_478_044)
        ->and($tracking->drfs['18']['declared'])->toBe(176_478_044);

    // Les trois paiements au-delà de l'engagement bloquent l'import, aux bonnes lignes du classeur.
    expect(collect($tracking->issues)->where('level', 'error')->pluck('row')->all())->toBe([37, 44, 179])
        ->and($messages['error']->implode("\n"))->toContain('Contrat  du comptable ASSALE')->toContain('16 450 000 FCFA payés pour 14 100 000 FCFA engagés')
        // Le total « DRF 2 à 6 » est saisi en dur dans le fichier et ne correspond pas au détail.
        ->and($messages['warning']->implode("\n"))->toContain('DRF 2 à 6 : 1 416 011 922 FCFA lus dans le détail, 1 401 264 475 FCFA');

    expect(fn () => $this->importer->import($tracking, $this->exercice, $this->coordination, drfDates($tracking)))
        ->toThrow(FinanceException::class, 'erreurs');
});

test('les contrats du personnel (lignes « T ») donnent un engagement chacun', function () {
    importPtbaFrom(trackingFile(), $this->exercice);
    $tracking = $this->analyzer->analyze(trackingFile(), $this->exercice);

    $contracts = collect($tracking->entries)->where('activity_label', 'Assurer la rémunération du personnel');
    expect($contracts)->toHaveCount(20)
        ->and($contracts->sum('engaged'))->toBe(598_463_502) // ligne 164, somme des contrats
        ->and($contracts->firstWhere('row', 165))->label->toBe('Contrat du coordonateur du Projet PRSEB')->engaged->toBe(71_703_930);
});

test('import du suivi corrigé, puis réimport sans doublon', function () {
    importPtbaFrom(correctedTrackingFile(), $this->exercice);
    $tracking = $this->analyzer->analyze(correctedTrackingFile(), $this->exercice);
    expect($tracking->hasErrors())->toBeFalse();
    $summary = $tracking->summary();

    $stats = $this->importer->import($tracking, $this->exercice, $this->coordination, drfDates($tracking));

    expect($stats)->toMatchArray(['drfs' => 12, 'engagements_created' => 105, 'engagements_updated' => 0, 'payments' => $summary['payments'], 'amount' => $summary['paid']])
        ->and(Drf::count())->toBe(12)
        ->and(Drf::where('number', 2)->first())->name()->toBe('DRF 2 à 6')->status->toBe(DrfStatus::Soumise)
        ->and(Drf::nextNumber())->toBe(19)
        ->and((int) Drf::where('number', 18)->first()->payments()->sum('amount'))->toBe(176_478_044)
        ->and((int) Payment::sum('amount'))->toBe($summary['paid'])
        ->and((int) Engagement::sum('amount'))->toBe($summary['engaged']);

    // Les montants de l'exercice reprennent ceux du fichier, activité par activité.
    $financials = Activity::withFinancials($this->exercice->id)->where('exercice_id', $this->exercice->id)->get();
    expect((int) $financials->sum('engaged'))->toBe($summary['engaged'])
        ->and((int) $financials->sum('paid'))->toBe($summary['paid'])
        ->and($financials->filter(fn ($a) => $a->paid > $a->engaged))->toBeEmpty();

    // Réimport du même fichier : les DRF existent déjà, rien n'est ajouté.
    $again = $this->analyzer->analyze(correctedTrackingFile(), $this->exercice);
    expect($again->newDrfs())->toBe([])
        ->and($this->importer->import($again, $this->exercice, $this->coordination, []))
        ->toMatchArray(['drfs' => 0, 'engagements_created' => 0, 'engagements_updated' => 105, 'payments' => 0])
        ->and((int) Payment::sum('amount'))->toBe($summary['paid']);
});

test('une DRF déjà saisie dans SIGPRO n\'est pas modifiée par l\'import', function () {
    importPtbaFrom(correctedTrackingFile(), $this->exercice);
    app(FinanceService::class)->createDrf($this->coordination, 7, '2025-01-15', 'Saisie à la main');

    $tracking = $this->analyzer->analyze(correctedTrackingFile(), $this->exercice);
    expect($tracking->hasErrors())->toBeFalse()
        ->and(array_keys($tracking->newDrfs()))->not->toContain('7')
        ->and(collect($tracking->issues)->pluck('message')->implode("\n"))->toContain('DRF 7 déjà enregistrée dans SIGPRO (0 FCFA, 62 091 331 FCFA dans le fichier)');

    $this->importer->import($tracking, $this->exercice, $this->coordination, drfDates($tracking));
    expect(Drf::where('number', 7)->sole()->payments()->count())->toBe(0);
});

test('le PTBA de l\'exercice doit être importé avant le suivi', function () {
    $tracking = $this->analyzer->analyze(correctedTrackingFile(), $this->exercice);

    expect($tracking->hasErrors())->toBeTrue()
        ->and(collect($tracking->issues)->where('level', 'error')->pluck('message')->implode("\n"))->toContain('importez d\'abord le PTBA');
});

test('une date est exigée pour chaque nouvelle DRF', function () {
    importPtbaFrom(correctedTrackingFile(), $this->exercice);
    $tracking = $this->analyzer->analyze(correctedTrackingFile(), $this->exercice);

    expect(fn () => $this->importer->import($tracking, $this->exercice, $this->coordination, ['7' => '2025-01-01']))
        ->toThrow(FinanceException::class, 'date de la DRF 2 à 6');
    expect(Drf::count())->toBe(0);
});

test('assistant : analyse, dates des DRF, import', function () {
    Storage::fake('local');
    importPtbaFrom(correctedTrackingFile(), $this->exercice);
    $this->actingAs($this->coordination);

    $page = Volt::test('finance.drf-import')
        ->set('file', UploadedFile::fake()->createWithContent('Suivi DRF18.xlsx', file_get_contents(correctedTrackingFile())))
        ->call('analyze')
        ->assertHasNoErrors()
        ->assertSee('DRF 2 à 6')
        ->assertSee('3 461 912 152')
        ->call('confirm')
        ->assertHasErrors('dates.18');

    foreach (drfDates($this->analyzer->analyze(correctedTrackingFile(), $this->exercice)) as $key => $date) {
        $page->set("dates.{$key}", $date);
    }
    $page->call('confirm')->assertHasNoErrors()->assertSee('Import terminé')->assertSet('path', null);

    expect(Drf::count())->toBe(12)
        ->and(Storage::disk('local')->files('imports'))->toBe([]);
});

test('réservé à la coordination', function () {
    $focal = tap(User::factory()->create())->assignRole(Role::PointFocal->value);

    $this->actingAs($focal)->get(route('finance.drf-import'))->assertForbidden();
    $this->actingAs($this->coordination)->get(route('finance.drf-import'))->assertOk()->assertSee('Importer un suivi des DRF');
});

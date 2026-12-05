<?php

use App\Imports\Ptba\PtbaAnalyzer;
use App\Imports\Ptba\PtbaImporter;
use App\Models\Activity;
use App\Models\BudgetLine;
use App\Models\Exercice;
use Database\Seeders\DirectionSeeder;

/*
 * Vrais fichiers PTBA du projet Django (prsep-django/app/data), copiés dans tests/fixtures/django.
 * Les chiffres attendus ont été relevés à l'analyse : un écart signale une régression des lecteurs.
 */

beforeEach(function () {
    $this->seed(DirectionSeeder::class);
    $this->exercice = Exercice::factory()->current()->create(['year' => 2025, 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
    $this->analyzer = app(PtbaAnalyzer::class);
});

function djangoFile(string $name): string
{
    return base_path("tests/fixtures/django/{$name}");
}

test('lecture complète, sans erreur bloquante', function (string $file, string $format, array $nodes, int $activities, int $lines, int $total, array $unknown) {
    $parsed = $this->analyzer->analyze(djangoFile($file), $this->exercice);
    $summary = $this->analyzer->summarize($parsed, $this->exercice);
    $messages = collect($parsed->issues)->pluck('message')->implode("\n");

    expect($parsed->format)->toBe($format)
        ->and($parsed->hasErrors())->toBeFalse()
        ->and(collect($parsed->nodes)->countBy('type')->all())->toBe($nodes)
        ->and($parsed->activities)->toHaveCount($activities)
        ->and($summary['lines'])->toBe($lines)
        ->and($summary['total'])->toBe($total);

    // Les sigles absents du référentiel des 25 directions sont signalés avant l'import.
    foreach ($unknown as $code) {
        expect($messages)->toContain("Structure « {$code} » inconnue");
    }
})->with([
    // Total projet = ligne « TOTAL PROJET » du fichier pour 2025 (6 256 950 294,79) : les coûts 2025 saisis à zéro ne comptent pas.
    'projet' => ['ptba-projet.xlsx', 'legacy_projet', ['project_component' => 1, 'project_subcomponent' => 5, 'project_indicator' => 24], 189, 145, 6_256_950_303, ['SPM', 'RAF', 'DCSPA', 'DE']],
    // « 2.1 » Évaluation (feuille 5) et « 3.1 » DE (feuille 18) sont distincts des 2.1 / 3.1 d'autres feuilles ; volet transversal (DSE, CT) reconnu.
    'programme' => ['ptba-programme.xlsx', 'legacy_programme', ['result_domain' => 6, 'result_subdomain' => 17, 'programme_component' => 37, 'programme_action' => 73], 400, 815, 82_790_742_351, ['DE', 'DCSPA']],
]);

test("l'import reprend exactement l'aperçu, et le réimport ne crée pas de doublons", function (string $file) {
    $parsed = $this->analyzer->analyze(djangoFile($file), $this->exercice);
    $summary = $this->analyzer->summarize($parsed, $this->exercice);
    $importer = app(PtbaImporter::class);

    $first = $importer->import($parsed, $this->exercice);

    expect($first)->toBe(['created' => $summary['activities'], 'updated' => 0, 'lines' => $summary['lines']])
        ->and(Activity::count())->toBe($summary['activities'])
        ->and((int) BudgetLine::sum('amount'))->toBe($summary['total']);

    $second = $importer->import($this->analyzer->analyze(djangoFile($file), $this->exercice), $this->exercice);

    expect($second)->toBe(['created' => 0, 'updated' => $summary['activities'], 'lines' => $summary['lines']])
        ->and(Activity::count())->toBe($summary['activities'])
        ->and(BudgetLine::count())->toBe($summary['lines'])
        ->and((int) BudgetLine::sum('amount'))->toBe($summary['total']);
})->with(['ptba-projet.xlsx', 'ptba-programme.xlsx']);

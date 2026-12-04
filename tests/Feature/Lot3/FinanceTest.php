<?php

use App\Enums\DrfStatus;
use App\Enums\Permission;
use App\Enums\Role;
use App\Finance\EngagementCarryOver;
use App\Finance\FinanceException;
use App\Finance\FinanceService;
use App\Imports\Ptba\PtbaAnalyzer;
use App\Imports\Ptba\PtbaImporter;
use App\Models\Activity;
use App\Models\Direction;
use App\Models\Drf;
use App\Models\Exercice;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Livewire\Volt\Volt;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\PtbaFixtures;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->dspa = Direction::factory()->create(['code' => 'DSPA']);
    Direction::factory()->create(['code' => 'DAF']);
    $this->exercice = Exercice::factory()->current()->create(['year' => 2025, 'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
    app(PtbaImporter::class)->import(app(PtbaAnalyzer::class)->analyze(PtbaFixtures::legacyProjet(), $this->exercice), $this->exercice);

    $this->finance = app(FinanceService::class);
    $this->coordination = tap(User::factory()->create())->assignRole(Role::Coordination->value);
    $this->focal = tap(User::factory()->create(['direction_id' => $this->dspa->id]))->assignRole(Role::PointFocal->value);
    $this->ateliers = Activity::where('label', 'Organiser deux ateliers')->first(); // planifié : 600 000
});

function engage(Activity $a, User $u, int $amount, array $extra = [])
{
    return app(FinanceService::class)->saveEngagement($a, $u, ['amount' => $amount, 'engaged_on' => '2025-03-01'] + $extra);
}

function pay(Activity $a, User $u, int $amount, array $extra = [])
{
    return app(FinanceService::class)->savePayment($a, $u, ['amount' => $amount, 'paid_on' => '2025-03-15'] + $extra);
}

describe('règles de gestion', function () {
    test('on ne paie pas plus que ce qui est engagé', function () {
        engage($this->ateliers, $this->coordination, 400_000);
        pay($this->ateliers, $this->coordination, 300_000);

        expect(fn () => pay($this->ateliers, $this->coordination, 150_000))
            ->toThrow(FinanceException::class, 'reste à payer de l\'activité (100 000 FCFA)');
    });

    test('ni plus que le reste d\'un engagement précis', function () {
        $hotel = engage($this->ateliers, $this->coordination, 200_000, ['label' => 'Hôtel']);
        engage($this->ateliers, $this->coordination, 300_000, ['label' => 'Transport']);

        expect(fn () => pay($this->ateliers, $this->coordination, 250_000, ['engagement_id' => $hotel->id]))
            ->toThrow(FinanceException::class, 'cet engagement');
    });

    test('un engagement payé ne se supprime pas et ne descend pas sous ses paiements', function () {
        $e = engage($this->ateliers, $this->coordination, 400_000);
        pay($this->ateliers, $this->coordination, 300_000, ['engagement_id' => $e->id]);

        expect(fn () => $this->finance->deleteEngagement($e, $this->coordination))->toThrow(FinanceException::class);
        expect(fn () => $this->finance->saveEngagement($this->ateliers, $this->coordination, ['amount' => 200_000, 'engaged_on' => '2025-03-01'], $e))
            ->toThrow(FinanceException::class, 'inférieur');
    });

    test('seule la coordination saisit', function () {
        expect(fn () => engage($this->ateliers, $this->focal, 100_000))->toThrow(AuthorizationException::class);
    });

    test('cycle d\'une DRF : brouillon, soumise (paiements figés), remboursée', function () {
        engage($this->ateliers, $this->coordination, 500_000);
        $p1 = pay($this->ateliers, $this->coordination, 200_000);
        $p2 = pay($this->ateliers, $this->coordination, 100_000);

        $drf = $this->finance->createDrf($this->coordination, Drf::nextNumber(), '2025-04-01', null);
        expect($drf->name())->toBe('DRF 1');

        expect(fn () => $this->finance->submitDrf($drf, $this->coordination))->toThrow(FinanceException::class, 'au moins un paiement');

        expect($this->finance->attachPayments($drf, $this->coordination, [$p1->id, $p2->id]))->toBe(2);
        $this->finance->submitDrf($drf->fresh(), $this->coordination);

        expect($p1->fresh()->isLocked())->toBeTrue();
        expect(fn () => $this->finance->deletePayment($p1->fresh(), $this->coordination))->toThrow(FinanceException::class);
        expect(fn () => $this->finance->detachPayment($drf->fresh(), $this->coordination, $p1))->toThrow(FinanceException::class);

        $this->finance->reimburseDrf($drf->fresh(), $this->coordination, '2025-05-10');
        expect($drf->fresh())->status->toBe(DrfStatus::Remboursee)->reimbursed_on->toDateString()->toBe('2025-05-10');
    });

    test('une DRF rejetée redevient modifiable', function () {
        engage($this->ateliers, $this->coordination, 500_000);
        $p = pay($this->ateliers, $this->coordination, 200_000);
        $drf = $this->finance->createDrf($this->coordination, 3, '2025-04-01', null);
        $this->finance->attachPayments($drf, $this->coordination, [$p->id]);
        $this->finance->submitDrf($drf->fresh(), $this->coordination);

        $this->finance->rejectDrf($drf->fresh(), $this->coordination, 'Pièces justificatives manquantes');

        expect($drf->fresh()->isEditable())->toBeTrue()
            ->and($p->fresh()->isLocked())->toBeFalse();
        $this->finance->detachPayment($drf->fresh(), $this->coordination, $p);
        expect($p->fresh()->drf_id)->toBeNull();
    });

    test('les DRF sont numérotées en continu sur le projet, plages historiques comprises', function () {
        $this->finance->createDrf($this->coordination, 2, '2024-06-01', 'DRF historiques', 6);
        expect(Drf::first()->name())->toBe('DRF 2 à 6')
            ->and(Drf::nextNumber())->toBe(7);

        $this->finance->createDrf($this->coordination, 7, '2025-01-10', null);
        expect(Drf::nextNumber())->toBe(8);

        // Le numéro ne recommence pas avec l'exercice suivant, et une plage ne peut pas en chevaucher une autre.
        Exercice::factory()->create(['year' => 2026]);
        expect(Drf::nextNumber())->toBe(8)
            ->and(fn () => $this->finance->createDrf($this->coordination, 7, '2026-01-02', null))->toThrow(FinanceException::class, 'déjà utilisé')
            ->and(fn () => $this->finance->createDrf($this->coordination, 5, '2026-01-02', null))->toThrow(FinanceException::class, 'déjà utilisé')
            ->and(fn () => $this->finance->createDrf($this->coordination, 1, '2026-01-02', null, 3))->toThrow(FinanceException::class, 'déjà utilisé');
    });

    test('une DRF regroupe des paiements de plusieurs exercices', function () {
        engage($this->ateliers, $this->coordination, 500_000);
        $p2025 = pay($this->ateliers, $this->coordination, 200_000);

        $next = Exercice::factory()->create(['year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        $activity2026 = Activity::factory()->create(['exercice_id' => $next->id]);
        engage($activity2026, $this->coordination, 100_000);
        $p2026 = pay($activity2026, $this->coordination, 100_000);

        $drf = $this->finance->createDrf($this->coordination, Drf::nextNumber(), '2026-01-15', null);
        expect($this->finance->attachPayments($drf, $this->coordination, [$p2025->id, $p2026->id]))->toBe(2);
    });
});

describe('report des engagements', function () {
    beforeEach(function () {
        // PTBA 2026 : mêmes activités, réimportées sur le nouvel exercice.
        $this->next = Exercice::factory()->create(['year' => 2026, 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31']);
        app(PtbaImporter::class)->import(app(PtbaAnalyzer::class)->analyze(PtbaFixtures::legacyProjet(), $this->next), $this->next);
        $this->ateliers2026 = Activity::where('exercice_id', $this->next->id)->where('import_key', $this->ateliers->import_key)->first();
        $this->carryOver = app(EngagementCarryOver::class);
    });

    test('le solde passe sur l\'exercice suivant, sans double compte', function () {
        $hotel = engage($this->ateliers, $this->coordination, 500_000, ['label' => 'Hôtel']);
        pay($this->ateliers, $this->coordination, 200_000, ['engagement_id' => $hotel->id]);
        // Engagement plus ancien, soldé par un paiement saisi sans engagement précis (imputé au plus ancien).
        $this->finance->saveEngagement($this->ateliers, $this->coordination, ['amount' => 50_000, 'engaged_on' => '2025-02-01']);
        pay($this->ateliers, $this->coordination, 50_000);

        $preview = $this->carryOver->preview($this->exercice, $this->next);
        expect($preview)->carried->toBe(1)->amount->toBe(300_000)->missing->toBe(0);

        $this->carryOver->run($this->exercice, $this->next, $this->coordination);

        $carried = $this->ateliers2026->engagements()->sole();
        expect($carried)->amount->toBe(300_000)->carried_from_id->toBe($hotel->id)->label->toBe('Hôtel')
            ->and($hotel->fresh())->carried_amount->toBe(300_000)->remaining()->toBe(0);

        // 2025 : engagé net 250 000, tout payé ; 2026 : 300 000 engagés à payer.
        $f2025 = Activity::withFinancials($this->exercice->id)->find($this->ateliers->id);
        $f2026 = Activity::withFinancials($this->next->id)->find($this->ateliers2026->id);
        expect((int) $f2025->engaged)->toBe(250_000)->and((int) $f2025->paid)->toBe(250_000)
            ->and((int) $f2026->engaged)->toBe(300_000)->and((int) $f2026->paid)->toBe(0);

        // Le solde se paie désormais sur 2026, plus sur 2025.
        expect(fn () => pay($this->ateliers, $this->coordination, 1_000))->toThrow(FinanceException::class, 'reste à payer');
        pay($this->ateliers2026, $this->coordination, 300_000, ['engagement_id' => $carried->id, 'paid_on' => '2026-02-01']);

        // Relancer le report ne reprend rien de plus.
        expect($this->carryOver->run($this->exercice, $this->next, $this->coordination)['carried'])->toBe(0);
    });

    test('annuler un report rend le solde à l\'engagement d\'origine', function () {
        $e = engage($this->ateliers, $this->coordination, 400_000);
        $this->carryOver->run($this->exercice, $this->next, $this->coordination);
        $carried = $this->ateliers2026->engagements()->sole();

        expect(fn () => $this->finance->deleteEngagement($e->fresh(), $this->coordination))->toThrow(FinanceException::class, 'reporté')
            ->and(fn () => $this->finance->saveEngagement($this->ateliers2026, $this->coordination, ['amount' => 500_000, 'engaged_on' => '2025-03-01'], $carried))
            ->toThrow(FinanceException::class, 'solde repris');

        $this->finance->deleteEngagement($carried, $this->coordination);
        expect($e->fresh())->carried_amount->toBe(0)->remaining()->toBe(400_000);
    });

    test('une activité absente du PTBA suivant n\'est pas reportée', function () {
        engage($this->ateliers, $this->coordination, 400_000);
        $this->ateliers2026->delete();

        expect($this->carryOver->run($this->exercice, $this->next, $this->coordination))->toBe(['carried' => 0, 'amount' => 0, 'missing' => 1]);
    });

    test('réservé à la coordination, vers un exercice ultérieur et ouvert', function () {
        engage($this->ateliers, $this->coordination, 400_000);

        expect(fn () => $this->carryOver->run($this->exercice, $this->next, $this->focal))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->carryOver->run($this->next, $this->exercice, $this->coordination))->toThrow(FinanceException::class, 'ultérieur');

        $this->next->update(['status' => 'clos']);
        expect(fn () => $this->carryOver->run($this->exercice, $this->next, $this->coordination))->toThrow(FinanceException::class, 'clos');
    });

    test('depuis l\'écran du suivi financier', function () {
        engage($this->ateliers, $this->coordination, 400_000);
        $this->actingAs($this->coordination);
        session(['exercice_id' => $this->next->id]);

        Volt::test('finance.carry-over')
            ->call('open')
            ->assertSet('fromId', (string) $this->exercice->id)
            ->assertSee('400 000')
            ->call('run')
            ->assertDispatched('finance-updated');

        expect($this->ateliers2026->engagements()->sum('amount'))->toEqual(400_000);
    });
});

describe('écrans', function () {
    test('le tableau financier cumule planifié, engagé et payé', function () {
        engage($this->ateliers, $this->coordination, 500_000);
        pay($this->ateliers, $this->coordination, 300_000);

        $this->actingAs($this->coordination)
            ->get(route('finance.index'))
            ->assertOk()
            ->assertSee('2 600 000') // planifié total
            ->assertSee('500 000')   // engagé
            ->assertSee('300 000')   // payé
            ->assertSee('50 %');     // 300 000 / 600 000 pour l'activité
    });

    test('sans le droit « Voir les finances », le point focal ne voit pas l\'exécution, même de son activité', function () {
        engage($this->ateliers, $this->coordination, 500_000);

        $this->actingAs($this->focal)->get(route('finance.index'))->assertForbidden();
        $this->actingAs($this->focal)->get(route('activities.show', $this->ateliers))
            ->assertOk()
            ->assertSee('Budget planifié')
            ->assertDontSee('Exécution financière');
    });

    test('avec le droit, il voit l\'exécution de l\'activité sans pouvoir la saisir', function () {
        engage($this->ateliers, $this->coordination, 500_000);
        Spatie\Permission\Models\Role::findByName(Role::PointFocal->value)->givePermissionTo(Permission::VoirFinances->value);

        $this->actingAs($this->focal->fresh())->get(route('activities.show', $this->ateliers))
            ->assertSee('Exécution financière')
            ->assertSee('500 000')
            ->assertDontSee('wire:click="newEngagement"', false);
    });

    test('saisie depuis le panneau de l\'activité', function () {
        $this->actingAs($this->coordination);

        Volt::test('finance.activity', ['activityId' => $this->ateliers->id])
            ->call('newEngagement')
            ->set('e_amount', 450_000)
            ->set('e_label', 'Hôtellerie')
            ->call('saveEngagement')
            ->assertHasNoErrors()
            ->assertDispatched('finance-updated')
            ->call('newPayment')
            ->assertSet('p_engagement', (string) $this->ateliers->engagements()->first()->id)
            ->set('p_amount', 500_000)
            ->call('savePayment')
            ->assertHasErrors('p_amount')
            ->set('p_amount', 450_000)
            ->call('savePayment')
            ->assertHasNoErrors();

        expect(Payment::sum('amount'))->toEqual(450_000);
    });

    test('la page DRF regroupe les paiements et suit le statut', function () {
        engage($this->ateliers, $this->coordination, 500_000);
        $p = pay($this->ateliers, $this->coordination, 200_000, ['reference' => 'MANDAT-12']);
        $this->actingAs($this->coordination);

        $page = Volt::test('finance.drf')
            ->assertSee('1 paiement(s)')
            ->call('newDrf')
            ->assertSet('number', 1)
            ->call('create');

        $drf = Drf::first();
        $page->assertSet('selectedId', $drf->id)
            ->set('toAttach', [(string) $p->id])
            ->call('attach')
            ->assertSee('MANDAT-12')
            ->call('submit');

        expect($drf->fresh()->status)->toBe(DrfStatus::Soumise);
    });

    test('exports Excel', function () {
        engage($this->ateliers, $this->coordination, 500_000);
        $p = pay($this->ateliers, $this->coordination, 200_000);
        $drf = $this->finance->createDrf($this->coordination, 12, '2025-04-01', null);
        $this->finance->attachPayments($drf, $this->coordination, [$p->id]);
        $this->actingAs($this->coordination);

        $tree = $this->get(route('finance.export', ['volet' => 'projet']));
        $tree->assertOk()->assertDownload('suivi-financier-projet-2025.xlsx');
        $sheet = IOFactory::load($tree->baseResponse->getFile()->getPathname())->getActiveSheet();
        expect($sheet->getCell('C4')->getValue())->toContain('Assistance Technique')
            ->and(collect($sheet->toArray(null, true, false))->last()[4])->toEqual(2_600_000);

        $this->get(route('finance.drf.export', $drf))->assertOk()->assertDownload('DRF-12.xlsx');
    });
});

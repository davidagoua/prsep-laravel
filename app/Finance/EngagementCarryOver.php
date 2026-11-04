<?php

namespace App\Finance;

use App\Enums\ExerciceStatus;
use App\Models\Activity;
use App\Models\Engagement;
use App\Models\Exercice;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Report des engagements non soldés d'un exercice sur le suivant.
 *
 * Le solde de chaque engagement est repris par un nouvel engagement sur l'activité correspondante
 * de l'exercice cible (même clé d'import, sinon même code). L'engagement d'origine garde la trace
 * de la part reportée : elle ne se paie plus sur l'exercice d'origine et n'y compte plus dans l'engagé.
 * Les paiements saisis sans engagement précis sont imputés aux engagements les plus anciens.
 * Relancer le report ne reprend que les soldes apparus depuis.
 */
class EngagementCarryOver
{
    /**
     * @return array{items: Collection<int, array{engagement: Engagement, remaining: int, target: ?Activity}>, carried: int, amount: int, missing: int, missing_amount: int}
     */
    public function preview(Exercice $from, Exercice $to): array
    {
        $this->ensureOrder($from, $to);

        $engagements = Engagement::query()
            ->where('exercice_id', $from->id)
            ->with('activity:id,volet,code,label,import_key')
            ->withSum('payments', 'amount')
            ->orderBy('activity_id')->orderBy('engaged_on')->orderBy('id')
            ->get();

        // Paiements saisis sans engagement précis : imputés aux engagements de l'activité, du plus ancien au plus récent.
        $unallocated = Payment::query()->where('exercice_id', $from->id)->whereNull('engagement_id')
            ->groupBy('activity_id')->selectRaw('activity_id, sum(amount) as total')->pluck('total', 'activity_id')
            ->map(fn ($total) => (int) $total);

        $remaining = $engagements->mapWithKeys(function (Engagement $e) use ($unallocated) {
            $open = $e->netAmount() - (int) $e->payments_sum_amount;
            $imputed = min(max(0, $open), $unallocated[$e->activity_id] ?? 0);
            $unallocated[$e->activity_id] = ($unallocated[$e->activity_id] ?? 0) - $imputed;

            return [$e->id => $open - $imputed];
        });
        $engagements = $engagements->filter(fn (Engagement $e) => $remaining[$e->id] > 0);

        $targets = $this->targets($to, $engagements->pluck('activity'));

        $items = $engagements->map(fn (Engagement $e) => [
            'engagement' => $e,
            'remaining' => $remaining[$e->id],
            'target' => $targets($e->activity),
        ])->values();

        [$ok, $missing] = $items->partition(fn ($i) => $i['target'] !== null);

        return [
            'items' => $items,
            'carried' => $ok->count(),
            'amount' => $ok->sum('remaining'),
            'missing' => $missing->count(),
            'missing_amount' => $missing->sum('remaining'),
        ];
    }

    /** @return array{carried: int, amount: int, missing: int} */
    public function run(Exercice $from, Exercice $to, User $user): array
    {
        Gate::forUser($user)->authorize('manage-finance');

        if ($to->status === ExerciceStatus::Clos) {
            throw new FinanceException("L'{$to->label} est clos : il ne peut plus recevoir de reports.");
        }

        return DB::transaction(function () use ($from, $to, $user) {
            $preview = $this->preview($from, $to);

            foreach ($preview['items']->whereNotNull('target') as ['engagement' => $e, 'remaining' => $remaining, 'target' => $target]) {
                $target->engagements()->create([
                    'exercice_id' => $to->id,
                    'carried_from_id' => $e->id,
                    'amount' => $remaining,
                    'engaged_on' => $e->engaged_on,
                    'reference' => $e->reference,
                    'supplier' => $e->supplier,
                    'label' => $e->label,
                    'user_id' => $user->id,
                ]);
                $e->increment('carried_amount', $remaining);
            }

            return ['carried' => $preview['carried'], 'amount' => $preview['amount'], 'missing' => $preview['missing']];
        });
    }

    private function ensureOrder(Exercice $from, Exercice $to): void
    {
        if ($from->year >= $to->year) {
            throw new FinanceException('Le report se fait d\'un exercice vers un exercice ultérieur.');
        }
    }

    /** Correspondance activité d'origine → activité de l'exercice cible. */
    private function targets(Exercice $to, Collection $activities): callable
    {
        $candidates = Activity::query()->where('exercice_id', $to->id)
            ->where(fn ($q) => $q->whereIn('import_key', $activities->pluck('import_key')->filter())
                ->orWhereIn('code', $activities->pluck('code')->filter()))
            ->get(['id', 'volet', 'code', 'import_key', 'exercice_id']);

        $byKey = $candidates->whereNotNull('import_key')->keyBy('import_key');
        $byCode = $candidates->whereNotNull('code')->keyBy(fn ($a) => $a->volet->value.'|'.$a->code);

        return fn (Activity $a) => ($a->import_key ? $byKey->get($a->import_key) : null)
            ?? ($a->code ? $byCode->get($a->volet->value.'|'.$a->code) : null);
    }
}

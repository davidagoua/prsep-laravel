<?php

namespace App\Imports\Drf;

use App\Enums\DrfStatus;
use App\Finance\FinanceException;
use App\Models\Drf;
use App\Models\Engagement;
use App\Models\Exercice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Enregistrement d'un suivi des DRF analysé, tout ou rien :
 * - un engagement par ligne du fichier, mis à jour lors d'un réimport ;
 * - les DRF absentes de SIGPRO sont créées (soumises, à la date indiquée), avec un paiement par case ;
 * - les DRF déjà enregistrées ne sont pas modifiées : un fichier plus récent n'ajoute que les nouvelles.
 */
class DrfTrackingImporter
{
    /**
     * @param  array<string, string>  $dates  date de chaque nouvelle DRF, par clé de colonne
     * @return array{engagements_created: int, engagements_updated: int, drfs: int, payments: int, amount: int}
     */
    public function import(DrfTracking $tracking, Exercice $exercice, User $user, array $dates): array
    {
        Gate::forUser($user)->authorize('manage-finance');

        if ($tracking->hasErrors()) {
            throw new FinanceException('Le fichier comporte des erreurs : corrigez-les avant d\'importer.');
        }
        foreach ($tracking->newDrfs() as $key => $drf) {
            if (empty($dates[$key])) {
                throw new FinanceException("Indiquez la date de la {$drf['name']}.");
            }
        }

        return DB::transaction(function () use ($tracking, $exercice, $user, $dates) {
            $stats = ['engagements_created' => 0, 'engagements_updated' => 0, 'drfs' => 0, 'payments' => 0, 'amount' => 0];

            $drfs = [];
            foreach ($tracking->newDrfs() as $key => $drf) {
                $drfs[$key] = Drf::create([
                    'number' => $drf['number'],
                    'number_to' => $drf['number_to'],
                    'date' => $dates[$key],
                    'label' => 'Reprise du suivi des DRF',
                    'status' => DrfStatus::Soumise,
                    'submitted_on' => $dates[$key],
                    'user_id' => $user->id,
                ]);
                $stats['drfs']++;
            }

            foreach ($tracking->entries as $e) {
                $engagement = Engagement::firstOrNew(['activity_id' => $e['activity_id'], 'import_key' => $e['import_key']]);
                $stats[$engagement->exists ? 'engagements_updated' : 'engagements_created']++;
                $engagement->fill([
                    'exercice_id' => $exercice->id,
                    'amount' => $e['engaged'],
                    'engaged_on' => $engagement->engaged_on ?? $exercice->starts_on,
                    'label' => $e['label'] ?? 'Engagement repris du suivi des DRF',
                    'user_id' => $engagement->user_id ?? $user->id,
                ])->save();

                foreach (array_intersect_key($e['payments'], $drfs) as $key => $amount) {
                    $engagement->payments()->create([
                        'activity_id' => $e['activity_id'],
                        'exercice_id' => $exercice->id,
                        'drf_id' => $drfs[$key]->id,
                        'amount' => $amount,
                        'paid_on' => $drfs[$key]->date,
                        'reference' => $drfs[$key]->name(),
                        'user_id' => $user->id,
                    ]);
                    $stats['payments']++;
                    $stats['amount'] += $amount;
                }
            }

            return $stats;
        });
    }
}

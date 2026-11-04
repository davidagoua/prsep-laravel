<?php

namespace App\Finance;

use App\Enums\DrfStatus;
use App\Models\Activity;
use App\Models\Drf;
use App\Models\Engagement;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Règles de l'exécution financière :
 * - on ne paie pas plus que ce qui a été engagé (globalement pour l'activité, et par engagement) ;
 * - un engagement déjà payé ne se supprime pas ;
 * - les paiements d'une DRF soumise ou remboursée sont figés ;
 * - la part d'un engagement reportée sur l'exercice suivant ne se paie plus sur l'exercice d'origine.
 */
class FinanceService
{
    /** @param  array{amount: int, engaged_on: string, reference?: ?string, supplier?: ?string, label?: ?string}  $data */
    public function saveEngagement(Activity $activity, User $user, array $data, ?Engagement $engagement = null): Engagement
    {
        Gate::forUser($user)->authorize('manage-finance');
        $this->ensurePositive($data['amount']);

        if ($engagement) {
            if ($engagement->carried_from_id && $data['amount'] !== $engagement->amount) {
                throw new FinanceException('Le montant d\'un engagement reporté est celui du solde repris : modifiez l\'engagement d\'origine ou annulez le report.');
            }
            $used = (int) $engagement->payments()->sum('amount') + $engagement->carried_amount;
            if ($data['amount'] < $used) {
                throw new FinanceException('Le montant engagé ne peut pas être inférieur aux paiements déjà effectués et aux reports ('.$this->fcfa($used).').');
            }
            $engagement->update($data);

            return $engagement;
        }

        return $activity->engagements()->create($data + [
            'exercice_id' => $activity->exercice_id,
            'user_id' => $user->id,
        ]);
    }

    public function deleteEngagement(Engagement $engagement, User $user): void
    {
        Gate::forUser($user)->authorize('manage-finance');

        if ($engagement->payments()->exists()) {
            throw new FinanceException('Cet engagement a des paiements : supprimez-les d\'abord.');
        }
        if ($engagement->carriedTo()->exists()) {
            throw new FinanceException('Cet engagement a été reporté sur l\'exercice suivant : supprimez d\'abord le report.');
        }

        // Supprimer un report rend son solde à l'engagement d'origine.
        DB::transaction(function () use ($engagement) {
            $engagement->carriedFrom?->decrement('carried_amount', $engagement->amount);
            $engagement->delete();
        });
    }

    /** @param  array{amount: int, paid_on: string, engagement_id?: ?int, reference?: ?string, label?: ?string}  $data */
    public function savePayment(Activity $activity, User $user, array $data, ?Payment $payment = null): Payment
    {
        Gate::forUser($user)->authorize('manage-finance');
        $this->ensurePositive($data['amount']);

        if ($payment?->isLocked()) {
            throw new FinanceException('Ce paiement fait partie d\'une DRF soumise : il ne peut plus être modifié.');
        }

        return DB::transaction(function () use ($activity, $user, $data, $payment) {
            $engaged = (int) $activity->engagements()->where('exercice_id', $activity->exercice_id)->sum(DB::raw('amount - carried_amount'));
            $paid = (int) $activity->payments()->where('exercice_id', $activity->exercice_id)
                ->when($payment, fn ($q) => $q->whereKeyNot($payment->id))->sum('amount');

            if ($paid + $data['amount'] > $engaged) {
                throw new FinanceException('Paiement supérieur au reste à payer de l\'activité ('.$this->fcfa(max(0, $engaged - $paid)).'). Enregistrez d\'abord l\'engagement correspondant.');
            }

            if ($data['engagement_id'] ?? null) {
                $engagement = $activity->engagements()->findOrFail($data['engagement_id']);
                if ($data['amount'] > $engagement->remaining($payment?->id)) {
                    throw new FinanceException('Paiement supérieur au reste à payer de cet engagement ('.$this->fcfa($engagement->remaining($payment?->id)).').');
                }
            }

            if ($payment) {
                $payment->update($data);

                return $payment;
            }

            return $activity->payments()->create($data + [
                'exercice_id' => $activity->exercice_id,
                'user_id' => $user->id,
            ]);
        });
    }

    public function deletePayment(Payment $payment, User $user): void
    {
        Gate::forUser($user)->authorize('manage-finance');

        if ($payment->isLocked()) {
            throw new FinanceException('Ce paiement fait partie d\'une DRF soumise : il ne peut plus être supprimé.');
        }

        $payment->delete();
    }

    /** Nouvelle DRF ; `$numberTo` pour une DRF historique couvrant une plage de numéros. */
    public function createDrf(User $user, int $number, string $date, ?string $label, ?int $numberTo = null): Drf
    {
        Gate::forUser($user)->authorize('manage-finance');

        if ($number < 1 || ($numberTo !== null && $numberTo <= $number)) {
            throw new FinanceException('Numéro de DRF invalide.');
        }
        if (Drf::numberTaken($number, $numberTo)) {
            throw new FinanceException('Le numéro '.($numberTo ? "{$number} à {$numberTo}" : $number).' est déjà utilisé par une autre DRF.');
        }

        return Drf::create([
            'number' => $number,
            'number_to' => $numberTo,
            'date' => $date,
            'label' => $label,
            'user_id' => $user->id,
        ]);
    }

    /** @param  list<int>  $paymentIds */
    public function attachPayments(Drf $drf, User $user, array $paymentIds): int
    {
        Gate::forUser($user)->authorize('manage-finance');
        $this->ensureEditable($drf);

        // Une DRF peut regrouper des paiements de plusieurs exercices.
        return Payment::whereIn('id', $paymentIds)
            ->whereNull('drf_id')
            ->update(['drf_id' => $drf->id]);
    }

    public function detachPayment(Drf $drf, User $user, Payment $payment): void
    {
        Gate::forUser($user)->authorize('manage-finance');
        $this->ensureEditable($drf);

        Payment::whereKey($payment->id)->where('drf_id', $drf->id)->update(['drf_id' => null]);
    }

    public function submitDrf(Drf $drf, User $user): Drf
    {
        Gate::forUser($user)->authorize('manage-finance');
        $this->ensureEditable($drf);

        if (! $drf->payments()->exists()) {
            throw new FinanceException('Ajoutez au moins un paiement avant de soumettre la DRF.');
        }

        $drf->update(['status' => DrfStatus::Soumise, 'submitted_on' => now()]);

        return $drf;
    }

    public function reimburseDrf(Drf $drf, User $user, string $date): Drf
    {
        Gate::forUser($user)->authorize('manage-finance');

        if ($drf->status !== DrfStatus::Soumise) {
            throw new FinanceException('Seule une DRF soumise peut être marquée comme remboursée.');
        }

        $drf->update(['status' => DrfStatus::Remboursee, 'reimbursed_on' => $date]);

        return $drf;
    }

    /** Rejet par le bailleur : la DRF redevient modifiable pour être corrigée et resoumise. */
    public function rejectDrf(Drf $drf, User $user, string $notes): Drf
    {
        Gate::forUser($user)->authorize('manage-finance');

        if ($drf->status !== DrfStatus::Soumise) {
            throw new FinanceException('Seule une DRF soumise peut être rejetée.');
        }

        $drf->update(['status' => DrfStatus::Rejetee, 'notes' => trim($notes)]);

        return $drf;
    }

    public function deleteDrf(Drf $drf, User $user): void
    {
        Gate::forUser($user)->authorize('manage-finance');
        $this->ensureEditable($drf);

        DB::transaction(function () use ($drf) {
            $drf->payments()->update(['drf_id' => null]);
            $drf->delete();
        });
    }

    private function ensureEditable(Drf $drf): void
    {
        if (! $drf->isEditable()) {
            throw new FinanceException('Cette DRF est '.mb_strtolower($drf->status->label()).' : elle ne peut plus être modifiée.');
        }
    }

    private function ensurePositive(int $amount): void
    {
        if ($amount <= 0) {
            throw new FinanceException('Le montant doit être supérieur à zéro.');
        }
    }

    private function fcfa(int $amount): string
    {
        return number_format($amount, 0, ',', ' ').' FCFA';
    }
}

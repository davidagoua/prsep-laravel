<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Engagement extends Model
{
    protected $fillable = ['activity_id', 'exercice_id', 'carried_from_id', 'amount', 'carried_amount', 'engaged_on', 'reference', 'supplier', 'label', 'import_key', 'user_id'];

    protected $attributes = ['carried_amount' => 0];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'carried_amount' => 'integer', 'engaged_on' => 'date'];
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function exercice(): BelongsTo
    {
        return $this->belongsTo(Exercice::class);
    }

    /** Engagement de l'exercice précédent dont celui-ci reprend le solde. */
    public function carriedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'carried_from_id');
    }

    /** Reports de cet engagement sur les exercices suivants. */
    public function carriedTo(): HasMany
    {
        return $this->hasMany(self::class, 'carried_from_id');
    }

    /** Montant engagé sur l'exercice de l'engagement, hors part reportée sur l'exercice suivant. */
    public function netAmount(): int
    {
        return $this->amount - $this->carried_amount;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Montant restant à payer sur cet engagement, hors part reportée (en excluant éventuellement
     * un paiement en cours de modification).
     */
    public function remaining(?int $exceptPaymentId = null): int
    {
        return $this->netAmount() - (int) $this->payments()->when($exceptPaymentId, fn ($q) => $q->whereKeyNot($exceptPaymentId))->sum('amount');
    }
}

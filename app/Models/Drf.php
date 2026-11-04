<?php

namespace App\Models;

use App\Enums\DrfStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Demande de remboursement de fonds : regroupe des paiements à faire rembourser par le bailleur.
 * Numérotée en continu sur le projet ; ses paiements peuvent venir de plusieurs exercices.
 */
class Drf extends Model
{
    protected $table = 'drfs';

    protected $fillable = ['number', 'number_to', 'date', 'label', 'status', 'submitted_on', 'reimbursed_on', 'notes', 'user_id'];

    protected $attributes = ['status' => 'brouillon'];

    protected function casts(): array
    {
        return [
            'status' => DrfStatus::class,
            'number' => 'integer',
            'number_to' => 'integer',
            'date' => 'date',
            'submitted_on' => 'date',
            'reimbursed_on' => 'date',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('paid_on');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, [DrfStatus::Brouillon, DrfStatus::Rejetee], true);
    }

    /** « DRF 18 », ou « DRF 2 à 6 » pour une DRF historique qui en regroupe plusieurs. */
    public function name(): string
    {
        return $this->number_to ? "DRF {$this->number} à {$this->number_to}" : "DRF {$this->number}";
    }

    /** Dernier numéro utilisé, plages comprises. */
    public function lastNumber(): int
    {
        return $this->number_to ?? $this->number;
    }

    /** Numéro suivant proposé : la numérotation est continue sur toute la durée du projet. */
    public static function nextNumber(): int
    {
        return (int) static::query()->max(DB::raw('coalesce(number_to, number)')) + 1;
    }

    /** Une autre DRF utilise déjà un numéro de la plage [from, to]. */
    public static function numberTaken(int $from, ?int $to = null, ?int $exceptId = null): bool
    {
        $to ??= $from;

        return static::query()
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->where('number', '<=', $to)
            ->where(DB::raw('coalesce(number_to, number)'), '>=', $from)
            ->exists();
    }
}

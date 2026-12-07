<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Locality extends Model
{
    protected $fillable = ['name', 'drena', 'sous_prefecture', 'latitude', 'longitude'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float'];
    }

    public function activities(): BelongsToMany
    {
        return $this->belongsToMany(Activity::class)->withTimestamps();
    }

    /** Recherche sans tenir compte des accents ni de la casse, sur le nom, la DRENA et la sous-préfecture. */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower(trim($term))).'%';
        $column = fn (string $c) => $query->getConnection()->getDriverName() === 'pgsql' ? "unaccent(lower({$c}))" : "lower({$c})";
        $value = $query->getConnection()->getDriverName() === 'pgsql' ? 'unaccent(?)' : '?';

        return $query->where(fn (Builder $q) => $q
            ->whereRaw("{$column('name')} like {$value}", [$like])
            ->orWhereRaw("{$column('drena')} like {$value}", [$like])
            ->orWhereRaw("{$column('sous_prefecture')} like {$value}", [$like]));
    }

    /** « Bouaké · DRENA Bouaké 1 · S/P Bouaké » */
    public function place(): string
    {
        return collect([$this->drena, $this->sous_prefecture ? 'S/P '.$this->sous_prefecture : null])->filter()->implode(' · ');
    }

    public function hasCoordinates(): bool
    {
        return $this->latitude !== null && $this->longitude !== null;
    }
}

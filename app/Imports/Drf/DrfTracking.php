<?php

namespace App\Imports\Drf;

/**
 * Contenu lu dans un fichier de suivi des DRF, avant import.
 *
 * - `entries` : une par ligne portant un engagement ou des paiements (activité, ou tâche « T » d'une
 *   activité, comme les contrats du personnel) ;
 * - `drfs` : une par colonne de DRF (« DRF7 », ou « Montant en DRF2à6 » pour une plage).
 */
class DrfTracking
{
    /** @var array<string, array{key: string, number: int, number_to: ?int, name: string, total: int, declared: ?int, existing_id: ?int, existing_total: ?int}> */
    public array $drfs = [];

    /** @var list<array{activity: string, activity_label: string, activity_id: ?int, row: int, label: ?string, import_key: string, engaged: int, payments: array<string, int>}> */
    public array $entries = [];

    /** @var list<array{level: string, row: ?int, message: string}> */
    public array $issues = [];

    public function error(?int $row, string $message): void
    {
        $this->issues[] = ['level' => 'error', 'row' => $row, 'message' => $message];
    }

    public function warning(?int $row, string $message): void
    {
        $this->issues[] = ['level' => 'warning', 'row' => $row, 'message' => $message];
    }

    public function hasErrors(): bool
    {
        return collect($this->issues)->contains('level', 'error');
    }

    /** DRF absentes de SIGPRO, qui seront créées par l'import. */
    public function newDrfs(): array
    {
        return array_filter($this->drfs, fn ($d) => $d['existing_id'] === null && $d['total'] > 0);
    }

    /** @return array{activities: int, entries: int, engaged: int, paid: int, new_paid: int, payments: int, drfs: int} */
    public function summary(): array
    {
        $new = array_keys($this->newDrfs());
        $entries = collect($this->entries);

        return [
            'activities' => $entries->pluck('activity')->unique()->count(),
            'entries' => $entries->count(),
            'engaged' => $entries->sum('engaged'),
            'paid' => $entries->sum(fn ($e) => array_sum($e['payments'])),
            'new_paid' => $entries->sum(fn ($e) => array_sum(array_intersect_key($e['payments'], array_flip($new)))),
            'payments' => $entries->sum(fn ($e) => count(array_intersect_key($e['payments'], array_flip($new)))),
            'drfs' => count($new),
        ];
    }
}

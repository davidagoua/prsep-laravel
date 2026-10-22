<?php

namespace App\Livewire\Concerns;

/**
 * Réserve un composant à l'administrateur, à chaque requête Livewire et pas seulement
 * à l'affichage de la page : les actions restent protégées même si la route change.
 */
trait AdminOnly
{
    public function bootAdminOnly(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }
}

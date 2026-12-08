<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

/**
 * Telescope : supervision technique (requêtes, exceptions, tâches, files…), réservée à l'administrateur.
 * Adresse : /{TELESCOPE_PATH} (valeur par défaut aléatoire, voir config/telescope.php). Hors local, seuls les incidents sont enregistrés.
 */
class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /** Clés masquées partout, y compris dans les échanges Livewire (formulaires de mot de passe). */
    private const SECRET = '/pass(word)?|token|secret|current_password/i';

    public function register(): void
    {
        $isLocal = $this->app->environment('local');

        Telescope::hideRequestParameters(['_token', 'password', 'password_confirmation', 'current_password']);
        Telescope::hideRequestHeaders(['cookie', 'set-cookie', 'x-csrf-token', 'x-xsrf-token', 'authorization']);

        Telescope::filter(function (IncomingEntry $entry) use ($isLocal) {
            if ($entry->type === EntryType::REQUEST) {
                $entry->content['payload'] = $this->scrub($entry->content['payload'] ?? []);
            }

            return $isLocal ||
                   $entry->isReportableException() ||
                   $entry->isFailedRequest() ||
                   $entry->isFailedJob() ||
                   $entry->isScheduledTask() ||
                   $entry->hasMonitoredTag();
        });
    }

    /** Remplace récursivement les valeurs secrètes (les mises à jour Livewire sont imbriquées). */
    private function scrub(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        foreach ($data as $key => $value) {
            $data[$key] = is_string($key) && preg_match(self::SECRET, $key) ? '********' : $this->scrub($value);
        }

        return $data;
    }

    /**
     * Accès réservé à l'administrateur, y compris en local (le comportement par défaut de Telescope
     * ouvrirait l'outil à tous en local).
     */
    protected function authorization(): void
    {
        $this->gate();

        Telescope::auth(fn ($request) => Gate::forUser($request->user())->check('viewTelescope'));
    }

    protected function gate(): void
    {
        Gate::define('viewTelescope', fn (?User $user = null) => (bool) $user?->isAdmin());
    }
}

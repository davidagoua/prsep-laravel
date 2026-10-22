<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\RemindersDigest;
use App\Support\Inbox;
use Illuminate\Console\Command;

/**
 * Relance quotidienne : un e-mail par utilisateur actif qui a des décisions, corrections,
 * rapports ou alertes du parc en attente dans « À traiter ». Rien n'est envoyé sinon.
 */
class SendReminders extends Command
{
    protected $signature = 'sigpro:relances {--dry-run : Affiche les relances sans envoyer d\'e-mail}';

    protected $description = 'Envoie à chaque utilisateur le résumé de ce qui l\'attend dans « À traiter »';

    /** Sections de « À traiter » qui justifient une relance (les brouillons et préparations n'en font pas partie). */
    private const URGENT = ['decide', 'fix', 'report_decide', 'report_fix', 'report_due', 'fleet_overdue', 'fleet_service'];

    public function handle(Inbox $inbox): int
    {
        $sent = 0;

        User::query()->active()->orderBy('id')->each(function (User $user) use ($inbox, &$sent) {
            $sections = collect($inbox->sections($user))
                ->filter(fn (array $s) => in_array($s['key'], self::URGENT, true))
                ->map(fn (array $s) => ['title' => $s['title'], 'description' => $s['description'], 'count' => $s['items']->count()])
                ->values()->all();

            if (! $sections) {
                return;
            }

            $digest = new RemindersDigest($sections);
            $this->line("{$user->email} : {$digest->total()} élément(s)");

            if (! $this->option('dry-run')) {
                $user->notify($digest);
            }
            $sent++;
        });

        $this->info($this->option('dry-run') ? "{$sent} relance(s) à envoyer." : "{$sent} relance(s) envoyée(s).");

        return self::SUCCESS;
    }
}

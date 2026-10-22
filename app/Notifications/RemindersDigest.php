<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Relance quotidienne par e-mail : résumé de ce qui attend l'utilisateur dans « À traiter ».
 * Pas de copie en base : la cloche et la page « À traiter » montrent déjà ces éléments.
 */
class RemindersDigest extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param list<array{title: string, description: string, count: int}> $sections */
    public function __construct(public array $sections) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function total(): int
    {
        return array_sum(array_column($this->sections, 'count'));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $total = $this->total();

        $mail = (new MailMessage)
            ->subject('[SIGPRO] '.$total.' '.Str::plural('élément', $total).' en attente')
            ->greeting('Bonjour '.Str::before($notifiable->name, ' ').',')
            ->line('Voici ce qui attend une action de votre part :');

        foreach ($this->sections as $section) {
            $mail->line("**{$section['title']}** : {$section['count']} — {$section['description']}");
        }

        return $mail->action('Ouvrir « À traiter »', route('inbox'))->salutation('SIGPRO — suivi du PRSEP');
    }
}

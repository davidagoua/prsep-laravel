<?php

use Illuminate\Support\Facades\Schedule;

// Tâches planifiées : le service `scheduler` exécute `php artisan schedule:work`.
// Heure d'Abidjan (UTC+0, sans heure d'été).

Schedule::command('sigpro:relances')
    ->weekdays()->at('07:30')->timezone('Africa/Abidjan')
    ->withoutOverlapping();

Schedule::command('sigpro:purger-imports')->dailyAt('02:00')->timezone('Africa/Abidjan');

Schedule::command('queue:prune-failed', ['--hours' => 24 * 30])->weekly();

// Telescope : entrées conservées 48 h.
Schedule::command('telescope:prune', ['--hours' => 48])->dailyAt('03:00')->timezone('Africa/Abidjan');

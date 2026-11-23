<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Planification L4 (php artisan schedule:work sur XAMPP — voir start-l4.bat)
|--------------------------------------------------------------------------
*/

// Détection des nouveaux jobs L3 complétés (2–5 min selon le cahier des
// charges ; 3 min = bon compromis réactivité/charge).
Schedule::command('l4:sync')->everyThreeMinutes()->withoutOverlapping();

// Refresh préventif des tokens OAuth (le refresh à la volée existe aussi
// avant chaque appel API ; cette commande double la sécurité et détecte
// les refresh tokens expirés — mode Testing : 7 jours).
Schedule::command('l4:token:refresh')->hourly();

// Snapshots YouTube Analytics quotidiens.
Schedule::command('l4:analytics:sync')->dailyAt('09:00')->timezone('Africa/Casablanca');

// Sélection de l'offre du jour (1 par chaîne) : à 04:00, puis rappel
// horaire idempotent pour couvrir un démarrage tardif de la machine.
Schedule::command('l4:select')
    ->dailyAt((string) config('selection.time', '04:00'))
    ->timezone((string) config('selection.timezone', 'Africa/Casablanca'))
    ->withoutOverlapping();
Schedule::command('l4:select')->hourlyAt(15)->withoutOverlapping();

// Hygiène du journal d'événements L4 (table l4_upload_events, > 180 jours).
Schedule::call(function () {
    DB::table('l4_upload_events')->where('created_at', '<', now()->subDays(180))->delete();
})->weekly()->sundays()->at('03:00')->name('l4: purge du journal d\'événements (180 jours)');

<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\Jobs\ProcessPendingOrderAssignments;
use App\Jobs\ProcessSmsOutbox;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // $schedule->command('inspire')->hourly();

        // $schedule->command('firebase:clean-tokens')->daily();

        // Exécuter le job toutes les 2 minutes, sans chevauchement : deux passes simultanées
        // inviteraient les mêmes chauffeurs. Le verrou expire après 10 minutes si le processus meurt.
        $schedule->job(new ProcessPendingOrderAssignments)->everyTwoMinutes()->withoutOverlapping(10);

        // Commandes Express acceptées mais non démarrées après EXPRESS_START_TIMEOUT_MINUTES : réattribution
        $schedule->command('orders:release-unstarted-express')->everyMinute()->withoutOverlapping(10);

        // Paiements en ligne : relecture des paiements en attente et annulation des commandes non payées
        $schedule->command('payments:reconcile')->everyMinute()->withoutOverlapping(10);

        // Locations : délais dépassés, remboursements manquants, retours non déclarés et versements dus
        $schedule->command('rentals:process')->everyMinute()->withoutOverlapping(10);

        // SMS déposés par le dashboard et identifiants présents ; exécuté par le worker
        $schedule->job(new ProcessSmsOutbox)->everyMinute()->withoutOverlapping(10);

        // Attribuer les commandes de nuit tous les jours à 20h
        $schedule->command('orders:assign-night')->dailyAt('20:00')->withoutOverlapping(60);

        // Réattribuer les commandes de nuit non démarrées tous les jours à 5h
        $schedule->command('orders:reassign-night')->dailyAt('05:00')->withoutOverlapping(60);

        //$schedule->command('notifications:check-failed')->everyFiveMinutes();

        // Planification du job toutes les 2 minutes
       // $schedule->job(new SendTestPushNotificationJob())
         //       ->everyTwoMinutes()
           //     ->withoutOverlapping() // Évite les chevauchements d'exécution
             //   ->onFailure(function () {
               //     Log::error('Échec de l\'envoi des notifications push de test');
                //});
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}

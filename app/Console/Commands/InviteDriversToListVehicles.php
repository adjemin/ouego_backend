<?php

namespace App\Console\Commands;

use App\Models\Driver;
use App\Models\Engin;
use App\Models\RentalListing;
use App\Models\Service;
use App\Models\TypeEnginModel;
use App\Payments\DriverNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Prépare l'ouverture des annonces : un brouillon par véhicule des chauffeurs qui proposent déjà la location, au prix
 * actuel du modèle, et une notification par chauffeur. Relancée, elle ne traite que les véhicules sans annonce.
 * Les photos du véhicule ne sont pas reprises : leur position (avant, arrière…) est inconnue.
 */
class InviteDriversToListVehicles extends Command
{
    protected $signature = 'rentals:invite-drivers {--dry-run : Compte sans rien écrire}';

    protected $description = 'Crée un brouillon d\'annonce par véhicule des chauffeurs qui proposent la location et les invite à le compléter';

    public function handle(): int
    {
        $driverIds = Driver::where('is_active', true)->whereJsonContains('services', Service::LOCATION)->pluck('id');
        $listed = RentalListing::pluck('engin_id')->flip();
        // engins.driver_id est une colonne texte
        $cars = Engin::whereIn('driver_id', $driverIds->map(fn ($id) => (string) $id))->orderBy('id')->get()
            ->reject(fn (Engin $car) => $listed->has($car->id))
            ->groupBy('driver_id');

        if ($this->option('dry-run')) {
            $this->info("{$cars->flatten(1)->count()} brouillon(s) à créer pour {$cars->count()} chauffeur(s)");

            return self::SUCCESS;
        }

        $prices = TypeEnginModel::pluck('day_location_price', 'slug');
        $created = 0;
        $cars->each(function (Collection $cars, $driverId) use ($prices, &$created) {
            $new = $cars->filter(fn (Engin $car) => RentalListing::firstOrCreate(['engin_id' => $car->id], [
                'driver_id' => (int) $driverId,
                'day_price' => (int) round((float) ($prices[$car->type_engin_model_slug] ?? 0)) ?: null,
                'status' => RentalListing::DRAFT,
            ])->wasRecentlyCreated);

            if ($new->isNotEmpty()) {
                DriverNotifier::notify(
                    (int) $driverId, 'Louez votre véhicule',
                    'Votre annonce est prête à compléter : ajoutez les photos, votre prix et vos conditions',
                    'rental_listings', RentalListing::where('engin_id', $new->first()->id)->value('id'),
                );
            }
            $created += $new->count();
        });

        $this->info("{$created} brouillon(s) créé(s)");

        return self::SUCCESS;
    }
}

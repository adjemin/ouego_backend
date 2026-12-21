<?php

namespace Database\Seeders;

use App\Models\Setting;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SettingsSeeder extends Seeder
{
    /**
     * Seed the settings table.
     */
    public function run(): void
    {
        $settings = [
            // Gravier
            ['name' => 'GRAVIER_DISTANCE_DE_BASE', 'value' => '45'],
            ['name' => 'GRAVIER_QUANTITE_DE_BASE', 'value' => '20'],
            ['name' => 'GRAVIER_PRIX_DE_BASE', 'value' => '55000'],
            ['name' => 'GRAVIER_PRIX_KILOMETRE', 'value' => '1000'],
            ['name' => 'GRAVIER_PRIX_TONNAGE', 'value' => '1000'],
            ['name' => 'GRAVIER_FRAIS_DE_ROUTE', 'value' => '10000'],
            ['name' => 'GRAVIER_COMMISSION_OUEGO', 'value' => '5000'],
            ['name' => 'GRAVIER_COMMISSION_OUEGO_MIN', 'value' => '5000'],

            // Ciment
            ['name' => 'CIMENT_DISTANCE_DE_BASE', 'value' => '0'],
            ['name' => 'CIMENT_QUANTITE_DE_BASE', 'value' => '0'],
            ['name' => 'CIMENT_PRIX_DE_BASE', 'value' => '0'],
            ['name' => 'CIMENT_PRIX_KILOMETRE', 'value' => '0'],
            ['name' => 'CIMENT_PRIX_TONNAGE', 'value' => '0'],
            ['name' => 'CIMENT_FRAIS_DE_ROUTE', 'value' => '0'],
            ['name' => 'CIMENT_COMMISSION_OUEGO', 'value' => '0'],
            ['name' => 'CIMENT_COMMISSION_OUEGO_MIN', 'value' => '0'],

            // Sable
            ['name' => 'SABLE_DISTANCE_DE_BASE', 'value' => '5'],
            ['name' => 'SABLE_PRIX_DE_BASE', 'value' => '20000'],
            ['name' => 'SABLE_PRIX_KILOMETRE', 'value' => '1000'],
            ['name' => 'SABLE_FRAIS_DE_ROUTE', 'value' => '0'],
            ['name' => 'SABLE_COMMISSION_OUEGO', 'value' => '5000'],
            ['name' => 'SABLE_COMMISSION_OUEGO_MIN', 'value' => '5000'],

            // Course
            ['name' => 'COURSE_COMMISSION_OUEGO', 'value' => '5000'],
            ['name' => 'OUEGO_COMMISSION_COURSE_MIN', 'value' => '5000'],
            ['name' => 'FRAIS_ROUTE', 'value' => '3000'],
            ['name' => 'COMMISSION_COURSE', 'value' => '100'],

            // Transport / Location
            ['name' => 'TRANSPORT_COMMISSION_OUEGO', 'value' => '5000'],
            ['name' => 'LOCATION_COMMISSION_OUEGO', 'value' => '5000'],
            ['name' => 'LOCATION_COMMISSION_OUEGO_MIN', 'value' => '5000'],

            // Location avec chauffeur (annonces) : 0 = parcours fermé aux clients
            ['name' => 'RENTAL_MARKETPLACE_ENABLED', 'value' => '0'],
            // Retenue quand le client annule tard : 1 = active, 0 = annulation toujours gratuite avant la livraison
            ['name' => 'RENTAL_CANCELLATION_FEES_ENABLED', 'value' => '1'],
            // Pénalité (XOF) d'un chauffeur qui annule une réservation confirmée
            ['name' => 'RENTAL_DRIVER_CANCEL_PENALTY', 'value' => '5000'],
            // En dessous de cette distance (km, à vol d'oiseau), le chantier est dans la ville du chauffeur
            ['name' => 'RENTAL_SAME_CITY_RADIUS_KM', 'value' => '30'],
            // Nourriture et logement du chauffeur hors de sa ville : montant indicatif par jour (vide : non affiché)
            ['name' => 'RENTAL_DRIVER_EXPENSES_PER_DAY', 'value' => ''],

            // Tarification
            ['name' => 'PRIX_CARBURANT', 'value' => '650'],
            ['name' => 'CONSO_LITRE', 'value' => '0.15'],
            ['name' => 'MARGE_CHAUFFEUR_COURSE', 'value' => '200'],
            ['name' => 'TAXE', 'value' => '0.18'],

            // Journée
            ['name' => 'JOURNEE_CUTOFF_HOUR', 'value' => '12'],

            // Express : délai (minutes) pour démarrer une course acceptée avant réattribution
            ['name' => 'EXPRESS_START_TIMEOUT_MINUTES', 'value' => '15'],

            // Paiement en ligne : délai (minutes) avant annulation d'une commande non payée
            ['name' => 'ONLINE_ORDER_PAYMENT_TIMEOUT_MINUTES', 'value' => '30'],

            // Commercial
            ['name' => 'COMMERCIAL_DISCOUNT_AMOUNT', 'value' => '2500'],
            ['name' => 'COMMERCIAL_CREDIT_AMOUNT', 'value' => '2500'],
            ['name' => 'COMMERCIAL_MAX_ORDERS', 'value' => '5'],
            ['name' => 'COMMERCIAL_VALIDITY_DAYS', 'value' => '30'],
        ];

        foreach ($settings as $setting) {
            DB::table('settings')->updateOrInsert(
                ['name' => $setting['name']],
                ['value' => $setting['value']]
            );
        }

        // updateOrInsert ne déclenche pas les événements du modèle
        Setting::flushCache();
    }
}

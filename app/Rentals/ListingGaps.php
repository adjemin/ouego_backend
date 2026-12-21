<?php

namespace App\Rentals;

use App\Models\Engin;

/**
 * Explique au chauffeur ce qui manque à son annonce et où le corriger. Les textes sont affichés tels quels par l'app.
 */
class ListingGaps
{
    /** Où corriger : fiche du véhicule, formulaire de l'annonce, ou support Ouego (le chauffeur n'y peut rien). */
    public const VEHICLE = 'vehicle';
    public const LISTING = 'listing';
    public const SUPPORT = 'support';

    private const MESSAGES = [
        self::VEHICLE => [
            'model' => 'Modèle du véhicule manquant : ouvrez « Mes véhicules », choisissez ce véhicule et sélectionnez son modèle.',
            'immatriculation' => "Immatriculation manquante : ouvrez « Mes véhicules », choisissez ce véhicule et saisissez son numéro d'immatriculation.",
            'year' => "Année de mise en circulation manquante : ouvrez « Mes véhicules », choisissez ce véhicule et saisissez l'année inscrite sur la carte grise (exemple : 2020).",
        ],
        self::SUPPORT => [
            'model_km_price' => "Le prix au kilomètre de ce modèle de véhicule n'est pas encore fixé par Ouego. Vous n'avez rien à modifier : veuillez contacter le support pour qu'il soit ajouté, puis envoyez à nouveau votre annonce.",
        ],
        self::LISTING => [
            'day_price' => 'Prix par jour manquant : indiquez votre prix de location par jour.',
            'condition' => 'État du véhicule manquant : choisissez neuf, bon état ou usagé.',
            'payload_tonnes' => 'Charge utile manquante : indiquez le poids maximal transporté, en tonnes.',
            'bucket_volume_m3' => 'Volume de la benne manquant : indiquez-le en m³.',
            'departure' => "Zone de mise à disposition incomplète : indiquez l'adresse du véhicule et placez-le sur la carte.",
            'max_distance_km' => 'Distance maximale manquante : indiquez jusqu\'à combien de kilomètres vous vous déplacez.',
            'photos' => 'Photos insuffisantes : ajoutez au moins 4 photos du véhicule.',
            'photos.front' => "Photo manquante : ajoutez une photo de l'avant du véhicule.",
            'photos.back' => "Photo manquante : ajoutez une photo de l'arrière du véhicule.",
            'photos.side' => 'Photo manquante : ajoutez une photo du côté du véhicule.',
            'photos.interior' => "Photo manquante : ajoutez une photo de l'intérieur ou de la benne.",
            'safety_checklist' => "Checklist de sécurité manquante : indiquez pour chaque point s'il est conforme ou non. Si elle n'apparaît pas, mettez l'application à jour.",
            'conditions.fuel' => 'Carburant non précisé : indiquez s\'il est à la charge du client ou inclus dans le prix.',
            'conditions.usage_zone' => "Zone d'utilisation manquante : indiquez où le véhicule peut circuler.",
        ],
    ];

    /**
     * @param  string[]  $codes  Codes de ListingService::missing
     * @return array<int, array{code: string, target: string, message: string}>
     */
    public static function explain(array $codes, ?Engin $car): array
    {
        return array_map(function (string $code) use ($car) {
            if ($code === 'carte_grise') {
                return ['code' => $code, 'target' => self::VEHICLE, 'message' => self::registrationCard($car)];
            }
            foreach (self::MESSAGES as $target => $messages) {
                if (isset($messages[$code])) {
                    return ['code' => $code, 'target' => $target, 'message' => $messages[$code]];
                }
            }
            throw new \LogicException("Élément d'annonce sans explication : {$code}");
        }, array_values($codes));
    }

    /** Message unique : le seul élément manquant, ou la liste de tous. */
    public static function summary(array $details): string
    {
        $messages = array_column($details, 'message');

        return count($messages) === 1
            ? $messages[0]
            : "Votre annonce ne peut pas encore être envoyée. À corriger :\n- ".implode("\n- ", $messages);
    }

    /** La carte grise demande le numéro et la photo : dire précisément lequel manque. */
    private static function registrationCard(?Engin $car): string
    {
        $where = 'ouvrez « Mes véhicules », choisissez ce véhicule et';

        return match (true) {
            empty($car?->numero_carte_grise) && empty($car?->car_docs) => "Carte grise manquante : {$where} saisissez le numéro de la carte grise, puis ajoutez sa photo.",
            empty($car?->numero_carte_grise) => "Numéro de carte grise manquant : {$where} saisissez le numéro inscrit sur la carte grise.",
            default => "Photo de la carte grise manquante : {$where} ajoutez une photo lisible de la carte grise.",
        };
    }
}

<?php

namespace App\Rentals;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ville d'un point, d'après Google. Seule la localité compte : Yopougon et Cocody sont à Abidjan.
 */
class CityResolver
{
    private const CACHE_DAYS = 30;

    /** Null si Google ne répond pas ou ne connaît pas la ville ; seul un succès est gardé en cache. */
    public function cityAt(float $latitude, float $longitude): ?string
    {
        $key = sprintf('rental_city_%.3F_%.3F', $latitude, $longitude);

        if ($cached = Cache::get($key)) {
            return $cached;
        }

        $city = $this->ask($latitude, $longitude);
        if ($city !== null) {
            Cache::put($key, $city, now()->addDays(self::CACHE_DAYS));
        }

        return $city;
    }

    private function ask(float $latitude, float $longitude): ?string
    {
        try {
            $results = Http::timeout(5)->get('https://maps.googleapis.com/maps/api/geocode/json', [
                'latlng' => "{$latitude},{$longitude}",
                'language' => 'fr',
                'key' => config('services.google_maps.key'),
            ])->throw()->json('results');
        } catch (\Throwable $e) {
            // Le message peut contenir l'URL, donc la clé Google
            Log::warning('Ville introuvable : Google ne répond pas', ['error' => $e::class]);

            return null;
        }

        foreach ((array) $results as $result) {
            foreach ($result['address_components'] ?? [] as $component) {
                if (in_array('locality', $component['types'] ?? [], true) && ! empty($component['long_name'])) {
                    return $component['long_name'];
                }
            }
        }

        return null;
    }
}

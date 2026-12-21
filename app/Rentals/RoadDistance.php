<?php

namespace App\Rentals;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Distance par la route, en km, entre des points de départ et un chantier (Google Distance Matrix).
 * Un seul appel pour tous les départs absents du cache. Seuls les succès sont gardés en cache (24 h).
 */
class RoadDistance
{
    /** Limite de Google pour un appel. */
    private const MAX_ORIGINS = 25;

    private const CACHE_SECONDS = 86400;

    /**
     * @param  array<int, array{0: float, 1: float}>  $origins  [identifiant => [latitude, longitude]]
     * @return array<int, float|null> même ordre ; null si la distance est inconnue
     */
    public function toSite(array $origins, float $latitude, float $longitude): array
    {
        $site = $this->point($latitude, $longitude);
        $distances = [];
        $missing = [];

        foreach ($origins as $id => [$originLatitude, $originLongitude]) {
            $point = $this->point($originLatitude, $originLongitude);
            $distances[$id] = Cache::get($this->key($point, $site));
            if ($distances[$id] === null) {
                $missing[$id] = $point;
            }
        }

        foreach (array_chunk($missing, self::MAX_ORIGINS, true) as $chunk) {
            foreach ($this->ask($chunk, $site) as $id => $km) {
                $distances[$id] = $km;
                Cache::put($this->key($chunk[$id], $site), $km, self::CACHE_SECONDS);
            }
        }

        return $distances;
    }

    /** @return array<int, float> seulement les distances trouvées */
    private function ask(array $points, string $site): array
    {
        try {
            $response = Http::timeout(5)->get('https://maps.googleapis.com/maps/api/distancematrix/json', [
                'origins' => implode('|', $points),
                'destinations' => $site,
                'mode' => 'driving',
                'key' => config('services.google_maps.key'),
            ])->throw()->json();
        } catch (\Throwable $e) {
            // Le message peut contenir l'URL, donc la clé Google
            Log::warning('Distance par la route indisponible', ['error' => $e::class]);

            return [];
        }

        if (($response['status'] ?? null) !== 'OK') {
            Log::warning('Distance par la route refusée par Google', ['status' => $response['status'] ?? null]);

            return [];
        }

        $found = [];
        foreach (array_keys($points) as $row => $id) {
            $element = $response['rows'][$row]['elements'][0] ?? [];
            if (($element['status'] ?? null) === 'OK' && isset($element['distance']['value'])) {
                $found[$id] = $element['distance']['value'] / 1000.0;
            }
        }

        return $found;
    }

    private function point(float $latitude, float $longitude): string
    {
        return sprintf('%.4F,%.4F', $latitude, $longitude);
    }

    private function key(string $origin, string $site): string
    {
        return "rental_road_{$origin}_{$site}";
    }
}

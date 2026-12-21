<?php

namespace App\Http\Resources\Rentals;

use App\Rentals\CancellationPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Annonce vue par son chauffeur. @mixin \App\Models\RentalListing */
class DriverListingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'rejection_reason' => $this->rejection_reason,
            'vehicle' => [
                'id' => $this->engin_id,
                'brand' => $this->engin?->brand,
                'type_engin' => $this->engin?->type_engin,
                'model' => $this->engin?->type_engin_model_slug,
                'immatriculation' => $this->engin?->immatriculation,
                'year' => $this->engin?->date_mise_en_production?->year,
            ],
            // Même forme qu'à l'envoi, pour préremplir le formulaire
            'safety_checklist' => $this->engin?->safety_checklist,
            'day_price' => $this->day_price,
            'night_price' => $this->night_price,
            'min_days' => $this->min_days,
            'cancellation_policy' => CancellationPolicy::current(),
            'max_days' => $this->max_days,
            'turnaround_days' => $this->turnaround_days,
            'condition' => $this->condition,
            'mileage_km' => $this->mileage_km,
            'payload_tonnes' => $this->payload_tonnes,
            'bucket_volume_m3' => $this->bucket_volume_m3,
            'refused_products' => $this->refused_products ?? [],
            'refused_products_text' => $this->refused_products_text,
            'conditions' => $this->currentConditions(),
            'description' => $this->description,
            'departure_address' => $this->departure_address,
            'departure_latitude' => $this->departure_latitude,
            'departure_longitude' => $this->departure_longitude,
            'city' => $this->city,
            'max_distance_km' => $this->max_distance_km,
            'photos' => $this->photos->map->only(['url', 'position'])->values()->all(),
            'video' => $this->video_url ? ['url' => $this->video_url, 'duration_seconds' => $this->video_duration_seconds] : null,
            'submitted_at' => $this->submitted_at,
            'updated_at' => $this->updated_at,
        ];
    }
}

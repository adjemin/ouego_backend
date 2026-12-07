<?php

namespace App\Http\Resources\Rentals;

use App\Models\Rental;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Partie d'une réservation commune au client et au chauffeur. @mixin Rental */
abstract class RentalResource extends JsonResource
{
    public const RELATIONS = ['engin', 'listing.photos', 'driver', 'customer', 'photos'];

    /** Numéros échangés de la confirmation à la fin, jamais pour une réservation annulée. */
    protected function sharesPhones(): bool
    {
        return in_array($this->status, [Rental::CONFIRMED, Rental::ONGOING, Rental::FINISHED, Rental::CLOSED], true);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status,
            'rental_listing_id' => $this->rental_listing_id,
            'vehicle' => [
                'brand' => $this->engin?->brand,
                'type_engin' => $this->engin?->type_engin,
                'model' => $this->engin?->type_engin_model_slug,
                'year' => $this->engin?->date_mise_en_production?->year,
                'photo' => $this->listing?->photos->first()?->url,
            ],
            'start_date' => $this->start_date->toDateString(),
            'end_date' => $this->end_date->toDateString(),
            'shift' => $this->shift,
            'days' => $this->days,
            'site_address' => $this->site_address,
            'site_latitude' => $this->site_latitude,
            'site_longitude' => $this->site_longitude,
            'unit_price' => $this->unit_price,
            'rental_amount' => $this->rental_amount,
            'distance_km' => $this->distance_km,
            'km_price' => $this->km_price,
            'delivery_amount' => $this->delivery_amount,
            'total_amount' => $this->total_amount,
            'currency_code' => 'XOF',
            'conditions' => $this->conditions_snapshot,
            'is_out_of_city' => $this->is_out_of_city,
            'driver_expenses_per_day' => $this->driver_expenses_per_day,
            'respond_by' => $this->respond_by,
            'confirmed_at' => $this->confirmed_at,
            'delivered_at' => $this->delivered_at,
            'received_at' => $this->received_at,
            'returned_at' => $this->returned_at,
            'cancelled_at' => $this->cancelled_at,
            'cancelled_by' => $this->cancelled_by,
            'cancel_reason' => $this->cancel_reason,
            'photos' => $this->photos->map->only(['kind', 'url'])->values()->all(),
            'created_at' => $this->created_at,
        ];
    }
}

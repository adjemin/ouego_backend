<?php

namespace App\Http\Resources\Rentals;

use App\Models\RentalListing;
use App\Rentals\RentalOffer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Résultat de recherche. Aucune donnée privée du chauffeur ni du véhicule. @mixin RentalListing */
class ListingCardResource extends JsonResource
{
    public function __construct(RentalListing $listing, protected RentalOffer $offer)
    {
        parent::__construct($listing);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'photo' => $this->photos->first()?->url,
            'brand' => $this->engin?->brand,
            'type_engin' => $this->engin?->type_engin,
            'model' => $this->engin?->type_engin_model_slug,
            'year' => $this->engin?->date_mise_en_production?->year,
            'condition' => $this->condition,
            'is_new_verified' => $this->is_new_verified,
            'payload_tonnes' => $this->payload_tonnes,
            'bucket_volume_m3' => $this->bucket_volume_m3,
            'city' => $this->city,
            'distance_km' => round($this->offer->straightKm, 1),
            // Les avis arrivent à l'étape 3
            'rating' => null,
            'day_price' => $this->day_price,
            'night_price' => $this->night_price,
            'total_amount' => $this->offer->quote?->totalAmount,
            'first_payment_amount' => $this->offer->quote?->firstPaymentAmount,
            'periods_count' => count($this->offer->paymentSchedule),
            'currency_code' => 'XOF',
            'is_payable_online' => $this->offer->isPayableOnline,
            'is_out_of_city' => $this->offer->isOutOfCity,
            'driver_expenses_per_day' => $this->offer->driverExpensesPerDay,
        ];
    }
}

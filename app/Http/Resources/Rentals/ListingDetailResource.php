<?php

namespace App\Http\Resources\Rentals;

use App\Models\RentalListing;
use App\Rentals\CancellationPolicy;
use App\Rentals\RentalOffer;
use App\Rentals\SafetyChecklist;
use App\Rentals\WorkDay;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** Fiche d'un véhicule pour un besoin précis. @mixin RentalListing */
class ListingDetailResource extends ListingCardResource
{
    public function __construct(RentalListing $listing, RentalOffer $offer, private bool $isAvailable, private array $unavailableDays)
    {
        parent::__construct($listing, $offer);
    }

    public function toArray(Request $request): array
    {
        $quote = $this->offer->quote;

        return parent::toArray($request) + [
            'revision' => $this->revision,
            'photos' => $this->photos->map->only(['url', 'position'])->values()->all(),
            'video' => $this->video_url ? ['url' => $this->video_url, 'duration_seconds' => $this->video_duration_seconds] : null,
            'description' => $this->description,
            'mileage_km' => $this->mileage_km,
            'min_days' => $this->min_days,
            'max_days' => $this->max_days,
            'conditions' => $this->currentConditions(),
            'work_day' => WorkDay::options(),
            'safety_checklist' => SafetyChecklist::describe($this->engin?->safety_checklist),
            'refused_products' => $this->refused_products ?? [],
            'refused_products_text' => $this->refused_products_text,
            'is_available' => $this->isAvailable,
            'unavailable_days' => $this->unavailableDays,
            // La part d'Ouego et celle du chauffeur ne sont pas montrées au client
            'price' => $quote ? Arr::except($quote->toArray(), ['commission_amount', 'driver_amount']) : null,
            'first_payment_amount' => $quote?->firstPaymentAmount,
            'payment_schedule' => $this->offer->paymentSchedule,
            'cancellation_policy' => CancellationPolicy::describeCurrent(),
        ];
    }
}

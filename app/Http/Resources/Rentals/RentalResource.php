<?php

namespace App\Http\Resources\Rentals;

use App\Models\Rental;
use App\Models\RentalPeriod;
use App\Rentals\SafetyChecklist;
use App\Rentals\WorkDay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** Partie d'une réservation commune au client et au chauffeur. @mixin Rental */
abstract class RentalResource extends JsonResource
{
    public const RELATIONS = ['engin', 'listing.photos', 'driver', 'customer', 'photos'];

    /** Numéros échangés de la confirmation à la fin, jamais pour une réservation annulée. */
    protected function sharesPhones(): bool
    {
        return in_array($this->status, [Rental::CONFIRMED, Rental::ONGOING, Rental::FINISHED, Rental::CLOSED], true);
    }

    /** @return Collection<int, RentalPeriod> */
    protected function schedule(): Collection
    {
        return $this->periods()->get();
    }

    /** Une ligne par période, commune au client et au chauffeur. */
    protected function periodLine(RentalPeriod $period): array
    {
        return [
            'sequence' => $period->sequence,
            'start_date' => $period->start_date->toDateString(),
            'end_date' => $period->end_date->toDateString(),
            'days' => $period->days,
            'amount' => $period->amount,
            'status' => $period->status,
            'refund_amount' => $period->refund_amount,
        ];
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
            // Vides sur les réservations faites avant que le client choisisse l'heure
            'start_time' => $this->start_time,
            'end_time' => $this->start_time ? WorkDay::endTime($this->shift, $this->start_time) : null,
            'hours_per_day' => $this->start_time ? WorkDay::hours($this->shift) : null,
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
            'cancellation_policy' => $this->cancellation_policy,
            'stop' => $this->stop_day ? [
                'day' => $this->stop_day->toDateString(),
                'by' => $this->stopped_by,
                'reason' => $this->stop_reason,
            ] : null,
            'extensions' => $this->extensions()->reorder('id', 'desc')->get()->map(fn ($e) => [
                'id' => $e->id,
                'status' => $e->status,
                'previous_end_date' => $e->previous_end_date->toDateString(),
                'new_end_date' => $e->new_end_date->toDateString(),
                'days' => $e->days,
                'unit_price' => $e->unit_price,
                'amount' => $e->amount,
                'respond_by' => $e->respond_by,
            ])->all(),
            // Déclarée par le chauffeur : à jour jusqu'à la livraison, figée ensuite
            'safety_checklist' => SafetyChecklist::describe($this->delivered_at ? $this->safety_checklist : $this->engin?->safety_checklist),
            'photos' => $this->photos->map->only(['kind', 'url'])->values()->all(),
            'created_at' => $this->created_at,
        ];
    }
}

<?php

namespace App\Http\Requests\API;

use App\Models\Rental;
use App\Rentals\RentalMarketplace;
use App\Rentals\RentalPricing;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/** Dates, créneau et chantier : communs à la recherche, à la fiche et à la réservation. */
class RentalNeedRequest extends RentalRequest
{
    public function rules(): array
    {
        return [
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'shift' => ['required', Rule::in(Rental::SHIFTS)],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isEmpty() && RentalPricing::days($this->start(), $this->end()) > RentalMarketplace::MAX_DAYS) {
                $validator->errors()->add('end_date', "Les locations de plus de 7 jours se font encore par l'ancien parcours");
            }
        });
    }

    public function start(): Carbon
    {
        return Carbon::parse($this->input('start_date'));
    }

    public function end(): Carbon
    {
        return Carbon::parse($this->input('end_date'));
    }
}

<?php

namespace App\Http\Requests\API;

/** Prolongation : nouvelle date de fin et montant affiché par l'app (comparaison seulement). */
class ExtendRentalRequest extends RentalRequest
{
    public function rules(): array
    {
        return [
            'end_date' => ['required', 'date_format:Y-m-d'],
            'expected_amount' => ['required', 'integer', 'min:0'],
        ];
    }
}

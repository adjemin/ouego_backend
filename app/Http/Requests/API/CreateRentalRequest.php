<?php

namespace App\Http\Requests\API;

class CreateRentalRequest extends RentalNeedRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'rental_listing_id' => ['required', 'integer'],
            'site_address' => ['required', 'string', 'max:255'],
            'accept_conditions' => ['accepted'],
            'accept_driver_expenses' => ['nullable', 'boolean'],
            // Total affiché par l'app, pour comparaison seulement
            'expected_total' => ['required', 'integer'],
        ];
    }

    public function messages(): array
    {
        return parent::messages() + ['accept_conditions.accepted' => 'Vous devez accepter les conditions du chauffeur'];
    }
}

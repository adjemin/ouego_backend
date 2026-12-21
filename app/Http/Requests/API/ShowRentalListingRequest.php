<?php

namespace App\Http\Requests\API;

class ShowRentalListingRequest extends RentalNeedRequest
{
    public function rules(): array
    {
        return parent::rules() + ['month' => ['nullable', 'date_format:Y-m']];
    }
}

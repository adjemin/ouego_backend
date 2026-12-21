<?php

namespace App\Http\Requests\API;

class SearchRentalListingsRequest extends RentalNeedRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'type_engin' => ['required', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'max_day_price' => ['nullable', 'integer', 'between:1,100000000'],
            'new_only' => ['nullable', 'in:0,1,true,false'],
            'min_year' => ['nullable', 'integer', 'between:1950,2100'],
            'sort' => ['nullable', 'in:distance,price,year'],
            'page' => ['nullable', 'integer', 'between:1,10000'],
        ];
    }

    public function criteria(): array
    {
        return [
            'new_only' => $this->boolean('new_only'),
            'latitude' => (float) $this->input('latitude'),
            'longitude' => (float) $this->input('longitude'),
        ] + $this->validated();
    }
}

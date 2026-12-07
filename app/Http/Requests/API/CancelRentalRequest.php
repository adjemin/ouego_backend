<?php

namespace App\Http\Requests\API;

class CancelRentalRequest extends RentalRequest
{
    public function rules(): array
    {
        return ['reason' => ['nullable', 'string', 'max:500']];
    }
}

<?php

namespace App\Http\Requests\API;

/** Photos d'état des lieux : au moins une, à la livraison comme au retour. */
class RentalPhotosRequest extends RentalRequest
{
    public function rules(): array
    {
        return [
            'photos' => ['required', 'array', 'min:1', 'max:20'],
            'photos.*' => ['required', 'url', 'max:2048'],
        ];
    }
}

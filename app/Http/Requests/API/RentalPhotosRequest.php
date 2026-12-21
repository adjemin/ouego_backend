<?php

namespace App\Http\Requests\API;

/** Photos d'état des lieux : au moins 4 à la livraison, au moins une au retour. */
class RentalPhotosRequest extends RentalRequest
{
    public function rules(): array
    {
        return [
            'photos' => ['required', 'array', 'min:'.($this->is('*/deliver') ? 4 : 1), 'max:20'],
            'photos.*' => ['required', 'url', 'max:2048'],
        ];
    }
}

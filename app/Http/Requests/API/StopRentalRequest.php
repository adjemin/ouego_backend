<?php

namespace App\Http\Requests\API;

/** Arrêt d'une location en cours : le client voit d'abord le remboursement (stop_refund). */
class StopRentalRequest extends RentalRequest
{
    public function rules(): array
    {
        $rules = ['reason' => ['required', 'string', 'max:500']];
        if ($this->is('api/v1/rentals/*')) {
            // Montant affiché par l'app, pour comparaison seulement
            $rules['expected_refund'] = ['required', 'integer'];
        }

        return $rules;
    }
}

<?php

namespace App\Http\Requests\API;

/** Annulation par le client. */
class CancelOwnRentalRequest extends CancelRentalRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            // Remboursement affiché par l'app (cancellation_refund), pour comparaison seulement
            'expected_refund' => ['required', 'integer'],
        ];
    }
}

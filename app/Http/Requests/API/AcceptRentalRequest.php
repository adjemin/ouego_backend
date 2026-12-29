<?php

namespace App\Http\Requests\API;

use App\Payments\PhoneNumber;

/** Le conducteur désigné est facultatif, mais son nom et son numéro vont ensemble. */
class AcceptRentalRequest extends RentalRequest
{
    public function rules(): array
    {
        return [
            'designated_driver_name' => ['nullable', 'required_with:designated_driver_phone', 'string', 'max:255'],
            'designated_driver_phone' => ['nullable', 'required_with:designated_driver_name', 'string', function ($attribute, $value, $fail) {
                $phone = PhoneNumber::normalizeCi($value);
                if ($phone === null) {
                    $fail('Le numéro du conducteur est invalide');
                } elseif ($phone === PhoneNumber::normalizeCi((string) auth('api-drivers')->user()?->phone)) {
                    $fail('Ce numéro est le vôtre : laissez le conducteur vide si vous conduisez vous-même');
                }
            }],
        ];
    }
}

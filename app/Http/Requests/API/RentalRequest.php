<?php

namespace App\Http\Requests\API;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Requêtes de location : une saisie invalide répond toujours en JSON 422, même sans en-tête Accept. */
abstract class RentalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** L'app affiche le message tel quel : il est en français, alors que les messages de Laravel sont en anglais. */
    public function messages(): array
    {
        return [
            'required' => 'Le champ :attribute est obligatoire',
            'required_with' => 'Le champ :attribute est obligatoire',
            'integer' => 'Le champ :attribute doit être un nombre entier',
            'numeric' => 'Le champ :attribute doit être un nombre',
            'string' => 'Le champ :attribute doit être un texte',
            'boolean' => 'Le champ :attribute doit être vrai ou faux',
            'array' => 'Le champ :attribute doit être une liste',
            'url' => 'Le champ :attribute doit être une adresse valide',
            'in' => 'La valeur du champ :attribute est invalide',
            'date_format' => 'Le format du champ :attribute est invalide (attendu : :format)',
            'after_or_equal' => 'La date du champ :attribute est trop ancienne',
            'between' => 'Le champ :attribute doit être compris entre :min et :max',
            'min' => 'Le champ :attribute doit valoir ou contenir au moins :min',
            'max' => 'Le champ :attribute doit valoir ou contenir au plus :max',
            'gt' => 'Le champ :attribute doit être supérieur à :value',
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422));
    }
}

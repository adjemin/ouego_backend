<?php

namespace App\Http\Requests\API;

use App\Models\RentalListingPhoto;
use App\Rentals\SafetyChecklist;
use Illuminate\Validation\Rule;

/**
 * Création et modification d'une annonce. Un brouillon peut être incomplet : la présence des éléments
 * obligatoires est vérifiée à la soumission (ListingService::missing).
 */
class SaveRentalListingRequest extends RentalRequest
{
    public function rules(): array
    {
        return [
            'engin_id' => [Rule::requiredIf($this->isMethod('POST')), 'integer'],
            'day_price' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'night_price' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'min_days' => ['sometimes', 'integer', 'between:1,365'],
            'max_days' => ['sometimes', 'nullable', 'integer', 'between:1,365'],
            'turnaround_days' => ['sometimes', 'integer', 'between:0,7'],
            'condition' => ['sometimes', 'nullable', 'in:new,good,used'],
            'mileage_km' => ['sometimes', 'nullable', 'integer', 'between:0,10000000'],
            'payload_tonnes' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:1000'],
            'bucket_volume_m3' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:1000'],
            'refused_products' => ['sometimes', 'nullable', 'array', 'max:50'],
            'refused_products.*' => ['string', 'max:100'],
            'refused_products_text' => ['sometimes', 'nullable', 'string', 'max:500'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'departure_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'departure_latitude' => ['sometimes', 'required_with:departure_longitude', 'numeric', 'between:-90,90'],
            'departure_longitude' => ['required_with:departure_latitude', 'numeric', 'between:-180,180'],
            'max_distance_km' => ['sometimes', 'nullable', 'integer', 'between:1,1000'],
            'conditions' => ['sometimes', 'array'],
            'conditions.fuel' => ['required_with:conditions', 'in:customer,included'],
            'conditions.usage_zone' => ['required_with:conditions', 'in:city,intercity,no_abroad'],
            'conditions.deposit_amount' => ['nullable', 'integer', 'between:0,100000000'],
            'conditions.overtime_hour_price' => ['nullable', 'integer', 'between:0,100000000'],
            'conditions.text' => ['nullable', 'string', 'max:1000'],
            // Contrat ou conditions de l'entreprise : le client le télécharge avant d'accepter
            'conditions.document_url' => ['bail', 'nullable', 'string', 'url:http,https', 'max:2048', function ($attribute, $value, $fail) {
                if (! str_ends_with(strtolower(rawurldecode((string) parse_url($value, PHP_URL_PATH))), '.pdf')) {
                    $fail('Le document des conditions doit être un fichier PDF');
                }
            }],
            'video_url' => ['sometimes', 'nullable', 'string', 'url:http,https', 'max:2048'],
            // Mesurée par l'app ; Ouego regarde la vidéo avant de publier
            'video_duration_seconds' => ['exclude_without:video_url', 'required', 'integer', 'between:1,30'],
            'photos' => ['sometimes', 'array', 'max:10'],
            'photos.*.url' => ['required', 'url', 'max:2048'],
            'photos.*.position' => ['required', Rule::in(RentalListingPhoto::POSITIONS)],
        ] + SafetyChecklist::rules();
    }

    public function messages(): array
    {
        return parent::messages() + ['video_duration_seconds.between' => 'La vidéo doit durer 30 secondes au plus'] + SafetyChecklist::messages();
    }
}

<?php

namespace App\Http\Requests\API;

/** Les deux champs sont toujours envoyés ; vides tous les deux, le propriétaire conduit lui-même. */
class DesignateDriverRequest extends AcceptRentalRequest
{
    public function rules(): array
    {
        return array_map(fn (array $rules) => ['present', ...$rules], parent::rules());
    }

    public function messages(): array
    {
        return parent::messages() + ['present' => 'Le champ :attribute est obligatoire'];
    }
}

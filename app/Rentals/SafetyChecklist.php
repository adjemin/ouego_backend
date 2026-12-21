<?php

namespace App\Rentals;

use Illuminate\Support\Facades\Validator;

/**
 * Checklist de sécurité d'un véhicule, déclarée par le chauffeur et montrée au client pour son inspection. Elle informe
 * seulement : un point non conforme ne bloque ni l'annonce, ni la réservation, ni la livraison.
 */
final class SafetyChecklist
{
    /** Code => texte montré au client. Un point est conforme quand le texte est vrai. */
    public const ITEMS = [
        'lights' => 'Phares, feux et clignotants en état de marche',
        'reverse_alarm' => 'Alarme de recul',
        'fire_extinguisher' => 'Extincteur',
        'warning_triangles' => 'Deux triangles de signalisation',
        'beacon' => 'Gyrophare installé au-dessus du véhicule',
        'first_aid_kit' => 'Boîte de premiers secours / pharmacie',
        'reflective_strips' => 'Bandes réfléchissantes ou fluorescentes sur la cabine et le long de la benne',
        'tyres' => 'Pneus en bon état et pneu de secours en état',
        'windshield_mirrors' => 'Pare-brise et rétroviseurs sans fissure compromettant la sécurité',
        'no_oil_leak' => "Aucune fuite d'huile moteur ou hydraulique",
        'driver_ppe' => 'EPI requis pour le chauffeur',
    ];

    private const INCOMPLETE = 'Checklist de sécurité incomplète : indiquez pour chaque point s\'il est conforme ou non';

    /** Facultative, mais complète dès qu'elle est envoyée : un point oublié ne doit pas passer pour non conforme. */
    public static function rules(): array
    {
        $rules = ['safety_checklist' => ['sometimes', 'required', 'array:'.implode(',', array_keys(self::ITEMS))]];
        foreach (array_keys(self::ITEMS) as $code) {
            $rules["safety_checklist.{$code}"] = ['required_with:safety_checklist', 'boolean'];
        }

        return $rules;
    }

    public static function messages(): array
    {
        return ['safety_checklist.required' => self::INCOMPLETE, 'safety_checklist.array' => self::INCOMPLETE]
            + ['safety_checklist.*.required_with' => self::INCOMPLETE, 'safety_checklist.*.boolean' => self::INCOMPLETE];
    }

    /** Message d'erreur de la checklist présente dans une saisie, ou null si elle est absente ou valide. */
    public static function error(array $input): ?string
    {
        $validator = Validator::make($input, self::rules(), self::messages());

        return $validator->fails() ? $validator->errors()->first() : null;
    }

    /** @return array<string, bool> les formulaires envoient aussi 0, 1, "0" ou "1" */
    public static function normalize(array $checklist): array
    {
        return array_map(fn ($value) => (bool) $value, array_intersect_key($checklist, self::ITEMS));
    }

    /** @return list<array{code: string, label: string, is_compliant: bool}>|null null : non renseignée par le chauffeur */
    public static function describe(?array $checklist): ?array
    {
        return $checklist === null ? null : array_map(fn (string $code, string $label) => [
            'code' => $code, 'label' => $label, 'is_compliant' => $checklist[$code] ?? false,
        ], array_keys(self::ITEMS), self::ITEMS);
    }
}

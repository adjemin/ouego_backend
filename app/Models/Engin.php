<?php

namespace App\Models;

use App\Models\Concerns\SerializesAppendedRelations;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Engin extends Model
{
    use SoftDeletes, SerializesAppendedRelations;

    public $table = 'engins';

    protected $appends = ['pictures', 'cylindree'];

    public $fillable = [
        'driver_id',
        'immatriculation',
        'numero_carte_grise',
        'brand',
        'serie',
        'type_engin',
        'type_engin_model_slug',
        'carrosserie',
        'color',
        'nombre_essieux',
        'nombre_roues',
        'oil',
        'usages',
        'ability_tonne',
        'ptac_tonne',
        'poids_vide',
        'charge_utile',
        'puissance_fiscale',
        'cylindree',
        'date_mise_en_production',
        'date_edition',
        'nom_proprietaire',
        'car_docs',
        'safety_checklist',
    ];

    protected $casts = [
        'driver_id' => 'integer',
        'immatriculation' => 'string',
        'numero_carte_grise' => 'string',
        'brand' => 'string',
        'serie' => 'string',
        'type_engin' => 'string',
        'type_engin_model_slug' => 'string',
        'carrosserie' => 'string',
        'color' => 'string',
        'nombre_essieux' => 'string',
        'nombre_roues' => 'string',
        'oil' => 'string',
        'usages' => 'array',
        'ability_tonne' => 'string',
        'ptac_tonne' => 'string',
        'poids_vide' => 'string',
        'charge_utile' => 'string',
        'puissance_fiscale' => 'string',
        'date_mise_en_production' => 'date',
        'date_edition' => 'date',
        'nom_proprietaire' => 'string',
        'car_docs'=> 'array',
        'safety_checklist' => 'array',
    ];

    public static array $rules = [

    ];

    /** Vérifiés par Ouego avant de publier une annonce de location : les modifier la renvoie en validation. */
    private const REVIEWED_FOR_RENTAL = [
        'type_engin', 'type_engin_model_slug', 'immatriculation', 'numero_carte_grise', 'date_mise_en_production', 'car_docs',
    ];

    protected static function booted(): void
    {
        static::updated(function (Engin $engin) {
            if ($engin->wasChanged(self::REVIEWED_FOR_RENTAL)) {
                app(\App\Rentals\ListingService::class)->vehicleChanged($engin);
            }
        });
    }

    public function serializedRelations(): array
    {
        return ['pictures'];
    }

    /** La colonne s'appelle « cylindre » ; les apps envoient « cylindree ». */
    protected function cylindree(): Attribute
    {
        return Attribute::make(
            get: fn ($value, array $attributes) => $attributes['cylindre'] ?? null,
            set: fn ($value) => ['cylindre' => $value === null ? null : (string) $value],
        );
    }

    public function pictures()
    {
        return $this->hasMany(EnginPicture::class, 'engin_id', 'id');
    }

    public function getPicturesAttribute(){
        return $this->serializedRelation('pictures');
    }


}

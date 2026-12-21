<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Service d'envoi choisi pour un réseau. provider_code vide : service par défaut. */
class SmsRoute extends Model
{
    public $fillable = ['network', 'provider_code'];
}

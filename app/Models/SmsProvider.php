<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Service d'envoi de SMS. Activation et choix par défaut se règlent dans le dashboard. */
class SmsProvider extends Model
{
    public $fillable = ['code', 'is_active', 'is_default', 'is_configured', 'checked_at'];

    protected $casts = [
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'is_configured' => 'boolean',
        'checked_at' => 'datetime',
    ];
}

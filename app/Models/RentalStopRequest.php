<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Arrêt d'une location en cours demandé par le chauffeur (validé ensuite par un admin) ou décidé par un admin.
 * Le dashboard écrit la décision ; l'API l'applique et pose applied_at.
 */
class RentalStopRequest extends Model
{
    const PENDING = 'PENDING';
    const APPROVED = 'APPROVED';
    const REFUSED = 'REFUSED';
    const WITHDRAWN = 'WITHDRAWN';

    protected $attributes = ['status' => self::PENDING, 'apply_penalty' => true];

    protected $fillable = [
        'rental_id', 'requested_by', 'requester_id', 'reason', 'status', 'apply_penalty', 'decided_by', 'decided_at',
        'decision_reason', 'applied_at',
    ];

    protected $casts = [
        'rental_id' => 'integer',
        'requester_id' => 'integer',
        'apply_penalty' => 'boolean',
        'decided_by' => 'integer',
        'decided_at' => 'datetime',
        'applied_at' => 'datetime',
    ];

    public function rental(): BelongsTo
    {
        return $this->belongsTo(Rental::class);
    }
}

<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * Réservation d'un véhicule avec chauffeur. Prix, distance, commission et conditions sont figés à la création.
 */
class Rental extends Model
{
    use HasFactory;

    const PAYMENT_PENDING = 'PAYMENT_PENDING';
    const REQUESTED = 'REQUESTED';
    const CONFIRMED = 'CONFIRMED';
    const ONGOING = 'ONGOING';
    const FINISHED = 'FINISHED';
    const CLOSED = 'CLOSED';
    const CANCELLED = 'CANCELLED';

    /** Occupent le véhicule (même liste que la contrainte rentals_vehicle_no_overlap). */
    const ACTIVE = [self::PAYMENT_PENDING, self::REQUESTED, self::CONFIRMED, self::ONGOING, self::FINISHED, self::CLOSED];
    /** En attente du paiement ou de la réponse du chauffeur. */
    const AWAITING = [self::PAYMENT_PENDING, self::REQUESTED];
    /** Non terminées : occupent aussi le propriétaire s'il conduit lui-même (voir scopeOccupyingOwner). */
    const IN_PROGRESS = [self::PAYMENT_PENDING, self::REQUESTED, self::CONFIRMED, self::ONGOING];

    /** Après la fin des dates, le chauffeur qui a oublié peut encore déclarer la livraison. */
    private const DELIVERY_GRACE_HOURS = 24;

    const SHIFT_DAY = 'day';
    const SHIFT_NIGHT = 'night';
    const SHIFT_DOUBLE = 'double';
    const SHIFTS = [self::SHIFT_DAY, self::SHIFT_NIGHT, self::SHIFT_DOUBLE];

    protected $fillable = [
        'reference', 'rental_listing_id', 'engin_id', 'driver_id', 'customer_id', 'start_date', 'end_date', 'start_time',
        'blocked_until', 'shift', 'days', 'site_address', 'site_latitude', 'site_longitude', 'site_city', 'unit_price',
        'rental_amount', 'distance_km', 'km_price', 'delivery_amount', 'total_amount', 'commission_amount',
        'driver_amount', 'conditions_snapshot', 'is_out_of_city', 'driver_expenses_per_day', 'status',
        'payment_expires_at', 'payment_id', 'respond_by', 'confirmed_at', 'designated_driver_name',
        'designated_driver_phone', 'delivered_at', 'received_at', 'returned_at', 'finished_at', 'cancelled_at',
        'cancelled_by', 'cancel_reason', 'refund_amount', 'cancel_notified_at', 'no_show_alerted_at',
        'delivery_reminded_at', 'cancellation_policy', 'stop_day', 'stopped_at', 'stopped_by', 'stop_reason',
        'safety_checklist',
    ];

    protected $casts = [
        'rental_listing_id' => 'integer',
        'engin_id' => 'integer',
        'driver_id' => 'integer',
        'customer_id' => 'integer',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'blocked_until' => 'date:Y-m-d',
        'days' => 'integer',
        'site_latitude' => 'float',
        'site_longitude' => 'float',
        'unit_price' => 'integer',
        'rental_amount' => 'integer',
        'distance_km' => 'float',
        'km_price' => 'integer',
        'delivery_amount' => 'integer',
        'total_amount' => 'integer',
        'commission_amount' => 'integer',
        'driver_amount' => 'integer',
        'conditions_snapshot' => 'array',
        'safety_checklist' => 'array',
        'is_out_of_city' => 'boolean',
        'driver_expenses_per_day' => 'integer',
        'payment_expires_at' => 'datetime',
        'payment_id' => 'integer',
        'respond_by' => 'datetime',
        'confirmed_at' => 'datetime',
        'delivered_at' => 'datetime',
        'received_at' => 'datetime',
        'returned_at' => 'datetime',
        'finished_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'refund_amount' => 'integer',
        'cancel_notified_at' => 'datetime',
        'no_show_alerted_at' => 'datetime',
        'delivery_reminded_at' => 'datetime',
        'stop_day' => 'date:Y-m-d',
        'stopped_at' => 'datetime',
    ];

    /** Sans conducteur désigné, le propriétaire conduit lui-même. */
    public function isDrivenByOwner(): bool
    {
        return $this->designated_driver_phone === null;
    }

    /**
     * Réservations qui occupent leur propriétaire : il conduit lui-même et la location n'est pas terminée. Les autres
     * n'occupent que le véhicule. Même condition que la contrainte rentals_driver_no_overlap.
     */
    public function scopeOccupyingOwner(Builder $query): void
    {
        $query->whereNull('rentals.designated_driver_phone')->whereIn('rentals.status', self::IN_PROGRESS);
    }

    public static function generateReference(): string
    {
        return 'LOC-'.Str::ulid();
    }

    /** Fin de la période louée : minuit après le dernier jour, 07h00 si la nuit est comprise. */
    public function endsAt(): Carbon
    {
        return Carbon::parse($this->end_date)->startOfDay()->addDay()
            ->addHours($this->shift === self::SHIFT_DAY ? 0 : 7);
    }

    /** Sans livraison déclarée à cet instant, la réservation est annulée et remboursée. */
    public function deliveryDeadline(): Carbon
    {
        return $this->endsAt()->addHours(self::DELIVERY_GRACE_HOURS);
    }

    /** @param string $actor customer|driver|system|admin */
    public function recordHistory(string $status, string $actor, ?int $actorId, ?string $reason = null): void
    {
        $this->histories()->create(['status' => $status, 'actor' => $actor, 'actor_id' => $actorId, 'reason' => $reason]);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(RentalListing::class, 'rental_listing_id');
    }

    public function engin(): BelongsTo
    {
        return $this->belongsTo(Engin::class)->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** Facture de la période 1. */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class)->oldestOfMany();
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->orderBy('id');
    }

    public function periods(): HasMany
    {
        return $this->hasMany(RentalPeriod::class)->orderBy('sequence');
    }

    public function extensions(): HasMany
    {
        return $this->hasMany(RentalExtension::class)->orderBy('id');
    }

    public function stopRequests(): HasMany
    {
        return $this->hasMany(RentalStopRequest::class)->orderBy('id');
    }

    /** Paiement réussi ; vide tant que le client n'a pas payé. */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(RentalPhoto::class)->orderBy('id');
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(RentalPayout::class)->orderBy('sequence');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(RentalHistory::class)->orderBy('id');
    }
}

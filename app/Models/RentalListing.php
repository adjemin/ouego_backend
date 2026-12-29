<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;

/**
 * Annonce de location d'un véhicule. Visible des clients seulement après validation dans le dashboard.
 */
class RentalListing extends Model
{
    use HasFactory;

    const DRAFT = 'DRAFT';
    const PENDING_REVIEW = 'PENDING_REVIEW';
    const PUBLISHED = 'PUBLISHED';
    const REJECTED = 'REJECTED';
    const SUSPENDED = 'SUSPENDED';
    /** Supprimée par le chauffeur, gardée pour ses réservations passées. Il ne la voit plus. */
    const ARCHIVED = 'ARCHIVED';

    const CONDITION_NEW = 'new';
    const CONDITION_GOOD = 'good';
    const CONDITION_USED = 'used';

    protected $attributes = [
        'status' => self::DRAFT,
        'revision' => 1,
        'min_days' => 1,
        'turnaround_days' => 0,
        'is_new_verified' => false,
    ];

    protected $fillable = [
        'engin_id', 'driver_id', 'day_price', 'night_price', 'min_days', 'max_days', 'turnaround_days', 'condition',
        'is_new_verified', 'mileage_km', 'payload_tonnes', 'bucket_volume_m3', 'refused_products',
        'refused_products_text', 'conditions', 'description', 'departure_address', 'departure_latitude',
        'departure_longitude', 'city', 'max_distance_km', 'status', 'revision', 'submitted_at', 'reviewed_by',
        'reviewed_at', 'rejection_reason', 'decision_notified_at', 'demoted_until', 'video_url',
        'video_duration_seconds',
    ];

    protected $hidden = ['departure_point'];

    protected $casts = [
        'engin_id' => 'integer',
        'driver_id' => 'integer',
        'day_price' => 'integer',
        'night_price' => 'integer',
        'min_days' => 'integer',
        'max_days' => 'integer',
        'turnaround_days' => 'integer',
        'is_new_verified' => 'boolean',
        'mileage_km' => 'integer',
        'payload_tonnes' => 'float',
        'bucket_volume_m3' => 'float',
        'refused_products' => 'array',
        'conditions' => 'array',
        'video_duration_seconds' => 'integer',
        'departure_latitude' => 'float',
        'departure_longitude' => 'float',
        'max_distance_km' => 'integer',
        'revision' => 'integer',
        'submitted_at' => 'datetime',
        'reviewed_by' => 'integer',
        'reviewed_at' => 'datetime',
        'decision_notified_at' => 'datetime',
        'demoted_until' => 'datetime',
    ];

    /**
     * Suspendue depuis le dashboard, toujours avec un motif : seul Ouego la remet en ligne. Sans motif, c'est le
     * chauffeur qui l'a masquée, et il la republie quand il veut.
     */
    public function isSuspendedByOuego(): bool
    {
        return $this->status === self::SUSPENDED && filled($this->rejection_reason);
    }

    public function scopeNotArchived(Builder $query): void
    {
        $query->where('rental_listings.status', '<>', self::ARCHIVED);
    }

    /** Publiée, par un chauffeur dont le compte est utilisable. Il n'a pas besoin d'être en ligne. */
    public function scopeVisible(Builder $query): void
    {
        $query->where('rental_listings.status', self::PUBLISHED)
            ->whereHas('engin')
            ->whereHas('driver', fn ($q) => $q->where('is_active', true)
                ->where(fn ($q) => $q->where('is_blocked', false)->orWhereNull('is_blocked')));
    }

    /** Chantier à portée du véhicule : distance à vol d'oiseau depuis son point de départ. Sans distance maximale, partout. */
    public function scopeWithinReach(Builder $query, float $latitude, float $longitude): void
    {
        $query->whereRaw(
            '(max_distance_km IS NULL OR ST_DWithin(departure_point, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, max_distance_km * 1000))',
            [$longitude, $latitude],
        );
    }

    /**
     * Conditions en vigueur. Les horaires (choisis par le client) et les frais de retard (le client prolonge) n'en font
     * plus partie : ignorés sur les annonces enregistrées avant leur retrait.
     */
    public function currentConditions(): ?array
    {
        return $this->conditions === null ? null : Arr::except($this->conditions, ['day_start', 'day_end', 'late_fee_per_day']);
    }

    public function acceptsDuration(int $days): bool
    {
        return $days >= $this->min_days && ($this->max_days === null || $days <= $this->max_days);
    }

    /** Un prix de nuit renseigné vaut accord pour louer la nuit ; sans lui, le véhicule ne se loue que de jour. */
    public function acceptsShift(string $shift): bool
    {
        return $shift === Rental::SHIFT_DAY || $this->night_price !== null;
    }

    /** Même règle que acceptsShift(), en SQL. */
    public function scopeAcceptingShift(Builder $query, string $shift): void
    {
        $query->when($shift !== Rental::SHIFT_DAY, fn ($q) => $q->whereNotNull('rental_listings.night_price'));
    }

    public function engin(): BelongsTo
    {
        return $this->belongsTo(Engin::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(RentalListingPhoto::class)->orderBy('sort_order')->orderBy('id');
    }

    public function unavailabilities(): HasMany
    {
        return $this->hasMany(RentalUnavailability::class)->orderBy('start_date');
    }

    public function rentals(): HasMany
    {
        return $this->hasMany(Rental::class);
    }
}

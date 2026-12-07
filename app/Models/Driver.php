<?php

namespace App\Models;

use App\Models\Concerns\SerializationScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;

class Driver extends Authenticatable  implements JWTSubject
{

    use HasFactory, SoftDeletes;

    public $table = 'drivers';

    protected $guard = 'api-drivers';

    protected $appends = ['cars', 'current_order_count', 'zone_base_info'];

    public $fillable = [
        'first_name',
        'last_name',
        'name',
        'dialing_code',
        'phone_number',
        'phone',
        'photo_url',
        'is_active',
        'current_balance',
        'old_balance',
        'is_available',
        'last_location_latitude',
        'last_location_longitude',
        'services',
        'driver_license_docs',
        'rate',
        'zone_base_id',
    ];

    protected $casts = [
        'first_name' => 'string',
        'last_name' => 'string',
        'name' => 'string',
        'dialing_code' => 'string',
        'phone_number' => 'string',
        'phone' => 'string',
        'photo_url' => 'string',
        'is_active' => 'boolean',
        'is_blocked' => 'boolean',
        'is_available' => 'boolean',
        'current_balance' => 'double',
        'old_balance' => 'double',
        'last_location_latitude' => 'double',
        'last_location_longitude' => 'double',
        'driver_license_docs' => 'array',
        'services' => 'array',
        'rate' => 'string',
        'zone_base_id' => 'integer',
    ];

    public static array $rules = [

    ];



    /**
     * Get the identifier that will be stored in the subject claim of the JWT.
     *
     * @return mixed
     */
    public function getJWTIdentifier()
    {
       return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     *
     * @return array
     */
    public function getJWTCustomClaims()
    {
        return [];
    }

    /**
     * Relation many-to-many avec Carrier
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function carriers()
    {
        return $this->belongsToMany(Carrier::class, 'driver_carriers', 'driver_id', 'carrier_id');
    }

    public function getCarsAttribute(){
        return SerializationScope::remember("Driver.cars:{$this->id}", function () {
            $cars = Engin::where('driver_id', $this->id)->get();

            return SerializationScope::active() ? $cars->load('pictures') : $cars;
        });
    }

    public function getServicesAttribute($value){
        if($value == null){
            return [];
        }

        $json_array =  json_decode(stripslashes($value), true);
        return $json_array ;
    }

    public function orders(){
        return $this->hasMany(Order::class, 'driver_id');
    }

    public function orderInvitations(){
        return $this->hasMany(OrderInvitation::class, 'driver_id');
    }

    /**
     * Exclut les chauffeurs dont l'invitation pour cette commande est close (refusée, ou retirée par le système),
     * pour laisser leur place à d'autres chauffeurs.
     */
    public function scopeWithoutClosedInvitationFor($query, ?int $orderId)
    {
        if ($orderId === null) {
            return $query;
        }

        return $query->whereDoesntHave('orderInvitations', function ($q) use ($orderId) {
            $q->where('order_id', $orderId)
              ->where('is_waiting_acceptation', false);
        });
    }

    public function getDriverLicenseDocsAttribute($value){
        if($value == null){
            return [];
        }
        $json_array =  json_decode(stripslashes($value), true);
        return $json_array ;
    }
    public function getCurrentOrderCountAttribute(){
        return SerializationScope::remember("Driver.current_order_count:{$this->id}", fn () => Order::where('driver_id', $this->id)
            // ->where('is_draft', false)
            ->where('is_completed', false)
            ->count());
    }

    public function setLastLocationAttribute($value){
        $latitude = $value['latitude'] ?? $this->last_location_latitude;
        $longitude = $value['longitude'] ?? $this->last_location_longitude;
        if ($latitude !== null && $longitude !== null) {
            $this->attributes['last_location'] = DB::raw("ST_SetSRID(ST_MakePoint($longitude, $latitude), 4326)::geography");
        }else{
            $this->attributes['last_location'] = null;
        }
    }

    /**
     * Modifie le solde en une seule requête SQL (current_balance = current_balance + delta) : une instance
     * périmée en mémoire ne peut pas écraser un débit/crédit concurrent. old_balance reçoit la valeur d'avant.
     */
    private function applyBalanceDelta($delta): void
    {
        static::withTrashed()->whereKey($this->getKey())->update([
            // Solde NULL (colonne nullable) traité comme 0 : sinon NULL + Δ reste NULL et le montant est perdu
            'old_balance' => DB::raw('COALESCE(current_balance, 0)'),
            'current_balance' => DB::raw('COALESCE(current_balance, 0) + '.((float) $delta)),
        ]);

        $fresh = static::withTrashed()->whereKey($this->getKey())->first(['current_balance', 'old_balance']);
        $this->current_balance = $fresh->current_balance;
        $this->old_balance = $fresh->old_balance;
        $this->syncOriginalAttributes(['current_balance', 'old_balance']);
    }

    //Credit
    public function creditBalance($amount, $orderId=null, ?int $rentalId=null){
        $this->applyBalanceDelta($amount);

        //Create Transaction
        Transaction::create([
            'user_id' => $this->id,
            'user_source' => $this->getTable(),
            'type' => Transaction::TYPE_CREDIT,
            'status' => Transaction::SUCCESSFUL,
            'currency_code' => 'XOF',
            'amount' => $amount,
            'is_in' => true,
            'order_id' => $orderId,
            'rental_id' => $rentalId
        ]);
    }


    public function debitBalance($amount, $orderId=null, ?int $rentalId=null){
        $this->applyBalanceDelta(-$amount);

        //Create Transaction
        Transaction::create([
            'user_id' => $this->id,
            'user_source' => $this->getTable(),
            'type' => Transaction::TYPE_DEBIT,
            'status' => Transaction::SUCCESSFUL,
            'currency_code' => 'XOF',
            'amount' => $amount,
            'is_in' => false,
            'order_id' => $orderId,
            'rental_id' => $rentalId
        ]);
    }

    public function hasCurrentOrders(){
        return Order::where('driver_id', $this->id)
            ->where('is_draft', false)
            ->where('is_completed', false)
            ->where('is_started', false)
            ->count();
    }

    public function ratingNote(){
        return Order::where('driver_id', $this->id)
            ->where('is_completed', true)
            ->avg('rating');
    }


    /**
     * Vérifie si le chauffeur a une location dont la période chevauche [startDate, endDate].
     */
    public function hasRentalConflict(\Carbon\Carbon $startDate, \Carbon\Carbon $endDate): bool
    {
        return Order::where('driver_id', $this->id)
            ->where('is_location', true)
            ->where('is_completed', false)
            ->whereNotIn('status', [
                Order::CANCELLED,
                Order::CANCELLED_WITH_PAYMENT,
                Order::CANCELLED_BY_TAXI,
                Order::FAILED,
            ])
            ->whereHas('orderItems', function ($q) use ($startDate, $endDate) {
                $q->where('location_start_date', '<=', $endDate->toDateString())
                  ->where('location_end_date', '>=', $startDate->toDateString());
            })
            ->exists();
    }

    /**
     * Vérifie si le chauffeur est en location active aujourd'hui (pour blocage des courses normales).
     */
    public function hasActiveRentalToday(): bool
    {
        $today = now()->toDateString();
        return Order::where('driver_id', $this->id)
            ->where('is_location', true)
            ->where('is_completed', false)
            ->whereNotIn('status', [
                Order::CANCELLED,
                Order::CANCELLED_WITH_PAYMENT,
                Order::CANCELLED_BY_TAXI,
                Order::FAILED,
            ])
            ->whereHas('orderItems', function ($q) use ($today) {
                $q->where('location_start_date', '<=', $today)
                  ->where('location_end_date', '>=', $today);
            })
            ->exists();
    }

    public function zoneBase()
    {
        return $this->belongsTo(Zone::class, 'zone_base_id', 'id');
    }

    public function getZoneBaseInfoAttribute()
    {
        if (!$this->zoneBase) {
            return null;
        }

        $zone = $this->zoneBase;
        $carriers = SerializationScope::remember(
            "Zone.carriers:{$zone->id}",
            fn () => $zone->carriers()->select(['carriers.id', 'carriers.name', 'carriers.location_latitude', 'carriers.location_longitude', 'carriers.phone'])->get()
        );
        
        return [
            'id' => $zone->id,
            'name' => $zone->name,
            'description' => $zone->description,
            'carriers' => $carriers
        ];
    }

}

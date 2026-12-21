<?php

namespace App\Models;

use App\Models\Concerns\SerializesAppendedRelations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{

    use SoftDeletes, SerializesAppendedRelations;

    const UNPAID = "UNPAID";
    const PAID = "PAID";
    const REFUNDED = "REFUNDED";

    public $appends = ['payments'];

    public $table = 'invoices';

    // Le JSON des commandes envoyé aux apps ne change pas
    protected $hidden = ['rental_id', 'rental_period_id'];

    public $fillable = [
        'order_id',
        'rental_id',
        'rental_period_id',
        'customer_id',
        'order_source',
        'reference',
        'subtotal',
        'tax',
        'fees_delivery',
        'fees_manutention',
        'total',
        'status',
        'is_paid_by_customer',
        'currency_code',
        'driver_due',
        'service_due',
        'discount',
        'coupon'
    ];

    protected $casts = [
        'order_id' => 'integer',
        'rental_id' => 'integer',
        'rental_period_id' => 'integer',
        'customer_id' => 'integer',
        'order_source' => 'string',
        'reference' => 'string',
        'subtotal' => 'double',
        'tax' => 'double',
        'fees_delivery' => 'double',
        'fees_manutention', 'double',
        'total' => 'double',
        'status' => 'string',
        'is_paid_by_customer' => 'boolean',
        'currency_code' => 'string',
        'driver_due' => 'double',
        'service_due' => 'double',
        'discount' => 'double',
        'coupon' => 'string'
    ];

    public static array $rules = [

    ];

    protected static function booted(): void
    {
        // La rémunération du chauffeur est affichée dans ses invitations en attente
        static::updated(function (Invoice $invoice) {
            if ($invoice->order_id && $invoice->wasChanged('driver_due')) {
                OrderInvitation::notifyWaitingDriversOfUpdate($invoice->order_id);
            }
        });
    }


     /**
     * Generate ID
     * @return int|string
     */
    public static function generateID($service, $orderId, $customerId){
        //get last record
        $record = Invoice::count() + 1;

        return $service.'-'.$record.'-'.$orderId.'-'.$customerId.'-'.time();
    }

    public function serializedRelations(): array
    {
        return ['payments'];
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'invoice_id', 'id');
    }

    public function getPaymentsAttribute(){
        return $this->serializedRelation('payments');
    }

}

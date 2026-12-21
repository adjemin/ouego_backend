<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    public $table = 'transactions';

    const CREATED = "CREATED";
    const PENDING = "PENDING";
    const SUCCESSFUL = "SUCCESSFUL";
    const FAILED = "FAILED";

    const TYPE_DEPOSIT = "deposit";
    const TYPE_CHARGE = "charge";
    const TYPE_WITHDRAWAL = "withdrawal";
    const TYPE_CREDIT = "credit";
    const TYPE_DEBIT = "debit";

    public $appends = ['invoice'];

    
    public $fillable = [
        'user_id',
        'user_source',
        'type',
        'currency_code',
        'amount',
        'is_in',
        'order_id',
        'rental_id',
        'status'
    ];

    protected $casts = [
        'user_id' => 'integer',
        'user_source' => 'string',
        'type' => 'string',
        'currency_code' => 'string',
        'amount' => 'double',
        'is_in' => 'boolean',
        'order_id' => 'integer',
        'rental_id' => 'integer',
        'status' => 'string'
    ];

    public static array $rules = [

    ];


    public function getInvoiceAttribute(){
        return Invoice::where(['order_id'=> $this->id, "order_source"=> "transactions"])->first();
    }

}

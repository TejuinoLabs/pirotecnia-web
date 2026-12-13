<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TechnicianPayment extends Model
{
    protected $guarded = ['id'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function allocations()
    {
        return $this->hasMany(TechnicianPaymentAllocation::class, 'payment_id');
    }

    public function reversal()
    {
        return $this->hasOne(TechnicianPaymentReversal::class, 'payment_id');
    }
}

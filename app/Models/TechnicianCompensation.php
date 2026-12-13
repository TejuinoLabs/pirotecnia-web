<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TechnicianCompensation extends Model
{
    protected $guarded = ['id'];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function allocations()
    {
        return $this->hasMany(TechnicianPaymentAllocation::class, 'compensation_id');
    }
}

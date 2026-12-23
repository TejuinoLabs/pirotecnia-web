<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Employee extends Model
{
    use HasFactory;

    protected $attributes = ['status' => 'active'];

    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($employee) {
            abort_if(\Illuminate\Support\Facades\DB::table('technician_compensations')->where('employee_id', $employee->id)->exists() || \Illuminate\Support\Facades\DB::table('technician_reconciliations')->where('employee_id', $employee->id)->exists() || \Illuminate\Support\Facades\DB::table('technician_default_rates')->where('employee_id', $employee->id)->exists(), 422, 'Este registro tiene acuerdos financieros. Conserva su historial y utiliza la cancelación o desactivación.');
            $employee->events()->detach();
        });
    }

    public function events(): BelongsToMany
    {
        return $this->belongsToMany(Event::class)->withPivot('salary', 'allowance_cents')->withTimestamps();
    }

    public function experienceLevel(): BelongsTo
    {
        return $this->belongsTo(ExperienceLevel::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

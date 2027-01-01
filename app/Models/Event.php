<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

class Event extends Model
{
    use HasFactory;

    protected $attributes = ['status' => 'pending'];

    protected $fillable = [
        'event_type_id',
        'package_id',
        'date',
        'phone',
        'client_name',
        'client_address',
        'event_address',
        'event_date',
        'discount',
        'advance',
        'travel_expenses',
        'notes',
        'contract_description',
        'reminder_send_date',
        'reminder_sent',
        'price',
    ];

    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($event) {
            abort_if(\Illuminate\Support\Facades\DB::table('technician_compensations')->where('event_id', $event->id)->exists() || \Illuminate\Support\Facades\DB::table('technician_reconciliations')->where('event_id', $event->id)->exists(), 422, 'Este registro tiene acuerdos financieros. Conserva su historial y utiliza la cancelación o desactivación.');
            $event->products()->detach();
            $event->employees()->detach();
            $event->packages()->detach();
        });
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function packages(): BelongsToMany
    {
        $relation = $this->belongsToMany(Package::class, 'event_package')->using(EventPackage::class)->withPivot('quantity', 'price')->withTimestamps();
        if (app(\App\Services\Packages\PackageEditions::class)->available()) {
            $relation->withPivot('package_version_id', 'contract_snapshot', 'selected_options');
        }

        return $relation;
    }

    public function equipments(): BelongsToMany
    {
        return $this->belongsToMany(Equipment::class)->withPivot('quantity', 'check_employee', 'check_almacen')->withTimestamps();
    }

    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class)->withPivot('salary', 'allowance_cents')->withTimestamps();
    }

    public function products(): MorphToMany
    {
        return $this->morphToMany(Product::class, 'productable')->withPivot('quantity', 'price', 'check_employee', 'check_almacen')->withTimestamps();
    }

    public function typeEvent(): BelongsTo
    {
        return $this->belongsTo(EventType::class, 'event_type_id', 'id');
    }
}

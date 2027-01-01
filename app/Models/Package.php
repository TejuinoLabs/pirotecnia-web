<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

class Package extends Model
{
    use HasFactory;

    public function currentVersion()
    {
        return $this->belongsTo(PackageVersion::class, 'current_version_id');
    }

    public function commercialProfile()
    {
        return $this->hasOne(WebsiteCommercialProfile::class, 'package_id');
    }

    protected $fillable = [
        'event_type_id',
        'name',
        'description',
        'price',
        'duration',
        'video_url',
        'experience_level_id',
        'status',
        'valid_from',
        'valid_until',
    ];

    protected $casts = [
        'valid_from' => 'date',
        'valid_until' => 'date',
    ];

    public function getVideoUrlAttribute(?string $value): ?string
    {
        return app(\App\Services\Admin\AdminMediaService::class)->present($value);
    }

    protected static function boot()
    {
        parent::boot();

        static::updating(function (self $package) {
            if ($package->getOriginal('current_version_id') && ! $package->isDirty('current_version_id')) {
                abort_if($package->isDirty(['name', 'description', 'price', 'duration']), 409, 'Los datos publicados se modifican mediante una nueva versión del paquete.');
            }
        });
        static::deleting(function ($package) {
            if (app(\App\Services\Packages\PackageEditions::class)->available()) {
                abort_if(PackageVersion::where('package_id', $package->id)->exists(), 409, 'El paquete tiene historial versionado. Archívalo para conservarlo.');
            }
            $package->products()->detach();
            $package->materials()->detach();
            $package->equipments()->detach();
        });
    }

    private function contracted(string $field, mixed $current): mixed
    {
        $snapshot = $this->relations['pivot']->contract_snapshot ?? null;

        return is_array($snapshot) ? ($snapshot['commercial'][$field] ?? $current) : $current;
    }

    public function getNameAttribute($value)
    {
        return $this->contracted('name', $value);
    }

    public function getDescriptionAttribute($value)
    {
        return $this->contracted('description', $value);
    }

    public function getDurationAttribute($value)
    {
        return $this->contracted('duration', $value);
    }

    public function getPriceAttribute($value)
    {
        $snapshot = $this->relations['pivot']->contract_snapshot ?? null;

        $amount = $snapshot['agreed_unit_price_cents'] ?? $snapshot['commercial']['price_cents'] ?? null;

        return $amount !== null ? \App\Services\Commercial\Fixed::money($amount) : $value;
    }

    public function materials(): MorphToMany
    {
        return $this->morphToMany(Product::class, 'productable')
            ->withPivot(['quantity', 'price'])
            ->withTimestamps()
            ->where(function ($query) {
                $query->where('product_role_id', 1)
                    ->orWhere('product_role_id', 2);
            });
    }

    public function requirements(): HasMany
    {
        $q = $this->hasMany(PackageRequirement::class)->where('active', true);
        if (app(\App\Services\Packages\PackageEditions::class)->available()) {
            if ($this->relationLoaded('pivot')) {
                $q->where('package_version_id', $this->getRelation('pivot')->package_version_id);
            } else {
                // Eager loads/counts build this relation on an empty parent model.
                // Resolve the current version for each actual package in SQL.
                $q->whereExists(function ($current) {
                    $current->selectRaw('1')->from('packages as configured_package')->whereColumn('configured_package.id', 'package_requirements.package_id')
                        ->where(fn ($version) => $version->whereColumn('configured_package.current_version_id', 'package_requirements.package_version_id')
                            ->orWhere(fn ($legacy) => $legacy->whereNull('configured_package.current_version_id')->whereNull('package_requirements.package_version_id')));
                });
            }
        }

        return $q;
    }

    public function products(): MorphToMany
    {
        return $this->morphToMany(Product::class, 'productable')
            ->withPivot(['quantity', 'price'])
            ->withTimestamps()
            ->where('product_role_id', 1);
    }

    public function equipments(): BelongsToMany
    {
        return $this->belongsToMany(Equipment::class)
            ->withPivot(['quantity', 'required'])
            ->withTimestamps();
    }

    public function events(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_package')->withPivot('quantity', 'price')->withTimestamps();
    }

    public function experienceLevel(): BelongsTo
    {
        return $this->belongsTo(ExperienceLevel::class, 'experience_level_id');
    }

    public function eventType(): BelongsTo
    {
        return $this->belongsTo(EventType::class, 'event_type_id');
    }
}

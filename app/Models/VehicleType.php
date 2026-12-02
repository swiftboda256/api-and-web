<?php

namespace App\Models;

use Database\Factories\VehicleTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class VehicleType extends BaseModel
{
    /** @use HasFactory<VehicleTypeFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'code',
        'capacity',
        'free_distance_km',
        'max_cargo_weight_kg',
        'icon_url',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'free_distance_km' => 'decimal:2',
            'max_cargo_weight_kg' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Vehicle, $this>
     */
    public function vehicles(): HasMany
    {
        return $this->hasMany(Vehicle::class);
    }

    /**
     * @return HasMany<VehicleModel, $this>
     */
    public function vehicleModels(): HasMany
    {
        return $this->hasMany(VehicleModel::class);
    }

    /**
     * @return HasMany<PricingRule, $this>
     */
    public function pricingRules(): HasMany
    {
        return $this->hasMany(PricingRule::class);
    }

    /**
     * @return HasMany<SurgePricingSchedule, $this>
     */
    public function surgePricingSchedules(): HasMany
    {
        return $this->hasMany(SurgePricingSchedule::class);
    }

    /**
     * Other vehicle types whose requests this type's riders also receive (e.g. Car XL → Car).
     *
     * @return BelongsToMany<VehicleType, $this>
     */
    public function servedVehicleTypes(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'vehicle_type_serves', 'vehicle_type_id', 'served_vehicle_type_id')->withTimestamps();
    }

    /**
     * Vehicle type ids whose riders can take a request for $vehicleTypeId: the type itself
     * plus every type set to also serve it.
     *
     * @return list<int>
     */
    public static function idsThatCanServe(int $vehicleTypeId): array
    {
        $others = DB::table('vehicle_type_serves')
            ->where('served_vehicle_type_id', $vehicleTypeId)
            ->pluck('vehicle_type_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_unique([$vehicleTypeId, ...$others]));
    }

    /**
     * Vehicle type ids whose requests a rider with a $vehicleTypeId vehicle can take: their
     * own type plus every type it is set to also serve.
     *
     * @return list<int>
     */
    public static function idsServedBy(int $vehicleTypeId): array
    {
        $others = DB::table('vehicle_type_serves')
            ->where('vehicle_type_id', $vehicleTypeId)
            ->pluck('served_vehicle_type_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_unique([$vehicleTypeId, ...$others]));
    }

    /**
     * @return BelongsToMany<ServiceCatalog, $this>
     */
    public function serviceCatalogs(): BelongsToMany
    {
        return $this->belongsToMany(ServiceCatalog::class, 'service_catalog_vehicle_types')->withTimestamps();
    }
}

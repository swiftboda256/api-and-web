<?php

use App\Models\RiderProfile;
use App\Models\Trip;
use App\Models\TripOffer;
use App\Models\TripPassenger;
use App\Models\TripStop;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use App\Services\Push\FcmGateway;
use App\Services\Trip\TripDispatchService;
use Clickbar\Magellan\Data\Geometries\Point;
use Laravel\Sanctum\Sanctum;

/**
 * A vehicle type can be set to also receive another type's requests (Car XL riders get
 * Car requests). One-way, and nothing is shared unless it is set.
 */
beforeEach(function () {
    $this->app->instance(FcmGateway::class, Mockery::spy(FcmGateway::class));
    $this->car = VehicleType::factory()->create(['name' => 'Car']);
    $this->carXl = VehicleType::factory()->create(['name' => 'Car XL']);
});

function servesTrip(VehicleType $type): Trip
{
    $trip = Trip::factory()->create([
        'type' => 'ride', 'status' => 'searching', 'rider_id' => null,
        'vehicle_type_id' => $type->id, 'requested_at' => now(),
    ]);
    $passenger = TripPassenger::query()->create([
        'trip_id' => $trip->id, 'customer_id' => User::factory()->create()->id,
        'seats_requested' => 1, 'status' => 'requested', 'requested_at' => now(),
    ]);
    TripStop::query()->create([
        'trip_id' => $trip->id, 'trip_passenger_id' => $passenger->id, 'stop_type' => 'pickup',
        'seats_delta' => 1, 'sequence' => 1, 'location' => Point::makeGeodetic(0.34, 32.5825),
    ]);

    return $trip;
}

function servesRider(VehicleType $type): User
{
    $rider = User::factory()->rider()->create();
    $profile = RiderProfile::factory()->create([
        'user_id' => $rider->id, 'availability_status' => 'online',
        'current_location' => Point::makeGeodetic(0.341, 32.5825),
    ]);
    Vehicle::factory()->create(['rider_profile_id' => $profile->id, 'vehicle_type_id' => $type->id]);

    return $rider;
}

test('a car request is offered to car xl riders only once car xl is set to serve car', function () {
    $carRider = servesRider($this->car);
    $xlRider = servesRider($this->carXl);

    $trip = servesTrip($this->car);
    app(TripDispatchService::class)->startSearch($trip);
    expect(TripOffer::query()->where('trip_id', $trip->id)->pluck('rider_id')->all())->toBe([$carRider->id]);

    $this->carXl->servedVehicleTypes()->attach($this->car);

    $trip = servesTrip($this->car);
    app(TripDispatchService::class)->startSearch($trip);
    expect(TripOffer::query()->where('trip_id', $trip->id)->pluck('rider_id')->sort()->values()->all())
        ->toBe(collect([$carRider->id, $xlRider->id])->sort()->values()->all());
});

test('serving is one-way: car riders do not get car xl requests', function () {
    $this->carXl->servedVehicleTypes()->attach($this->car);
    servesRider($this->car);
    $xlRider = servesRider($this->carXl);

    $trip = servesTrip($this->carXl);
    app(TripDispatchService::class)->startSearch($trip);

    expect(TripOffer::query()->where('trip_id', $trip->id)->pluck('rider_id')->all())->toBe([$xlRider->id]);
});

test('the new trips list and accept follow the setting', function () {
    $xlRider = servesRider($this->carXl);
    $carTrip = servesTrip($this->car);
    Sanctum::actingAs($xlRider);

    $this->getJson('/api/v1/rider-app/rides/new')->assertOk()->assertJsonMissing(['id' => $carTrip->id]);
    $this->patchJson("/api/v1/rider-app/rides/{$carTrip->id}/accept")->assertUnprocessable();

    $this->carXl->servedVehicleTypes()->attach($this->car);

    $this->getJson('/api/v1/rider-app/rides/new')->assertOk()->assertJsonFragment(['id' => $carTrip->id]);
    $this->patchJson("/api/v1/rider-app/rides/{$carTrip->id}/accept")->assertOk();
    expect($carTrip->fresh())->rider_id->toBe($xlRider->id)->vehicle_type_id->toBe($this->car->id);
});

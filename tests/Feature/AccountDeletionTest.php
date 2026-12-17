<?php

use App\Models\RiderProfile;
use App\Models\Trip;
use App\Models\User;
use App\Models\UserDeleteRequest;
use App\Models\Vehicle;
use App\Notifications\AccountDeletionRequestedNotification;
use App\Services\Auth\UserAccountService;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

/**
 * Admin delete goes through the same flow as "delete account" in the apps, and a deleted
 * account frees its phone, email and plate number (unique) for a new account.
 */
beforeEach(function () {
    Notification::fake();
});

function riderWithVehicle(): array
{
    $rider = User::factory()->rider()->create(['email' => 'rider@example.com']);
    $profile = RiderProfile::factory()->create(['user_id' => $rider->id]);
    $vehicle = Vehicle::factory()->create(['rider_profile_id' => $profile->id, 'plate_number' => 'UBA 123X']);

    return [$rider, $vehicle];
}

it('deletes an account from the admin exactly like the app does', function () {
    $admin = User::factory()->create();
    $this->actingAs($admin);
    [$rider, $vehicle] = riderWithVehicle();

    $requests = app(UserAccountService::class)->bulkDelete([$rider->id], 'Asked by phone');

    expect($requests)->toHaveCount(1);

    $request = UserDeleteRequest::query()->sole();
    expect($request->status)->toBe('completed')
        ->and($request->reason)->toBe('Asked by phone')
        ->and($request->created_by)->toBe($admin->id);

    $rider = User::withTrashed()->find($rider->id);
    expect($rider->trashed())->toBeTrue()
        ->and($rider->phone)->toBe('deleted-user-'.$rider->id)
        ->and($rider->email)->toBeNull();

    $vehicle = Vehicle::withTrashed()->find($vehicle->id);
    expect($vehicle->trashed())->toBeTrue()
        ->and($vehicle->plate_number)->toBe('deleted-vehicle-'.$vehicle->id);

    Notification::assertSentTo($rider, AccountDeletionRequestedNotification::class);
});

it('scrubs the plate when a rider deletes their account from the app', function () {
    [$rider, $vehicle] = riderWithVehicle();
    $phone = $rider->phone;
    Sanctum::actingAs($rider);

    $this->deleteJson('/api/v1/rider-app/profile')->assertOk();

    expect(Vehicle::withTrashed()->find($vehicle->id)->plate_number)->toBe('deleted-vehicle-'.$vehicle->id);

    $newRider = User::factory()->rider()->create(['phone' => $phone, 'email' => 'rider@example.com']);
    $newProfile = RiderProfile::factory()->create(['user_id' => $newRider->id]);

    expect(Vehicle::factory()->create(['rider_profile_id' => $newProfile->id, 'plate_number' => 'UBA 123X'])->exists)->toBeTrue();
});

it('skips users with an active trip', function () {
    $this->actingAs(User::factory()->create());
    [$rider] = riderWithVehicle();
    Trip::factory()->create(['rider_id' => $rider->id, 'status' => 'in_progress']);
    $customer = User::factory()->customer()->create();

    $requests = app(UserAccountService::class)->bulkDelete([$rider->id, $customer->id]);

    expect($requests->pluck('user_id')->all())->toBe([$customer->id])
        ->and($rider->fresh()->trashed())->toBeFalse()
        ->and(User::withTrashed()->find($customer->id)->trashed())->toBeTrue();
});

it('keeps keyed hashes of the deleted phone and email, never the values themselves', function () {
    $customer = User::factory()->customer()->create(['phone' => '+256700000001', 'email' => 'Jane@Example.com']);
    Sanctum::actingAs($customer);

    $this->deleteJson('/api/v1/user-app/profile')->assertOk();

    $request = UserDeleteRequest::query()->sole();
    expect($request->phone_hash)->toBe(UserDeleteRequest::hashPhone('+256700000001'))
        ->and($request->phone_hash)->not->toBe(hash('sha256', '256700000001'))
        ->and(UserDeleteRequest::phoneWasDeleted('256700000001'))->toBeTrue()
        ->and(UserDeleteRequest::phoneWasDeleted('+256700000002'))->toBeFalse()
        ->and($request->email_hash)->toBe(UserDeleteRequest::hashEmail('jane@example.com'))
        ->and(UserDeleteRequest::emailWasDeleted(' JANE@example.com '))->toBeTrue()
        ->and(UserDeleteRequest::emailWasDeleted('other@example.com'))->toBeFalse();
});

it('hashes and scrubs accounts that were deleted without the deletion flow', function () {
    $user = User::factory()->customer()->create(['phone' => '+256700000003', 'email' => 'old@example.com']);
    $user->delete();

    (require database_path('migrations/2026_12_17_000200_scrub_unique_values_of_deleted_accounts.php'))->up();

    $user = User::withTrashed()->find($user->id);
    expect($user->phone)->toBe('deleted-user-'.$user->id)
        ->and($user->email)->toBeNull()
        ->and(UserDeleteRequest::query()->where('user_id', $user->id)->sole()->status)->toBe('completed')
        ->and(UserDeleteRequest::phoneWasDeleted('+256700000003'))->toBeTrue()
        ->and(UserDeleteRequest::emailWasDeleted('old@example.com'))->toBeTrue();
});

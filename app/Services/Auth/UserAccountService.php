<?php

namespace App\Services\Auth;

use App\Jobs\ProcessAccountDeletionJob;
use App\Models\DeliveryDetails;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\User;
use App\Models\UserDeleteRequest;
use App\Notifications\AccountDeletionRequestedNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UserAccountService
{
    public function delete(User $user, ?string $reason = null): UserDeleteRequest
    {
        $existing = $user->deleteRequests()->where('status', 'pending')->first();

        if ($existing !== null) {
            return $existing;
        }

        $this->ensureNoActiveTrip($user);

        $deleteRequest = DB::transaction(function () use ($user, $reason): UserDeleteRequest {
            $deleteRequest = UserDeleteRequest::query()->create([
                'user_id' => $user->id,
                'phone_hash' => UserDeleteRequest::hashPhone($user->phone),
                'email_hash' => filled($user->email) ? UserDeleteRequest::hashEmail($user->email) : null,
                'status' => 'pending',
                'reason' => $reason,
                'requested_at' => now(),
                'scheduled_for' => now(),
            ]);

            $user->status = 'requested_delete';
            $user->allow_login = false;
            $user->save();

            return $deleteRequest;
        });

        if (filled($user->email)) {
            $user->notify(new AccountDeletionRequestedNotification);
        }

        ProcessAccountDeletionJob::dispatch($deleteRequest->id);

        return $deleteRequest;
    }

    /**
     * The admin panel's delete: the same flow as "delete account" in the apps (delete()) for
     * each user, so the request, status, email and processing job are identical. Users with an
     * active trip are skipped; a user with a pending request returns that request.
     *
     * @param  array<int, int>  $userIds
     * @return Collection<int, UserDeleteRequest>
     */
    public function bulkDelete(array $userIds, ?string $reason = null): Collection
    {
        $deleteRequests = new Collection;

        User::query()
            ->whereIn('id', array_values(array_unique($userIds)))
            ->get()
            ->each(function (User $user) use ($reason, $deleteRequests): void {
                try {
                    $deleteRequests->push($this->delete($user, $reason));
                } catch (ValidationException) {
                    // Active trip: skipped, the caller reports the difference.
                }
            });

        return $deleteRequests;
    }

    /**
     * Suspends the user and revokes every API token and web session so they are
     * signed out immediately.
     */
    public function suspend(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $user->update(['status' => 'suspended']);

            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
        });
    }

    public function unsuspend(User $user): void
    {
        $user->update(['status' => 'active']);
    }

    public function ensureNotSuspended(string $phone): void
    {
        $isSuspended = User::query()
            ->where('phone', $phone)
            ->where('status', 'suspended')
            ->exists();

        if ($isSuspended) {
            throw ValidationException::withMessages([
                'phone' => 'Your account has been suspended. Please contact support.',
            ]);
        }
    }

    /**
     * Blocks an existing rider from registering/logging in as a passenger on the customer app.
     */
    public function ensureNotRegisteredAsRider(string $phone): void
    {
        $isRider = User::query()
            ->where('phone', $phone)
            ->role('rider')
            ->exists();

        if ($isRider) {
            throw ValidationException::withMessages([
                'phone' => 'This phone number is already registered as a rider. Please use the rider app to log in.',
            ]);
        }
    }

    /**
     * Blocks an existing passenger from registering/logging in as a rider on the rider app.
     */
    public function ensureNotRegisteredAsCustomer(string $phone): void
    {
        $isCustomer = User::query()
            ->where('phone', $phone)
            ->role('customer')
            ->exists();

        if ($isCustomer) {
            throw ValidationException::withMessages([
                'phone' => 'This phone number is already registered as a passenger. Please use the passenger app to log in.',
            ]);
        }
    }

    public function ensureNoActiveTrip(User $user): void
    {
        if ($this->hasActiveTripAsCustomer($user->id) || $this->hasActiveTripAsRider($user->id)) {
            throw ValidationException::withMessages([
                'account' => 'You have an active trip. Please complete or cancel it before deleting your account.',
            ]);
        }
    }

    /**
     * A customer's own active segment -- trips carry no customer_id of their own since the
     * trip_passengers/delivery_details unification, so this checks their individual
     * passenger/delivery rows instead of the vehicle trip as a whole.
     */
    private function hasActiveTripAsCustomer(int $userId): bool
    {
        $activePassengerStatuses = ['requested', 'pending_approval', 'matched', 'arrived_pickup', 'picked_up', 'arrived_dropoff'];

        return TripPassenger::query()->whereHas('trip')->where('customer_id', $userId)->whereIn('status', $activePassengerStatuses)->exists()
            || DeliveryDetails::query()->whereHas('trip')->where('sender_id', $userId)->whereIn('status', $activePassengerStatuses)->exists();
    }

    private function hasActiveTripAsRider(int $userId): bool
    {
        $activeStatuses = ['requested', 'searching', 'accepted', 'arrived', 'in_progress'];

        return Trip::query()->where('rider_id', $userId)->whereIn('status', $activeStatuses)->exists();
    }
}

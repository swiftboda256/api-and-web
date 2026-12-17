<?php

use App\Models\UserDeleteRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Accounts deleted before the deletion job scrubbed everything (e.g. Filament's plain delete on
 * the user edit page) kept their phone, email and vehicle plate, which are unique, so nobody
 * could register with them again. Scrubs them the same way ProcessAccountDeletionJob now does.
 * Before a phone or email is scrubbed its hash is stored on the user's deletion request; users deleted
 * without one (the old plain delete) get a completed request so the deletion is on record.
 * Irreversible: the original values are not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->whereNotNull('deleted_at')
            ->where(fn ($query) => $query->where('phone', 'not like', 'deleted-user-%')->orWhereNotNull('email'))
            ->select(['id', 'phone', 'email', 'deleted_at', 'deleted_by'])
            ->chunkById(200, function ($users): void {
                foreach ($users as $user) {
                    $this->recordHashes($user);

                    DB::table('users')->where('id', $user->id)->update([
                        'phone' => 'deleted-user-'.$user->id,
                        'email' => null,
                    ]);
                }
            });

        DB::table('vehicles')
            ->where('plate_number', 'not like', 'deleted-vehicle-%')
            ->where(fn ($query) => $query
                ->whereNotNull('vehicles.deleted_at')
                ->orWhereIn('rider_profile_id', DB::table('rider_profiles')
                    ->join('users', 'users.id', '=', 'rider_profiles.user_id')
                    ->where(fn ($inner) => $inner->whereNotNull('rider_profiles.deleted_at')->orWhereNotNull('users.deleted_at'))
                    ->select('rider_profiles.id')))
            ->update(['plate_number' => DB::raw("'deleted-vehicle-' || id")]);
    }

    private function recordHashes(object $user): void
    {
        $hashes = array_filter([
            'phone_hash' => str_starts_with($user->phone, 'deleted-user-') ? null : UserDeleteRequest::hashPhone($user->phone),
            'email_hash' => filled($user->email) ? UserDeleteRequest::hashEmail($user->email) : null,
        ]);

        if ($hashes === []) {
            return;
        }

        $request = DB::table('user_delete_requests')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->first(['id', 'phone_hash', 'email_hash']);

        if ($request !== null) {
            $missing = array_filter($hashes, fn (string $hash, string $column): bool => $request->{$column} === null, ARRAY_FILTER_USE_BOTH);

            if ($missing !== []) {
                DB::table('user_delete_requests')->where('id', $request->id)->update($missing);
            }

            return;
        }

        DB::table('user_delete_requests')->insert([
            'user_id' => $user->id,
            ...$hashes,
            'status' => 'completed',
            'reason' => 'Deleted before deletion requests were recorded.',
            'requested_at' => $user->deleted_at,
            'scheduled_for' => $user->deleted_at,
            'completed_at' => $user->deleted_at,
            'created_by' => $user->deleted_by,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        //
    }
};

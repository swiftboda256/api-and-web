<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $phone_hash
 * @property string|null $email_hash
 * @property string $status
 * @property string|null $reason
 * @property CarbonImmutable $requested_at
 * @property CarbonImmutable $scheduled_for
 * @property CarbonImmutable|null $processing_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $failure_reason
 */
class UserDeleteRequest extends BaseModel
{
    protected $fillable = [
        'user_id',
        'phone_hash',
        'email_hash',
        'status',
        'reason',
        'requested_at',
        'scheduled_for',
        'processing_at',
        'completed_at',
        'cancelled_at',
        'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'scheduled_for' => 'datetime',
            'processing_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Leading "+" is ignored so "+2567..." and "2567..." match.
     */
    public static function hashPhone(string $phone): string
    {
        return self::hmac(ltrim(trim($phone), '+'));
    }

    /**
     * Case-insensitive, so "Jane@Example.com" and "jane@example.com" match.
     */
    public static function hashEmail(string $email): string
    {
        return self::hmac(mb_strtolower(trim($email)));
    }

    /**
     * Whether an account with this phone was deleted before.
     */
    public static function phoneWasDeleted(string $phone): bool
    {
        return self::query()->where('phone_hash', self::hashPhone($phone))->exists();
    }

    /**
     * Whether an account with this email was deleted before.
     */
    public static function emailWasDeleted(string $email): bool
    {
        return self::query()->where('email_hash', self::hashEmail($email))->exists();
    }

    /**
     * HMAC keyed with the app key: a plain hash of a phone number or email is easy to brute
     * force. Changing APP_KEY makes older hashes unmatchable.
     */
    private static function hmac(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

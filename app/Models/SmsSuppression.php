<?php

namespace App\Models;

use App\Models\Concerns\SetsCreatedAt;
use Illuminate\Database\Eloquent\Model;

/**
 * "Never text this number": the one fact kept after a visitor replies DELETE and
 * their details are erased. Only a keyed hash is stored, so the table cannot be read
 * back into phone numbers. The key is APP_KEY: rotating it makes the old entries stop
 * matching, so rotating needs a re-hash first.
 */
class SmsSuppression extends Model
{
    use SetsCreatedAt;

    public $timestamps = false;

    protected $fillable = ['phone_hash', 'reason'];

    public static function hashFor(string $e164): string
    {
        return hash_hmac('sha256', $e164, (string) config('app.key'));
    }

    public static function add(string $e164, string $reason = 'delete'): void
    {
        static::query()->insertOrIgnore([
            'phone_hash' => self::hashFor($e164),
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    /** Opted out through a STOP reply on a visitor row, or erased through DELETE. */
    public static function blocks(string $e164): bool
    {
        return static::query()->where('phone_hash', self::hashFor($e164))->exists()
            || Visitor::query()->where('phone_e164', $e164)->where('sms_opt_out', true)->exists();
    }
}

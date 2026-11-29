<?php

namespace App\Services;

use App\Models\Message;

/**
 * The per-number daily ceiling on check-in texts, shared by the public check-in and the
 * agent's manual (paper) entry so neither can be used to pile texts onto one number.
 */
final class TextLimits
{
    /** Check-in texts one phone number may receive across all events in 24 hours. */
    public const PHONE_SMS_LIMIT_PER_DAY = 3;

    /** Prefix of Message.error for a text skipped by the per-phone limit. */
    public const RATE_LIMITED = 'rate_limited';

    public static function overDailyLimit(string $phone): bool
    {
        return Message::query()
            ->where('direction', 'out')
            ->where('kind', 'checkin')
            ->where('to_addr', $phone)
            ->where('created_at', '>=', now()->subDay())
            ->where(fn ($q) => $q->whereNull('error')->orWhere('error', 'not like', self::RATE_LIMITED.'%'))
            ->count() >= self::PHONE_SMS_LIMIT_PER_DAY;
    }

    public static function limitedError(): string
    {
        return self::RATE_LIMITED.': more than '.self::PHONE_SMS_LIMIT_PER_DAY.' check-in texts to this number in 24 hours.';
    }
}

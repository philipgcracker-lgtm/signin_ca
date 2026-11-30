<?php

namespace App\Services;

/**
 * Minimal North American (+1) phone normalizer. v1 serves Ontario listing
 * agents, so non-NANP numbers are rejected instead of guessed at.
 */
final class PhoneNumber
{
    /**
     * Canadian geographic area codes (CNA / NANPA lists, checked 2026-11-29), including
     * the overlays already approved for later in-service dates (273, 568, 851). Update
     * when the CNA announces a new code, or real guests with that code are turned away.
     */
    private const CANADIAN_AREA_CODES = [
        '204', '226', '236', '249', '250', '257', '263', '273', '289', '306', '343', '354', '365', '367', '368',
        '382', '403', '416', '418', '428', '431', '437', '438', '450', '468', '474', '506', '514', '519', '548',
        '568', '579', '581', '584', '587', '604', '613', '639', '647', '672', '683', '705', '709', '742', '753',
        '778', '780', '782', '807', '819', '825', '851', '867', '873', '879', '902', '905', '942',
    ];

    /**
     * @return string|null E.164 like +16135550123, or null if it is not a valid NANP number
     */
    public static function toE164(string $raw): ?string
    {
        $raw = trim($raw);

        if (str_starts_with($raw, '+') && ! str_starts_with($raw, '+1')) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) !== 10) {
            return null;
        }

        // NANP: area code and exchange cannot start with 0 or 1.
        if ($digits[0] < '2' || $digits[3] < '2') {
            return null;
        }

        return '+1'.$digits;
    }

    /**
     * A number the public check-in may text: a real Canadian area code, and not a
     * service number (x11 exchange). Everything else (Caribbean, US, premium 900/976)
     * is refused so the form cannot be used to run up text charges on far-away numbers.
     * 555-01xx numbers pass on purpose: they are unroutable, and tests and the form
     * placeholder use them.
     */
    public static function isCanadianMobileCandidate(string $e164): bool
    {
        if (! preg_match('/^\+1([2-9]\d{2})([2-9]\d{2})(\d{4})$/', $e164, $m)) {
            return false;
        }

        if (! in_array($m[1], self::CANADIAN_AREA_CODES, true)) {
            return false;
        }

        // N11 service codes (411, 911...).
        return ! ($m[2][1] === '1' && $m[2][2] === '1');
    }
}

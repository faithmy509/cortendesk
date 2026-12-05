<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;

/**
 * Service-window values are entered in Beijing time but stored in UTC.
 *
 * The console uses <input type="datetime-local">, which carries no timezone.
 * Laravel's application timezone is UTC, so a raw "21:13" would otherwise be
 * stored as 21:13 UTC (05:13 the next day in Beijing). This helper keeps the
 * UI and the Admin API consistent: naive values mean Asia/Shanghai, explicit
 * offsets are honoured, and everything is persisted as UTC.
 */
class ValidityWindow
{
    public const DISPLAY_TIMEZONE = 'Asia/Shanghai';

    /** Naive datetime-local input (or API value) => UTC Carbon. */
    public static function toUtc(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->copy()->utc();
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        // Z or ±HH:MM is unambiguous; convert it instead of assuming Beijing.
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $text)) {
            return Carbon::parse($text)->utc();
        }

        try {
            return Carbon::createFromFormat('!Y-m-d\TH:i', $text, self::DISPLAY_TIMEZONE)->utc();
        } catch (InvalidFormatException) {
            return Carbon::parse($text, self::DISPLAY_TIMEZONE)->utc();
        }
    }

    /** UTC Carbon => value for <input type="datetime-local"> in Beijing time. */
    public static function forInput(mixed $value): ?string
    {
        return self::toUtc($value)?->timezone(self::DISPLAY_TIMEZONE)->format('Y-m-d\TH:i');
    }

    /** UTC Carbon => human-readable Beijing time for detail pages. */
    public static function display(mixed $value): ?string
    {
        return self::toUtc($value)?->timezone(self::DISPLAY_TIMEZONE)->format('Y-m-d H:i');
    }
}

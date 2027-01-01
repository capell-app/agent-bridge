<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Support;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DateMalformedStringException;

/** Reads a day and a time as people type them, such as "09:00 tomorrow" or "midnight on 1 September 2027". */
final class AgentBridgeTypedMoment
{
    private const string CLOCK = '(?<clock>\d{1,2}:\d{2}(?::\d{2})?(?:\s*[ap]m)?|\d{1,2}\s*[ap]m|noon|midnight)';

    /**
     * A time that names no zone is meant in the given one. Null when the words are no day and time.
     *
     * PHP reads "09:00 tomorrow" as midnight and refuses "1 September 2027 at 09:00", so the clock is read apart from the day.
     */
    public static function read(string $typed, string $zone): ?CarbonImmutable
    {
        $typed = trim($typed);

        try {
            if (preg_match('/^' . self::CLOCK . '\s+(?:on\s+)?(?<day>\S.*)$/i', $typed, $words) === 1
                || preg_match('/^(?<day>.*?\S)\s+(?:at\s+)?' . self::CLOCK . '$/i', $typed, $words) === 1) {
                return CarbonImmutable::parse($words['day'], $zone)->modify($words['clock']);
            }

            return CarbonImmutable::parse($typed, $zone);
        } catch (InvalidFormatException|DateMalformedStringException) {
            return null;
        }
    }
}

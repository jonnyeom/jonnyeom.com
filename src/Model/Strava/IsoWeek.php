<?php

declare(strict_types=1);

namespace App\Model\Strava;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

use function array_search;
use function implode;
use function sprintf;

/**
 * The address of a plan or a stat: ISO year, ISO week number and day code (Mon..Sun), and the
 * date they stand for. The ISO year is that of the week's Thursday: 2026-12-28 is in 2026 W53,
 * 2025-12-29 in 2026 W1.
 */
final class IsoWeek
{
    public const array DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    /**
     * The date of a day of an ISO week.
     *
     * @throws InvalidArgumentException for an unknown day, or a week the year doesn't have.
     */
    public static function date(int $year, int $weekNumber, string $day): DateTimeImmutable
    {
        $index = array_search($day, self::DAYS, true);
        if ($index === false) {
            throw new InvalidArgumentException(sprintf('Unknown day "%s", expected one of %s.', $day, implode(', ', self::DAYS)));
        }

        $date = (new DateTimeImmutable())->setISODate($year, $weekNumber, $index + 1)->setTime(0, 0);
        if (self::year($date) !== $year || self::weekNumber($date) !== $weekNumber) {
            throw new InvalidArgumentException(sprintf('%d has no ISO week %d.', $year, $weekNumber));
        }

        return $date;
    }

    public static function year(DateTimeInterface $date): int
    {
        return (int) $date->format('o');
    }

    public static function weekNumber(DateTimeInterface $date): int
    {
        return (int) $date->format('W');
    }

    /** Mon..Sun */
    public static function day(DateTimeInterface $date): string
    {
        return $date->format('D');
    }
}

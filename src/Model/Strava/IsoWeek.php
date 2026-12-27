<?php

declare(strict_types=1);

namespace App\Model\Strava;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

use function array_search;
use function implode;
use function preg_match;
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

    /** The Monday (00:00) of the week $date is in. */
    public static function weekStartOf(DateTimeInterface $date = new DateTimeImmutable()): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($date)->modify('monday this week')->setTime(0, 0);
    }

    /**
     * Parses a week start (Y-m-d), which must be a Monday.
     *
     * @throws InvalidArgumentException
     */
    public static function parseWeekStart(string $weekStart): DateTimeImmutable
    {
        // Checked first: createFromFormat() throws a ValueError on NUL bytes.
        $valid = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $weekStart) === 1;
        $date  = $valid ? DateTimeImmutable::createFromFormat('!Y-m-d', $weekStart) : false;
        if ($date === false || $date->format('Y-m-d') !== $weekStart) {
            throw new InvalidArgumentException(sprintf('Invalid week "%s", expected a date as YYYY-MM-DD.', $weekStart));
        }

        self::assertMonday($date);

        return $date;
    }

    /** @throws InvalidArgumentException when $date is not a Monday. */
    public static function assertMonday(DateTimeInterface $date): void
    {
        if ($date->format('D') !== 'Mon') {
            throw new InvalidArgumentException(sprintf('A week starts on a Monday, %s was given.', $date->format('l Y-m-d')));
        }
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

<?php

declare(strict_types=1);

namespace App\Tests\Model\Strava;

use App\Model\Strava\IsoWeek;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IsoWeekTest extends TestCase
{
    /** @return iterable<string, array{int, int, string, string}> */
    public static function days(): iterable
    {
        yield 'Tuesday of week 52' => [2026, 52, 'Tue', '2026-12-22'];
        yield 'Sunday of week 53, in the next year' => [2026, 53, 'Sun', '2027-01-03'];
        yield 'Monday of week 1, in the year before' => [2026, 1, 'Mon', '2025-12-29'];
    }

    #[DataProvider('days')]
    public function testDateAndBack(int $year, int $weekNumber, string $day, string $date): void
    {
        $result = IsoWeek::date($year, $weekNumber, $day);

        self::assertSame($date . ' 00:00', $result->format('Y-m-d H:i'));
        self::assertSame($year, IsoWeek::year($result));
        self::assertSame($weekNumber, IsoWeek::weekNumber($result));
        self::assertSame($day, IsoWeek::day($result));
        self::assertSame($day, IsoWeek::day(new DateTimeImmutable($date . ' 18:30')));
    }

    public function testUnknownDay(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown day "Tuesday"');

        IsoWeek::date(2026, 52, 'Tuesday');
    }

    public function testWeekTheYearDoesNotHave(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('2025 has no ISO week 53.');

        IsoWeek::date(2025, 53, 'Mon');
    }

    public function testWeekStartOfReturnsTheMondayAtMidnight(): void
    {
        self::assertSame('2026-12-21 00:00', IsoWeek::weekStartOf(new DateTimeImmutable('2026-12-21 15:30'))->format('Y-m-d H:i'));
        self::assertSame('2026-12-21 00:00', IsoWeek::weekStartOf(new DateTimeImmutable('2026-12-27 23:59'))->format('Y-m-d H:i'));
    }

    public function testParseWeekStart(): void
    {
        self::assertSame('2026-11-23', IsoWeek::parseWeekStart('2026-11-23')->format('Y-m-d'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidWeekStarts(): iterable
    {
        yield 'invalid calendar date' => ['2026-02-30'];
        yield 'not a Monday' => ['2026-11-24'];
        yield 'wrong format' => ['11/23/2026'];
    }

    #[DataProvider('invalidWeekStarts')]
    public function testParseWeekStartRejectsInvalidValues(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        IsoWeek::parseWeekStart($value);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\StravaDayPlan;
use App\Entity\StravaPlannedActivity;
use App\Entity\StravaWeeklyPlan;
use App\Enum\SportType;
use App\Exception\Strava\InvalidPlan;
use DateTimeImmutable;
use Doctrine\Common\Collections\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function array_map;
use function str_repeat;

final class StravaWeeklyPlanTest extends TestCase
{
    public function testNewPlanIsEmpty(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-11-23'));

        self::assertNull($plan->getId());
        self::assertSame(12345, $plan->getAthleteId());
        self::assertSame('2026-11-23', $plan->getWeekStart()->format('Y-m-d'));
        self::assertSame([], $plan->getDays());
        self::assertNull($plan->getNotes());
        self::assertSame([], $plan->getDayNotes());
        self::assertTrue($plan->isEmpty());
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function isoWeeks(): iterable
    {
        yield 'week 52' => ['2026-12-21', 2026, 52];
        yield 'week 53' => ['2026-12-28', 2026, 53];

        // Starts in December 2025, but its Thursday is in 2026.
        yield 'week 1 of the next year' => ['2025-12-29', 2026, 1];
    }

    #[DataProvider('isoWeeks')]
    public function testYearAndWeekNumberAreTheIsoWeek(string $weekStart, int $year, int $weekNumber): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable($weekStart));

        self::assertSame($year, $plan->getYear());
        self::assertSame($weekNumber, $plan->getWeekNumber());
    }

    public function testUpdateKeepsADayPlanPerDayWithMilesOrNotes(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-12-21'));
        $plan->update(['Sat' => ['Run' => 10], 'Tue' => ['Bike' => 20]], null, ['Tue' => 'FTP ride', 'Fri' => 'Rest']);

        $dayPlans = $plan->getDayPlans();
        self::assertSame(['2026-12-22', '2026-12-25', '2026-12-26'], array_map(static fn (StravaDayPlan $day): string => $day->getDate()->format('Y-m-d'), $dayPlans));
        self::assertSame(['Bike' => 20.0], $dayPlans[0]->getSports());
        self::assertSame('FTP ride', $dayPlans[0]->getNotes());
        self::assertSame($plan, $dayPlans[0]->getWeekPlan());
        self::assertSame([], $dayPlans[1]->getSports());

        // The same day plan is updated; a day left empty loses its day plan.
        $tuesday = $dayPlans[0];
        $plan->update(['Mon' => ['Run' => 3], 'Tue' => ['Bike' => 25]]);

        self::assertSame(['Mon', 'Tue'], array_map(static fn (StravaDayPlan $day): string => $day->getDay(), $plan->getDayPlans()));
        self::assertSame($tuesday, $plan->getDayPlan('Tue'));
        self::assertNull($tuesday->getNotes());
    }

    public function testADayPlanHasAnActivityPerSport(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-12-21'));
        $plan->update(['Tue' => ['Swim' => 1, 'Bike' => 20]]);

        $tuesday = $plan->getDayPlan('Tue');
        self::assertNotNull($tuesday);
        $activity = $tuesday->getActivities()[0];
        self::assertSame(SportType::Bike, $activity->getSport());
        self::assertSame(20.0, $activity->getMiles());
        self::assertSame($tuesday, $activity->getDayPlan());
        self::assertCount(2, $tuesday->getActivities());

        // The activity of a sport is updated; a sport without miles loses its activity.
        $plan->update(['Tue' => ['Bike' => 25, 'Run' => 3]]);

        self::assertSame(['Run' => 3.0, 'Bike' => 25.0], $tuesday->getSports());
        self::assertContains($activity, $tuesday->getActivities());
        self::assertCount(2, $tuesday->getActivities());
    }

    public function testSavingASportKeepsOneActivityOfIt(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-12-21'));
        $plan->update(['Tue' => ['Run' => 3]]);
        $tuesday = $plan->getDayPlan('Tue');
        self::assertNotNull($tuesday);

        // A second run, which the plan doesn't create yet.
        $activities = (new ReflectionProperty(StravaDayPlan::class, 'activities'))->getValue($tuesday);
        self::assertInstanceOf(Collection::class, $activities);
        $activities->add(new StravaPlannedActivity($tuesday, SportType::Run, 4.0));
        self::assertSame(['Run' => 7.0], $tuesday->getSports());

        $plan->update(['Tue' => ['Run' => 5]]);

        self::assertSame(['Run' => 5.0], $tuesday->getSports());
        self::assertCount(1, $tuesday->getActivities());
    }

    public function testWeekMustStartOnMonday(): void
    {
        $this->expectException(InvalidPlan::class);

        new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-11-24'));
    }

    public function testUpdateNormalizesDays(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-11-23'));

        $plan->update([
            'Sat' => ['Run' => 10],
            'Mon' => ['Bike' => '30', 'Run' => 5.0, 'Swim' => 0],
            'Wed' => ['Swim' => 1, 'Tennis' => 1.5],
            'Thu' => [],
        ], '  Recovery week  ');

        // Mon..Sun and Run, Bike, Swim, Tennis order; zero and empty entries dropped.
        self::assertSame([
            'Mon' => ['Run' => 5.0, 'Bike' => 30.0],
            'Wed' => ['Swim' => 1.0, 'Tennis' => 1.5],
            'Sat' => ['Run' => 10.0],
        ], $plan->getDays());
        self::assertSame('Recovery week', $plan->getNotes());
        self::assertFalse($plan->isEmpty());
    }

    public function testUpdateNormalizesDayNotes(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-11-23'));

        $plan->update([], null, ['Sat' => ' Long ride ', 'Tue' => 'FTP ride: 6-8 x 5 min', 'Wed' => '  ', 'Thu' => null]);

        // Mon..Sun order, trimmed, empty notes dropped.
        self::assertSame(['Tue' => 'FTP ride: 6-8 x 5 min', 'Sat' => 'Long ride'], $plan->getDayNotes());
        self::assertFalse($plan->isEmpty());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidDayNotes(): iterable
    {
        yield 'unknown day' => [['Tuesday' => 'FTP ride']];
        yield 'not a string' => [['Tue' => ['FTP ride']]];
        yield 'too long' => [['Tue' => str_repeat('a', StravaDayPlan::MAX_NOTES_LENGTH + 1)]];
    }

    /** @param array<mixed> $dayNotes */
    #[DataProvider('invalidDayNotes')]
    public function testUpdateRejectsInvalidDayNotes(array $dayNotes): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-11-23'));

        $this->expectException(InvalidPlan::class);

        $plan->update([], null, $dayNotes);
    }

    public function testUpdateReplacesThePreviousPlan(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-11-23'));
        $plan->update(['Mon' => ['Run' => 5]], 'notes', ['Mon' => 'Easy']);

        $plan->update(['Tue' => ['Run' => 3]]);

        self::assertSame(['Tue' => ['Run' => 3.0]], $plan->getDays());
        self::assertNull($plan->getNotes());
        self::assertSame([], $plan->getDayNotes());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidDays(): iterable
    {
        yield 'unknown day' => [['Monday' => ['Run' => 5]]];
        yield 'unknown sport' => [['Mon' => ['Hike' => 5]]];
        yield 'day is not an object' => [['Mon' => 5]];
        yield 'negative miles' => [['Mon' => ['Run' => -1]]];
        yield 'too many miles' => [['Mon' => ['Run' => 301]]];
        yield 'not a number' => [['Mon' => ['Run' => 'five']]];
    }

    /** @param array<mixed> $days */
    #[DataProvider('invalidDays')]
    public function testUpdateRejectsInvalidDays(array $days): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-11-23'));

        $this->expectException(InvalidPlan::class);

        $plan->update($days);
    }

    public function testInvalidUpdateChangesNothing(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-11-23'));
        $plan->update(['Mon' => ['Run' => 5]], 'notes');

        try {
            $plan->update(['Tue' => ['Run' => 3]], str_repeat('a', StravaWeeklyPlan::MAX_NOTES_LENGTH + 1));
            self::fail('Expected an InvalidPlan exception');
        } catch (InvalidPlan) {
        }

        self::assertSame(['Mon' => ['Run' => 5.0]], $plan->getDays());
        self::assertSame('notes', $plan->getNotes());
    }

    public function testUpdateRejectsTooLongNotes(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-11-23'));

        $this->expectException(InvalidPlan::class);

        $plan->update([], str_repeat('a', StravaWeeklyPlan::MAX_NOTES_LENGTH + 1));
    }
}

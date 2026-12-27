<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\StravaActivity;
use App\Entity\StravaDayStat;
use App\Entity\StravaWeeklyPlan;
use App\Entity\StravaWeeklyStat;
use App\Enum\SportType;
use App\Model\Strava\StravaActivityData;
use DateTimeImmutable;
use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function array_map;
use function round;

final class StravaWeeklyStatTest extends TestCase
{
    public function testNewEntityHasIdentityAndEmptyMetrics(): void
    {
        $weekStart = new DateTimeImmutable('2026-11-16');
        $before    = new DateTimeImmutable();

        $stat = new StravaWeeklyStat(12345, $weekStart);

        self::assertNull($stat->getId());
        self::assertSame(12345, $stat->getAthleteId());
        self::assertSame('2026-11-16', $stat->getWeekStart()->format('Y-m-d'));
        self::assertSame(2026, $stat->getYear());
        self::assertSame(47, $stat->getWeekNumber());
        self::assertSame(0.0, $stat->getTotalDistance());
        self::assertSame(0.0, $stat->getTotalMiles());
        self::assertSame(0.0, $stat->getFiveWeekAverage());
        self::assertSame([], $stat->getDayStats());
        self::assertSame(0, $stat->getActivityCount());
        self::assertGreaterThanOrEqual($before, $stat->getUpdatedAt());
    }

    public function testNonMondayFailsConstruct(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A week starts on a Monday, Tuesday 2026-11-17 was given.');

        new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-17'));
    }

    public function testYearAndWeekNumberAreTheIsoWeek(): void
    {
        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2025-12-29'));

        // Starts in December 2025, but its Thursday is in 2026.
        self::assertSame(2026, $stat->getYear());
        self::assertSame(1, $stat->getWeekNumber());
    }

    public function testReplaceActivitiesKeepsADayStatPerDayWithActivities(): void
    {
        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-16'));

        $stat->replaceActivities([
            StravaActivityData::fromStrava(['id' => 2001, 'sport_type' => 'Run', 'distance' => 8046.7, 'start_date_local' => '2026-11-18T18:00:00Z']),
            StravaActivityData::fromStrava(['id' => 2002, 'sport_type' => 'VirtualRide', 'distance' => 32186.8, 'start_date_local' => '2026-11-16T06:00:00Z']),
            StravaActivityData::fromStrava(['id' => 2003, 'sport_type' => 'Walk', 'distance' => 3000.0, 'start_date_local' => '2026-11-18T07:00:00Z']),
        ]);
        $stat->setFiveWeekAverage(25000.0);

        self::assertSame(17242.93, $stat->getTotalDistance());
        self::assertSame(10.7, $stat->getTotalMiles()); // 5 + 20 / 3.5; the walk doesn't count
        self::assertSame(25000.0, $stat->getFiveWeekAverage());
        self::assertSame(['Mon', 'Wed'], array_map(static fn (StravaDayStat $day): string => $day->getDay(), $stat->getDayStats()));
        self::assertSame(3, $stat->getActivityCount());

        $wednesday = $stat->getDayStat('Wed');
        self::assertNotNull($wednesday);
        self::assertSame($stat, $wednesday->getWeekStat());
        self::assertSame('2026-11-18', $wednesday->getDate()->format('Y-m-d'));

        // In the order they started; the walk doesn't count towards the miles.
        [$walk, $run] = $wednesday->getActivities();
        self::assertNull($walk->getSport());
        self::assertSame('Walk', $walk->getStravaSportType());
        self::assertSame(SportType::Run, $run->getSport());
        self::assertSame(2001, $run->getStravaId());
        self::assertSame(5.0, round($run->getMiles(), 2));
        self::assertSame('2026-11-18 18:00', $run->getStartDateLocal()->format('Y-m-d H:i'));
        self::assertSame(['Run' => 5.0], $wednesday->getSports());
        self::assertSame(['Bike' => 20.0], $stat->getDayStat('Mon')?->getSports());
    }

    public function testReplaceActivitiesKeepsTheDayStatsOfTheDaysWithActivitiesLeft(): void
    {
        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-16'));
        $stat->replaceActivities([
            StravaActivityData::fromStrava(['sport_type' => 'Run', 'distance' => 1000.0, 'start_date_local' => '2026-11-16T08:00:00Z']),
            StravaActivityData::fromStrava(['sport_type' => 'Run', 'distance' => 1000.0, 'start_date_local' => '2026-11-17T08:00:00Z']),
        ]);
        $monday         = $stat->getDayStat('Mon');
        $firstUpdatedAt = $stat->getUpdatedAt();

        $stat->replaceActivities([
            StravaActivityData::fromStrava(['sport_type' => 'Run', 'distance' => 3000.0, 'start_date_local' => '2026-11-16T08:00:00Z']),
        ]);

        self::assertSame(3000.0, $stat->getTotalDistance());
        self::assertSame($monday, $stat->getDayStat('Mon'));
        self::assertNull($stat->getDayStat('Tue'));
        self::assertSame(1, $stat->getActivityCount());
        self::assertGreaterThanOrEqual($firstUpdatedAt, $stat->getUpdatedAt());
    }

    public function testReplaceActivitiesKeepsUnchangedActivitiesRegardlessOfOrder(): void
    {
        $runData  = StravaActivityData::fromStrava(['id' => 2001, 'sport_type' => 'Run', 'distance' => 5012.3, 'start_date_local' => '2026-11-16T08:00:00Z']);
        $swimData = StravaActivityData::fromStrava(['id' => 2003, 'sport_type' => 'Swim', 'distance' => 1000.0, 'start_date_local' => '2026-11-16T18:00:00Z']);
        $rideData = StravaActivityData::fromStrava(['id' => 2002, 'sport_type' => 'Ride', 'distance' => 20000.0, 'start_date_local' => '2026-11-17T08:00:00Z']);

        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-16'));
        $stat->replaceActivities([$runData, $swimData, $rideData]);
        $run  = $stat->getDayStat('Mon')?->getActivities()[0];
        $ride = $stat->getDayStat('Tue')?->getActivities()[0];

        // Same day activities in reverse order: unchanged rows stay untouched.
        $stat->replaceActivities([$swimData, $runData, $rideData]);
        self::assertSame($run, $stat->getDayStat('Mon')?->getActivities()[0]);
        self::assertSame($ride, $stat->getDayStat('Tue')?->getActivities()[0]);

        // Tuesday's ride edited on Strava: only Tuesday is replaced.
        $editedRide = StravaActivityData::fromStrava(['id' => 2002, 'sport_type' => 'Ride', 'distance' => 25000.0, 'start_date_local' => '2026-11-17T08:00:00Z']);
        $stat->replaceActivities([$runData, $swimData, $editedRide]);
        self::assertSame($run, $stat->getDayStat('Mon')?->getActivities()[0]);
        self::assertNotSame($ride, $stat->getDayStat('Tue')?->getActivities()[0]);
        self::assertSame(['Bike' => 15.53], $stat->getDayStat('Tue')?->getSports());
    }

    #[DataProvider('provideDifferentSports')]
    public function testEachSportCountsItsRelativeDistance(string $sportType, float $meters, float $expectedDistance, float $expectedMiles): void
    {
        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-16'));
        $stat->replaceActivities([
            StravaActivityData::fromStrava([
                'sport_type' => $sportType,
                'distance' => $meters,
                'start_date_local' => '2026-11-16T08:00:00Z',
            ]),
        ]);

        self::assertSame($expectedDistance, $stat->getTotalDistance());
        self::assertSame($expectedMiles, $stat->getTotalMiles());
    }

    public static function provideDifferentSports(): Generator
    {
        yield '5k run' => ['Run', 5000.0, 5000.0, 3.1];
        yield '10k run' => ['Run', 10000.0, 10000.0, 6.2];
        yield '35k bike' => ['Ride', 35000.0, 10000.0, 6.2];
        yield '2mi tennis' => ['Tennis', 3218.7, 6437.4, 4.0];
        yield '1mi swim' => ['Swim', 1623.06, 6492.24, 4.0];
        yield 'walk does not count' => ['Walk', 3000.0, 0.0, 0.0];
    }

    public function testRecalculateTotalDistanceRecomputesFromStoredActivities(): void
    {
        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-16'));
        $stat->replaceActivities([
            StravaActivityData::fromStrava(['sport_type' => 'Run', 'distance' => 5000.0, 'start_date_local' => '2026-11-16T08:00:00Z']),
            StravaActivityData::fromStrava(['sport_type' => 'Swim', 'distance' => 1000.0, 'start_date_local' => '2026-11-18T07:00:00Z']),
        ]);

        // Simulate stale stored values before recalculation (e.g. an old weighting or sport mapping).
        (new ReflectionProperty($stat, 'totalDistance'))->setValue($stat, 1234.0);
        $swim = $stat->getDayStat('Wed')?->getActivities()[0];
        self::assertNotNull($swim);
        (new ReflectionProperty($swim, 'sport'))->setValue($swim, null);

        $stat->recalculateTotalDistance();

        self::assertSame(SportType::Swim, $swim->getSport());
        self::assertSame(9000.0, $stat->getTotalDistance());
        self::assertSame(['Mon' => ['Run' => 3.11], 'Wed' => ['Swim' => 0.62]], $stat->getDays());
    }

    public function testADayHasItsRelativeMilesAndSports(): void
    {
        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-16'));
        $stat->replaceActivities([
            StravaActivityData::fromStrava(['sport_type' => 'VirtualRide', 'distance' => 10 * 1609.34, 'start_date_local' => '2026-11-17T18:00:00Z']),
            StravaActivityData::fromStrava(['sport_type' => 'Run', 'distance' => 5 * 1609.34, 'start_date_local' => '2026-11-17T07:00:00Z']),
            StravaActivityData::fromStrava(['sport_type' => 'Walk', 'distance' => 1609.34, 'start_date_local' => '2026-11-17T20:00:00Z']),
        ]);
        $tuesday = $stat->getDayStat('Tue');

        self::assertNotNull($tuesday);
        self::assertSame(7.9, $tuesday->getTotalMiles()); // 5 + 10 / 3.5; the walk doesn't count
        self::assertSame([SportType::Run, SportType::Bike], $tuesday->getSportTypes());
        self::assertSame(['Run', 'Ride', 'Walk'], array_map(
            static fn (StravaActivity $activity): string => $activity->getSportLabel(),
            $tuesday->getActivities(),
        ));
    }

    public function testAPlanDayAndAStatDayCompareTheSameWay(): void
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-12-21'));
        $plan->update(['Tue' => ['Bike' => 20, 'Run' => 3]]);
        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-12-21'));
        $stat->replaceActivities([
            StravaActivityData::fromStrava(['sport_type' => 'VirtualRide', 'distance' => 32186.8, 'start_date_local' => '2026-12-22T07:00:00Z']),
            StravaActivityData::fromStrava(['sport_type' => 'Run', 'distance' => 4828.02, 'start_date_local' => '2026-12-22T18:00:00Z']),
        ]);

        // Same address (ISO year, week, day) and the same miles by sport, in the same order.
        self::assertSame([$plan->getYear(), $plan->getWeekNumber()], [$stat->getYear(), $stat->getWeekNumber()]);
        self::assertSame($plan->getDayPlan('Tue')?->getSports(), $stat->getDayStat('Tue')?->getSports());
        self::assertInstanceOf(StravaActivity::class, $stat->getDayStat('Tue')?->getActivities()[0]);
    }
}

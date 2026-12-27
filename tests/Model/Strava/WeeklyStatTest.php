<?php

declare(strict_types=1);

namespace App\Tests\Model\Strava;

use App\Exception\Strava\InvalidStat;
use App\Model\Strava\WeeklyStat;
use DateTime;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function date;
use function strtotime;

/** @phpstan-import-type Activity from WeeklyStat */
class WeeklyStatTest extends TestCase
{
    use UseSampleWeeklyActivities;

    public function testNonMondayFailsConstruct(): void
    {
        // @Todo: mock.
        $activities = $this->getSampleWeeklyActivities();

        $weekOfActivity = new DateTime($activities[0]['start_date_local']);
        $firstDayOfWeek = date('Y-m-d', strtotime('tuesday this week', $weekOfActivity->getTimestamp()));

        $this->expectException(InvalidStat::class);
        $this->expectExceptionMessage('First day of Week should be a Monday. Tuesday was given');

        new WeeklyStat($firstDayOfWeek);
    }

    public function testCorrectConstruct(): void
    {
        // @Todo: mock.
        $activities = $this->getSampleWeeklyActivities();

        $weekOfActivity = new DateTime($activities[0]['start_date_local']);
        $firstDayOfWeek = date('Y-m-d', strtotime('monday this week', $weekOfActivity->getTimestamp()));

        $weeklyStat = new WeeklyStat($firstDayOfWeek);

        $weeklyStat->addStravaActivity($activities[0]);
        $weeklyStat->addStravaActivity($activities[1]);

        $this->assertSame(2, $weeklyStat->getActivityCount());
        $this->assertSame(15000.0, $weeklyStat->getTotalDistance());
        $this->assertSame(9.3, $weeklyStat->getTotalMiles());
    }

    /** @param Activity $activity */
    #[DataProvider('provideDifferentActivities')]
    public function testEachSportCountsItsRelativeDistance(array $activity, float $distance, float $miles): void
    {
        $weeklyStat = new WeeklyStat('2026-11-16');
        $weeklyStat->addStravaActivity($activity);

        $this->assertSame($distance, $weeklyStat->getTotalDistance());
        $this->assertSame($miles, $weeklyStat->getTotalMiles());
    }

    public static function provideDifferentActivities(): Generator
    {
        $activities = self::getSampleWeeklyActivities();

        yield '5k run' => [$activities[0], 5000.0, 3.1];
        yield '10k run' => [$activities[1], 10000.0, 6.2];
        yield '2mi tennis' => [$activities[2], 6437.4, 4.0];
        yield '1mi swim' => [$activities[3], 6492.24, 4.0];
    }

    public function testOtherSportsAreKeptButDontCount(): void
    {
        $weeklyStat = new WeeklyStat('2026-11-16');
        $weeklyStat->addStravaActivity([
            'sport_type' => 'Walk',
            'distance' => 3000.0,
            'start_date_local' => '2026-11-16T08:00:00Z',
        ]);

        $this->assertSame(1, $weeklyStat->getActivityCount());
        $this->assertSame(0.0, $weeklyStat->getTotalDistance());
    }

    public function testActivitiesKeepWhatTheStatsNeedWithStravasId(): void
    {
        $weeklyStat = new WeeklyStat('2026-11-16');
        $weeklyStat->addStravaActivity([
            'id' => 2001,
            'name' => 'Morning Run',
            'sport_type' => 'Run',
            'distance' => 5012.3,
            'start_date_local' => '2026-11-16T08:00:00Z',
        ]);
        $weeklyStat->addStravaActivity(['sport_type' => 'Swim', 'distance' => 1000, 'start_date_local' => '2026-11-18T07:00:00Z']);

        $this->assertSame([
            ['id' => 2001, 'sport_type' => 'Run', 'distance' => 5012.3, 'start_date_local' => '2026-11-16T08:00:00Z'],
            ['sport_type' => 'Swim', 'distance' => 1000.0, 'start_date_local' => '2026-11-18T07:00:00Z'],
        ], $weeklyStat->getActivities());
    }
}

<?php

declare(strict_types=1);

namespace App\Model\Strava;

use App\Enum\SportType;
use App\Exception\Strava\InvalidStat;
use DateTimeImmutable;

use function count;
use function round;
use function sprintf;

/**
 * DTO of one ISO week (Monday start) of Strava activities, while StravaDataProvider groups and totals them;
 * WeeklyStatRecorder then stores it as a StravaWeeklyStat, which is what the pages read.
 *
 * @phpstan-type Activity array{id?: int, sport_type: string, distance: float, start_date_local: string}
 */
class WeeklyStat
{
    /** Strava distances are in meters; the pages show miles. */
    public const float METERS_PER_MILE = 1609.34;

    private readonly DateTimeImmutable $firstDayOfWeek;

    /** @var list<Activity> reduced to what the stats need */
    private array $activities = [];

    /** Total weekly relative (run-equivalent) distance, in meters. */
    private float $totalDistance = 0;

    /** 5-week average of the relative distance, in meters. */
    private float $fiveWeekAverage = 0;

    /** @throws InvalidStat */
    public function __construct(string $firstDayOfWeek)
    {
        $this->firstDayOfWeek = new DateTimeImmutable($firstDayOfWeek);
        if ($this->firstDayOfWeek->format('D') !== 'Mon') {
            throw new InvalidStat(sprintf(
                'First day of Week should be a Monday. %s was given',
                $this->firstDayOfWeek->format('l'),
            ));
        }
    }

    /**
     * Adds an activity as Strava gives it (distance in meters). Other sport types (e.g. walks) are kept but
     * don't count towards the distance.
     *
     * @param array<string, mixed> $activity with at least sport_type, distance and start_date_local
     */
    public function addStravaActivity(array $activity): void
    {
        $reduced = [
            'sport_type' => (string) $activity['sport_type'],
            'distance' => (float) $activity['distance'],
            'start_date_local' => (string) $activity['start_date_local'],
        ];

        $this->activities[] = isset($activity['id']) ? ['id' => (int) $activity['id']] + $reduced : $reduced;

        $sportType = SportType::fromStrava($reduced['sport_type']);
        if ($sportType === null) {
            return;
        }

        $this->totalDistance += $sportType->relativeDistance($reduced['distance']);
    }

    public function getTotalDistance(): float
    {
        return $this->totalDistance;
    }

    /** Total relative miles of the week. */
    public function getTotalMiles(): float
    {
        return round($this->totalDistance / self::METERS_PER_MILE, 1);
    }

    public function getFiveWeekAverage(): float
    {
        return $this->fiveWeekAverage;
    }

    /** The 5-week average in relative miles. */
    public function getFiveWeekAverageMiles(): float
    {
        return round($this->fiveWeekAverage / self::METERS_PER_MILE, 1);
    }

    public function setFiveWeekAverage(float $fiveWeekAverage): void
    {
        $this->fiveWeekAverage = $fiveWeekAverage;
    }

    public function getFirstDayOfWeek(): DateTimeImmutable
    {
        return $this->firstDayOfWeek;
    }

    /** @return list<Activity> in the order they were added */
    public function getActivities(): array
    {
        return $this->activities;
    }

    public function getActivityCount(): int
    {
        return count($this->activities);
    }
}

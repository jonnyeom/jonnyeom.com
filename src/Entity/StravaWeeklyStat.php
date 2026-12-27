<?php

declare(strict_types=1);

namespace App\Entity;

use App\Model\Strava\IsoWeek;
use App\Model\Strava\StravaActivityData;
use App\Repository\StravaWeeklyStatRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function array_key_exists;
use function round;
use function usort;

/**
 * What was done in one athlete's ISO week (Monday start), from Strava: the weekly metrics, and a
 * StravaDayStat for each day with activities. The counterpart of StravaWeeklyPlan, addressed the
 * same way (ISO year, week number, day).
 */
#[ORM\Entity(repositoryClass: StravaWeeklyStatRepository::class)]
#[ORM\Table(name: 'strava_weekly_stat')]
#[ORM\UniqueConstraint(name: 'uniq_strava_weekly_stat_athlete_week', columns: ['athlete_id', 'week_start'])]
#[ORM\UniqueConstraint(name: 'uniq_strava_weekly_stat_athlete_year_week_number', columns: ['athlete_id', 'year', 'week_number'])]
class StravaWeeklyStat
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private int|null $id = null;

    /** The ISO year of the week. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $year;

    /** The ISO week number, 1-53. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $weekNumber;

    /** Total weekly relative distance, in meters. */
    #[ORM\Column(type: Types::FLOAT)]
    private float $totalDistance = 0;

    /** Five-week rolling average of relative distance, in meters. */
    #[ORM\Column(type: Types::FLOAT)]
    private float $fiveWeekAverage = 0;

    /** @var Collection<int, StravaDayStat> */
    #[ORM\OneToMany(targetEntity: StravaDayStat::class, mappedBy: 'weekStat', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $dayStats;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(
        #[ORM\Column(type: Types::BIGINT)]
        private int $athleteId,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private DateTimeImmutable $weekStart,
    ) {
        IsoWeek::assertMonday($weekStart);

        $this->weekStart  = $weekStart->setTime(0, 0);
        $this->year       = IsoWeek::year($weekStart);
        $this->weekNumber = IsoWeek::weekNumber($weekStart);
        $this->dayStats   = new ArrayCollection();
        $this->updatedAt  = new DateTimeImmutable();
    }

    /**
     * Replaces the week's activities and recomputes its total relative distance. A day keeps its
     * StravaDayStat while it has activities, so a refresh never adds a second one for the same date.
     *
     * @param list<StravaActivityData> $activities
     */
    public function replaceActivities(array $activities): void
    {
        $byDate = [];
        foreach ($activities as $activity) {
            $byDate[$activity->dateKey()][] = $activity;
        }

        foreach ($this->dayStats as $dayStat) {
            $date = $dayStat->getDate()->format('Y-m-d');
            if (array_key_exists($date, $byDate)) {
                continue;
            }

            $this->dayStats->removeElement($dayStat);
        }

        foreach ($byDate as $date => $dayActivities) {
            $dayStat = $this->dayStats->findFirst(static fn (int $key, StravaDayStat $dayStat): bool => $dayStat->getDate()->format('Y-m-d') === $date);
            if (! $dayStat instanceof StravaDayStat) {
                $dayStat = new StravaDayStat($this, new DateTimeImmutable((string) $date));
                $this->dayStats->add($dayStat);
            }

            $dayStat->replaceActivities($dayActivities);
        }

        $this->totalDistance = $this->computeTotalDistance();
        $this->updatedAt     = new DateTimeImmutable();
    }

    /** Recomputes the sport mappings and total relative distance from the stored activities. */
    public function recalculateTotalDistance(): void
    {
        foreach ($this->dayStats as $dayStat) {
            foreach ($dayStat->getActivities() as $activity) {
                $activity->refreshSport();
            }
        }

        $this->totalDistance = $this->computeTotalDistance();
        $this->updatedAt     = new DateTimeImmutable();
    }

    public function setFiveWeekAverage(float $fiveWeekAverage): void
    {
        $this->fiveWeekAverage = $fiveWeekAverage;
        $this->updatedAt       = new DateTimeImmutable();
    }

    public function getId(): int|null
    {
        return $this->id;
    }

    public function getAthleteId(): int
    {
        return $this->athleteId;
    }

    public function getWeekStart(): DateTimeImmutable
    {
        return $this->weekStart;
    }

    public function getYear(): int
    {
        return $this->year;
    }

    public function getWeekNumber(): int
    {
        return $this->weekNumber;
    }

    public function getTotalDistance(): float
    {
        return $this->totalDistance;
    }

    public function getTotalMiles(): float
    {
        return round($this->totalDistance / StravaActivityData::METERS_PER_MILE, 1);
    }

    /** The five-week average in run-equivalent miles, like getTotalMiles(). */
    public function getFiveWeekAverageMiles(): float
    {
        return round($this->fiveWeekAverage / StravaActivityData::METERS_PER_MILE, 1);
    }

    public function getFiveWeekAverage(): float
    {
        return $this->fiveWeekAverage;
    }

    /** @return list<StravaDayStat> Mon..Sun, only the days with activities */
    public function getDayStats(): array
    {
        $dayStats = $this->dayStats->getValues();
        usort($dayStats, static fn (StravaDayStat $a, StravaDayStat $b): int => $a->getDate() <=> $b->getDate());

        return $dayStats;
    }

    public function getDayStat(string $day): StravaDayStat|null
    {
        foreach ($this->dayStats as $dayStat) {
            if ($dayStat->getDay() === $day) {
                return $dayStat;
            }
        }

        return null;
    }

    /**
     * Miles by day (Mon..Sun), then by sport type, like StravaWeeklyPlan::getDays().
     *
     * @return array<string, array<string, float>>
     */
    public function getDays(): array
    {
        $days = [];
        foreach ($this->getDayStats() as $dayStat) {
            if ($dayStat->getSports() === []) {
                continue;
            }

            $days[$dayStat->getDay()] = $dayStat->getSports();
        }

        return $days;
    }

    public function getActivityCount(): int
    {
        $count = 0;
        foreach ($this->dayStats as $dayStat) {
            $count += $dayStat->getActivityCount();
        }

        return $count;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /** Total relative (run-equivalent) distance across the week's activities, in meters. */
    private function computeTotalDistance(): float
    {
        $miles = 0.0;
        foreach ($this->dayStats as $dayStat) {
            foreach ($dayStat->getActivities() as $activity) {
                $miles += $activity->getRelativeMiles();
            }
        }

        return round($miles * StravaActivityData::METERS_PER_MILE, 2);
    }
}

<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SportType;
use App\Model\Strava\IsoWeek;
use App\Model\Strava\StravaActivityData;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function array_keys;
use function array_map;
use function count;
use function round;
use function usort;

/**
 * What was done on one day of a StravaWeeklyStat: its Strava activities. The counterpart of a
 * StravaDayPlan. Only days with activities have a row.
 */
#[ORM\Entity]
#[ORM\Table(name: 'strava_day_stat')]
#[ORM\UniqueConstraint(name: 'uniq_strava_day_stat_week_stat_date', columns: ['week_stat_id', 'date'])]
class StravaDayStat
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private int|null $id = null;

    /** @var Collection<int, StravaActivity> */
    #[ORM\OneToMany(targetEntity: StravaActivity::class, mappedBy: 'dayStat', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $activities;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'dayStats')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StravaWeeklyStat $weekStat,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private DateTimeImmutable $date,
    ) {
        $this->date       = $date->setTime(0, 0);
        $this->activities = new ArrayCollection();
    }

    /**
     * Replaces the day's activities. Unchanged ones are left as they are, so a refresh doesn't
     * rewrite rows that didn't change.
     *
     * @param list<StravaActivityData> $activities
     */
    public function replaceActivities(array $activities): void
    {
        usort($activities, static fn (StravaActivityData $a, StravaActivityData $b): int => $a->startDateLocal <=> $b->startDateLocal);

        $stored = $this->getActivities();
        if (count($stored) === count($activities)) {
            $same = true;
            foreach ($stored as $index => $activity) {
                if (! $activity->matches($activities[$index])) {
                    $same = false;
                    break;
                }
            }

            if ($same) {
                return;
            }
        }

        $this->activities->clear();
        foreach ($activities as $activity) {
            $this->activities->add(StravaActivity::fromData($this, $activity));
        }
    }

    public function getId(): int|null
    {
        return $this->id;
    }

    public function getWeekStat(): StravaWeeklyStat
    {
        return $this->weekStat;
    }

    public function getDate(): DateTimeImmutable
    {
        return $this->date;
    }

    /** Mon..Sun */
    public function getDay(): string
    {
        return IsoWeek::day($this->date);
    }

    /** @return list<StravaActivity> in the order they started */
    public function getActivities(): array
    {
        $activities = $this->activities->getValues();
        usort($activities, static fn (StravaActivity $a, StravaActivity $b): int => $a->getStartDateLocal() <=> $b->getStartDateLocal());

        return $activities;
    }

    public function getActivityCount(): int
    {
        return $this->activities->count();
    }

    /** Total relative (run-equivalent) miles of the day, like StravaWeeklyStat::getTotalMiles(). */
    public function getTotalMiles(): float
    {
        $miles = 0.0;
        foreach ($this->activities as $activity) {
            $miles += $activity->getRelativeMiles();
        }

        return round($miles, 1);
    }

    /** @return list<SportType> the sports done that day, in SportType order */
    public function getSportTypes(): array
    {
        return array_map(SportType::from(...), array_keys($this->getSports()));
    }

    /**
     * Miles by sport type, in SportType order, like StravaDayPlan::getSports(): the activities that
     * don't count (e.g. walks) are left out.
     *
     * @return array<string, float>
     */
    public function getSports(): array
    {
        $sports = [];
        foreach (SportType::cases() as $sport) {
            foreach ($this->activities as $activity) {
                if ($activity->getSport() !== $sport) {
                    continue;
                }

                $sports[$sport->value] = round(($sports[$sport->value] ?? 0.0) + $activity->getMiles(), 2);
            }
        }

        return $sports;
    }
}

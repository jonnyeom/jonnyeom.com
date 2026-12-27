<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SportType;
use App\Model\Strava\IsoWeek;
use App\Model\Strava\WeeklyStat;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function array_keys;
use function array_map;
use function round;
use function usort;

/**
 * What was done on one day of a StravaWeeklyStat: its Strava activities. The counterpart of a
 * StravaDayPlan. Only days with activities have a row.
 *
 * @phpstan-import-type Activity from WeeklyStat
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
     * Replaces the day's activities. Unchanged ones are left as they are, so a refresh or a
     * recalculation doesn't rewrite the rows of the whole history.
     *
     * @param list<Activity> $activities in the order they started, like getActivities()
     */
    public function replaceActivities(array $activities): void
    {
        $stored = array_map(static fn (StravaActivity $activity): array => $activity->toStrava(), $this->getActivities());
        if ($stored === $activities) {
            return;
        }

        $this->activities->clear();
        foreach ($activities as $activity) {
            $this->activities->add(StravaActivity::fromStrava($this, $activity));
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

    /** Total relative (run-equivalent) miles of the day, like StravaWeeklyStat::getTotalMiles(). */
    public function getTotalMiles(): float
    {
        $miles = 0.0;
        foreach ($this->activities as $activity) {
            $miles += $activity->getSport()?->relativeDistance($activity->getMiles()) ?? 0.0;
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

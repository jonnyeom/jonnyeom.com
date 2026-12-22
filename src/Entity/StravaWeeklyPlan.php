<?php

declare(strict_types=1);

namespace App\Entity;

use App\Exception\Strava\InvalidPlan;
use App\Repository\StravaWeeklyPlanRepository;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function array_keys;
use function implode;
use function in_array;
use function mb_strlen;
use function sprintf;
use function trim;
use function usort;

/**
 * Planned mileage for one athlete and ISO week (Monday start): the week's notes, and a StravaDayPlan
 * for each day with miles or notes.
 *
 * The counterpart of StravaWeeklyStat: the stat is what was done, the plan is what is intended.
 * Planned distances are stored in miles of the sport itself (e.g. 20 miles of biking).
 */
#[ORM\Entity(repositoryClass: StravaWeeklyPlanRepository::class)]
#[ORM\Table(name: 'strava_weekly_plan')]
#[ORM\UniqueConstraint(name: 'uniq_strava_weekly_plan_athlete_week', columns: ['athlete_id', 'week_start'])]
#[ORM\UniqueConstraint(name: 'uniq_strava_weekly_plan_athlete_year_week_number', columns: ['athlete_id', 'year', 'week_number'])]
class StravaWeeklyPlan
{
    public const array DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    public const int MAX_NOTES_LENGTH = 2000;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private int|null $id = null;

    /** The ISO year of the week (that of its Thursday: 2026-12-28 is in 2026 W53). */
    #[ORM\Column(type: Types::INTEGER)]
    private int $year;

    /** The ISO week number, 1-53. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $weekNumber;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private string|null $notes = null;

    /** @var Collection<int, StravaDayPlan> */
    #[ORM\OneToMany(targetEntity: StravaDayPlan::class, mappedBy: 'weekPlan', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $dayPlans;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    /** @throws InvalidPlan when $weekStart is not a Monday. */
    public function __construct(
        #[ORM\Column(type: Types::BIGINT)]
        private int $athleteId,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private DateTimeImmutable $weekStart,
    ) {
        if ($weekStart->format('D') !== 'Mon') {
            throw new InvalidPlan(sprintf('A week starts on a Monday, %s was given.', $weekStart->format('l Y-m-d')));
        }

        $this->weekStart  = $weekStart->setTime(0, 0);
        $this->year       = (int) $weekStart->format('o');
        $this->weekNumber = (int) $weekStart->format('W');
        $this->dayPlans   = new ArrayCollection();
        $this->updatedAt  = new DateTimeImmutable();
    }

    /**
     * Replaces the planned miles and notes. Days without miles or notes have no StravaDayPlan.
     *
     * @param array<mixed> $days     miles keyed by day (Mon..Sun), then by sport type (Run, Bike, Swim, Tennis)
     * @param array<mixed> $dayNotes notes keyed by day (Mon..Sun)
     *
     * @throws InvalidPlan
     */
    public function update(array $days, string|null $notes = null, array $dayNotes = []): void
    {
        // Validate everything before changing anything.
        self::assertDays($days);
        self::assertDays($dayNotes);
        $sports     = [];
        $notesByDay = [];
        foreach (self::DAYS as $day) {
            $sports[$day]     = StravaDayPlan::normalizeSports($days[$day] ?? [], $day);
            $notesByDay[$day] = StravaDayPlan::normalizeNotes($dayNotes[$day] ?? null, $day);
        }

        $notes = self::normalizeNotes($notes);

        foreach (self::DAYS as $index => $day) {
            $dayPlan = $this->getDayPlan($day);
            if ($sports[$day] === [] && $notesByDay[$day] === null) {
                if ($dayPlan instanceof StravaDayPlan) {
                    $this->dayPlans->removeElement($dayPlan);
                }

                continue;
            }

            if (! $dayPlan instanceof StravaDayPlan) {
                $dayPlan = new StravaDayPlan($this, $this->weekStart->modify(sprintf('+%d days', $index)));
                $this->dayPlans->add($dayPlan);
            }

            $dayPlan->update($sports[$day], $notesByDay[$day]);
        }

        $this->notes     = $notes;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function isEmpty(): bool
    {
        return $this->dayPlans->isEmpty() && $this->notes === null;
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

    /** @return list<StravaDayPlan> Mon..Sun, only the days with miles or notes */
    public function getDayPlans(): array
    {
        $dayPlans = $this->dayPlans->toArray();
        // Days added by update() are at the end.
        usort($dayPlans, static fn (StravaDayPlan $a, StravaDayPlan $b): int => $a->getDate() <=> $b->getDate());

        return $dayPlans;
    }

    public function getDayPlan(string $day): StravaDayPlan|null
    {
        foreach ($this->dayPlans as $dayPlan) {
            if ($dayPlan->getDay() === $day) {
                return $dayPlan;
            }
        }

        return null;
    }

    /** @return array<string, array<string, float>> planned miles by day (Mon..Sun), then sport type */
    public function getDays(): array
    {
        $days = [];
        foreach ($this->getDayPlans() as $dayPlan) {
            if ($dayPlan->getSports() === []) {
                continue;
            }

            $days[$dayPlan->getDay()] = $dayPlan->getSports();
        }

        return $days;
    }

    /** @return array<string, string> notes by day (Mon..Sun) */
    public function getDayNotes(): array
    {
        $notes = [];
        foreach ($this->getDayPlans() as $dayPlan) {
            if ($dayPlan->getNotes() === null) {
                continue;
            }

            $notes[$dayPlan->getDay()] = $dayPlan->getNotes();
        }

        return $notes;
    }

    public function getNotes(): string|null
    {
        return $this->notes;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * @param array<mixed> $byDay
     *
     * @throws InvalidPlan
     */
    private static function assertDays(array $byDay): void
    {
        foreach (array_keys($byDay) as $day) {
            if (! in_array($day, self::DAYS, true)) {
                throw new InvalidPlan(sprintf('Unknown day "%s", expected one of %s.', $day, implode(', ', self::DAYS)));
            }
        }
    }

    /** @throws InvalidPlan */
    private static function normalizeNotes(string|null $notes): string|null
    {
        $notes = $notes === null ? '' : trim($notes);
        if (mb_strlen($notes) > self::MAX_NOTES_LENGTH) {
            throw new InvalidPlan(sprintf('Notes must be at most %d characters.', self::MAX_NOTES_LENGTH));
        }

        return $notes === '' ? null : $notes;
    }
}

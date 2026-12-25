<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SportType;
use App\Exception\Strava\InvalidPlan;
use App\Model\Strava\IsoWeek;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

use function array_keys;
use function array_shift;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function mb_strlen;
use function round;
use function sprintf;
use function trim;

/**
 * What is planned on one day of a StravaWeeklyPlan: its name (e.g. "FTP Ride 1hr & Legs"), activities
 * (StravaPlannedActivity) and notes (e.g. the workout). Only days with any of them have a row.
 */
#[ORM\Entity]
#[ORM\Table(name: 'strava_day_plan')]
#[ORM\UniqueConstraint(name: 'uniq_strava_day_plan_week_plan_date', columns: ['week_plan_id', 'date'])]
class StravaDayPlan
{
    /** Upper bound for a single sport, to catch typos (e.g. 500 instead of 5.0). */
    public const float MAX_MILES = 300.0;

    public const int MAX_NOTES_LENGTH = 500;

    public const int MAX_NAME_LENGTH = 100;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    private int|null $id = null;

    /** @var Collection<int, StravaPlannedActivity> */
    #[ORM\OneToMany(targetEntity: StravaPlannedActivity::class, mappedBy: 'dayPlan', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $activities;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private string|null $notes = null;

    #[ORM\Column(length: self::MAX_NAME_LENGTH, nullable: true)]
    private string|null $name = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'dayPlans')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private StravaWeeklyPlan $weekPlan,
        #[ORM\Column(type: Types::DATE_IMMUTABLE)]
        private DateTimeImmutable $date,
    ) {
        $this->date       = $date->setTime(0, 0);
        $this->activities = new ArrayCollection();
    }

    /**
     * Replaces the activities (one per sport with miles), the notes and the name.
     *
     * @param array<string, float> $sports miles by sport type, already normalized (normalizeSports())
     * @param string|null          $notes  already normalized (normalizeNotes())
     * @param string|null          $name   already normalized (normalizeName())
     */
    public function update(array $sports, string|null $notes, string|null $name = null): void
    {
        foreach (SportType::cases() as $sport) {
            $miles = $sports[$sport->value] ?? 0.0;
            // One activity per sport: the first is kept (and updated), any others are removed.
            $ofSport  = $this->activities->filter(static fn (StravaPlannedActivity $activity): bool => $activity->getSport() === $sport)->getValues();
            $activity = array_shift($ofSport);
            foreach ($ofSport as $other) {
                $this->activities->removeElement($other);
            }

            if ($miles <= 0.0) {
                if ($activity instanceof StravaPlannedActivity) {
                    $this->activities->removeElement($activity);
                }

                continue;
            }

            if ($activity instanceof StravaPlannedActivity) {
                $activity->setMiles($miles);
            } else {
                $this->activities->add(new StravaPlannedActivity($this, $sport, $miles));
            }
        }

        $this->notes = $notes;
        $this->name  = $name;
    }

    public function getId(): int|null
    {
        return $this->id;
    }

    public function getWeekPlan(): StravaWeeklyPlan
    {
        return $this->weekPlan;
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

    /** @return list<StravaPlannedActivity> */
    public function getActivities(): array
    {
        return $this->activities->getValues();
    }

    /** @return array<string, float> miles by sport type, in SportType order */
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

    public function getNotes(): string|null
    {
        return $this->notes;
    }

    public function getName(): string|null
    {
        return $this->name;
    }

    /**
     * @return string|null trimmed, null when empty
     *
     * @throws InvalidPlan
     */
    public static function normalizeName(mixed $name, string $day): string|null
    {
        if ($name !== null && ! is_string($name)) {
            throw new InvalidPlan(sprintf('The name of %s must be a string.', $day));
        }

        $name = trim($name ?? '');
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidPlan(
                sprintf('The name of %s must be at most %d characters.', $day, self::MAX_NAME_LENGTH),
            );
        }

        return $name === '' ? null : $name;
    }

    /**
     * @return array<string, float> miles by sport type, in SportType order, zero entries dropped
     *
     * @throws InvalidPlan
     */
    public static function normalizeSports(mixed $sports, string $day): array
    {
        if (! is_array($sports)) {
            throw new InvalidPlan(sprintf('%s must be an object of miles keyed by sport type.', $day));
        }

        foreach (array_keys($sports) as $sport) {
            if (SportType::tryFrom((string) $sport) === null) {
                throw new InvalidPlan(sprintf('Unknown sport type "%s" on %s.', $sport, $day));
            }
        }

        $normalized = [];
        foreach (SportType::cases() as $sport) {
            $miles = self::normalizeMiles($sports[$sport->value] ?? null, $day, $sport);
            if ($miles <= 0.0) {
                continue;
            }

            $normalized[$sport->value] = $miles;
        }

        return $normalized;
    }

    /**
     * @return string|null trimmed, null when empty
     *
     * @throws InvalidPlan
     */
    public static function normalizeNotes(mixed $notes, string $day): string|null
    {
        if ($notes !== null && ! is_string($notes)) {
            throw new InvalidPlan(sprintf('The notes of %s must be a string.', $day));
        }

        $notes = trim($notes ?? '');
        if (mb_strlen($notes) > self::MAX_NOTES_LENGTH) {
            throw new InvalidPlan(sprintf('The notes of %s must be at most %d characters.', $day, self::MAX_NOTES_LENGTH));
        }

        return $notes === '' ? null : $notes;
    }

    /** @throws InvalidPlan */
    private static function normalizeMiles(mixed $miles, string $day, SportType $sport): float
    {
        if ($miles === null || $miles === '') {
            return 0.0;
        }

        if (! is_int($miles) && ! is_float($miles) && ! (is_string($miles) && is_numeric($miles))) {
            throw new InvalidPlan(sprintf('%s miles on %s must be a number.', $sport->value, $day));
        }

        $miles = (float) $miles;
        if (! is_finite($miles) || $miles < 0.0 || $miles > self::MAX_MILES) {
            throw new InvalidPlan(sprintf(
                '%s miles on %s must be between 0 and %d.',
                $sport->value,
                $day,
                (int) self::MAX_MILES,
            ));
        }

        return round($miles, 2);
    }
}

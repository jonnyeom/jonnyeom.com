<?php

declare(strict_types=1);

namespace App\Service\Strava;

use App\Entity\StravaWeeklyPlan;
use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\InvalidPlan;
use App\Repository\StravaWeeklyPlanRepository;
use App\Repository\StravaWeeklyStatRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use LogicException;

use function array_filter;
use function array_map;
use function count;
use function intdiv;
use function max;
use function min;
use function preg_match;
use function round;
use function sprintf;

/**
 * Reads and writes the weekly mileage plans of the allowed athlete, and puts them next to the
 * actual (Strava) mileage of the same weeks.
 *
 * @phpstan-type WeekPlanView array{
 *     weekStart: string,
 *     days: array<string, array<string, float>>,
 *     notes: string|null,
 *     actual: array{totalMiles: float, fiveWeekAverage: float}|null,
 * }
 */
class WeeklyPlanManager
{
    private const float METERS_PER_MILE = 1609.34;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StravaWeeklyPlanRepository $planRepository,
        private readonly StravaWeeklyStatRepository $statRepository,
        private readonly AthleteGuard $athleteGuard,
    ) {
    }

    /**
     * Parses a week start (Y-m-d), which must be a Monday.
     *
     * @throws InvalidPlan
     */
    public static function parseWeekStart(string $weekStart): DateTimeImmutable
    {
        // Checked first: createFromFormat() throws a ValueError on NUL bytes.
        $valid = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $weekStart) === 1;
        $date  = $valid ? DateTimeImmutable::createFromFormat('!Y-m-d', $weekStart) : false;
        if ($date === false || $date->format('Y-m-d') !== $weekStart) {
            throw new InvalidPlan(sprintf('Invalid week "%s", expected a date as YYYY-MM-DD.', $weekStart));
        }

        if ($date->format('D') !== 'Mon') {
            throw new InvalidPlan(sprintf('A week starts on a Monday, %s was given.', $date->format('l Y-m-d')));
        }

        return $date;
    }

    /**
     * The Monday of the week $date is in.
     *
     * @throws Exception
     */
    public static function weekStartOf(DateTimeImmutable $date): DateTimeImmutable
    {
        return $date->modify('monday this week')->setTime(0, 0);
    }

    /**
     * $weeks consecutive weeks from $from (a Monday), oldest first. Weeks without a plan are
     * included with an empty plan.
     *
     * @return list<WeekPlanView>
     */
    public function getWeeks(DateTimeImmutable $from, int $weeks): array
    {
        $athleteId  = $this->athleteGuard->getAllowedAthleteId();
        $weekStarts = [];
        for ($i = 0; $i < $weeks; $i++) {
            $weekStarts[] = $from->modify(sprintf('+%d weeks', $i));
        }

        // Without an allowed athlete there is nothing to read: every week is empty.
        $plans = $athleteId === null ? [] : $this->planRepository->findBetween(
            $athleteId,
            $from,
            $from->modify(sprintf('+%d weeks', $weeks - 1)),
        );
        $stats = $athleteId === null ? [] : $this->statRepository->findByAthleteAndWeeks(
            $athleteId,
            array_map(static fn (DateTimeImmutable $week): string => $week->format('Y-m-d'), $weekStarts),
        );

        $views = [];
        foreach ($weekStarts as $weekStart) {
            $key     = $weekStart->format('Y-m-d');
            $views[] = self::toView($weekStart, $plans[$key] ?? null, $stats[$key] ?? null);
        }

        return $views;
    }

    /**
     * Every week with data (a plan or stats), oldest first: from the first such week to the last planned
     * one, and at least the current week ($currentWeek, a Monday). Like getWeeks(), with the weeks
     * between them (also those without data).
     *
     * @return list<WeekPlanView>
     */
    public function getAllWeeks(DateTimeImmutable $currentWeek): array
    {
        $athleteId = $this->athleteGuard->getAllowedAthleteId();
        if ($athleteId === null) {
            return $this->getWeeks($currentWeek, 1);
        }

        $plans = $this->planRepository->findWeekRange($athleteId);
        $stats = $this->statRepository->findWeekRange($athleteId);
        $first = min(array_filter([$plans['first'], $stats['first'], $currentWeek]));
        $last  = max(array_filter([$plans['last'], $currentWeek]));

        return $this->getWeeks($first, intdiv((int) $first->diff($last)->days, 7) + 1);
    }

    /**
     * Creates or replaces the plan of a week. Saving an empty plan (no miles, no notes) removes it.
     *
     * @param array<mixed> $days
     *
     * @return WeekPlanView
     *
     * @throws InvalidPlan
     */
    public function save(DateTimeImmutable $weekStart, array $days, string|null $notes): array
    {
        $this->apply($weekStart, $days, $notes);
        $this->entityManager->flush();

        return $this->getWeeks($weekStart, 1)[0];
    }

    /**
     * Creates or replaces the plans of several weeks (CSV import, already validated). The single
     * flush writes all of them in one transaction.
     *
     * @param array<string, array{days: array<mixed>, notes: string|null}> $plans keyed by week start (Y-m-d)
     *
     * @return int the number of weeks saved
     *
     * @throws InvalidPlan
     */
    public function saveMany(array $plans): int
    {
        foreach ($plans as $weekStart => $plan) {
            $this->apply(new DateTimeImmutable((string) $weekStart), $plan['days'], $plan['notes']);
        }

        $this->entityManager->flush();

        return count($plans);
    }

    /**
     * Creates, updates or removes (when empty) the week's plan, without flushing.
     *
     * @param array<mixed> $days
     *
     * @throws InvalidPlan
     */
    private function apply(DateTimeImmutable $weekStart, array $days, string|null $notes): void
    {
        $athleteId = $this->athleteGuard->getAllowedAthleteId()
            ?? throw new LogicException('Plans can only be saved for an allowed athlete.');
        $plan      = $this->planRepository->findOneByAthleteAndWeek($athleteId, $weekStart);

        if (! $plan instanceof StravaWeeklyPlan) {
            $plan = new StravaWeeklyPlan($athleteId, $weekStart);
            $plan->update($days, $notes);
            if (! $plan->isEmpty()) {
                $this->entityManager->persist($plan);
            }

            return;
        }

        $plan->update($days, $notes);
        if (! $plan->isEmpty()) {
            return;
        }

        $this->entityManager->remove($plan);
    }

    /** @return WeekPlanView */
    private static function toView(DateTimeImmutable $weekStart, StravaWeeklyPlan|null $plan, StravaWeeklyStat|null $stat): array
    {
        return [
            'weekStart' => $weekStart->format('Y-m-d'),
            'days' => $plan?->getDays() ?? [],
            'notes' => $plan?->getNotes(),
            'actual' => $stat === null ? null : [
                'totalMiles' => $stat->getTotalMiles(),
                'fiveWeekAverage' => round($stat->getFiveWeekAverage() / self::METERS_PER_MILE, 1),
            ],
        ];
    }
}

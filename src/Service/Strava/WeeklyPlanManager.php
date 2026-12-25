<?php

declare(strict_types=1);

namespace App\Service\Strava;

use App\Entity\StravaWeeklyPlan;
use App\Entity\StravaWeeklyStat;
use App\Enum\SportType;
use App\Exception\Strava\InvalidPlan;
use App\Model\Strava\IsoWeek;
use App\Model\Strava\WeeklyStat;
use App\Repository\StravaWeeklyPlanRepository;
use App\Repository\StravaWeeklyStatRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Exception;

use function array_map;
use function array_slice;
use function array_sum;
use function count;
use function preg_match;
use function round;
use function sprintf;

/**
 * Reads and writes the weekly mileage plans of an athlete, and puts them next to the
 * actual (Strava) mileage of the same weeks.
 *
 * @phpstan-type WeekPlanView array{
 *     weekStart: string,
 *     days: array<string, array<string, float>>,
 *     notes: string|null,
 *     dayNotes: array<string, string>,
 *     name: string|null,
 *     dayNames: array<string, string>,
 *     actual: array{totalMiles: float, fiveWeekAverage: float}|null,
 *     plannedAverage: float|null,
 * }
 * @phpstan-type DoneWeekView array{
 *     year: int,
 *     week: int,
 *     weekStart: string,
 *     totalMiles: float|null,
 *     fiveWeekAverage: float|null,
 * }
 * @phpstan-type PlannedWeekView array{
 *     year: int,
 *     week: int,
 *     weekStart: string,
 *     plannedMiles: float,
 *     expectedFiveWeekAverage: float|null,
 * }
 * @phpstan-type ProgressView array{currentWeek: string, done: list<DoneWeekView>, planned: list<PlannedWeekView>}
 */
class WeeklyPlanManager
{
    /** Weeks of getProgress(): done before the current week, planned from it. */
    public const int PROGRESS_WEEKS = 4;

    /** The 5-week averages: of the week and the 4 before it. */
    private const int AVERAGE_WEEKS = 5;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StravaWeeklyPlanRepository $planRepository,
        private readonly StravaWeeklyStatRepository $statRepository,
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
     * Each with its planned 5-week average (`plannedAverage`): of the week's plan and the 4 weeks before
     * it, which count their actual miles once done (before $currentWeek, by default this week) and their
     * plan otherwise; null for a week without planned miles. Miles are run-equivalent, like the stats
     * (SportType::relativeDistance()). Calculated on each call, never stored: it changes with the plans
     * and stats of 5 weeks, and when a week is done.
     *
     * @return list<WeekPlanView>
     */
    public function getWeeks(
        int $athleteId,
        DateTimeImmutable $from,
        int $weeks,
        DateTimeImmutable|null $currentWeek = null,
    ): array {
        $currentWeek ??= self::weekStartOf(new DateTimeImmutable());
        // The weeks before $from too, for the averages.
        $first      = $from->modify(sprintf('-%d weeks', self::AVERAGE_WEEKS - 1));
        $weekStarts = [];
        for ($i = 0; $i < $weeks + self::AVERAGE_WEEKS - 1; $i++) {
            $weekStarts[] = $first->modify(sprintf('+%d weeks', $i));
        }

        $plans = $this->planRepository->findBetween($athleteId, $first, $weekStarts[count($weekStarts) - 1]);
        $stats = $this->statRepository->findByAthleteAndWeeks(
            $athleteId,
            array_map(static fn (DateTimeImmutable $week): string => $week->format('Y-m-d'), $weekStarts),
        );

        $views = [];
        // The miles each week counts in the averages of the weeks after it, oldest first.
        $counted = [];
        foreach ($weekStarts as $index => $weekStart) {
            $key          = $weekStart->format('Y-m-d');
            $plan         = $plans[$key] ?? null;
            $stat         = $stats[$key] ?? null;
            $plannedMiles = $plan === null ? 0.0 : self::plannedMiles($plan->getDays());
            $before       = array_slice($counted, -(self::AVERAGE_WEEKS - 1));
            $counted[]    = $weekStart < $currentWeek ? ($stat?->getTotalMiles() ?? 0.0) : $plannedMiles;
            if ($index < self::AVERAGE_WEEKS - 1) {
                continue;
            }

            $plannedAverage = $plannedMiles <= 0.0
                ? null
                : round((array_sum($before) + $plannedMiles) / self::AVERAGE_WEEKS, 1);
            $views[]        = self::toView($weekStart, $plan, $stat, $plannedAverage);
        }

        return $views;
    }

    /**
     * The PROGRESS_WEEKS weeks before $currentWeek (a Monday) with their actual miles and 5-week averages,
     * then $currentWeek and the weeks after it with their planned miles and expected 5-week averages
     * (getWeeks()' plannedAverage). Miles are run-equivalent, like the stats. Oldest first.
     *
     * @return ProgressView
     */
    public function getProgress(int $athleteId, DateTimeImmutable $currentWeek): array
    {
        $weeks = $this->getWeeks(
            $athleteId,
            $currentWeek->modify(sprintf('-%d weeks', self::PROGRESS_WEEKS)),
            2 * self::PROGRESS_WEEKS,
            $currentWeek,
        );

        $done    = [];
        $planned = [];
        foreach ($weeks as $index => $week) {
            $weekStart = new DateTimeImmutable($week['weekStart']);
            $isoWeek   = [
                'year' => IsoWeek::year($weekStart),
                'week' => IsoWeek::weekNumber($weekStart),
                'weekStart' => $week['weekStart'],
            ];

            if ($index < self::PROGRESS_WEEKS) {
                $done[] = $isoWeek + [
                    'totalMiles' => $week['actual']['totalMiles'] ?? null,
                    'fiveWeekAverage' => $week['actual']['fiveWeekAverage'] ?? null,
                ];

                continue;
            }

            $planned[] = $isoWeek + [
                'plannedMiles' => round(self::plannedMiles($week['days']), 1),
                'expectedFiveWeekAverage' => $week['plannedAverage'],
            ];
        }

        return ['currentWeek' => $currentWeek->format('Y-m-d'), 'done' => $done, 'planned' => $planned];
    }

    /**
     * Run-equivalent miles of a week's plan.
     *
     * @param array<string, array<string, float>> $days miles by day, then sport type
     */
    private static function plannedMiles(array $days): float
    {
        $miles = 0.0;
        foreach ($days as $sports) {
            foreach ($sports as $sport => $sportMiles) {
                $miles += SportType::from($sport)->relativeDistance($sportMiles);
            }
        }

        return $miles;
    }

    /**
     * Creates or replaces the plan of a week. Saving an empty plan (no miles, notes or names) removes it.
     *
     * @param array<mixed> $days
     * @param array<mixed> $dayNotes
     * @param array<mixed> $dayNames
     *
     * @return WeekPlanView
     *
     * @throws InvalidPlan
     */
    public function save(
        int $athleteId,
        DateTimeImmutable $weekStart,
        array $days,
        string|null $notes,
        array $dayNotes = [],
        string|null $name = null,
        array $dayNames = [],
    ): array {
        $this->apply($athleteId, $weekStart, $days, $notes, $dayNotes, ['name' => $name, 'dayNames' => $dayNames]);
        $this->entityManager->flush();

        return $this->getWeeks($athleteId, $weekStart, 1)[0];
    }

    /**
     * Creates or replaces the plans of several weeks (CSV import, already validated). The single
     * flush writes all of them in one transaction. The CSV has no names: the weeks keep theirs.
     *
     * @param array<string, array{days: array<mixed>, notes: string|null, dayNotes: array<mixed>}> $plans keyed by week start (Y-m-d)
     *
     * @return int the number of weeks saved
     *
     * @throws InvalidPlan
     */
    public function saveMany(int $athleteId, array $plans): int
    {
        foreach ($plans as $weekStart => $plan) {
            $this->apply($athleteId, new DateTimeImmutable((string) $weekStart), $plan['days'], $plan['notes'], $plan['dayNotes'], null);
        }

        $this->entityManager->flush();

        return count($plans);
    }

    /**
     * Creates, updates or removes (when empty) the week's plan, without flushing.
     *
     * @param array<mixed>                                          $days
     * @param array<mixed>                                          $dayNotes
     * @param array{name: string|null, dayNames: array<mixed>}|null $names    null keeps the plan's names
     *
     * @throws InvalidPlan
     */
    private function apply(
        int $athleteId,
        DateTimeImmutable $weekStart,
        array $days,
        string|null $notes,
        array $dayNotes,
        array|null $names,
    ): void {
        $plan    = $this->planRepository->findOneByAthleteAndWeek($athleteId, $weekStart);
        $names ??= ['name' => $plan?->getName(), 'dayNames' => $plan?->getDayNames() ?? []];

        if (! $plan instanceof StravaWeeklyPlan) {
            $plan = new StravaWeeklyPlan($athleteId, $weekStart);
            $plan->update($days, $notes, $dayNotes, $names['name'], $names['dayNames']);
            if (! $plan->isEmpty()) {
                $this->entityManager->persist($plan);
            }

            return;
        }

        $plan->update($days, $notes, $dayNotes, $names['name'], $names['dayNames']);
        if (! $plan->isEmpty()) {
            return;
        }

        $this->entityManager->remove($plan);
    }

    /** @return WeekPlanView */
    private static function toView(
        DateTimeImmutable $weekStart,
        StravaWeeklyPlan|null $plan,
        StravaWeeklyStat|null $stat,
        float|null $plannedAverage,
    ): array {
        return [
            'weekStart' => $weekStart->format('Y-m-d'),
            'days' => $plan?->getDays() ?? [],
            'notes' => $plan?->getNotes(),
            'dayNotes' => $plan?->getDayNotes() ?? [],
            'name' => $plan?->getName(),
            'dayNames' => $plan?->getDayNames() ?? [],
            'actual' => $stat === null ? null : [
                'totalMiles' => $stat->getTotalMiles(),
                'fiveWeekAverage' => round($stat->getFiveWeekAverage() / WeeklyStat::METERS_PER_MILE, 1),
            ],
            'plannedAverage' => $plannedAverage,
        ];
    }
}

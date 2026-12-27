<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\StravaDayPlan;
use App\Entity\StravaWeeklyPlan;
use App\Entity\StravaWeeklyStat;
use App\Enum\SportType;
use App\Exception\Strava\InvalidPlan;
use App\Model\Strava\IsoWeek;
use App\Repository\StravaWeeklyPlanRepository;
use App\Repository\StravaWeeklyStatRepository;
use App\Security\McpAthlete;
use App\Service\Strava\WeeklyPlanManager;
use DateTimeImmutable;
use InvalidArgumentException;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;

use function array_map;
use function array_merge;

/**
 * MCP tools to read and update the training plan of the athlete the access token is for, by ISO year,
 * ISO week number and day (Mon..Sun). Planned distances are miles of the sport itself (e.g. 20 miles of
 * biking). Reading needs the plan:read scope (security.yaml), updating plan:write too. The stats: StatTools.
 *
 * @phpstan-type DayPlanView array{day: string, date: string, name: string|null, sports: object, notes: string|null}
 * @phpstan-type WeekEdit array{
 *     days: array<mixed>,
 *     notes: string|null,
 *     dayNotes: array<mixed>,
 *     name: string|null,
 *     dayNames: array<mixed>,
 * }
 * @phpstan-import-type ProgressView from WeeklyPlanManager
 * @phpstan-import-type WeekPlanView from WeeklyPlanManager
 */
final readonly class PlanTools
{
    /** The miles of each sport, for the input schema of update-day-plan. */
    private const array SPORTS_SCHEMA = [
        SportType::Run->value => ['type' => 'number', 'minimum' => 0, 'maximum' => StravaDayPlan::MAX_MILES],
        SportType::Bike->value => ['type' => 'number', 'minimum' => 0, 'maximum' => StravaDayPlan::MAX_MILES],
        SportType::Swim->value => ['type' => 'number', 'minimum' => 0, 'maximum' => StravaDayPlan::MAX_MILES],
        SportType::Tennis->value => ['type' => 'number', 'minimum' => 0, 'maximum' => StravaDayPlan::MAX_MILES],
    ];

    /** One day's changes, for the input schema of update-week-plan: like update-day-plan's arguments. */
    private const array DAY_EDIT_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'sports' => [
                'type' => 'object',
                'description' => 'Planned miles by sport to set, e.g. {"Run": 6, "Bike": 0}: 0 removes the sport',
                'properties' => self::SPORTS_SCHEMA,
                'additionalProperties' => false,
            ],
            'name' => [
                'type' => 'string',
                'description' => 'The day\'s name, e.g. "FTP Ride 1hr & Legs"; an empty string removes it',
                'maxLength' => StravaDayPlan::MAX_NAME_LENGTH,
            ],
            'notes' => [
                'type' => 'string',
                'description' => 'The day\'s notes, e.g. the workout; an empty string removes them',
                'maxLength' => StravaDayPlan::MAX_NOTES_LENGTH,
            ],
        ],
        'additionalProperties' => false,
    ];

    public function __construct(
        private StravaWeeklyPlanRepository $planRepository,
        private StravaWeeklyStatRepository $statRepository,
        private Security $security,
        private WeeklyPlanManager $planManager,
        private ClockInterface|null $clock = null,
    ) {
    }

    /**
     * @return array{
     *     year: int,
     *     week: int,
     *     weekStart: string,
     *     name: string|null,
     *     notes: string|null,
     *     days: list<DayPlanView>,
     * }
     *
     * @throws ToolCallException
     */
    #[McpTool(
        name: 'get-week-plan',
        description: 'The training plan of an ISO week: the week\'s name (e.g. "FTP build phase 1 week 4") and '
            . 'notes and, for each day Mon..Sun, the day\'s name (e.g. "FTP Ride 1hr & Legs"), planned miles by '
            . 'sport (Run, Bike, Swim, Tennis; miles of the sport itself) and notes.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function getWeekPlan(
        #[Schema(description: 'ISO year, e.g. 2026', minimum: 2000, maximum: 2100)]
        int $year,
        #[Schema(description: 'ISO week number, 1-53', minimum: 1, maximum: 53)]
        int $week,
    ): array {
        $monday         = self::date($year, $week, 'Mon');
        $today          = $this->today();
        $todayKey       = $today->format('Y-m-d');
        $mondayKey      = $monday->format('Y-m-d');
        $currentWeekKey = IsoWeek::weekStartOf($today)->format('Y-m-d');
        $athleteId      = $this->athleteId();

        // Past weeks use stats; current week uses stats for previous days and plan from today onward;
        // future weeks use the plan.
        $plan = $mondayKey >= $currentWeekKey
            ? $this->planRepository->findOneByAthleteAndIsoWeek($athleteId, $year, $week)
            : null;
        $stat = $mondayKey < $todayKey
            ? $this->statRepository->findOneByAthleteAndIsoWeek($athleteId, $year, $week)
            : null;

        return [
            'year' => $year,
            'week' => $week,
            'weekStart' => $mondayKey,
            'name' => $plan?->getName(),
            'notes' => $plan?->getNotes(),
            'days' => array_map(
                static fn (string $day): array => self::date($year, $week, $day)->format('Y-m-d') < $todayKey
                    ? self::statDayView($stat, $year, $week, $day)
                    : self::dayView($plan, $year, $week, $day),
                IsoWeek::DAYS,
            ),
        ];
    }

    /**
     * @return array{
     *     year: int,
     *     week: int,
     *     day: string,
     *     date: string,
     *     name: string|null,
     *     sports: object,
     *     notes: string|null,
     * }
     *
     * @throws ToolCallException
     */
    #[McpTool(
        name: 'get-day-plan',
        description: 'The training plan of one day of an ISO week: the day\'s name (e.g. "FTP Ride 1hr & Legs"), '
            . 'planned miles by sport (Run, Bike, Swim, Tennis; miles of the sport itself) and notes, e.g. the '
            . 'workout.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function getDayPlan(
        #[Schema(description: 'ISO year, e.g. 2026', minimum: 2000, maximum: 2100)]
        int $year,
        #[Schema(description: 'ISO week number, 1-53', minimum: 1, maximum: 53)]
        int $week,
        #[Schema(description: 'Day of the week', enum: IsoWeek::DAYS)]
        string $day,
    ): array {
        self::date($year, $week, $day);
        $plan = $this->planRepository->findOneByAthleteAndIsoWeek($this->athleteId(), $year, $week);

        return ['year' => $year, 'week' => $week] + self::dayView($plan, $year, $week, $day);
    }

    /**
     * @return ProgressView
     *
     * @throws ToolCallException
     */
    #[McpTool(
        name: 'get-progress',
        description: 'Training progress around the current week, oldest first. done: the 4 weeks before the '
            . 'current one with their actual total miles and 5-week averages (null when not loaded from '
            . 'Strava). planned: the current week and the 3 after it with their planned total miles and '
            . 'expected 5-week averages (of the week\'s plan and the 4 weeks before it: actual miles once done, '
            . 'planned miles otherwise; null when nothing is planned that week). Totals are run-equivalent '
            . 'miles: bike miles / 3.5, swim x 4, tennis x 2.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function getProgress(): array
    {
        return $this->planManager->getProgress(
            $this->athleteId(),
            IsoWeek::weekStartOf($this->today()),
        );
    }

    /**
     * @param array<string, mixed>|null $sports
     *
     * @return array{
     *     year: int,
     *     week: int,
     *     day: string,
     *     date: string,
     *     name: string|null,
     *     sports: object,
     *     notes: string|null,
     * }
     *
     * @throws ToolCallException
     */
    #[McpTool(
        name: 'update-day-plan',
        description: 'Updates the training plan of one day of an ISO week and returns the day as saved. '
            . 'sports sets the planned miles of the sports given (miles of the sport itself): a sport not '
            . 'planned yet is added, a planned one changed, 0 removes it; sports left out stay as they are. '
            . 'name and notes replace the day\'s name (e.g. "FTP Ride 1hr & Legs") and notes (e.g. the workout); '
            . 'an empty string removes them, left out they stay. The rest of the week is unchanged.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true),
    )]
    public function updateDayPlan(
        #[Schema(description: 'ISO year, e.g. 2026', minimum: 2000, maximum: 2100)]
        int $year,
        #[Schema(description: 'ISO week number, 1-53', minimum: 1, maximum: 53)]
        int $week,
        #[Schema(description: 'Day of the week', enum: IsoWeek::DAYS)]
        string $day,
        #[Schema(definition: [
            'type' => 'object',
            'description' => 'Planned miles by sport to set, e.g. {"Run": 6, "Bike": 0}: 0 removes the sport',
            'properties' => self::SPORTS_SCHEMA,
            'additionalProperties' => false,
        ])]
        array|null $sports = null,
        #[Schema(
            description: 'The day\'s notes, e.g. the workout; an empty string removes them',
            maxLength: StravaDayPlan::MAX_NOTES_LENGTH,
        )]
        string|null $notes = null,
        #[Schema(
            description: 'The day\'s name, e.g. "FTP Ride 1hr & Legs"; an empty string removes it',
            maxLength: StravaDayPlan::MAX_NAME_LENGTH,
        )]
        string|null $name = null,
    ): array {
        self::date($year, $week, $day);
        $saved = $this->editWeek(
            $year,
            $week,
            static fn (array $edit): array => self::editDay($edit, $day, $sports, $notes, $name),
        );

        return ['year' => $year, 'week' => $week] + self::savedDayView($saved, $year, $week, $day);
    }

    /**
     * @param array<mixed>|null $days
     *
     * @return array{
     *     year: int,
     *     week: int,
     *     weekStart: string,
     *     name: string|null,
     *     notes: string|null,
     *     days: list<DayPlanView>,
     * }
     *
     * @throws ToolCallException
     */
    #[McpTool(
        name: 'update-week-plan',
        description: 'Updates an ISO week\'s training plan in one call and returns the whole week as saved. '
            . 'name (e.g. "FTP build phase 1 week 4") and notes replace the week\'s; an empty string removes '
            . 'one, left out it stays. days changes several days at once, keyed by day (Mon..Sun), each like '
            . 'update-day-plan: sports sets the planned miles of the sports given (miles of the sport itself; 0 '
            . 'removes one, sports left out stay), name and notes replace the day\'s (an empty string removes '
            . 'them). Days left out are unchanged.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true),
    )]
    public function updateWeekPlan(
        #[Schema(description: 'ISO year, e.g. 2026', minimum: 2000, maximum: 2100)]
        int $year,
        #[Schema(description: 'ISO week number, 1-53', minimum: 1, maximum: 53)]
        int $week,
        #[Schema(
            description: 'The week\'s name, e.g. "FTP build phase 1 week 4"; an empty string removes it',
            maxLength: StravaWeeklyPlan::MAX_NAME_LENGTH,
        )]
        string|null $name = null,
        #[Schema(
            description: 'The week\'s notes; an empty string removes them',
            maxLength: StravaWeeklyPlan::MAX_NOTES_LENGTH,
        )]
        string|null $notes = null,
        #[Schema(definition: [
            'type' => 'object',
            'description' => 'Changes by day, e.g. {"Mon": {"sports": {"Run": 5}, "name": "Easy run"}, '
                . '"Tue": {"sports": {"Bike": 20}}}',
            'properties' => [
                'Mon' => self::DAY_EDIT_SCHEMA,
                'Tue' => self::DAY_EDIT_SCHEMA,
                'Wed' => self::DAY_EDIT_SCHEMA,
                'Thu' => self::DAY_EDIT_SCHEMA,
                'Fri' => self::DAY_EDIT_SCHEMA,
                'Sat' => self::DAY_EDIT_SCHEMA,
                'Sun' => self::DAY_EDIT_SCHEMA,
            ],
            'additionalProperties' => false,
        ])]
        array|null $days = null,
    ): array {
        // The input schema is validated first: only days Mon..Sun, each with the types above.
        $saved = $this->editWeek($year, $week, static function (array $edit) use ($name, $notes, $days): array {
            $edit['name']  = $name ?? $edit['name'];
            $edit['notes'] = $notes ?? $edit['notes'];
            foreach ($days ?? [] as $day => $dayEdit) {
                $edit = self::editDay(
                    $edit,
                    (string) $day,
                    $dayEdit['sports'] ?? null,
                    $dayEdit['notes'] ?? null,
                    $dayEdit['name'] ?? null,
                );
            }

            return $edit;
        });

        return [
            'year' => $year,
            'week' => $week,
            'weekStart' => $saved['weekStart'],
            'name' => $saved['name'],
            'notes' => $saved['notes'],
            'days' => array_map(
                static fn (string $day): array => self::savedDayView($saved, $year, $week, $day),
                IsoWeek::DAYS,
            ),
        ];
    }

    /**
     * A day of the week as saved, like dayView().
     *
     * @param WeekPlanView $saved
     *
     * @return DayPlanView
     */
    private static function savedDayView(array $saved, int $year, int $week, string $day): array
    {
        return [
            'day' => $day,
            'date' => self::date($year, $week, $day)->format('Y-m-d'),
            'name' => $saved['dayNames'][$day] ?? null,
            'sports' => (object) ($saved['days'][$day] ?? []),
            'notes' => $saved['dayNotes'][$day] ?? null,
        ];
    }

    /**
     * One day's changes: the sports given are set (0 removes one), the others stay; a name or notes
     * given replace the day's.
     *
     * @param WeekEdit          $edit
     * @param array<mixed>|null $sports
     *
     * @return WeekEdit
     */
    private static function editDay(
        array $edit,
        string $day,
        array|null $sports,
        string|null $notes,
        string|null $name,
    ): array {
        if ($sports !== null) {
            $edit['days'][$day] = array_merge($edit['days'][$day] ?? [], $sports);
        }

        if ($notes !== null) {
            $edit['dayNotes'][$day] = $notes;
        }

        if ($name !== null) {
            $edit['dayNames'][$day] = $name;
        }

        return $edit;
    }

    /**
     * Changes the week's plan as it is and saves it (saving replaces the whole week), for the athlete of
     * the token, which needs the plan:write scope.
     *
     * @param callable(WeekEdit): WeekEdit $change
     *
     * @return WeekPlanView the week as saved
     *
     * @throws ToolCallException
     */
    private function editWeek(int $year, int $week, callable $change): array
    {
        if (! $this->security->isGranted('OAUTH2_SCOPE(plan:write)')) {
            throw new ToolCallException('Updating the plan needs the plan:write scope.');
        }

        $monday    = self::date($year, $week, 'Mon');
        $athleteId = $this->athleteId();
        $plan      = $this->planRepository->findOneByAthleteAndIsoWeek($athleteId, $year, $week);
        $edit      = $change([
            'days' => $plan?->getDays() ?? [],
            'notes' => $plan?->getNotes(),
            'dayNotes' => $plan?->getDayNotes() ?? [],
            'name' => $plan?->getName(),
            'dayNames' => $plan?->getDayNames() ?? [],
        ]);

        try {
            return $this->planManager->save(
                $athleteId,
                $monday,
                $edit['days'],
                $edit['notes'],
                $edit['dayNotes'],
                $edit['name'],
                $edit['dayNames'],
            );
        } catch (InvalidPlan $e) {
            throw new ToolCallException($e->getMessage(), 0, $e);
        }
    }

    /** @return DayPlanView */
    private static function statDayView(StravaWeeklyStat|null $stat, int $year, int $week, string $day): array
    {
        $dayStat = $stat?->getDayStat($day);

        return [
            'day' => $day,
            'date' => self::date($year, $week, $day)->format('Y-m-d'),
            'name' => null,
            // miles by sport, e.g. {"Bike": 20}: an object even when empty
            'sports' => (object) ($dayStat?->getSports() ?? []),
            'notes' => null,
        ];
    }

    /** @return DayPlanView */
    private static function dayView(StravaWeeklyPlan|null $plan, int $year, int $week, string $day): array
    {
        $dayPlan = $plan?->getDayPlan($day);

        return [
            'day' => $day,
            'date' => self::date($year, $week, $day)->format('Y-m-d'),
            'name' => $dayPlan?->getName(),
            // miles by sport, e.g. {"Bike": 20}: an object even when empty
            'sports' => (object) ($dayPlan?->getSports() ?? []),
            'notes' => $dayPlan?->getNotes(),
        ];
    }

    private function today(): DateTimeImmutable
    {
        return ($this->clock?->now() ?? new DateTimeImmutable())->setTime(0, 0);
    }

    /** @throws ToolCallException for an unknown day or a week the year doesn't have. */
    private static function date(int $year, int $week, string $day): DateTimeImmutable
    {
        try {
            return IsoWeek::date($year, $week, $day);
        } catch (InvalidArgumentException $e) {
            throw new ToolCallException($e->getMessage(), 0, $e);
        }
    }

    /**
     * The athlete of this request's access token, never of the MCP session: the bundle doesn't bind
     * sessions to a user, so a session ID reused with another token only ever reads that token's athlete.
     */
    private function athleteId(): int
    {
        $user = $this->security->getUser();
        if (! $user instanceof McpAthlete) {
            throw new ToolCallException('Not authenticated as an athlete.');
        }

        return $user->getAthleteId();
    }
}

<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\StravaWeeklyPlan;
use App\Model\Strava\IsoWeek;
use App\Repository\StravaWeeklyPlanRepository;
use App\Security\McpAthlete;
use DateTimeImmutable;
use InvalidArgumentException;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;

use function array_map;

/**
 * MCP tools to read the training plan of the athlete the access token is for, by ISO year, ISO week
 * number and day (Mon..Sun). Planned distances are miles of the sport itself (e.g. 20 miles of biking).
 *
 * @phpstan-type DayPlanView array{day: string, date: string, sports: object, notes: string|null}
 */
final readonly class PlanTools
{
    public function __construct(
        private StravaWeeklyPlanRepository $planRepository,
        private Security $security,
    ) {
    }

    /**
     * @return array{year: int, week: int, weekStart: string, notes: string|null, days: list<DayPlanView>}
     *
     * @throws ToolCallException
     */
    #[McpTool(
        name: 'get-week-plan',
        description: 'The training plan of an ISO week: the week\'s notes and, for each day Mon..Sun, '
            . 'the planned miles by sport (Run, Bike, Swim, Tennis; miles of the sport itself) and the day\'s notes.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function getWeekPlan(
        #[Schema(description: 'ISO year, e.g. 2026', minimum: 2000, maximum: 2100)]
        int $year,
        #[Schema(description: 'ISO week number, 1-53', minimum: 1, maximum: 53)]
        int $week,
    ): array {
        $monday = self::date($year, $week, 'Mon');
        $plan   = $this->planRepository->findOneByAthleteAndIsoWeek($this->athleteId(), $year, $week);

        return [
            'year' => $year,
            'week' => $week,
            'weekStart' => $monday->format('Y-m-d'),
            'notes' => $plan?->getNotes(),
            'days' => array_map(fn (string $day): array => $this->dayView($plan, $year, $week, $day), IsoWeek::DAYS),
        ];
    }

    /**
     * @return array{year: int, week: int, day: string, date: string, sports: object, notes: string|null}
     *
     * @throws ToolCallException
     */
    #[McpTool(
        name: 'get-day-plan',
        description: 'The training plan of one day of an ISO week: the planned miles by sport '
            . '(Run, Bike, Swim, Tennis; miles of the sport itself) and the day\'s notes, e.g. the workout.',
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

        return ['year' => $year, 'week' => $week] + $this->dayView($plan, $year, $week, $day);
    }

    /** @return DayPlanView */
    private function dayView(StravaWeeklyPlan|null $plan, int $year, int $week, string $day): array
    {
        $dayPlan = $plan?->getDayPlan($day);

        return [
            'day' => $day,
            'date' => self::date($year, $week, $day)->format('Y-m-d'),
            // miles by sport, e.g. {"Bike": 20}: an object even when empty
            'sports' => (object) ($dayPlan?->getSports() ?? []),
            'notes' => $dayPlan?->getNotes(),
        ];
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

<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Entity\StravaActivity;
use App\Entity\StravaWeeklyStat;
use App\Enum\SportType;
use App\Model\Strava\IsoWeek;
use App\Repository\StravaWeeklyStatRepository;
use App\Security\McpAthlete;
use DateTimeImmutable;
use InvalidArgumentException;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Bundle\SecurityBundle\Security;

use function array_map;
use function round;

/**
 * MCP tools to read what the athlete of the access token did (their Strava stats) by ISO year, ISO week
 * number and day (Mon..Sun), the counterpart of PlanTools. Needs the stats:read scope, on top of the
 * plan:read every MCP request needs (security.yaml).
 *
 * @phpstan-type ActivityView array{sportType: string, sport: string|null, miles: float, start: string}
 * @phpstan-type DayStatView array{
 *     day: string,
 *     date: string,
 *     totalMiles: float,
 *     sports: object,
 *     activities: list<ActivityView>,
 * }
 */
final readonly class StatTools
{
    public function __construct(
        private StravaWeeklyStatRepository $statRepository,
        private Security $security,
    ) {
    }

    /**
     * @return array{
     *     year: int,
     *     week: int,
     *     weekStart: string,
     *     loaded: bool,
     *     totalMiles: float|null,
     *     fiveWeekAverage: float|null,
     *     days: list<DayStatView>,
     * }
     *
     * @throws ToolCallException
     */
    #[McpTool(
        name: 'get-week-stats',
        description: 'What was done in an ISO week, from Strava: the week\'s total miles and 5-week average '
            . '(run-equivalent miles: bike miles / 3.5, swim x 4, tennis x 2; null when the week isn\'t loaded '
            . 'from Strava) and, for each day Mon..Sun, its total run-equivalent miles, miles by sport (Run, '
            . 'Bike, Swim, Tennis; miles of the sport itself) and activities. Activities that don\'t count '
            . 'towards the miles (e.g. walks) are listed with a null sport.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function getWeekStats(
        #[Schema(description: 'ISO year, e.g. 2026', minimum: 2000, maximum: 2100)]
        int $year,
        #[Schema(description: 'ISO week number, 1-53', minimum: 1, maximum: 53)]
        int $week,
    ): array {
        $monday = self::date($year, $week, 'Mon');
        $stat   = $this->findStat($year, $week);

        return [
            'year' => $year,
            'week' => $week,
            'weekStart' => $monday->format('Y-m-d'),
            'loaded' => $stat !== null,
            'totalMiles' => $stat?->getTotalMiles(),
            'fiveWeekAverage' => $stat?->getFiveWeekAverageMiles(),
            'days' => array_map(
                static fn (string $day): array => self::dayView($stat, $year, $week, $day),
                IsoWeek::DAYS,
            ),
        ];
    }

    /**
     * @return array{
     *     year: int,
     *     week: int,
     *     loaded: bool,
     *     day: string,
     *     date: string,
     *     totalMiles: float,
     *     sports: object,
     *     activities: list<ActivityView>,
     * }
     *
     * @throws ToolCallException
     */
    #[McpTool(
        name: 'get-day-stats',
        description: 'What was done on one day of an ISO week, from Strava: the day\'s total run-equivalent '
            . 'miles (bike miles / 3.5, swim x 4, tennis x 2), miles by sport (Run, Bike, Swim, Tennis; miles '
            . 'of the sport itself) and activities. loaded is false when the week isn\'t loaded from Strava.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function getDayStats(
        #[Schema(description: 'ISO year, e.g. 2026', minimum: 2000, maximum: 2100)]
        int $year,
        #[Schema(description: 'ISO week number, 1-53', minimum: 1, maximum: 53)]
        int $week,
        #[Schema(description: 'Day of the week', enum: IsoWeek::DAYS)]
        string $day,
    ): array {
        self::date($year, $week, $day);
        $stat = $this->findStat($year, $week);

        $view = self::dayView($stat, $year, $week, $day);

        return ['year' => $year, 'week' => $week, 'loaded' => $stat !== null] + $view;
    }

    /** @throws ToolCallException without the stats:read scope. */
    private function findStat(int $year, int $week): StravaWeeklyStat|null
    {
        if (! $this->security->isGranted('OAUTH2_SCOPE(stats:read)')) {
            throw new ToolCallException('Reading the stats needs the stats:read scope.');
        }

        return $this->statRepository->findOneByAthleteAndIsoWeek($this->athleteId(), $year, $week);
    }

    /** @return DayStatView */
    private static function dayView(StravaWeeklyStat|null $stat, int $year, int $week, string $day): array
    {
        $dayStat = $stat?->getDayStat($day);
        $sports  = $dayStat?->getSports() ?? [];

        return [
            'day' => $day,
            'date' => self::date($year, $week, $day)->format('Y-m-d'),
            'totalMiles' => self::totalMiles($sports),
            // miles by sport, e.g. {"Bike": 20.4}: an object even when empty
            'sports' => (object) $sports,
            'activities' => array_map(
                static fn (StravaActivity $activity): array => [
                    // Strava's, e.g. "VirtualRide"
                    'sportType' => $activity->getStravaSportType(),
                    // what it counts as, e.g. "Bike"; null when it doesn't count
                    'sport' => $activity->getSport()?->value,
                    'miles' => round($activity->getMiles(), 2),
                    'start' => $activity->getStartDateLocal()->format('Y-m-d\TH:i'),
                ],
                $dayStat?->getActivities() ?? [],
            ),
        ];
    }

    /**
     * Run-equivalent miles of a day's miles by sport.
     *
     * @param array<string, float> $sports
     */
    private static function totalMiles(array $sports): float
    {
        $miles = 0.0;
        foreach ($sports as $sport => $sportMiles) {
            $miles += SportType::from($sport)->relativeDistance($sportMiles);
        }

        return round($miles, 1);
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

    /** The athlete of this request's access token, like PlanTools::athleteId(). */
    private function athleteId(): int
    {
        $user = $this->security->getUser();
        if (! $user instanceof McpAthlete) {
            throw new ToolCallException('Not authenticated as an athlete.');
        }

        return $user->getAthleteId();
    }
}

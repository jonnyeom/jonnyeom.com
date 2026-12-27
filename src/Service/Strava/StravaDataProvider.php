<?php

declare(strict_types=1);

namespace App\Service\Strava;

use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\AccessTokenMissing;
use App\Model\Strava\WeeklyStat;
use App\Repository\StravaWeeklyStatRepository;
use DateTime;
use DateTimeImmutable;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;

use function array_key_exists;
use function array_map;
use function array_merge;
use function array_reverse;
use function array_slice;
use function array_values;
use function count;
use function date;
use function min;
use function sprintf;
use function strtotime;

/**
 * Loads an athlete's weekly stats from Strava and stores them. The pages read the stored weeks
 * (StravaWeeklyStatRepository); Strava is only called to:
 * - refresh the latest week(s): refresh() (Refresh button, app:strava:refresh-stats command);
 * - reload the last RESET_MONTHS months: reset() (Reset button);
 * - load the weeks before the oldest stored one: loadOlderWeeks() ("Load more" past the stored weeks).
 *
 * The callers say which athlete: the session of the browser (WeeklyStatsTable) or the allowlist (commands).
 * WeeklyStat is the DTO the activities are grouped and totalled in before WeeklyStatRecorder stores them.
 */
class StravaDataProvider
{
    /** Strava's maximum page size for GET /athlete/activities. */
    private const int ACTIVITIES_PER_PAGE = 200;

    /** Previous weeks needed for the 5-week average. */
    private const int HISTORY_WEEKS = 4;

    private const int DAY = 86400;

    /** Months Reset loads; older weeks load on demand with loadOlderWeeks(). */
    private const int RESET_MONTHS = 4;

    public function __construct(
        private readonly ClientProvider $clientProvider,
        private readonly WeeklyStatRecorder $weeklyStatRecorder,
        private readonly StravaWeeklyStatRepository $weeklyStatRepository,
        private readonly StravaTokenManager $tokenManager,
    ) {
    }

    /**
     * Refreshes the latest week(s) from Strava: the Refresh button and the app:strava:refresh-stats command.
     *
     * @return array<int, WeeklyStat> the refreshed weeks, newest first
     *
     * @throws AccessTokenMissing When no token is stored (the athlete has to connect at /strava first).
     * @throws IdentityProviderException
     */
    public function refresh(int $athleteId): array
    {
        return $this->refreshLatestWeeks($athleteId, $this->tokenManager->getValidToken($athleteId));
    }

    /**
     * Reset button: deletes the stored weeks and reloads the last RESET_MONTHS months from Strava.
     *
     * @return array<int, WeeklyStat> all stored weeks, newest first
     *
     * @throws AccessTokenMissing
     * @throws IdentityProviderException
     */
    public function reset(int $athleteId): array
    {
        return $this->reloadRecentWeeks($athleteId, $this->tokenManager->getValidToken($athleteId));
    }

    /**
     * "Load more" past the stored weeks: loads the $count weeks before the oldest stored week from
     * Strava and stores them. Nothing stored yet: loads the last RESET_MONTHS months instead.
     *
     * @return array<int, WeeklyStat> the loaded weeks, newest first
     *
     * @throws AccessTokenMissing
     * @throws IdentityProviderException
     */
    public function loadOlderWeeks(int $athleteId, int $count): array
    {
        $accessToken = $this->tokenManager->getValidToken($athleteId);

        $oldestStored = $this->weeklyStatRepository->findOldestForAthlete($athleteId);
        if (! $oldestStored instanceof StravaWeeklyStat) {
            return $this->reloadRecentWeeks($athleteId, $accessToken);
        }

        $lastMonday  = $oldestStored->getWeekStart()->modify('-1 week');
        $firstMonday = $lastMonday->modify(sprintf('-%d weeks', $count - 1));
        $weeklyStats = $this->fetchWeeks($firstMonday, $lastMonday, $accessToken);
        $this->weeklyStatRecorder->record($athleteId, $weeklyStats);

        return $weeklyStats;
    }

    /**
     * Recalculates the stored weeks of an athlete from their stored activities, e.g. after a
     * change of SportType::relativeDistance(), for the app:strava:recalculate-stats command. Never
     * calls Strava.
     *
     * @return array<int, WeeklyStat> all stored weeks, newest first
     */
    public function recalculateStoredStats(int $athleteId): array
    {
        // Every week since the last Reset is stored (also the weeks without). The weeks before the oldest
        // aren't, so the oldest HISTORY_WEEKS weeks' 5-week averages use fewer weeks until the next Reset.
        $weeklyStats = array_map(
            static fn (StravaWeeklyStat $stat): WeeklyStat => $stat->toWeeklyStat(),
            $this->weeklyStatRepository->findAllForAthlete($athleteId),
        );
        self::calculateWeeklyMetrics($weeklyStats);
        $this->weeklyStatRecorder->record($athleteId, $weeklyStats);

        return array_reverse($weeklyStats);
    }

    /**
     * The 5-week average of each week: of the week and the (up to) 4 before it in $weeklyStats, oldest first.
     *
     * @param WeeklyStat[] $weeklyStats
     */
    private static function calculateWeeklyMetrics(array $weeklyStats): void
    {
        $dekeyedWeeklyStats = array_values($weeklyStats);
        foreach ($dekeyedWeeklyStats as $index => $weeklyStat) {
            $weeksAvailable = min($index, 4) + 1;

            $fiveWeekTotal = 0;
            for ($week = 0; $week < $weeksAvailable; $week++) {
                $fiveWeekTotal += $dekeyedWeeklyStats[$index - $week]->getTotalDistance() / $weeksAvailable;
            }

            $weeklyStat->setFiveWeekAverage($fiveWeekTotal);
        }
    }

    /**
     * Refreshes every week from the latest stored week up to this week: usually just this week,
     * but also any week that ended since the last refresh (e.g. a Sunday run before a Monday
     * refresh). The 5-week averages use the stored weeks before them.
     *
     * Nothing stored yet: loads the last RESET_MONTHS months instead.
     *
     * @return array<int, WeeklyStat> the refreshed weeks, newest first
     *
     * @throws IdentityProviderException
     */
    private function refreshLatestWeeks(int $athleteId, AccessToken $accessToken): array
    {
        $latestStored = $this->weeklyStatRepository->findLatestForAthlete($athleteId, 1)[0] ?? null;
        if (! $latestStored instanceof StravaWeeklyStat) {
            return $this->reloadRecentWeeks($athleteId, $accessToken);
        }

        $firstMonday = $latestStored->getWeekStart();

        // Strava's "after" is exclusive, so start one second before that Monday.
        $activities = $this->fetchActivities((string) ($this->toTimestamp($firstMonday) - 1), $accessToken);

        $history = array_map(
            static fn (StravaWeeklyStat $stat): WeeklyStat => $stat->toWeeklyStat(),
            array_reverse($this->weeklyStatRepository->findBeforeWeek($athleteId, $firstMonday, self::HISTORY_WEEKS)),
        );

        $weeklyStats = $this->calculateWeeklyStats($activities, $firstMonday, $this->mondayOf('now'), $history);

        // The database is what the page shows, so a failed save must surface here.
        $this->weeklyStatRecorder->record($athleteId, $weeklyStats);

        return $weeklyStats;
    }

    /**
     * Fetches the last RESET_MONTHS months from Strava and replaces every stored week.
     *
     * @return array<int, WeeklyStat> all weeks, newest first
     *
     * @throws IdentityProviderException
     */
    private function reloadRecentWeeks(int $athleteId, AccessToken $accessToken): array
    {
        $weeklyStats = $this->fetchWeeks(
            $this->mondayOf(sprintf('-%d months', self::RESET_MONTHS)),
            $this->mondayOf('now'),
            $accessToken,
        );

        $this->weeklyStatRecorder->replaceAll($athleteId, $weeklyStats);

        return $weeklyStats;
    }

    /**
     * Fetches the weeks from $firstMonday to $lastMonday from Strava. The HISTORY_WEEKS weeks before
     * $firstMonday are fetched too, for the 5-week averages, but not returned.
     *
     * @return array<int, WeeklyStat> the weeks from $firstMonday to $lastMonday, newest first
     *
     * @throws IdentityProviderException
     */
    private function fetchWeeks(
        DateTimeImmutable $firstMonday,
        DateTimeImmutable $lastMonday,
        AccessToken $accessToken,
    ): array {
        $historyMonday = $firstMonday->modify(sprintf('-%d weeks', self::HISTORY_WEEKS));

        // Strava filters on the UTC start time, the weeks on the local one: a day more on both sides, so the
        // first Monday and the last Sunday are complete in any timezone. Activities outside the weeks are
        // left out by calculateWeeklyStats().
        $activities = $this->fetchActivities(
            (string) ($this->toTimestamp($historyMonday) - self::DAY),
            $accessToken,
            (string) ($this->toTimestamp($lastMonday->modify('+1 week')) + self::DAY),
        );

        $weeklyStats = $this->calculateWeeklyStats($activities, $historyMonday, $lastMonday, []);

        // Newest first: the history weeks are the last HISTORY_WEEKS.
        return array_slice($weeklyStats, 0, count($weeklyStats) - self::HISTORY_WEEKS);
    }

    /**
     * Groups the activities into every week from $firstMonday to $lastMonday (weeks without
     * activities included) and calculates the metrics. $history holds the stored weeks right
     * before $firstMonday (oldest first) and is only used for the 5-week averages.
     *
     * @param array<int, mixed> $activities
     * @param WeeklyStat[]      $history
     *
     * @return array<int, WeeklyStat> the weeks from $firstMonday to $lastMonday, newest first
     */
    private function calculateWeeklyStats(
        array $activities,
        DateTimeImmutable $firstMonday,
        DateTimeImmutable $lastMonday,
        array $history,
    ): array {
        $weeklyStats = [];
        $monday      = $firstMonday;
        while ($monday <= $lastMonday) {
            $weeklyStats[$monday->format('o.W')] = new WeeklyStat($monday->format('Y-m-d'));
            $monday                              = $monday->modify('+1 week');
        }

        foreach ($activities as $item) {
            $weekKey = (new DateTime($item['start_date_local']))->format('o.W');
            if (! array_key_exists($weekKey, $weeklyStats)) {
                continue;
            }

            $weeklyStats[$weekKey]->addStravaActivity($item);
        }

        $weeklyStats = array_values($weeklyStats);

        self::calculateWeeklyMetrics(array_merge($history, $weeklyStats));

        return array_reverse($weeklyStats);
    }

    private function mondayOf(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable(date('Y-m-d', (int) strtotime('monday this week', (int) strtotime($date))));
    }

    private function toTimestamp(DateTimeImmutable $date): int
    {
        // Week starts are stored as dates; interpret them in the default timezone, like the weeks.
        return (int) strtotime($date->format('Y-m-d'));
    }

    /**
     * Fetches all activities after the given Unix timestamp (and before $before, if given), following
     * Strava's pagination.
     *
     * @return array<int, mixed>
     *
     * @throws IdentityProviderException
     */
    private function fetchActivities(string $after, AccessToken $accessToken, string|null $before = null): array
    {
        $apiClient = $this->clientProvider->getAPIClient($accessToken->getToken());

        $page       = 1;
        $activities = [];
        do {
            $response   = $apiClient->getAthleteActivities($before, $after, $page, self::ACTIVITIES_PER_PAGE);
            $activities = array_merge($activities, $response);
            $page++;
        } while (count($response) === self::ACTIVITIES_PER_PAGE);

        return $activities;
    }
}

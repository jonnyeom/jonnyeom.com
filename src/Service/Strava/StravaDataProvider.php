<?php

declare(strict_types=1);

namespace App\Service\Strava;

use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\AccessTokenMissing;
use App\Model\Strava\IsoWeek;
use App\Model\Strava\StravaActivityData;
use App\Repository\StravaWeeklyStatRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;

use function array_map;
use function array_merge;
use function array_reverse;
use function array_values;
use function count;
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
        private readonly EntityManagerInterface $entityManager,
        private readonly StravaWeeklyStatRepository $weeklyStatRepository,
        private readonly StravaTokenManager $tokenManager,
    ) {
    }

    /**
     * Refreshes the latest week(s) from Strava: the Refresh button and the app:strava:refresh-stats command.
     *
     * @return list<StravaWeeklyStat> the refreshed weeks, newest first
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
     * @return list<StravaWeeklyStat> all stored weeks, newest first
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
     * @return list<StravaWeeklyStat> the loaded weeks, newest first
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
        $weeklyStats = $this->fetchWeeks($athleteId, $firstMonday, $lastMonday, $accessToken);

        foreach ($weeklyStats as $stat) {
            $this->entityManager->persist($stat);
        }

        $this->entityManager->flush();

        return array_reverse($weeklyStats);
    }

    /**
     * Recalculates the stored weeks of an athlete from their stored activities, e.g. after a
     * change of SportType::relativeDistance(), for the app:strava:recalculate-stats command. Never
     * calls Strava.
     *
     * @return list<StravaWeeklyStat> all stored weeks, newest first
     */
    public function recalculateStoredStats(int $athleteId): array
    {
        // Every week since the last Reset is stored (also the weeks without). The weeks before the oldest
        // aren't, so the oldest HISTORY_WEEKS weeks' 5-week averages use fewer weeks until the next Reset.
        $weeklyStats = $this->weeklyStatRepository->findAllForAthlete($athleteId);
        foreach ($weeklyStats as $stat) {
            $stat->recalculateTotalDistance();
        }

        self::calculateFiveWeekAverages($weeklyStats);
        $this->entityManager->flush();

        return array_reverse($weeklyStats);
    }

    /**
     * Sets the 5-week rolling average on each week in $weeklyStats (oldest first), using $history
     * (the stored weeks right before $weeklyStats, oldest first) without modifying $history.
     *
     * @param list<StravaWeeklyStat> $weeklyStats
     * @param list<StravaWeeklyStat> $history
     */
    private static function calculateFiveWeekAverages(array $weeklyStats, array $history = []): void
    {
        $all    = [...$history, ...$weeklyStats];
        $offset = count($history);

        foreach ($weeklyStats as $i => $weeklyStat) {
            $index          = $offset + $i;
            $weeksAvailable = min($index, self::HISTORY_WEEKS) + 1;

            $fiveWeekTotal = 0.0;
            for ($week = 0; $week < $weeksAvailable; $week++) {
                $fiveWeekTotal += $all[$index - $week]->getTotalDistance() / $weeksAvailable;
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
     * @return list<StravaWeeklyStat> the refreshed weeks, newest first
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
        $firstKey    = $firstMonday->format('Y-m-d');

        // Strava's "after" is exclusive, so start one second before that Monday.
        $byWeek  = self::groupByWeek($this->fetchActivities((string) ($this->toTimestamp($firstMonday) - 1), $accessToken));
        $history = array_reverse($this->weeklyStatRepository->findBeforeWeek($athleteId, $firstMonday, self::HISTORY_WEEKS));

        $weeklyStats = [];
        foreach (self::mondaysBetween($firstMonday, IsoWeek::weekStartOf()) as $monday) {
            if ($monday->format('Y-m-d') === $firstKey) {
                $stat = $latestStored;
            } else {
                $stat = new StravaWeeklyStat($athleteId, $monday);
                $this->entityManager->persist($stat);
            }

            $stat->replaceActivities($byWeek[$monday->format('o.W')] ?? []);
            $weeklyStats[] = $stat;
        }

        self::calculateFiveWeekAverages($weeklyStats, $history);

        // The database is what the page shows, so a failed save must surface here.
        $this->entityManager->flush();

        return array_reverse($weeklyStats);
    }

    /**
     * Fetches the last RESET_MONTHS months from Strava and replaces every stored week.
     *
     * @return list<StravaWeeklyStat> all weeks, newest first
     *
     * @throws IdentityProviderException
     */
    private function reloadRecentWeeks(int $athleteId, AccessToken $accessToken): array
    {
        $weeklyStats = $this->fetchWeeks(
            $athleteId,
            IsoWeek::weekStartOf(new DateTimeImmutable(sprintf('-%d months', self::RESET_MONTHS))),
            IsoWeek::weekStartOf(),
            $accessToken,
        );

        $this->entityManager->wrapInTransaction(function () use ($athleteId, $weeklyStats): void {
            $this->weeklyStatRepository->deleteForAthlete($athleteId);
            $this->entityManager->clear();

            foreach ($weeklyStats as $stat) {
                $this->entityManager->persist($stat);
            }

            $this->entityManager->flush();
        });

        return array_reverse($weeklyStats);
    }

    /**
     * Fetches the weeks from $firstMonday to $lastMonday from Strava. The HISTORY_WEEKS weeks before
     * $firstMonday are fetched too, for the 5-week averages, but not returned.
     *
     * @return list<StravaWeeklyStat> oldest first
     *
     * @throws IdentityProviderException
     */
    private function fetchWeeks(
        int $athleteId,
        DateTimeImmutable $firstMonday,
        DateTimeImmutable $lastMonday,
        AccessToken $accessToken,
    ): array {
        $historyMonday = $firstMonday->modify(sprintf('-%d weeks', self::HISTORY_WEEKS));

        // Strava filters on the UTC start time, the weeks on the local one: a day more on both sides, so the
        // first Monday and the last Sunday are complete in any timezone. Activities outside the weeks are
        // left out by buildWeeks().
        $activities = $this->fetchActivities(
            (string) ($this->toTimestamp($historyMonday) - self::DAY),
            $accessToken,
            (string) ($this->toTimestamp($lastMonday->modify('+1 week')) + self::DAY),
        );

        $byWeek       = self::groupByWeek($activities);
        $historyStats = self::buildWeeks($athleteId, $historyMonday, $firstMonday->modify('-1 week'), $byWeek);
        $weeklyStats  = self::buildWeeks($athleteId, $firstMonday, $lastMonday, $byWeek);
        self::calculateFiveWeekAverages($weeklyStats, $historyStats);

        return $weeklyStats;
    }

    /**
     * Builds new StravaWeeklyStat instances for every week in [$firstMonday, $lastMonday], oldest first.
     *
     * @param array<string, list<StravaActivityData>> $byWeek
     *
     * @return list<StravaWeeklyStat>
     */
    private static function buildWeeks(
        int $athleteId,
        DateTimeImmutable $firstMonday,
        DateTimeImmutable $lastMonday,
        array $byWeek,
    ): array {
        $weeklyStats = [];
        foreach (self::mondaysBetween($firstMonday, $lastMonday) as $monday) {
            $stat = new StravaWeeklyStat($athleteId, $monday);
            $stat->replaceActivities($byWeek[$monday->format('o.W')] ?? []);
            $weeklyStats[] = $stat;
        }

        return $weeklyStats;
    }

    /** @return list<DateTimeImmutable> */
    private static function mondaysBetween(DateTimeImmutable $firstMonday, DateTimeImmutable $lastMonday): array
    {
        $mondays = [];
        $monday  = $firstMonday;
        while ($monday <= $lastMonday) {
            $mondays[] = $monday;
            $monday    = $monday->modify('+1 week');
        }

        return $mondays;
    }

    /**
     * @param list<StravaActivityData> $activities
     *
     * @return array<string, list<StravaActivityData>>
     */
    private static function groupByWeek(array $activities): array
    {
        $byWeek = [];
        foreach ($activities as $activity) {
            $byWeek[$activity->weekKey()][] = $activity;
        }

        return $byWeek;
    }

    private function toTimestamp(DateTimeImmutable $date): int
    {
        // Week starts are stored as dates; interpret them in the default timezone, like the weeks.
        return (int) strtotime($date->format('Y-m-d'));
    }

    /**
     * Fetches all activities after the given Unix timestamp (and before $before, if given), following
     * Strava's pagination, and normalizes them at the API boundary.
     *
     * @return list<StravaActivityData>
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

        return array_values(array_map(StravaActivityData::fromStrava(...), $activities));
    }
}

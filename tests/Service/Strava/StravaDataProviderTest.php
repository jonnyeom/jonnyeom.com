<?php

declare(strict_types=1);

namespace App\Tests\Service\Strava;

use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\AccessTokenMissing;
use App\Model\Strava\StravaActivityData;
use App\Repository\StravaWeeklyStatRepository;
use App\Service\Strava\ClientProvider;
use App\Service\Strava\StravaDataProvider;
use App\Service\Strava\StravaTokenManager;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Strava\API\Client;

use function array_fill;
use function array_filter;
use function array_values;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function gmdate;
use function round;
use function strtotime;
use function time;

final class StravaDataProviderTest extends TestCase
{
    private const int ALLOWED_ATHLETE_ID = 12345;

    private const int OTHER_ALLOWED_ATHLETE_ID = 67890;

    private const int DAY  = 86400;
    private const int WEEK = 7 * self::DAY;

    /** @var MockObject&ClientProvider */
    private MockObject $clientProvider;

    /** @var MockObject&Client */
    private MockObject $stravaClient;

    /** @var MockObject&EntityManagerInterface */
    private MockObject $entityManager;

    /** @var MockObject&StravaWeeklyStatRepository */
    private MockObject $repository;

    /** @var MockObject&StravaTokenManager */
    private MockObject $tokenManager;

    private StravaDataProvider $provider;

    private string $originalTimezone;

    private int $mondayThisWeek;

    protected function setUp(): void
    {
        // Week boundaries are computed in the default timezone; pin it so the tests are deterministic.
        $this->originalTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $this->mondayThisWeek = (int) strtotime('monday this week');

        $this->stravaClient   = $this->createMock(Client::class);
        $this->clientProvider = $this->createMock(ClientProvider::class);
        $this->clientProvider->method('getAPIClient')->willReturn($this->stravaClient);

        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager
            ->method('wrapInTransaction')
            ->willReturnCallback(fn (callable $callback): mixed => $callback($this->entityManager));
        $this->repository   = $this->createMock(StravaWeeklyStatRepository::class);
        $this->tokenManager = $this->createMock(StravaTokenManager::class);

        $this->provider = new StravaDataProvider(
            $this->clientProvider,
            $this->entityManager,
            $this->repository,
            $this->tokenManager,
        );
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimezone);
    }

    public function testRecalculateStoredStatsRecalculatesFromTheStoredActivitiesWithoutCallingStrava(): void
    {
        // Stored with stale totals and averages (e.g. an old bike weighting).
        $first = new StravaWeeklyStat(self::ALLOWED_ATHLETE_ID, new DateTimeImmutable('2026-11-09'));
        $first->replaceActivities([
            StravaActivityData::fromStrava(['sport_type' => 'Ride', 'distance' => 35000.0, 'start_date_local' => '2026-11-09T08:00:00Z']),
        ]);
        (new ReflectionProperty($first, 'totalDistance'))->setValue($first, 11666.7);
        $first->setFiveWeekAverage(11666.7);

        $second = new StravaWeeklyStat(self::ALLOWED_ATHLETE_ID, new DateTimeImmutable('2026-11-16'));

        $this->repository
            ->expects($this->once())
            ->method('findAllForAthlete')
            ->with(self::ALLOWED_ATHLETE_ID)
            ->willReturn([$first, $second]);
        $this->clientProvider->expects($this->never())->method('getAPIClient');
        $this->tokenManager->expects($this->never())->method('getValidToken');
        $this->entityManager->expects($this->once())->method('flush');

        $stats = $this->provider->recalculateStoredStats(self::ALLOWED_ATHLETE_ID);

        self::assertCount(2, $stats);
        self::assertSame(10000.0, $first->getTotalDistance()); // 35000 / 3.5
        self::assertSame(10000.0, $first->getFiveWeekAverage());
        self::assertSame(5000.0, $second->getFiveWeekAverage()); // (10000 + 0) / 2
        // Newest first.
        self::assertSame('2026-11-16', $stats[0]->getWeekStart()->format('Y-m-d'));
    }

    public function testRefreshOnlyFetchesFromTheLatestStoredWeek(): void
    {
        $this->stubValidToken();
        $lastMonday = $this->mondayThisWeek - self::WEEK;

        // Last week was stored before its Sunday run; this week has a new run.
        $latestStored = $this->storedWeek($lastMonday, 3000.0);
        $history      = [ // Newest first, like the repository.
            $this->storedWeek($lastMonday - self::WEEK, 10000.0, 9999.0),
            $this->storedWeek($lastMonday - 2 * self::WEEK, 10000.0, 9999.0),
            $this->storedWeek($lastMonday - 3 * self::WEEK, 10000.0, 9999.0),
            $this->storedWeek($lastMonday - 4 * self::WEEK, 10000.0, 9999.0),
        ];

        $this->repository
            ->method('findLatestForAthlete')
            ->with(self::ALLOWED_ATHLETE_ID, 1)
            ->willReturn([$latestStored]);
        $this->repository
            ->expects($this->once())
            ->method('findBeforeWeek')
            ->with(self::ALLOWED_ATHLETE_ID, $this->isInstanceOf(DateTimeImmutable::class), 4)
            ->willReturn($history);

        $this->stravaClient
            ->expects($this->once())
            ->method('getAthleteActivities')
            ->with(null, (string) ($lastMonday - 1), 1, 200)
            ->willReturn([
                $this->activity('Run', 3000.0, $lastMonday + 3600),
                $this->activity('Run', 5000.0, $lastMonday + 6 * 86400 + 3600), // Sunday.
                $this->activity('Run', 6000.0, $this->mondayThisWeek + 3600),
            ]);

        // Only this week is new; last week is updated in place.
        $this->entityManager->expects($this->once())->method('persist');
        $this->entityManager->expects($this->once())->method('flush');
        $this->repository->expects($this->never())->method('deleteForAthlete');

        $stats = $this->provider->refresh(self::ALLOWED_ATHLETE_ID);

        // Only last week (completed with its Sunday run) and this week, newest first.
        self::assertCount(2, $stats);
        self::assertSame(gmdate('Y-m-d', $this->mondayThisWeek), $stats[0]->getWeekStart()->format('Y-m-d'));
        self::assertSame(6000.0, $stats[0]->getTotalDistance());
        self::assertSame($latestStored, $stats[1]);
        self::assertSame(gmdate('Y-m-d', $lastMonday), $stats[1]->getWeekStart()->format('Y-m-d'));
        self::assertSame(8000.0, $stats[1]->getTotalDistance());

        // 5-week averages use the stored weeks before them, without mutating the history entities.
        self::assertEqualsWithDelta(9600.0, $stats[1]->getFiveWeekAverage(), 0.001); // (4 * 10000 + 8000) / 5
        self::assertEqualsWithDelta(8800.0, $stats[0]->getFiveWeekAverage(), 0.001); // (3 * 10000 + 8000 + 6000) / 5
        foreach ($history as $past) {
            self::assertSame(9999.0, $past->getFiveWeekAverage());
        }
    }

    public function testResetIsForTheGivenAthlete(): void
    {
        $this->tokenManager
            ->expects($this->once())
            ->method('getValidToken')
            ->with(self::OTHER_ALLOWED_ATHLETE_ID)
            ->willReturn($this->validToken());
        $this->stubActivities([]);
        $this->repository->expects($this->once())->method('deleteForAthlete')->with(self::OTHER_ALLOWED_ATHLETE_ID);

        $this->provider->reset(self::OTHER_ALLOWED_ATHLETE_ID);
    }

    public function testRefreshWhenThisWeekIsStoredOnlyRefreshesThisWeek(): void
    {
        $this->stubValidToken();

        $this->repository->method('findLatestForAthlete')->willReturn([$this->storedWeek($this->mondayThisWeek, 1000.0)]);
        $this->repository->method('findBeforeWeek')->willReturn([]);
        $this->stravaClient
            ->expects($this->once())
            ->method('getAthleteActivities')
            ->with(null, (string) ($this->mondayThisWeek - 1), 1, 200)
            ->willReturn([$this->activity('Run', 5000.0, $this->mondayThisWeek + 3600)]);
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->once())->method('flush');

        $stats = $this->provider->refresh(self::ALLOWED_ATHLETE_ID);

        self::assertCount(1, $stats);
        self::assertSame(5000.0, $stats[0]->getTotalDistance());
        self::assertSame(5000.0, $stats[0]->getFiveWeekAverage());
    }

    public function testRefreshWithNothingStoredLoadsTheLastFourMonths(): void
    {
        $this->stubValidToken();
        $this->repository->method('findLatestForAthlete')->willReturn([]);
        $this->repository->expects($this->never())->method('findBeforeWeek');
        $this->stubActivities([$this->activity('Run', 5000.0, $this->mondayThisWeek + 3600)]);

        $this->repository->expects($this->once())->method('deleteForAthlete')->with(self::ALLOWED_ATHLETE_ID);
        $this->entityManager->expects($this->exactly($this->resetWeekCount()))->method('persist');
        $this->entityManager->expects($this->once())->method('flush');

        $stats = $this->provider->refresh(self::ALLOWED_ATHLETE_ID);

        self::assertSame(5000.0, $stats[0]->getTotalDistance());
    }

    public function testResetReloadsTheLastFourMonthsAndReplacesTheStoredWeeks(): void
    {
        $this->stubValidToken();

        // Reset ignores what is stored.
        $this->repository->expects($this->never())->method('findLatestForAthlete');

        $resetMonday   = $this->resetMonday();
        $historyMonday = $resetMonday - 4 * self::WEEK;
        $this->stravaClient
            ->expects($this->once())
            ->method('getAthleteActivities')
            // From the 4 weeks before (for the 5-week averages) up to the end of this week, a day more on both
            // sides: Strava filters on the UTC time, the weeks are local.
            ->with((string) ($this->mondayThisWeek + self::WEEK + self::DAY), (string) ($historyMonday - self::DAY), 1, 200)
            ->willReturn([
                // Local times out of the weeks, inside the padding: left out.
                $this->activity('Run', 99999.0, $historyMonday - 3600),
                $this->activity('Run', 99999.0, $this->mondayThisWeek + self::WEEK + 3600),
                $this->activity('Run', 10000.0, $historyMonday + 3600),
                $this->activity('Run', 8000.0, $resetMonday + 3600),
                $this->activity('Run', 5000.0, $this->mondayThisWeek + 3600),
            ]);

        $persisted = [];
        $this->repository->expects($this->once())->method('deleteForAthlete')->with(self::ALLOWED_ATHLETE_ID);
        $this->entityManager->expects($this->once())->method('clear');
        $this->entityManager
            ->method('persist')
            ->willReturnCallback(static function (StravaWeeklyStat $stat) use (&$persisted): void {
                $persisted[] = $stat;
            });
        $this->entityManager->expects($this->once())->method('flush');

        $stats = $this->provider->reset(self::ALLOWED_ATHLETE_ID);

        // Every week from 4 months ago to this week; the history weeks aren't stored.
        self::assertCount($this->resetWeekCount(), $stats);
        self::assertCount($this->resetWeekCount(), $persisted);
        self::assertSame(5000.0, $stats[0]->getTotalDistance());
        $oldest = $stats[$this->resetWeekCount() - 1];
        self::assertSame(gmdate('Y-m-d', $resetMonday), $oldest->getWeekStart()->format('Y-m-d'));
        self::assertSame(8000.0, $oldest->getTotalDistance());
        self::assertSame(18000.0 / 5, $oldest->getFiveWeekAverage());
    }

    public function testResetFollowsStravaPagination(): void
    {
        $this->stubValidToken();

        $fullPage = array_fill(0, 200, $this->activity('Run', 10.0, $this->mondayThisWeek + 3600));
        $lastPage = [$this->activity('Run', 10.0, $this->mondayThisWeek + 7200)];

        $this->stravaClient
            ->expects($this->exactly(2))
            ->method('getAthleteActivities')
            ->willReturnCallback(static fn (string|null $before, string|null $after, int $page): array => $page === 1 ? $fullPage : $lastPage);

        $stats = $this->provider->reset(self::ALLOWED_ATHLETE_ID);

        self::assertSame(201, $stats[0]->getActivityCount());
    }

    public function testResetWithoutActivitiesStoresEmptyWeeks(): void
    {
        $this->stubValidToken();
        $this->stubActivities([]);

        $this->repository->expects($this->once())->method('deleteForAthlete')->with(self::ALLOWED_ATHLETE_ID);
        $this->entityManager->expects($this->exactly($this->resetWeekCount()))->method('persist');
        $this->entityManager->expects($this->once())->method('flush');

        $stats = $this->provider->reset(self::ALLOWED_ATHLETE_ID);

        self::assertSame(0.0, $stats[0]->getTotalDistance());
    }

    public function testLoadOlderWeeksLoadsTheWeeksBeforeTheOldestStoredWeek(): void
    {
        $this->stubValidToken();

        $oldestMonday  = $this->mondayThisWeek - 10 * self::WEEK;
        $firstMonday   = $oldestMonday - 3 * self::WEEK;
        $historyMonday = $firstMonday - 4 * self::WEEK;
        $this->repository->method('findOldestForAthlete')->willReturn($this->storedWeek($oldestMonday, 1000.0));
        $this->stravaClient
            ->expects($this->once())
            ->method('getAthleteActivities')
            // Up to the oldest stored week, with the 4 weeks before for the 5-week averages; a day more on both
            // sides (Strava filters on the UTC time).
            ->with((string) ($oldestMonday + self::DAY), (string) ($historyMonday - self::DAY), 1, 200)
            ->willReturn([
                // A late Sunday (local) of the newest week: counted.
                $this->activity('Run', 1000.0, $oldestMonday - 3600),
                $this->activity('Run', 10000.0, $historyMonday + 3600),
                $this->activity('Run', 4000.0, $oldestMonday - self::WEEK + 3600),
            ]);
        $this->entityManager->expects($this->exactly(3))->method('persist');
        $this->entityManager->expects($this->once())->method('flush');
        $this->repository->expects($this->never())->method('deleteForAthlete');

        $stats = $this->provider->loadOlderWeeks(self::ALLOWED_ATHLETE_ID, 3);

        self::assertCount(3, $stats);
        self::assertSame(gmdate('Y-m-d', $oldestMonday - self::WEEK), $stats[0]->getWeekStart()->format('Y-m-d'));
        self::assertSame(5000.0, $stats[0]->getTotalDistance());
        self::assertSame(gmdate('Y-m-d', $firstMonday), $stats[2]->getWeekStart()->format('Y-m-d'));
        self::assertSame(10000.0 / 5, $stats[2]->getFiveWeekAverage());
    }

    public function testLoadOlderWeeksWithNothingStoredLoadsTheLastFourMonths(): void
    {
        $this->stubValidToken();
        $this->repository->method('findOldestForAthlete')->willReturn(null);
        $this->stubActivities([]);

        $this->repository->expects($this->once())->method('deleteForAthlete')->with(self::ALLOWED_ATHLETE_ID);
        $this->entityManager->expects($this->exactly($this->resetWeekCount()))->method('persist');
        $this->entityManager->expects($this->once())->method('flush');

        $this->provider->loadOlderWeeks(self::ALLOWED_ATHLETE_ID, 10);
    }

    public function testRefreshFailsWhenStoringFails(): void
    {
        $this->stubValidToken();
        $this->repository->method('findLatestForAthlete')->willReturn([$this->storedWeek($this->mondayThisWeek, 0.0)]);
        $this->repository->method('findBeforeWeek')->willReturn([]);
        $this->stubActivities([$this->activity('Run', 5000.0, $this->mondayThisWeek + 3600)]);

        $this->entityManager->method('flush')->willThrowException(new RuntimeException('database is down'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('database is down');

        $this->provider->refresh(self::ALLOWED_ATHLETE_ID);
    }

    public function testRefreshUsesTheTokenStoredInTheDatabase(): void
    {
        $this->repository->method('findLatestForAthlete')->willReturn([]);

        $this->tokenManager
            ->expects($this->once())
            ->method('getValidToken')
            ->with(self::ALLOWED_ATHLETE_ID)
            ->willReturn($this->validToken('database-token'));
        $this->clientProvider
            ->expects($this->atLeastOnce())
            ->method('getAPIClient')
            ->with('database-token')
            ->willReturn($this->stravaClient);
        $this->stubActivities([$this->activity('Run', 5000.0, $this->mondayThisWeek + 3600)]);

        $this->provider->refresh(self::ALLOWED_ATHLETE_ID);
    }

    public function testRefreshWithoutStoredTokenThrows(): void
    {
        $this->tokenManager->method('getValidToken')->willThrowException(new AccessTokenMissing());
        $this->clientProvider->expects($this->never())->method('getAPIClient');
        $this->entityManager->expects($this->never())->method('flush');

        $this->expectException(AccessTokenMissing::class);

        $this->provider->refresh(self::ALLOWED_ATHLETE_ID);
    }

    public function testRefreshWhenStravaRejectsTheTokenThrows(): void
    {
        $this->tokenManager
            ->method('getValidToken')
            ->willThrowException(new IdentityProviderException('Bad Request', 400, []));
        $this->clientProvider->expects($this->never())->method('getAPIClient');

        $this->expectException(IdentityProviderException::class);

        $this->provider->refresh(self::ALLOWED_ATHLETE_ID);
    }

    /** The Monday of the week 4 months ago: the oldest week Reset loads. */
    private function resetMonday(): int
    {
        return (int) strtotime('monday this week', (int) strtotime('-4 months'));
    }

    private function resetWeekCount(): int
    {
        return (int) round(($this->mondayThisWeek - $this->resetMonday()) / self::WEEK) + 1;
    }

    private function stubValidToken(): void
    {
        $this->tokenManager->method('getValidToken')->willReturn($this->validToken());
    }

    private function storedWeek(int $monday, float $runDistance, float $fiveWeekAverage = 0.0): StravaWeeklyStat
    {
        $stat = new StravaWeeklyStat(self::ALLOWED_ATHLETE_ID, new DateTimeImmutable(gmdate('Y-m-d', $monday)));
        $stat->replaceActivities([StravaActivityData::fromStrava($this->activity('Run', $runDistance, $monday + 3600))]);
        $stat->setFiveWeekAverage($fiveWeekAverage);

        return $stat;
    }

    private function validToken(string $token = 'valid-token'): AccessToken
    {
        return new AccessToken([
            'access_token' => $token,
            'refresh_token' => 'refresh-token',
            'expires' => time() + 3600,
        ]);
    }

    /**
     * Makes the mocked Strava client return the given activities that fall in the requested window,
     * like the real `GET /athlete/activities?before=&after=` endpoint.
     *
     * @param array<int, array{sport_type: string, distance: float, start_date_local: string}> $activities
     */
    private function stubActivities(array $activities): void
    {
        $this->stravaClient
            ->method('getAthleteActivities')
            ->willReturnCallback(static fn (string|null $before, string|null $after): array => array_values(array_filter(
                $activities,
                /** @param array{sport_type: string, distance: float, start_date_local: string} $activity */
                static function (array $activity) use ($before, $after): bool {
                    $ts = (int) strtotime($activity['start_date_local']);

                    return ($after === null || $ts > (int) $after) && ($before === null || $ts < (int) $before);
                },
            )));
    }

    /** @return array{sport_type: string, distance: float, start_date_local: string} */
    private function activity(string $sportType, float $distance, int $timestamp): array
    {
        return [
            'sport_type' => $sportType,
            'distance' => $distance,
            'start_date_local' => gmdate('Y-m-d\TH:i:s\Z', $timestamp),
        ];
    }
}

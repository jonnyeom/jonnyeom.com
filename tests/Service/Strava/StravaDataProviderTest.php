<?php

declare(strict_types=1);

namespace App\Tests\Service\Strava;

use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\AccessTokenMissing;
use App\Model\Strava\WeeklyStat;
use App\Repository\StravaWeeklyStatRepository;
use App\Service\Strava\AthleteGuard;
use App\Service\Strava\ClientProvider;
use App\Service\Strava\StravaDataProvider;
use App\Service\Strava\StravaTokenManager;
use App\Service\Strava\WeeklyStatRecorder;
use DateTimeImmutable;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Strava\API\Client;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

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

    private Session $session;

    /** @var MockObject&ClientProvider */
    private MockObject $clientProvider;

    /** @var MockObject&Client */
    private MockObject $stravaClient;

    /** @var MockObject&WeeklyStatRecorder */
    private MockObject $recorder;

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

        $this->session = new Session(new MockArraySessionStorage());
        $request       = new Request();
        $request->setSession($this->session);
        $request->cookies->set($this->session->getName(), 'session-id');
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $this->stravaClient   = $this->createMock(Client::class);
        $this->clientProvider = $this->createMock(ClientProvider::class);
        $this->clientProvider->method('getAPIClient')->willReturn($this->stravaClient);

        $this->recorder     = $this->createMock(WeeklyStatRecorder::class);
        $this->repository   = $this->createMock(StravaWeeklyStatRepository::class);
        $this->tokenManager = $this->createMock(StravaTokenManager::class);

        $this->provider = new StravaDataProvider(
            $requestStack,
            $this->clientProvider,
            new AthleteGuard(self::ALLOWED_ATHLETE_ID . ',' . self::OTHER_ALLOWED_ATHLETE_ID),
            $this->recorder,
            $this->repository,
            $this->tokenManager,
        );
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalTimezone);
    }

    public function testStoredStatsAreReadFromTheDatabaseWithoutCallingStrava(): void
    {
        $this->session->set(AthleteGuard::SESSION_KEY, self::ALLOWED_ATHLETE_ID);

        $stored = new StravaWeeklyStat(self::ALLOWED_ATHLETE_ID, new DateTimeImmutable('2026-11-16'));
        $stored->update(5000.0, 6500.0, [
            ['sport_type' => 'Run', 'distance' => 5000.0, 'start_date_local' => '2026-11-16T08:00:00Z'],
        ]);

        $this->repository
            ->expects($this->once())
            ->method('findLatestForAthlete')
            ->with(self::ALLOWED_ATHLETE_ID, 20)
            ->willReturn([$stored]);
        $this->clientProvider->expects($this->never())->method('getAPIClient');
        $this->tokenManager->expects($this->never())->method('getValidToken');
        $this->recorder->expects($this->never())->method('record');

        $stats = $this->provider->getStoredWeeklyStats(20);

        self::assertCount(1, $stats);
        self::assertSame('2026-11-16', $stats[0]->getFirstDayOfWeek()->format('Y-m-d'));
        self::assertSame(5000.0, $stats[0]->getTotalDistance());
        self::assertSame(6500.0, $stats[0]->getFiveWeekAverage());
        self::assertSame(1, $stats[0]->getActivityCount());
    }

    public function testStoredStatsAreTheConnectedAthletesOwn(): void
    {
        $this->session->set(AthleteGuard::SESSION_KEY, self::OTHER_ALLOWED_ATHLETE_ID);
        $this->repository
            ->expects($this->once())
            ->method('findLatestForAthlete')
            ->with(self::OTHER_ALLOWED_ATHLETE_ID, 20)
            ->willReturn([$this->storedWeek($this->mondayThisWeek, 5000.0)]);

        self::assertCount(1, $this->provider->getStoredWeeklyStats(20));
    }

    public function testStoredStatsArePrivate(): void
    {
        // Not connected: nothing is read.
        $this->repository->expects($this->never())->method('findLatestForAthlete');

        $this->assertThrowsAccessTokenMissing(fn () => $this->provider->getStoredWeeklyStats(20));
        self::assertSame([], $this->session->all());
    }

    public function testStoredStatsLeaveAnotherAthletesSessionAlone(): void
    {
        $this->session->set(AthleteGuard::SESSION_KEY, '99999');
        $this->repository->expects($this->never())->method('findLatestForAthlete');

        $this->assertThrowsAccessTokenMissing(fn () => $this->provider->getStoredWeeklyStats(20));
        self::assertSame('99999', $this->session->get(AthleteGuard::SESSION_KEY));
    }

    #[DataProvider('stravaActions')]
    public function testStravaActionsThrowWhenNotConnected(string $action): void
    {
        $this->clientProvider->expects($this->never())->method('getAPIClient');
        $this->recorder->expects($this->never())->method('record');
        $this->recorder->expects($this->never())->method('replaceAll');

        $this->expectException(AccessTokenMissing::class);

        $this->provider->{$action}();
    }

    #[DataProvider('stravaActionsForDisallowedAthletes')]
    public function testStravaActionsRejectDisallowedAthleteAndClearSession(string $action, string|null $sessionAthleteId): void
    {
        $this->setSessionAthlete($sessionAthleteId);

        $this->clientProvider->expects($this->never())->method('getAPIClient');
        $this->stravaClient->expects($this->never())->method('getAthleteActivities');
        $this->recorder->expects($this->never())->method('record');
        $this->recorder->expects($this->never())->method('replaceAll');

        $this->assertThrowsAccessTokenMissing(fn () => $this->provider->{$action}());

        self::assertFalse($this->session->has(AthleteGuard::SESSION_KEY));
        self::assertFalse($this->session->has(AthleteGuard::LEGACY_TOKEN_SESSION_KEY));
    }

    /** @return array<string, array{string|null}> */
    public static function disallowedAthletes(): array
    {
        return [
            'another athlete' => ['99999'],
            'legacy session with only a token' => [null],
        ];
    }

    /** @return array<string, array{string}> */
    public static function stravaActions(): array
    {
        return ['refresh' => ['refresh'], 'reset' => ['reset']];
    }

    /** @return array<string, array{string, string|null}> */
    public static function stravaActionsForDisallowedAthletes(): array
    {
        $cases = [];
        foreach (self::stravaActions() as $name => [$action]) {
            foreach (self::disallowedAthletes() as $case => [$athleteId]) {
                $cases[$name . ', ' . $case] = [$action, $athleteId];
            }
        }

        return $cases;
    }

    public function testWithoutAnAllowedAthleteThereAreNoStats(): void
    {
        $this->repository->expects($this->never())->method('findLatestForAthlete');

        $provider = new StravaDataProvider(
            new RequestStack(),
            $this->clientProvider,
            new AthleteGuard(''),
            $this->recorder,
            $this->repository,
            $this->tokenManager,
        );

        $this->assertThrowsAccessTokenMissing(static fn () => $provider->getStoredWeeklyStats(20));
    }

    public function testRecalculateStoredStatsRecalculatesFromTheStoredActivitiesWithoutCallingStrava(): void
    {
        // Stored with stale totals and averages (e.g. an old bike weighting).
        $first = new StravaWeeklyStat(self::ALLOWED_ATHLETE_ID, new DateTimeImmutable('2026-11-09'));
        $first->update(11666.7, 11666.7, [
            ['sport_type' => 'Ride', 'distance' => 35000.0, 'start_date_local' => '2026-11-09T08:00:00Z'],
        ]);
        $second = new StravaWeeklyStat(self::ALLOWED_ATHLETE_ID, new DateTimeImmutable('2026-11-16'));
        $second->update(0.0, 0.0, []);

        $this->repository
            ->expects($this->once())
            ->method('findAllForAthlete')
            ->with(self::ALLOWED_ATHLETE_ID)
            ->willReturn([$first, $second]);
        $this->clientProvider->expects($this->never())->method('getAPIClient');
        $this->tokenManager->expects($this->never())->method('getValidToken');

        $recorded = [];
        $this->recorder
            ->expects($this->once())
            ->method('record')
            ->willReturnCallback(static function (int $athleteId, array $stats) use (&$recorded): void {
                $recorded = $stats;
            });

        $stats = $this->provider->recalculateStoredStats(self::ALLOWED_ATHLETE_ID);

        self::assertCount(2, $recorded);
        self::assertSame(10000.0, $recorded[0]->getTotalDistance()); // 35000 / 3.5
        self::assertSame(10000.0, $recorded[0]->getFiveWeekAverage());
        self::assertSame(5000.0, $recorded[1]->getFiveWeekAverage()); // (10000 + 0) / 2
        // Newest first.
        self::assertSame('2026-11-16', $stats[0]->getFirstDayOfWeek()->format('Y-m-d'));
    }

    public function testRefreshOnlyFetchesFromTheLatestStoredWeek(): void
    {
        $this->connectAllowedAthlete();
        $lastMonday = $this->mondayThisWeek - self::WEEK;

        // Last week was stored before its Sunday run; this week has a new run.
        $this->repository
            ->method('findLatestForAthlete')
            ->with(self::ALLOWED_ATHLETE_ID, 1)
            ->willReturn([$this->storedWeek($lastMonday, 3000.0)]);
        $this->repository
            ->expects($this->once())
            ->method('findBeforeWeek')
            ->with(self::ALLOWED_ATHLETE_ID, $this->isInstanceOf(DateTimeImmutable::class), 4)
            ->willReturn([ // Newest first, like the repository.
                $this->storedWeek($lastMonday - self::WEEK, 10000.0),
                $this->storedWeek($lastMonday - 2 * self::WEEK, 10000.0),
                $this->storedWeek($lastMonday - 3 * self::WEEK, 10000.0),
                $this->storedWeek($lastMonday - 4 * self::WEEK, 10000.0),
            ]);

        $this->stravaClient
            ->expects($this->once())
            ->method('getAthleteActivities')
            ->with(null, (string) ($lastMonday - 1), 1, 200)
            ->willReturn([
                $this->activity('Run', 3000.0, $lastMonday + 3600),
                $this->activity('Run', 5000.0, $lastMonday + 6 * 86400 + 3600), // Sunday.
                $this->activity('Run', 6000.0, $this->mondayThisWeek + 3600),
            ]);

        /** @var WeeklyStat[]|null $stored */
        $stored = null;
        $this->recorder
            ->expects($this->once())
            ->method('record')
            ->with(self::ALLOWED_ATHLETE_ID, $this->anything())
            ->willReturnCallback(
                /** @param WeeklyStat[] $stats */
                static function (int $athleteId, array $stats) use (&$stored): void {
                    $stored = $stats;
                },
            );
        $this->recorder->expects($this->never())->method('replaceAll');

        $stats = $this->provider->refresh();

        // Only last week (completed with its Sunday run) and this week, newest first.
        self::assertCount(2, $stats);
        self::assertSame(gmdate('Y-m-d', $this->mondayThisWeek), $stats[0]->getFirstDayOfWeek()->format('Y-m-d'));
        self::assertSame(6000.0, $stats[0]->getTotalDistance());
        self::assertSame(gmdate('Y-m-d', $lastMonday), $stats[1]->getFirstDayOfWeek()->format('Y-m-d'));
        self::assertSame(8000.0, $stats[1]->getTotalDistance());

        // 5-week averages use the stored weeks before them.
        self::assertEqualsWithDelta(9600.0, $stats[1]->getFiveWeekAverage(), 0.001); // (4 * 10000 + 8000) / 5
        self::assertEqualsWithDelta(8800.0, $stats[0]->getFiveWeekAverage(), 0.001); // (3 * 10000 + 8000 + 6000) / 5

        self::assertSame($stats, $stored);
    }

    public function testResetIsForTheConnectedAthleteNotTheFirstInTheList(): void
    {
        $this->session->set(AthleteGuard::SESSION_KEY, self::OTHER_ALLOWED_ATHLETE_ID);
        $this->tokenManager
            ->expects($this->once())
            ->method('getValidToken')
            ->with(self::OTHER_ALLOWED_ATHLETE_ID)
            ->willReturn($this->validToken());
        $this->stubActivities([]);
        $this->recorder->expects($this->once())->method('replaceAll')->with(self::OTHER_ALLOWED_ATHLETE_ID);

        $this->provider->reset();
    }

    public function testRefreshWhenThisWeekIsStoredOnlyRefreshesThisWeek(): void
    {
        $this->connectAllowedAthlete();

        $this->repository->method('findLatestForAthlete')->willReturn([$this->storedWeek($this->mondayThisWeek, 1000.0)]);
        $this->repository->method('findBeforeWeek')->willReturn([]);
        $this->stravaClient
            ->expects($this->once())
            ->method('getAthleteActivities')
            ->with(null, (string) ($this->mondayThisWeek - 1), 1, 200)
            ->willReturn([$this->activity('Run', 5000.0, $this->mondayThisWeek + 3600)]);

        $stats = $this->provider->refresh();

        self::assertCount(1, $stats);
        self::assertSame(5000.0, $stats[0]->getTotalDistance());
        self::assertSame(5000.0, $stats[0]->getFiveWeekAverage());
    }

    public function testRefreshWithNothingStoredLoadsTheLastFourMonths(): void
    {
        $this->connectAllowedAthlete();
        $this->repository->method('findLatestForAthlete')->willReturn([]);
        $this->repository->expects($this->never())->method('findBeforeWeek');
        $this->stubActivities([$this->activity('Run', 5000.0, $this->mondayThisWeek + 3600)]);

        $this->recorder->expects($this->never())->method('record');
        $this->recorder
            ->expects($this->once())
            ->method('replaceAll')
            ->with(self::ALLOWED_ATHLETE_ID, $this->countOf($this->resetWeekCount()));

        $stats = $this->provider->refresh();

        self::assertSame(5000.0, $stats[0]->getTotalDistance());
    }

    public function testResetReloadsTheLastFourMonthsAndReplacesTheStoredWeeks(): void
    {
        $this->connectAllowedAthlete();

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

        /** @var WeeklyStat[]|null $replaced */
        $replaced = null;
        $this->recorder
            ->expects($this->once())
            ->method('replaceAll')
            ->willReturnCallback(
                /** @param WeeklyStat[] $stats */
                static function (int $athleteId, array $stats) use (&$replaced): void {
                    $replaced = $stats;
                },
            );
        $this->recorder->expects($this->never())->method('record');

        $stats = $this->provider->reset();

        // Every week from 4 months ago to this week; the history weeks aren't stored.
        self::assertCount($this->resetWeekCount(), $stats);
        self::assertSame(5000.0, $stats[0]->getTotalDistance());
        $oldest = $stats[$this->resetWeekCount() - 1];
        self::assertSame(gmdate('Y-m-d', $resetMonday), $oldest->getFirstDayOfWeek()->format('Y-m-d'));
        self::assertSame(8000.0, $oldest->getTotalDistance());
        self::assertSame(18000.0 / 5, $oldest->getFiveWeekAverage());
        self::assertSame($stats, $replaced);
    }

    public function testTheSessionIsSavedBeforeCallingStrava(): void
    {
        $this->connectAllowedAthlete();

        // A saved session is no longer locked: the athlete's other requests don't wait for Strava.
        $this->stravaClient
            ->expects($this->once())
            ->method('getAthleteActivities')
            ->willReturnCallback(function (): array {
                self::assertFalse($this->session->isStarted());

                return [];
            });

        $this->provider->reset();
    }

    public function testResetFollowsStravaPagination(): void
    {
        $this->connectAllowedAthlete();

        $fullPage = array_fill(0, 200, $this->activity('Run', 10.0, $this->mondayThisWeek + 3600));
        $lastPage = [$this->activity('Run', 10.0, $this->mondayThisWeek + 7200)];

        $this->stravaClient
            ->expects($this->exactly(2))
            ->method('getAthleteActivities')
            ->willReturnCallback(static fn (string|null $before, string|null $after, int $page): array => $page === 1 ? $fullPage : $lastPage);

        $stats = $this->provider->reset();

        self::assertSame(201, $stats[0]->getActivityCount());
    }

    public function testResetWithoutActivitiesStoresEmptyWeeks(): void
    {
        $this->connectAllowedAthlete();
        $this->stubActivities([]);

        $this->recorder
            ->expects($this->once())
            ->method('replaceAll')
            ->with(self::ALLOWED_ATHLETE_ID, $this->countOf($this->resetWeekCount()));

        $stats = $this->provider->reset();

        self::assertSame(0.0, $stats[0]->getTotalDistance());
    }

    public function testLoadOlderWeeksLoadsTheWeeksBeforeTheOldestStoredWeek(): void
    {
        $this->connectAllowedAthlete();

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
        $this->recorder->expects($this->once())->method('record')->with(self::ALLOWED_ATHLETE_ID, $this->countOf(3));
        $this->recorder->expects($this->never())->method('replaceAll');

        $stats = $this->provider->loadOlderWeeks(3);

        self::assertCount(3, $stats);
        self::assertSame(gmdate('Y-m-d', $oldestMonday - self::WEEK), $stats[0]->getFirstDayOfWeek()->format('Y-m-d'));
        self::assertSame(5000.0, $stats[0]->getTotalDistance());
        self::assertSame(gmdate('Y-m-d', $firstMonday), $stats[2]->getFirstDayOfWeek()->format('Y-m-d'));
        self::assertSame(10000.0 / 5, $stats[2]->getFiveWeekAverage());
    }

    public function testLoadOlderWeeksWithNothingStoredLoadsTheLastFourMonths(): void
    {
        $this->connectAllowedAthlete();
        $this->repository->method('findOldestForAthlete')->willReturn(null);
        $this->stubActivities([]);

        $this->recorder
            ->expects($this->once())
            ->method('replaceAll')
            ->with(self::ALLOWED_ATHLETE_ID, $this->countOf($this->resetWeekCount()));

        $this->provider->loadOlderWeeks(10);
    }

    public function testRefreshFailsWhenStoringFails(): void
    {
        $this->connectAllowedAthlete();
        $this->repository->method('findLatestForAthlete')->willReturn([$this->storedWeek($this->mondayThisWeek, 0.0)]);
        $this->repository->method('findBeforeWeek')->willReturn([]);
        $this->stubActivities([$this->activity('Run', 5000.0, $this->mondayThisWeek + 3600)]);

        $this->recorder->method('record')->willThrowException(new RuntimeException('database is down'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('database is down');

        $this->provider->refresh();
    }

    public function testRefreshUsesTheTokenStoredInTheDatabase(): void
    {
        $this->session->set(AthleteGuard::SESSION_KEY, self::ALLOWED_ATHLETE_ID);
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

        $this->provider->refresh();

        // The token is never put in the session.
        self::assertFalse($this->session->has(AthleteGuard::LEGACY_TOKEN_SESSION_KEY));
    }

    public function testRefreshWithoutStoredTokenDisconnectsSoYouCanReconnect(): void
    {
        $this->session->set(AthleteGuard::SESSION_KEY, self::ALLOWED_ATHLETE_ID);

        $this->tokenManager->method('getValidToken')->willThrowException(new AccessTokenMissing());
        $this->clientProvider->expects($this->never())->method('getAPIClient');
        $this->recorder->expects($this->never())->method('record');

        $this->assertThrowsAccessTokenMissing(fn () => $this->provider->refresh());

        self::assertFalse($this->session->has(AthleteGuard::SESSION_KEY));
    }

    public function testRefreshWhenStravaRejectsTheTokenDisconnectsSoYouCanReconnect(): void
    {
        $this->session->set(AthleteGuard::SESSION_KEY, self::ALLOWED_ATHLETE_ID);

        $this->tokenManager
            ->method('getValidToken')
            ->willThrowException(new IdentityProviderException('Bad Request', 400, []));
        $this->clientProvider->expects($this->never())->method('getAPIClient');

        try {
            $this->provider->refresh();
            self::fail('Expected IdentityProviderException.');
        } catch (IdentityProviderException) {
            // Expected.
        }

        self::assertFalse($this->session->has(AthleteGuard::SESSION_KEY));
    }

    public function testRefreshLatestStatsWorksWithoutABrowserSession(): void
    {
        // Console: nothing in the session, the token comes from the database.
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
        $this->repository->method('findLatestForAthlete')->willReturn([$this->storedWeek($this->mondayThisWeek, 0.0)]);
        $this->repository->method('findBeforeWeek')->willReturn([]);
        $this->stubActivities([$this->activity('Run', 5000.0, $this->mondayThisWeek + 3600)]);
        $this->recorder
            ->expects($this->once())
            ->method('record')
            ->with(self::ALLOWED_ATHLETE_ID, $this->countOf(1));

        $stats = $this->provider->refreshLatestStats(self::ALLOWED_ATHLETE_ID);

        self::assertCount(1, $stats);
        self::assertSame(5000.0, $stats[0]->getTotalDistance());
        self::assertSame([], $this->session->all());
    }

    public function testRefreshLatestStatsWithoutStoredTokenThrows(): void
    {
        $this->tokenManager->method('getValidToken')->willThrowException(new AccessTokenMissing());
        $this->clientProvider->expects($this->never())->method('getAPIClient');
        $this->recorder->expects($this->never())->method('record');

        $this->expectException(AccessTokenMissing::class);

        $this->provider->refreshLatestStats(self::ALLOWED_ATHLETE_ID);
    }

    public function testConfirmConnectionForAllowedAthlete(): void
    {
        $this->connectAllowedAthlete();

        self::assertTrue($this->provider->confirmConnection());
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

    private function connectAllowedAthlete(): void
    {
        $this->session->set(AthleteGuard::SESSION_KEY, self::ALLOWED_ATHLETE_ID);

        $this->tokenManager->method('getValidToken')->willReturn($this->validToken());
    }

    /** A null athlete is a session from before #379, which only held the Strava token. */
    private function setSessionAthlete(string|null $athleteId): void
    {
        if ($athleteId === null) {
            $this->session->set(AthleteGuard::LEGACY_TOKEN_SESSION_KEY, $this->validToken());

            return;
        }

        $this->session->set(AthleteGuard::SESSION_KEY, $athleteId);
    }

    private function assertThrowsAccessTokenMissing(callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected AccessTokenMissing to be thrown.');
        } catch (AccessTokenMissing) {
            // Expected.
        }
    }

    private function storedWeek(int $monday, float $runDistance): StravaWeeklyStat
    {
        $stat = new StravaWeeklyStat(self::ALLOWED_ATHLETE_ID, new DateTimeImmutable(gmdate('Y-m-d', $monday)));
        $stat->update($runDistance, 0.0, [$this->activity('Run', $runDistance, $monday + 3600)]);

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

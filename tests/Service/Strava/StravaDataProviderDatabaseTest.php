<?php

declare(strict_types=1);

namespace App\Tests\Service\Strava;

use App\Entity\StravaActivity;
use App\Entity\StravaDayStat;
use App\Entity\StravaWeeklyStat;
use App\Model\Strava\IsoWeek;
use App\Model\Strava\StravaActivityData;
use App\Repository\StravaWeeklyStatRepository;
use App\Service\Strava\ClientProvider;
use App\Service\Strava\StravaDataProvider;
use App\Service\Strava\StravaTokenManager;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Strava\API\Client;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function array_map;
use function time;

/**
 * Integration tests against a real database (Postgres in CI, see .github/workflows/ci.yml).
 * The schema is created by running the migrations before the test suite.
 */
#[Group('database')]
final class StravaDataProviderDatabaseTest extends KernelTestCase
{
    private const int ATHLETE_ID = 12345;

    private EntityManagerInterface $entityManager;

    private StravaWeeklyStatRepository $repository;

    /** @var MockObject&Client */
    private MockObject $stravaClient;

    private StravaDataProvider $provider;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $entityManager = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;

        $repository = $container->get(StravaWeeklyStatRepository::class);
        self::assertInstanceOf(StravaWeeklyStatRepository::class, $repository);
        $this->repository = $repository;

        $this->stravaClient = $this->createMock(Client::class);
        $clientProvider     = $this->createMock(ClientProvider::class);
        $clientProvider->method('getAPIClient')->willReturn($this->stravaClient);

        $tokenManager = $this->createMock(StravaTokenManager::class);
        $tokenManager->method('getValidToken')->willReturn(new AccessToken([
            'access_token' => 'token',
            'refresh_token' => 'refresh',
            'expires' => time() + 3600,
        ]));

        $this->provider = new StravaDataProvider($clientProvider, $this->entityManager, $this->repository, $tokenManager);

        $this->entityManager->getConnection()->executeStatement('DELETE FROM strava_weekly_stat');
    }

    public function testStoresTheDaysAndActivitiesWithStravasId(): void
    {
        $week = $this->persistWeek(self::ATHLETE_ID, '2026-12-21', [
            ['id' => 16000000001, 'sport_type' => 'VirtualRide', 'distance' => 32186.8, 'start_date_local' => '2026-12-22T07:00:00Z'],
            ['id' => 16000000002, 'sport_type' => 'Walk', 'distance' => 2000.0, 'start_date_local' => '2026-12-22T12:00:00Z'],
        ]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $stat = $this->repository->findOneByAthleteAndIsoWeek(self::ATHLETE_ID, 2026, 52);
        self::assertNotNull($stat);
        self::assertSame($week->getWeekStart()->format('Y-m-d'), $stat->getWeekStart()->format('Y-m-d'));
        $tuesday = $stat->getDayStat('Tue');
        self::assertNotNull($tuesday);
        self::assertSame([16000000001, 16000000002], array_map(static fn (StravaActivity $activity): int|null => $activity->getStravaId(), $tuesday->getActivities()));
        self::assertSame(['Bike' => 20.0], $tuesday->getSports());
        self::assertNull($this->repository->findOneByAthleteAndIsoWeek(self::ATHLETE_ID, 2026, 53));
    }

    public function testRefreshingAWeekUpdatesInPlaceAndReplacesItsActivities(): void
    {
        $thisMonday = IsoWeek::weekStartOf();
        $monDate    = $thisMonday->format('Y-m-d');
        $tueDate    = $thisMonday->modify('+1 day')->format('Y-m-d');

        $this->persistWeek(self::ATHLETE_ID, $monDate, [
            ['sport_type' => 'Run', 'distance' => 5000.0, 'start_date_local' => $monDate . 'T08:00:00Z'],
            ['sport_type' => 'Run', 'distance' => 3000.0, 'start_date_local' => $tueDate . 'T08:00:00Z'],
        ]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        // Tuesday's run was deleted on Strava, a ride was added on Monday.
        $this->stravaClient->method('getAthleteActivities')->willReturn([
            ['sport_type' => 'Run', 'distance' => 5000.0, 'start_date_local' => $monDate . 'T08:00:00Z'],
            ['sport_type' => 'Ride', 'distance' => 35000.0, 'start_date_local' => $monDate . 'T17:00:00Z'],
        ]);

        $this->provider->refresh(self::ATHLETE_ID);
        $this->entityManager->clear();

        self::assertSame(1, $this->repository->count([]));
        $stat = $this->findWeek(self::ATHLETE_ID, $monDate);
        self::assertSame(15000.0, $stat->getTotalDistance());
        self::assertSame(['Mon'], array_map(static fn (StravaDayStat $day): string => $day->getDay(), $stat->getDayStats()));
        self::assertSame(2, $stat->getActivityCount());
        $connection = $this->entityManager->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM strava_day_stat'));
        self::assertSame(2, (int) $connection->fetchOne('SELECT COUNT(*) FROM strava_activity'));
    }

    public function testResetDeletesTheAthletesOldWeeksOnly(): void
    {
        $thisMonday = IsoWeek::weekStartOf();
        $monDate    = $thisMonday->format('Y-m-d');

        $this->persistWeek(self::ATHLETE_ID, '2020-01-06', []);
        $this->persistWeek(9876543210, '2020-01-06', []);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $this->stravaClient->method('getAthleteActivities')->willReturn([
            ['sport_type' => 'Run', 'distance' => 9000.0, 'start_date_local' => $monDate . 'T08:00:00Z'],
        ]);

        $this->provider->reset(self::ATHLETE_ID);
        $this->entityManager->clear();

        self::assertSame(9000.0, $this->findWeek(self::ATHLETE_ID, $monDate)->getTotalDistance());
        self::assertNull($this->repository->findByAthleteAndWeeks(self::ATHLETE_ID, ['2020-01-06'])['2020-01-06'] ?? null);

        // Other athletes are untouched.
        self::assertCount(1, $this->repository->findLatestForAthlete(9876543210, 10));
    }

    public function testRecalculateStoredStatsUpdatesTotalsInPlace(): void
    {
        $first  = $this->persistWeek(self::ATHLETE_ID, '2026-11-09', [
            ['sport_type' => 'Ride', 'distance' => 35000.0, 'start_date_local' => '2026-11-09T08:00:00Z'],
        ]);
        $second = $this->persistWeek(self::ATHLETE_ID, '2026-11-16', []);
        $first->setFiveWeekAverage(0.0);
        $second->setFiveWeekAverage(0.0);
        $this->entityManager->flush();

        // Simulate stale stored total_distance and sport column values in the database.
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('UPDATE strava_weekly_stat SET total_distance = 1234.0 WHERE id = ?', [$first->getId()]);
        $connection->executeStatement('UPDATE strava_activity SET sport = NULL');
        $this->entityManager->clear();

        $this->provider->recalculateStoredStats(self::ATHLETE_ID);
        $this->entityManager->clear();

        $recalculatedFirst = $this->findWeek(self::ATHLETE_ID, '2026-11-09');
        self::assertSame(10000.0, $recalculatedFirst->getTotalDistance());
        self::assertSame(10000.0, $recalculatedFirst->getFiveWeekAverage());
        self::assertSame(['Mon' => ['Bike' => 21.75]], $recalculatedFirst->getDays());
        self::assertSame(5000.0, $this->findWeek(self::ATHLETE_ID, '2026-11-16')->getFiveWeekAverage());
    }

    public function testRefreshingAcrossAWeekBoundaryKeepsHistoryUntouched(): void
    {
        $thisMonday = IsoWeek::weekStartOf();
        $lastMonday = $thisMonday->modify('-1 week');
        $twoAgo     = $thisMonday->modify('-2 weeks');

        $past = $this->persistWeek(self::ATHLETE_ID, $twoAgo->format('Y-m-d'), [
            ['sport_type' => 'Run', 'distance' => 10000.0, 'start_date_local' => $twoAgo->format('Y-m-d') . 'T08:00:00Z'],
        ]);
        $past->setFiveWeekAverage(9999.0);
        $this->persistWeek(self::ATHLETE_ID, $lastMonday->format('Y-m-d'), [
            ['sport_type' => 'Run', 'distance' => 3000.0, 'start_date_local' => $lastMonday->format('Y-m-d') . 'T08:00:00Z'],
        ]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $this->stravaClient->method('getAthleteActivities')->willReturn([
            ['sport_type' => 'Run', 'distance' => 3000.0, 'start_date_local' => $lastMonday->format('Y-m-d') . 'T08:00:00Z'],
            ['sport_type' => 'Run', 'distance' => 5000.0, 'start_date_local' => $lastMonday->modify('+6 days')->format('Y-m-d') . 'T08:00:00Z'],
            ['sport_type' => 'Run', 'distance' => 6000.0, 'start_date_local' => $thisMonday->format('Y-m-d') . 'T08:00:00Z'],
        ]);

        $this->provider->refresh(self::ATHLETE_ID);
        $this->entityManager->clear();

        self::assertSame(9999.0, $this->findWeek(self::ATHLETE_ID, $twoAgo->format('Y-m-d'))->getFiveWeekAverage());
        self::assertSame(8000.0, $this->findWeek(self::ATHLETE_ID, $lastMonday->format('Y-m-d'))->getTotalDistance());
        self::assertSame(9000.0, $this->findWeek(self::ATHLETE_ID, $lastMonday->format('Y-m-d'))->getFiveWeekAverage());
        self::assertSame(6000.0, $this->findWeek(self::ATHLETE_ID, $thisMonday->format('Y-m-d'))->getTotalDistance());
        self::assertSame(8000.0, $this->findWeek(self::ATHLETE_ID, $thisMonday->format('Y-m-d'))->getFiveWeekAverage());
    }

    public function testSameWeekForDifferentAthletesIsStoredSeparately(): void
    {
        $this->persistWeek(self::ATHLETE_ID, '2026-11-16', [
            ['sport_type' => 'Run', 'distance' => 5000.0, 'start_date_local' => '2026-11-16T08:00:00Z'],
        ]);
        $this->persistWeek(9876543210, '2026-11-16', [
            ['sport_type' => 'Run', 'distance' => 1000.0, 'start_date_local' => '2026-11-16T08:00:00Z'],
        ]);
        $this->entityManager->flush();
        $this->entityManager->clear();

        self::assertSame(2, $this->repository->count([]));
        self::assertSame(5000.0, $this->findWeek(self::ATHLETE_ID, '2026-11-16')->getTotalDistance());
        self::assertSame(1000.0, $this->findWeek(9876543210, '2026-11-16')->getTotalDistance());
    }

    public function testDatabaseRejectsDuplicateAthleteWeek(): void
    {
        $this->entityManager->persist(new StravaWeeklyStat(self::ATHLETE_ID, new DateTimeImmutable('2026-11-16')));
        $this->entityManager->flush();

        $this->entityManager->persist(new StravaWeeklyStat(self::ATHLETE_ID, new DateTimeImmutable('2026-11-16')));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->entityManager->flush();
    }

    public function testFindLatestAndFindBeforeWeekReturnNewestFirstAndCountWeeksNotActivities(): void
    {
        $activities = static fn (string $monday): array => [
            ['sport_type' => 'Run', 'distance' => 5000.0, 'start_date_local' => $monday . 'T08:00:00Z'],
            ['sport_type' => 'Run', 'distance' => 3000.0, 'start_date_local' => $monday . 'T18:00:00Z'],
            ['sport_type' => 'Swim', 'distance' => 1000.0, 'start_date_local' => $monday . 'T12:00:00Z'],
        ];
        $this->persistWeek(self::ATHLETE_ID, '2026-11-02', $activities('2026-11-02'));
        $this->persistWeek(self::ATHLETE_ID, '2026-11-09', $activities('2026-11-09'));
        $this->persistWeek(self::ATHLETE_ID, '2026-11-16', $activities('2026-11-16'));
        $this->persistWeek(9876543210, '2026-11-23', []);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $latest = $this->repository->findLatestForAthlete(self::ATHLETE_ID, 2);
        self::assertSame(['2026-11-16', '2026-11-09'], array_map(static fn (StravaWeeklyStat $week): string => $week->getWeekStart()->format('Y-m-d'), $latest));
        self::assertSame([3, 3], array_map(static fn (StravaWeeklyStat $week): int => $week->getActivityCount(), $latest));

        $before = $this->repository->findBeforeWeek(self::ATHLETE_ID, new DateTimeImmutable('2026-11-16'), 2);
        self::assertSame(['2026-11-09', '2026-11-02'], array_map(static fn (StravaWeeklyStat $week): string => $week->getWeekStart()->format('Y-m-d'), $before));
        self::assertSame([3, 3], array_map(static fn (StravaWeeklyStat $week): int => $week->getActivityCount(), $before));
    }

    private function findWeek(int $athleteId, string $weekStart): StravaWeeklyStat
    {
        $stat = $this->repository->findByAthleteAndWeeks($athleteId, [$weekStart])[$weekStart] ?? null;
        self::assertInstanceOf(StravaWeeklyStat::class, $stat, 'Week ' . $weekStart . ' was not stored.');

        return $stat;
    }

    /** @param list<array<string, mixed>> $activities */
    private function persistWeek(int $athleteId, string $monday, array $activities): StravaWeeklyStat
    {
        $stat = new StravaWeeklyStat($athleteId, new DateTimeImmutable($monday));
        $stat->replaceActivities(array_map(StravaActivityData::fromStrava(...), $activities));
        $this->entityManager->persist($stat);

        return $stat;
    }
}

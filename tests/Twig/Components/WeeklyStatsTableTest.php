<?php

declare(strict_types=1);

namespace App\Tests\Twig\Components;

use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\AccessTokenMissing;
use App\Model\Strava\StravaActivityData;
use App\Repository\StravaWeeklyStatRepository;
use App\Service\Strava\AthleteGuard;
use App\Service\Strava\StravaDataProvider;
use App\Twig\Components\WeeklyStatsTable;
use DateTime;
use DateTimeImmutable;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;
use Throwable;

use function array_unique;
use function sprintf;
use function trim;

final class WeeklyStatsTableTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    /** In STRAVA_ATHLETE_IDS of the test environment. */
    private const int ATHLETE_ID = 67890;

    private KernelBrowser $client;

    /** @var MockObject&StravaDataProvider */
    private MockObject $stravaDataProvider;

    /** @var MockObject&StravaWeeklyStatRepository */
    private MockObject $repository;

    private string $sessionId = '';

    protected function setUp(): void
    {
        // Live actions (call()) go through a real HTTP request. By default the test client reboots the
        // kernel before each request, which would drop the mocks from the container.
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->stravaDataProvider = $this->createMock(StravaDataProvider::class);
        self::getContainer()->set(StravaDataProvider::class, $this->stravaDataProvider);
        $this->repository = $this->createMock(StravaWeeklyStatRepository::class);
        self::getContainer()->set(StravaWeeklyStatRepository::class, $this->repository);

        $this->connect(self::ATHLETE_ID);
    }

    public function testInitialRenderShowsTheConnectedAthletesStoredWeeks(): void
    {
        $this->repository
            ->expects($this->once())
            ->method('findLatestForAthlete')
            ->with(self::ATHLETE_ID, 20)  // INITIAL_VISIBLE_WEEKS
            ->willReturn($this->buildWeeklyStats(3));

        $rendered = (string) $this->component()->render();

        $this->assertStringContainsString('Load more', $rendered);
        $this->assertStringNotContainsString('is-danger', $rendered);
    }

    public function testPageLoadReadsFromDatabaseAndDoesNotCallStrava(): void
    {
        $this->repository
            ->expects($this->once())
            ->method('findLatestForAthlete')
            ->willReturn($this->buildWeeklyStats(3));
        $this->stravaDataProvider->expects($this->never())->method('refresh');

        $this->component()->render();
    }

    public function testEmptyDatabaseAsksToRefresh(): void
    {
        $this->repository->method('findLatestForAthlete')->willReturn([]);

        $rendered = (string) $this->component()->render();

        $this->assertStringContainsString('No stored data yet', $rendered);
        $this->assertStringNotContainsString('is-danger', $rendered);
    }

    public function testNotConnectedAsksToConnectInsteadOfShowingNoData(): void
    {
        // E.g. the session ran out while the page was open, then "Load more". The stats are private.
        $this->client->getCookieJar()->clear();
        $this->repository->expects($this->never())->method('findLatestForAthlete');

        $rendered = (string) $this->component()->render();

        $this->assertStringContainsString('No access token. Please connect to Strava.', $rendered);
        $this->assertStringContainsString('is-danger', $rendered);
        $this->assertStringNotContainsString('No stored data yet', $rendered);
    }

    public function testAnotherAllowedAthleteSeesTheirOwnWeeks(): void
    {
        $this->connect(12345);
        $this->repository
            ->expects($this->once())
            ->method('findLatestForAthlete')
            ->with(12345, 20)
            ->willReturn([]);

        $this->component()->render();
    }

    public function testLoadMorePastTheStoredWeeksLoadsTheOlderWeeksFromStrava(): void
    {
        // 25 stored weeks before Load more, all 30 after.
        $this->repository
            ->method('findLatestForAthlete')
            ->willReturnOnConsecutiveCalls($this->buildWeeklyStats(25), $this->buildWeeklyStats(30));
        $this->stravaDataProvider
            ->expects($this->once())
            ->method('loadOlderWeeks')
            ->with(self::ATHLETE_ID, 5)
            ->willReturn([]);

        $component = $this->directComponent();
        $component->loadMore();

        $this->assertCount(30, $component->getWeeklyStats());
    }

    public function testLoadMoreWithinTheStoredWeeksDoesNotCallStrava(): void
    {
        $this->repository->method('findLatestForAthlete')->willReturn($this->buildWeeklyStats(30));
        $this->stravaDataProvider->expects($this->never())->method('loadOlderWeeks');

        $component = $this->directComponent();
        $component->loadMore();

        $this->assertCount(30, $component->getWeeklyStats());
    }

    public function testADayHasAMenuOfItsActivities(): void
    {
        $week = $this->weekWithActivities('monday this week', ['Mon' => ['Run']]);
        $this->repository->method('findLatestForAthlete')->willReturn([$week]);

        $rendered = $this->component()->render();
        $day      = $rendered->crawler()->filter('.dropdown[data-controller="dropdown"]');

        $this->assertCount(1, $day);
        $button = $day->filter('button.dropdown-trigger');
        $this->assertSame('false', $button->attr('aria-expanded'));
        $menu = $day->filter('.dropdown-menu');
        $this->assertSame($button->attr('aria-controls'), $menu->attr('id'));
        $this->assertStringContainsString('5 mi', $menu->text());
        // The icons on phones, under the miles.
        $this->assertCount(1, $day->filter('.strava-day-icons .fa-person-running'));
        $this->assertStringNotContainsString('symfony--ux-chartjs', (string) $rendered);
    }

    public function testADayShowsItsRelativeMilesAndTheWeekItsTotals(): void
    {
        // Tue: a 5 mile run and a 10 mile ride (/ 3.5); a walk is listed but doesn't count.
        $week = new StravaWeeklyStat(self::ATHLETE_ID, new DateTimeImmutable('2026-11-16'));
        $week->replaceActivities([
            StravaActivityData::fromStrava(['sport_type' => 'Run', 'distance' => 5 * 1609.34, 'start_date_local' => '2026-11-17T08:00:00Z']),
            StravaActivityData::fromStrava(['sport_type' => 'Ride', 'distance' => 10 * 1609.34, 'start_date_local' => '2026-11-17T18:00:00Z']),
            StravaActivityData::fromStrava(['sport_type' => 'Walk', 'distance' => 1609.34, 'start_date_local' => '2026-11-17T20:00:00Z']),
        ]);
        $week->setFiveWeekAverage(20 * 1609.34);
        $this->repository->method('findLatestForAthlete')->willReturn([$week]);

        $crawler = $this->component()->render()->crawler();
        $cells   = $crawler->filter('tbody tr')->first()->children();

        $this->assertSame('11.16', $cells->eq(0)->text());
        $this->assertSame('7.9', $cells->eq(2)->filter('.icon-text > span')->first()->text());
        $this->assertCount(1, $cells->eq(2)->filter('.strava-day-icons .fa-person-biking'));
        $this->assertCount(3, $cells->eq(2)->filter('.dropdown-item'));
        $this->assertCount(1, $cells->eq(2)->filter('.dropdown-item .fa-circle-question'));
        $this->assertStringContainsString('7.9', $cells->eq(8)->text());
        $this->assertStringContainsString('20', $cells->eq(9)->text());
    }

    public function testADayWithOnlyAWalkIsEmpty(): void
    {
        // A walk doesn't count towards the miles.
        $week = $this->weekWithActivities('monday this week', ['Mon' => ['Walk']]);
        $this->repository->method('findLatestForAthlete')->willReturn([$week]);

        $crawler = $this->component()->render()->crawler();

        $this->assertCount(0, $crawler->filter('.dropdown'));
        $this->assertSame('', trim($crawler->filter('tbody tr')->first()->children()->eq(1)->text()));
    }

    public function testAVirtualRideIsListedAsARide(): void
    {
        $week = $this->weekWithActivities('monday this week', ['Mon' => ['VirtualRide']]);
        $this->repository->method('findLatestForAthlete')->willReturn([$week]);

        $menu = $this->component()->render()->crawler()->filter('.dropdown-menu');

        $this->assertSame('Ride', $menu->filter('.dropdown-item .has-text-grey')->text());
    }

    public function testTheMenusOpenTowardsTheTable(): void
    {
        // Newest first, like the repository.
        $this->repository->method('findLatestForAthlete')->willReturn([
            $this->weekWithActivities('monday this week', ['Mon' => ['Run'], 'Sun' => ['Run', 'Ride']]),
            $this->weekWithActivities('monday this week -1 week', ['Mon' => ['Run']]),
            $this->weekWithActivities('monday this week -2 weeks', ['Mon' => ['Run']]),
        ]);

        $crawler = $this->component()->render()->crawler();
        $classes = $crawler->filter('tbody tr')->each(
            static fn (Crawler $row): array => $row->filter('.dropdown')->each(
                static fn (Crawler $day): string => (string) $day->attr('class'),
            ),
        );

        // First row: Mon opens to the right and down; Sun (several activities, hover too) to the left.
        $this->assertStringNotContainsString('is-right', $classes[0][0]);
        $this->assertStringNotContainsString('is-up', $classes[0][0]);
        $this->assertStringNotContainsString('strava-day--several', $classes[0][0]);
        $this->assertStringContainsString('is-right', $classes[0][1]);
        $this->assertStringContainsString('strava-day--several', $classes[0][1]);
        // The last 2 rows open upwards.
        $this->assertStringContainsString('is-up', $classes[1][0]);
        $this->assertStringContainsString('is-up', $classes[2][0]);
        // Unique menus.
        $ids = $crawler->filter('.dropdown-menu')
            ->each(static fn (Crawler $menu): string => (string) $menu->attr('id'));
        $this->assertSame($ids, array_unique($ids));
    }

    public function testRefreshAndResetTellTheChartToReload(): void
    {
        $this->stravaDataProvider->method('refresh')->willReturn([]);
        $this->stravaDataProvider->method('reset')->willReturn([]);
        $this->repository->method('findLatestForAthlete')->willReturn($this->buildWeeklyStats(3));

        foreach (['refresh', 'reset'] as $action) {
            $component = $this->component()->call($action);
            $this->assertComponentDispatchBrowserEvent($component, WeeklyStatsTable::REFRESHED_EVENT);
        }
    }

    public function testLoadMoreIncreasesLimit(): void
    {
        $this->repository->method('findLatestForAthlete')->willReturn($this->buildWeeklyStats(40));
        $component = $this->directComponent();

        $this->assertSame(20, $component->visibleWeeks);

        $component->loadMore();
        $this->assertSame(30, $component->visibleWeeks);

        $component->loadMore();
        $this->assertSame(40, $component->visibleWeeks);
    }

    public function testRefreshUpdatesTheLatestWeekThenReloadsFromTheDatabase(): void
    {
        $this->stravaDataProvider
            ->expects($this->once())
            ->method('refresh')
            ->with(self::ATHLETE_ID)
            ->willReturn([]);
        $this->stravaDataProvider->expects($this->never())->method('reset');
        $this->repository->method('findLatestForAthlete')->willReturn($this->buildWeeklyStats(3));

        $component = $this->component();
        $rendered  = (string) $component->render();

        $this->assertStringContainsString('Refresh', $rendered);
        $this->assertStringContainsString('Reset', $rendered);
        $this->assertStringNotContainsString('Updated with fresh Strava data', $rendered);

        $rendered = (string) $component->call('refresh')->render();

        $this->assertStringContainsString('Updated with fresh Strava data', $rendered);
        $this->assertStringNotContainsString('is-danger', $rendered);
        $this->assertStringNotContainsString('Your activity data has been reset', $rendered);
    }

    public function testResetReloadsTheLastMonths(): void
    {
        $this->stravaDataProvider
            ->expects($this->once())
            ->method('reset')
            ->with(self::ATHLETE_ID)
            ->willReturn([]);
        $this->stravaDataProvider->expects($this->never())->method('refresh');
        $this->repository->method('findLatestForAthlete')->willReturn($this->buildWeeklyStats(20));

        $rendered = (string) $this->component()
            ->call('reset')
            ->render();

        $this->assertStringContainsString('Your activity data has been reset', $rendered);
        $this->assertStringContainsString('fa-person-running', $rendered);
        $this->assertStringNotContainsString('is-danger', $rendered);
    }

    public function testTheSessionIsSavedBeforeCallingStrava(): void
    {
        $this->repository->method('findLatestForAthlete')->willReturn([]);
        $this->stravaDataProvider
            ->expects($this->once())
            ->method('reset')
            ->willReturnCallback(static function (): array {
                // A saved session is no longer locked: the athlete's other requests don't wait for Strava.
                $requestStack = self::getContainer()->get('request_stack');
                self::assertInstanceOf(RequestStack::class, $requestStack);
                self::assertFalse($requestStack->getSession()->isStarted());

                return [];
            });

        $this->component()->call('reset');
    }

    #[DataProvider('stravaConnectionErrors')]
    public function testATokenErrorRedirectsToTheConnectPageAndDisconnects(string $action, Throwable $error): void
    {
        $this->stravaDataProvider
            ->expects($this->once())
            ->method($action)
            ->willThrowException($error);
        $this->repository->method('findLatestForAthlete')->willReturn($this->buildWeeklyStats(3));

        $response = $this->component()
            ->call($action)
            ->response();

        $this->assertStringContainsString('/strava/connect/entry', (string) $response->headers->get('Location'));
        // So the connect page offers a new login instead of redirecting back.
        $this->assertFalse($this->storedSession()->has(AthleteGuard::SESSION_KEY));
    }

    /** @return array<string, array{string, Throwable}> */
    public static function stravaConnectionErrors(): array
    {
        return [
            'refresh, no stored token' => ['refresh', new AccessTokenMissing()],
            'refresh, token rejected' => ['refresh', new IdentityProviderException('Bad Request', 400, [])],
            'reset, no stored token' => ['reset', new AccessTokenMissing()],
            'reset, token rejected' => ['reset', new IdentityProviderException('Bad Request', 400, [])],
        ];
    }

    /** @return array<string, array{string|null}> */
    public static function disallowedAthletes(): array
    {
        return [
            'another athlete' => ['99999'],
            'legacy session with only a token' => [null],
        ];
    }

    #[DataProvider('disallowedAthletes')]
    public function testAStravaActionOfADisallowedAthleteRedirectsAndClearsTheSession(string|null $athleteId): void
    {
        $this->connect($athleteId);
        $this->stravaDataProvider->expects($this->never())->method('refresh');

        $response = $this->component()->call('refresh')->response();

        $this->assertStringContainsString('/strava/connect/entry', (string) $response->headers->get('Location'));
        $session = $this->storedSession();
        $this->assertFalse($session->has(AthleteGuard::SESSION_KEY));
        $this->assertFalse($session->has(AthleteGuard::LEGACY_TOKEN_SESSION_KEY));
    }

    #[DataProvider('stravaActions')]
    public function testOtherRefreshOrResetErrorsAreShownAboveTheStoredWeeks(string $action): void
    {
        $this->stravaDataProvider
            ->expects($this->once())
            ->method($action)
            ->willThrowException(new RuntimeException('Strava is down'));
        $this->repository->method('findLatestForAthlete')->willReturn($this->buildWeeklyStats(3));

        $rendered = (string) $this->component()
            ->call($action)
            ->render();

        $this->assertStringContainsString('Could not update the stats. Try again later.', $rendered);
        $this->assertStringNotContainsString('Strava is down', $rendered);
        // The stored weeks and the buttons stay, to try again.
        $this->assertStringContainsString('Load more', $rendered);
        $this->assertStringContainsString('data-live-action-param="refresh"', $rendered);
        $this->assertStringNotContainsString('No stored data yet', $rendered);
        $this->assertStringNotContainsString('Updated with fresh Strava data', $rendered);
        // Still connected: only token errors disconnect.
        $this->assertTrue($this->storedSession()->has(AthleteGuard::SESSION_KEY));
    }

    /** @return array<string, array{string}> */
    public static function stravaActions(): array
    {
        return ['refresh' => ['refresh'], 'reset' => ['reset']];
    }

    public function testAFailedRefreshIsLogged(): void
    {
        $this->stravaDataProvider->method('refresh')->willThrowException(new RuntimeException('Strava is down'));
        $this->repository->method('findLatestForAthlete')->willReturn($this->buildWeeklyStats(3));

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Strava is down'));

        $component = $this->directComponent($logger);
        $component->refresh();

        $this->assertSame('Could not update the stats. Try again later.', $component->getActionError());
        $this->assertNull($component->getError());
    }

    public function testAFailedRefreshDoesNotReloadTheChart(): void
    {
        $this->stravaDataProvider->method('refresh')->willThrowException(new RuntimeException('database is down'));

        $component = $this->component()->call('refresh');

        $this->assertComponentNotDispatchBrowserEvent($component, WeeklyStatsTable::REFRESHED_EVENT);
    }

    public function testADatabaseErrorIsShownAndLogged(): void
    {
        $this->repository
            ->method('findLatestForAthlete')
            ->willThrowException(new RuntimeException('database is down'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with($this->stringContains('database is down'));

        $component = $this->directComponent($logger);

        $this->assertSame('Application error: database is down', $component->getError());
    }

    public function testNotConnectedIsNotLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $component = new WeeklyStatsTable(
            $this->stravaDataProvider,
            $this->repository,
            new AthleteGuard((string) self::ATHLETE_ID),
            new RequestStack([new Request()]),
            $logger,
        );

        $this->assertNotNull($component->getError());
    }

    private function component(): TestLiveComponent
    {
        return $this->createLiveComponent('WeeklyStatsTable', [], $this->client);
    }

    /** The component outside of a request, for the athlete of the test, e.g. to call an action directly. */
    private function directComponent(LoggerInterface|null $logger = null): WeeklyStatsTable
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(AthleteGuard::SESSION_KEY, self::ATHLETE_ID);
        $request = new Request();
        $request->setSession($session);
        $request->cookies->set($session->getName(), 'session-id');

        return new WeeklyStatsTable(
            $this->stravaDataProvider,
            $this->repository,
            new AthleteGuard((string) self::ATHLETE_ID),
            new RequestStack([$request]),
            $logger ?? $this->createMock(LoggerInterface::class),
        );
    }

    /**
     * Connects the test client's session as the athlete; null is a session from before #379, which only
     * held the Strava token.
     */
    private function connect(int|string|null $athleteId): void
    {
        $session = $this->sessionFactory()->createSession();
        if ($athleteId === null) {
            $session->set(AthleteGuard::LEGACY_TOKEN_SESSION_KEY, 'legacy-token');
        } else {
            $session->set(AthleteGuard::SESSION_KEY, $athleteId);
        }

        $session->save();
        $this->sessionId = $session->getId();

        $this->client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
    }

    /** The test client's session as stored after the request. */
    private function storedSession(): SessionInterface
    {
        $session = $this->sessionFactory()->createSession();
        $session->setId($this->sessionId);
        $session->start();

        return $session;
    }

    private function sessionFactory(): SessionFactoryInterface
    {
        $sessionFactory = self::getContainer()->get('session.factory');
        self::assertInstanceOf(SessionFactoryInterface::class, $sessionFactory);

        return $sessionFactory;
    }

    /**
     * A stored week of 5-mile activities, e.g. ['Mon' => ['Run'], 'Sun' => ['Run', 'Ride']].
     *
     * @param array<string, list<string>> $days
     */
    private function weekWithActivities(string $monday, array $days): StravaWeeklyStat
    {
        $start      = new DateTimeImmutable($monday);
        $activities = [];
        foreach ($days as $day => $sports) {
            $date = $start->modify($day === 'Mon' ? '+0 days' : 'next ' . $day);
            foreach ($sports as $sport) {
                $activities[] = StravaActivityData::fromStrava([
                    'sport_type' => $sport,
                    'distance' => 5 * 1609.34,
                    'start_date_local' => $date->format('Y-m-d') . 'T08:00:00Z',
                ]);
            }
        }

        $week = new StravaWeeklyStat(self::ATHLETE_ID, $start);
        $week->replaceActivities($activities);

        return $week;
    }

    /**
     * $count stored weeks for consecutive Mondays ending last week.
     *
     * @return list<StravaWeeklyStat>
     */
    private function buildWeeklyStats(int $count): array
    {
        $stats  = [];
        $monday = new DateTime('last monday');

        for ($i = $count - 1; $i >= 0; $i--) {
            $date    = clone $monday;
            $stats[] = new StravaWeeklyStat(
                self::ATHLETE_ID,
                DateTimeImmutable::createFromMutable($date->modify(sprintf('-%d weeks', $i)))->setTime(0, 0),
            );
        }

        return $stats;
    }
}

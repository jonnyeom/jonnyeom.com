<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Entity\StravaWeeklyPlan;
use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\InvalidPlan;
use App\Mcp\PlanTools;
use App\Model\Strava\IsoWeek;
use App\Model\Strava\StravaActivityData;
use App\Repository\StravaWeeklyPlanRepository;
use App\Repository\StravaWeeklyStatRepository;
use App\Service\Strava\WeeklyPlanManager;
use DateTimeImmutable;
use Jose\Component\KeyManagement\JWKFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security;

use function array_filter;
use function array_keys;
use function array_values;
use function json_decode;
use function json_encode;
use function str_starts_with;

use const JSON_THROW_ON_ERROR;

/** The MCP server over HTTP: OAuth (the fake Auth0's tokens) and the plan tools. */
final class PlanToolsTest extends WebTestCase
{
    private KernelBrowser $client;

    private StravaWeeklyPlanRepository&MockObject $planRepository;

    private WeeklyPlanManager&MockObject $planManager;

    private StravaWeeklyStatRepository&MockObject $statRepository;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->planRepository = $this->createMock(StravaWeeklyPlanRepository::class);
        self::getContainer()->set(StravaWeeklyPlanRepository::class, $this->planRepository);
        $this->planManager = $this->createMock(WeeklyPlanManager::class);
        self::getContainer()->set(WeeklyPlanManager::class, $this->planManager);
        $this->statRepository = $this->createMock(StravaWeeklyStatRepository::class);
        self::getContainer()->set(StravaWeeklyStatRepository::class, $this->statRepository);
    }

    public function testWithoutATokenTheClientIsToldWhereToGetOne(): void
    {
        $this->rpc('initialize', self::initializeParams(), token: null);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame(
            'WWW-Authenticate',
            'Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"',
        );
    }

    public function testTheProtectedResourceMetadataNamesAuth0(): void
    {
        $this->client->request('GET', '/.well-known/oauth-protected-resource/mcp');

        self::assertResponseIsSuccessful();
        $metadata = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('http://localhost/mcp', $metadata['resource']);
        self::assertSame([FakeAuthorizationServer::ISSUER], $metadata['authorization_servers']);
        self::assertSame(['plan:read', 'plan:write', 'stats:read'], $metadata['scopes_supported']);
    }

    /** @return iterable<string, array{string}> */
    public static function rejectedTokens(): iterable
    {
        $otherKey = (new JWKFactory())->rsa(2048, ['alg' => 'RS256', 'kid' => 'test-key']);

        yield 'signed by another key' => [FakeAuthorizationServer::token(key: $otherKey)];
        yield 'for another API' => [FakeAuthorizationServer::token(['aud' => 'https://other.test/api'])];
        yield 'from another issuer' => [FakeAuthorizationServer::token(['iss' => 'https://evil.test/'])];
        yield 'expired' => [FakeAuthorizationServer::token(['iat' => 1_000, 'exp' => 2_000])];
        yield 'an ID token' => [FakeAuthorizationServer::token(type: 'JWT')];
        yield 'of a user with no athlete' => [FakeAuthorizationServer::token(['sub' => 'auth0|stranger'])];
        yield 'of an athlete no longer allowed' => [FakeAuthorizationServer::token(['sub' => 'auth0|not-allowed'])];
    }

    #[DataProvider('rejectedTokens')]
    public function testATokenIsRejected(string $token): void
    {
        $this->rpc('initialize', self::initializeParams(), token: $token);

        self::assertResponseStatusCodeSame(401);
        $challenge = (string) $this->client->getResponse()->headers->get('WWW-Authenticate');
        self::assertStringContainsString('error="invalid_token"', $challenge);
    }

    public function testATokenWithoutThePlanScopeIsForbidden(): void
    {
        $token = FakeAuthorizationServer::token(['scope' => 'openid']);
        $this->rpc('initialize', self::initializeParams(), token: $token);

        self::assertResponseStatusCodeSame(403);
        $challenge = (string) $this->client->getResponse()->headers->get('WWW-Authenticate');
        self::assertStringContainsString('insufficient_scope', $challenge);
    }

    public function testGetWeekPlanIsTheAthletesOwnWeek(): void
    {
        $this->freezeDate('2026-12-16');
        $this->planRepository
            ->expects($this->once())
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 52)
            ->willReturn(self::plan());
        $this->statRepository->expects($this->never())->method('findOneByAthleteAndIsoWeek');

        $week = $this->callTool('get-week-plan', ['year' => 2026, 'week' => 52]);

        self::assertSame('2026-12-21', $week['weekStart']);
        self::assertSame('FTP build phase 1 week 4', $week['name']);
        self::assertSame('Recovery week', $week['notes']);
        self::assertCount(7, $week['days']);
        self::assertSame(
            ['day' => 'Mon', 'date' => '2026-12-21', 'name' => null, 'sports' => [], 'notes' => null],
            $week['days'][0],
        );
        self::assertSame(
            [
                'day' => 'Tue',
                'date' => '2026-12-22',
                'name' => 'FTP Ride 1hr & Legs',
                'sports' => ['Bike' => 20],
                'notes' => 'FTP ride: 6-8 x 5 min',
            ],
            $week['days'][1],
        );
        self::assertSame(['Run' => 5], $week['days'][3]['sports']);
    }

    public function testGetWeekPlanOfAWeekWithoutAPlan(): void
    {
        $this->freezeDate('2026-12-23');
        $this->planRepository->method('findOneByAthleteAndIsoWeek')->willReturn(null);
        $this->statRepository->expects($this->never())->method('findOneByAthleteAndIsoWeek');

        $week = $this->callTool('get-week-plan', ['year' => 2026, 'week' => 53]);

        self::assertSame('2026-12-28', $week['weekStart']);
        self::assertNull($week['notes']);
        self::assertSame('2027-01-03', $week['days'][6]['date']);
        self::assertSame([], $week['days'][6]['sports']);
        // decoded as arrays above: the JSON has an object, like a planned day's
        self::assertStringContainsString('"sports":{}', (string) $this->client->getResponse()->getContent());
    }

    public function testGetWeekPlanOfAPastWeekReturnsStatsFormattedAsAPlan(): void
    {
        $this->freezeDate('2026-12-23');
        $this->planRepository->expects($this->never())->method('findOneByAthleteAndIsoWeek');
        $this->statRepository
            ->expects($this->once())
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 51)
            ->willReturn(self::stat());

        $week = $this->callTool('get-week-plan', ['year' => 2026, 'week' => 51]);

        self::assertSame(2026, $week['year']);
        self::assertSame(51, $week['week']);
        self::assertSame('2026-12-14', $week['weekStart']);
        self::assertNull($week['name']);
        self::assertNull($week['notes']);
        self::assertCount(7, $week['days']);
        self::assertSame(
            ['day' => 'Mon', 'date' => '2026-12-14', 'name' => null, 'sports' => [], 'notes' => null],
            $week['days'][0],
        );
        self::assertSame(
            ['day' => 'Tue', 'date' => '2026-12-15', 'name' => null, 'sports' => ['Run' => 5, 'Bike' => 10], 'notes' => null],
            $week['days'][1],
        );
        self::assertStringContainsString('"sports":{}', (string) $this->client->getResponse()->getContent());
    }

    public function testGetWeekPlanOfTheCurrentWeekMixesPastStatsAndUpcomingPlan(): void
    {
        // Wednesday of ISO week 52 (2026-12-21..2026-12-27).
        $this->freezeDate('2026-12-23');

        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-12-21'));
        $plan->update(
            ['Tue' => ['Bike' => 20], 'Wed' => ['Run' => 6], 'Thu' => ['Swim' => 1]],
            'Build week',
            ['Tue' => 'Planned ride', 'Wed' => 'Tempo run'],
            'Phase 1 week 5',
            ['Tue' => 'FTP Ride', 'Wed' => 'Tempo'],
        );

        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-12-21'));
        $stat->replaceActivities([
            StravaActivityData::fromStrava(['id' => 10, 'sport_type' => 'Run', 'distance' => 4 * 1609.34, 'start_date_local' => '2026-12-21T07:00:00Z']),
            StravaActivityData::fromStrava(['id' => 11, 'sport_type' => 'Ride', 'distance' => 15 * 1609.34, 'start_date_local' => '2026-12-22T07:00:00Z']),
            // Activity already logged today: today still uses the plan.
            StravaActivityData::fromStrava(['id' => 12, 'sport_type' => 'Run', 'distance' => 3 * 1609.34, 'start_date_local' => '2026-12-23T07:00:00Z']),
        ]);

        $this->planRepository
            ->expects($this->once())
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 52)
            ->willReturn($plan);
        $this->statRepository
            ->expects($this->once())
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 52)
            ->willReturn($stat);

        $week = $this->callTool('get-week-plan', ['year' => 2026, 'week' => 52]);

        self::assertSame('Phase 1 week 5', $week['name']);
        self::assertSame('Build week', $week['notes']);
        // Mon & Tue (before today): actual stats.
        self::assertSame(
            ['day' => 'Mon', 'date' => '2026-12-21', 'name' => null, 'sports' => ['Run' => 4], 'notes' => null],
            $week['days'][0],
        );
        self::assertSame(
            ['day' => 'Tue', 'date' => '2026-12-22', 'name' => null, 'sports' => ['Bike' => 15], 'notes' => null],
            $week['days'][1],
        );
        // Wed (today) and Thu (future): plan.
        self::assertSame(
            ['day' => 'Wed', 'date' => '2026-12-23', 'name' => 'Tempo', 'sports' => ['Run' => 6], 'notes' => 'Tempo run'],
            $week['days'][2],
        );
        self::assertSame(
            ['day' => 'Thu', 'date' => '2026-12-24', 'name' => null, 'sports' => ['Swim' => 1], 'notes' => null],
            $week['days'][3],
        );
    }

    public function testGetWeekPlanOfAPastWeekWithoutStatsReturnsEmptyDays(): void
    {
        $this->freezeDate('2026-12-23');
        $this->planRepository->expects($this->never())->method('findOneByAthleteAndIsoWeek');
        $this->statRepository->method('findOneByAthleteAndIsoWeek')->willReturn(null);

        $week = $this->callTool('get-week-plan', ['year' => 2026, 'week' => 51]);

        self::assertSame('2026-12-14', $week['weekStart']);
        self::assertNull($week['name']);
        self::assertNull($week['notes']);
        self::assertCount(7, $week['days']);
        self::assertSame([], $week['days'][0]['sports']);
        self::assertStringContainsString('"sports":{}', (string) $this->client->getResponse()->getContent());
    }

    public function testGetWeekPlanOnMondayUsesOnlyThePlan(): void
    {
        $this->freezeDate('2026-12-21');
        $this->planRepository
            ->expects($this->once())
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 52)
            ->willReturn(self::plan());
        $this->statRepository->expects($this->never())->method('findOneByAthleteAndIsoWeek');

        $week = $this->callTool('get-week-plan', ['year' => 2026, 'week' => 52]);

        self::assertSame('FTP build phase 1 week 4', $week['name']);
        self::assertSame(['Bike' => 20], $week['days'][1]['sports']);
    }

    public function testGetDayPlan(): void
    {
        $this->planRepository
            ->expects($this->once())
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 52)
            ->willReturn(self::plan());

        $day = $this->callTool('get-day-plan', ['year' => 2026, 'week' => 52, 'day' => 'Tue']);

        self::assertSame([
            'year' => 2026,
            'week' => 52,
            'day' => 'Tue',
            'date' => '2026-12-22',
            'name' => 'FTP Ride 1hr & Legs',
            'sports' => ['Bike' => 20],
            'notes' => 'FTP ride: 6-8 x 5 min',
        ], $day);
    }

    public function testAWeekTheYearDoesNotHaveIsAToolError(): void
    {
        $this->planRepository->expects($this->never())->method('findOneByAthleteAndIsoWeek');

        $result = $this->callTool('get-day-plan', ['year' => 2025, 'week' => 53, 'day' => 'Mon'], structured: false);

        self::assertTrue($result['isError']);
        self::assertSame('2025 has no ISO week 53.', $result['content'][0]['text']);
    }

    public function testGetProgressIsTheAthletesOwnFromTheCurrentWeek(): void
    {
        $progress = ['currentWeek' => '2026-12-21', 'done' => [], 'planned' => []];
        $this->planManager
            ->expects($this->once())
            ->method('getProgress')
            ->with(12345, IsoWeek::weekStartOf())
            ->willReturn($progress);

        self::assertSame($progress, $this->callTool('get-progress', []));
    }

    public function testUpdateDayPlanIsListedWithItsSchema(): void
    {
        $token = FakeAuthorizationServer::token();
        $this->rpc('initialize', self::initializeParams(), token: $token);
        $sessionId = (string) $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $this->rpc('notifications/initialized', token: $token, sessionId: $sessionId, id: null);

        $tools = $this->rpc('tools/list', token: $token, sessionId: $sessionId)['result']['tools'];
        $tool  = array_values(
            array_filter($tools, static fn (array $tool): bool => $tool['name'] === 'update-day-plan'),
        )[0];

        self::assertSame(['year', 'week', 'day'], $tool['inputSchema']['required']);
        $sports = $tool['inputSchema']['properties']['sports'];
        self::assertSame(['Run', 'Bike', 'Swim', 'Tennis'], array_keys($sports['properties']));
        self::assertFalse($sports['additionalProperties']);
        self::assertFalse($tool['annotations']['readOnlyHint']);
    }

    public function testUpdateDayPlanAddsChangesAndRemovesSportsAndKeepsTheRestOfTheWeek(): void
    {
        $this->planRepository
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 52)
            ->willReturn(self::plan());
        $this->planManager
            ->expects($this->once())
            ->method('save')
            ->with(
                12345,
                new DateTimeImmutable('2026-12-21'),
                // Tue: Run added, Bike removed (0), renamed; Thu and the week's name as they were.
                ['Tue' => ['Bike' => 0, 'Run' => 6], 'Thu' => ['Run' => 5.0]],
                'Recovery week',
                ['Tue' => 'Easy run'],
                'FTP build phase 1 week 4',
                ['Tue' => 'Recovery spin'],
            )
            ->willReturn(self::savedWeek(
                ['Tue' => ['Run' => 6.0], 'Thu' => ['Run' => 5.0]],
                ['Tue' => 'Easy run'],
                ['Tue' => 'Recovery spin'],
            ));

        $day = $this->callTool(
            'update-day-plan',
            [
                'year' => 2026,
                'week' => 52,
                'day' => 'Tue',
                'sports' => ['Run' => 6, 'Bike' => 0],
                'notes' => 'Easy run',
                'name' => 'Recovery spin',
            ],
            token: self::writeToken(),
        );

        self::assertSame([
            'year' => 2026,
            'week' => 52,
            'day' => 'Tue',
            'date' => '2026-12-22',
            'name' => 'Recovery spin',
            'sports' => ['Run' => 6],
            'notes' => 'Easy run',
        ], $day);
    }

    public function testUpdateDayPlanOnlyChangesWhatIsGiven(): void
    {
        $this->planRepository->method('findOneByAthleteAndIsoWeek')->willReturn(self::plan());
        $this->planManager
            ->expects($this->once())
            ->method('save')
            // Bike changed; the notes stay.
            ->with(
                12345,
                new DateTimeImmutable('2026-12-21'),
                ['Tue' => ['Bike' => 25], 'Thu' => ['Run' => 5.0]],
                'Recovery week',
                ['Tue' => 'FTP ride: 6-8 x 5 min'],
                'FTP build phase 1 week 4',
                ['Tue' => 'FTP Ride 1hr & Legs'],
            )
            ->willReturn(self::savedWeek(
                ['Tue' => ['Bike' => 25.0]],
                ['Tue' => 'FTP ride: 6-8 x 5 min'],
                ['Tue' => 'FTP Ride 1hr & Legs'],
            ));

        $day = $this->callTool(
            'update-day-plan',
            ['year' => 2026, 'week' => 52, 'day' => 'Tue', 'sports' => ['Bike' => 25]],
            token: self::writeToken(),
        );

        self::assertSame(['Bike' => 25], $day['sports']);
        self::assertSame('FTP ride: 6-8 x 5 min', $day['notes']);
        self::assertSame('FTP Ride 1hr & Legs', $day['name']);
    }

    public function testUpdateWeekPlanChangesTheNameAndKeepsTheDays(): void
    {
        $this->planRepository->method('findOneByAthleteAndIsoWeek')->willReturn(self::plan());
        $this->planManager
            ->expects($this->once())
            ->method('save')
            // The notes stay.
            ->with(
                12345,
                new DateTimeImmutable('2026-12-21'),
                ['Tue' => ['Bike' => 20.0], 'Thu' => ['Run' => 5.0]],
                'Recovery week',
                ['Tue' => 'FTP ride: 6-8 x 5 min'],
                'FTP build phase 2 week 1',
                ['Tue' => 'FTP Ride 1hr & Legs'],
            )
            ->willReturn(['name' => 'FTP build phase 2 week 1'] + self::savedWeek([], [], []));

        $week = $this->callTool(
            'update-week-plan',
            ['year' => 2026, 'week' => 52, 'name' => 'FTP build phase 2 week 1'],
            token: self::writeToken(),
        );

        self::assertSame('2026-12-21', $week['weekStart']);
        self::assertSame('FTP build phase 2 week 1', $week['name']);
        self::assertSame('Recovery week', $week['notes']);
        self::assertCount(7, $week['days']);
    }

    public function testUpdateWeekPlanChangesSeveralDaysAndKeepsTheOthers(): void
    {
        $this->planRepository
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 52)
            ->willReturn(self::plan());
        $this->planManager
            ->expects($this->once())
            ->method('save')
            // Mon added; Tue: Bike removed (0), Run added, name cleared; Thu as it was.
            ->with(
                12345,
                new DateTimeImmutable('2026-12-21'),
                ['Tue' => ['Bike' => 0, 'Run' => 6], 'Thu' => ['Run' => 5.0], 'Mon' => ['Swim' => 1]],
                'Taper',
                ['Tue' => 'FTP ride: 6-8 x 5 min', 'Mon' => 'Easy 1 mile'],
                'FTP build phase 1 week 4',
                ['Tue' => '', 'Mon' => 'Swim'],
            )
            ->willReturn(['notes' => 'Taper'] + self::savedWeek(
                ['Mon' => ['Swim' => 1.0], 'Tue' => ['Run' => 6.0], 'Thu' => ['Run' => 5.0]],
                ['Mon' => 'Easy 1 mile', 'Tue' => 'FTP ride: 6-8 x 5 min'],
                ['Mon' => 'Swim'],
            ));

        $week = $this->callTool(
            'update-week-plan',
            [
                'year' => 2026,
                'week' => 52,
                'notes' => 'Taper',
                'days' => [
                    'Mon' => ['sports' => ['Swim' => 1], 'name' => 'Swim', 'notes' => 'Easy 1 mile'],
                    'Tue' => ['sports' => ['Run' => 6, 'Bike' => 0], 'name' => ''],
                ],
            ],
            token: self::writeToken(),
        );

        self::assertSame('Taper', $week['notes']);
        self::assertSame(
            [
                'day' => 'Mon',
                'date' => '2026-12-21',
                'name' => 'Swim',
                'sports' => ['Swim' => 1],
                'notes' => 'Easy 1 mile',
            ],
            $week['days'][0],
        );
        self::assertSame(['Run' => 6], $week['days'][1]['sports']);
        self::assertNull($week['days'][1]['name']);
        self::assertSame(['Run' => 5], $week['days'][3]['sports']);
    }

    public function testUpdateWeekPlanNeedsThePlanWriteScope(): void
    {
        $this->planManager->expects($this->never())->method('save');

        $result = $this->callTool(
            'update-week-plan',
            ['year' => 2026, 'week' => 52, 'name' => 'Base'],
            structured: false,
        );

        self::assertTrue($result['isError']);
        self::assertSame('Updating the plan needs the plan:write scope.', $result['content'][0]['text']);
    }

    public function testUpdateDayPlanOfAWeekWithoutAPlan(): void
    {
        $this->planRepository->method('findOneByAthleteAndIsoWeek')->willReturn(null);
        $this->planManager
            ->expects($this->once())
            ->method('save')
            ->with(12345, new DateTimeImmutable('2026-12-28'), ['Sat' => ['Run' => 10]], null, [], null, [])
            ->willReturn(self::savedWeek(['Sat' => ['Run' => 10.0]], [], []));

        $day = $this->callTool(
            'update-day-plan',
            ['year' => 2026, 'week' => 53, 'day' => 'Sat', 'sports' => ['Run' => 10]],
            token: self::writeToken(),
        );

        self::assertSame('2027-01-02', $day['date']);
        self::assertSame(['Run' => 10], $day['sports']);
        self::assertNull($day['notes']);
    }

    public function testUpdateDayPlanNeedsThePlanWriteScope(): void
    {
        $this->planManager->expects($this->never())->method('save');

        $result = $this->callTool(
            'update-day-plan',
            ['year' => 2026, 'week' => 52, 'day' => 'Tue', 'sports' => ['Run' => 6]],
            structured: false,
        );

        self::assertTrue($result['isError']);
        self::assertSame('Updating the plan needs the plan:write scope.', $result['content'][0]['text']);
    }

    public function testAnInvalidUpdateIsAToolError(): void
    {
        $this->planRepository->method('findOneByAthleteAndIsoWeek')->willReturn(null);
        $this->planManager
            ->method('save')
            ->willThrowException(new InvalidPlan('Run miles on Tue must be between 0 and 300.'));

        $result = $this->callTool(
            'update-day-plan',
            ['year' => 2026, 'week' => 52, 'day' => 'Tue', 'sports' => ['Run' => 6]],
            structured: false,
            token: self::writeToken(),
        );

        self::assertTrue($result['isError']);
        self::assertSame('Run miles on Tue must be between 0 and 300.', $result['content'][0]['text']);
    }

    public function testGetWeekStatsIsTheAthletesOwnWeek(): void
    {
        $this->statRepository
            ->expects($this->once())
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 51)
            ->willReturn(self::stat());

        $week = $this->callTool('get-week-stats', ['year' => 2026, 'week' => 51], token: self::statsToken());

        self::assertSame('2026-12-14', $week['weekStart']);
        self::assertTrue($week['loaded']);
        self::assertEqualsWithDelta(7.9, $week['totalMiles'], 0.001);
        self::assertEqualsWithDelta(20.0, $week['fiveWeekAverage'], 0.001);
        self::assertCount(7, $week['days']);
        self::assertSame([], $week['days'][0]['activities']);
        self::assertSame('Tue', $week['days'][1]['day']);
        // 5 run + 10 bike / 3.5
        self::assertEqualsWithDelta(7.9, $week['days'][1]['totalMiles'], 0.001);
        self::assertEqualsWithDelta(5.0, $week['days'][1]['sports']['Run'], 0.001);
        self::assertEqualsWithDelta(10.0, $week['days'][1]['sports']['Bike'], 0.001);
        self::assertCount(3, $week['days'][1]['activities']);
        self::assertSame('Run', $week['days'][1]['activities'][0]['sport']);
        self::assertSame('2026-12-15T07:00', $week['days'][1]['activities'][0]['start']);
        self::assertSame('VirtualRide', $week['days'][1]['activities'][1]['sportType']);
        self::assertSame('Bike', $week['days'][1]['activities'][1]['sport']);
        // a walk: listed, not counted
        self::assertNull($week['days'][1]['activities'][2]['sport']);
    }

    public function testGetWeekStatsOfAWeekNotLoaded(): void
    {
        $this->statRepository->method('findOneByAthleteAndIsoWeek')->willReturn(null);

        $week = $this->callTool('get-week-stats', ['year' => 2026, 'week' => 52], token: self::statsToken());

        self::assertFalse($week['loaded']);
        self::assertNull($week['totalMiles']);
        self::assertNull($week['fiveWeekAverage']);
        self::assertSame([], $week['days'][6]['sports']);
    }

    public function testGetDayStats(): void
    {
        $this->statRepository->method('findOneByAthleteAndIsoWeek')->willReturn(self::stat());

        $day = $this->callTool(
            'get-day-stats',
            ['year' => 2026, 'week' => 51, 'day' => 'Tue'],
            token: self::statsToken(),
        );

        self::assertSame(2026, $day['year']);
        self::assertTrue($day['loaded']);
        self::assertSame('2026-12-15', $day['date']);
        self::assertCount(3, $day['activities']);
    }

    public function testGetDayStatsOfAWeekNotLoaded(): void
    {
        $this->statRepository->method('findOneByAthleteAndIsoWeek')->willReturn(null);

        $day = $this->callTool(
            'get-day-stats',
            ['year' => 2026, 'week' => 52, 'day' => 'Sun'],
            token: self::statsToken(),
        );

        self::assertFalse($day['loaded']);
        self::assertSame('2026-12-27', $day['date']);
        self::assertSame([], $day['activities']);
    }

    public function testUpdateWeekPlanRejectsAnUnknownDay(): void
    {
        $this->planManager->expects($this->never())->method('save');

        $token = self::writeToken();
        $this->rpc('initialize', self::initializeParams(), token: $token);
        $sessionId = (string) $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $this->rpc('notifications/initialized', token: $token, sessionId: $sessionId, id: null);
        $response = $this->rpc('tools/call', [
            'name' => 'update-week-plan',
            'arguments' => ['year' => 2026, 'week' => 52, 'days' => ['Funday' => ['sports' => ['Run' => 3]]]],
        ], $token, $sessionId);

        // The input schema: only Mon..Sun.
        self::assertSame(-32602, $response['error']['code']);
    }

    public function testGetWeekStatsNeedsTheStatsReadScope(): void
    {
        $this->statRepository->expects($this->never())->method('findOneByAthleteAndIsoWeek');

        $result = $this->callTool('get-week-stats', ['year' => 2026, 'week' => 51], structured: false);

        self::assertTrue($result['isError']);
        self::assertSame('Reading the stats needs the stats:read scope.', $result['content'][0]['text']);
    }

    private function freezeDate(string $date): void
    {
        $clock    = new class ($date) implements ClockInterface {
            public function __construct(private readonly string $date)
            {
            }

            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable($this->date);
            }
        };
        $security = self::getContainer()->get(Security::class);
        self::assertInstanceOf(Security::class, $security);

        self::getContainer()->set(
            PlanTools::class,
            new PlanTools($this->planRepository, $this->statRepository, $security, $this->planManager, $clock),
        );
    }

    private static function statsToken(): string
    {
        return FakeAuthorizationServer::token(['scope' => 'plan:read stats:read']);
    }

    /** Week 51 of 2026: on Tue a 5 mile run, a 10 mile virtual ride and a walk. */
    private static function stat(): StravaWeeklyStat
    {
        $stat = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-12-14'));
        $stat->replaceActivities([
            StravaActivityData::fromStrava(['id' => 1, 'sport_type' => 'Run', 'distance' => 5 * 1609.34, 'start_date_local' => '2026-12-15T07:00:00Z']),
            StravaActivityData::fromStrava([
                'id' => 2,
                'sport_type' => 'VirtualRide',
                'distance' => 10 * 1609.34,
                'start_date_local' => '2026-12-15T18:00:00Z',
            ]),
            StravaActivityData::fromStrava(['id' => 3, 'sport_type' => 'Walk', 'distance' => 1609.34, 'start_date_local' => '2026-12-15T20:00:00Z']),
        ]);
        $stat->setFiveWeekAverage(20 * 1609.34);

        return $stat;
    }

    private static function writeToken(): string
    {
        return FakeAuthorizationServer::token(['scope' => 'plan:read plan:write']);
    }

    /**
     * What WeeklyPlanManager::save() returns.
     *
     * @param array<string, array<string, float>> $days
     * @param array<string, string>               $dayNotes
     * @param array<string, string>               $dayNames
     *
     * @return array{
     *     weekStart: string,
     *     days: array<string, array<string, float>>,
     *     notes: string|null,
     *     dayNotes: array<string, string>,
     *     name: string|null,
     *     dayNames: array<string, string>,
     *     actual: null,
     *     plannedAverage: null,
     * }
     */
    private static function savedWeek(array $days, array $dayNotes, array $dayNames): array
    {
        return [
            'weekStart' => '2026-12-21',
            'days' => $days,
            'notes' => 'Recovery week',
            'dayNotes' => $dayNotes,
            'name' => 'FTP build phase 1 week 4',
            'dayNames' => $dayNames,
            'actual' => null,
            'plannedAverage' => null,
        ];
    }

    private static function plan(): StravaWeeklyPlan
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-12-21'));
        $plan->update(
            ['Tue' => ['Bike' => 20], 'Thu' => ['Run' => 5]],
            'Recovery week',
            ['Tue' => 'FTP ride: 6-8 x 5 min'],
            'FTP build phase 1 week 4',
            ['Tue' => 'FTP Ride 1hr & Legs'],
        );

        return $plan;
    }

    /**
     * Initializes a session, as an MCP client does, then calls the tool.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> the structured content, or the whole result when $structured is false
     */
    private function callTool(string $name, array $arguments, bool $structured = true, string|null $token = null): array
    {
        $token ??= FakeAuthorizationServer::token();
        $this->rpc('initialize', self::initializeParams(), token: $token);
        self::assertResponseIsSuccessful();
        $sessionId = (string) $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $this->rpc('notifications/initialized', token: $token, sessionId: $sessionId, id: null);

        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments], $token, $sessionId);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('result', $response, json_encode($response, JSON_THROW_ON_ERROR));

        return $structured ? $response['result']['structuredContent'] : $response['result'];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> the JSON-RPC response, empty for a notification or an HTTP error
     */
    private function rpc(
        string $method,
        array $params = [],
        string|null $token = null,
        string|null $sessionId = null,
        int|null $id = 1,
    ): array {
        $message = ['jsonrpc' => '2.0', 'method' => $method]
            + ($id === null ? [] : ['id' => $id])
            + ($params === [] ? [] : ['params' => $params]);
        $server  = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        if ($sessionId !== null) {
            $server['HTTP_MCP_SESSION_ID']       = $sessionId;
            $server['HTTP_MCP_PROTOCOL_VERSION'] = '2025-11-25';
        }

        $this->client->request('POST', '/mcp', server: $server, content: json_encode($message, JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();
        if (! str_starts_with((string) $response->headers->get('Content-Type'), 'application/json')) {
            return [];
        }

        return (array) json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function initializeParams(): array
    {
        return [
            'protocolVersion' => '2025-11-25',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ];
    }
}

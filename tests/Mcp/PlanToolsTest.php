<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\Entity\StravaWeeklyPlan;
use App\Repository\StravaWeeklyPlanRepository;
use DateTimeImmutable;
use Jose\Component\KeyManagement\JWKFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use function json_decode;
use function json_encode;
use function str_starts_with;

use const JSON_THROW_ON_ERROR;

/** The MCP server over HTTP: OAuth (the fake Auth0's tokens) and the plan tools. */
final class PlanToolsTest extends WebTestCase
{
    private KernelBrowser $client;

    private StravaWeeklyPlanRepository&MockObject $planRepository;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->planRepository = $this->createMock(StravaWeeklyPlanRepository::class);
        self::getContainer()->set(StravaWeeklyPlanRepository::class, $this->planRepository);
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
        self::assertSame(['plan:read'], $metadata['scopes_supported']);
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
        $this->planRepository
            ->expects($this->once())
            ->method('findOneByAthleteAndIsoWeek')
            ->with(12345, 2026, 52)
            ->willReturn(self::plan());

        $week = $this->callTool('get-week-plan', ['year' => 2026, 'week' => 52]);

        self::assertSame('2026-12-21', $week['weekStart']);
        self::assertSame('Recovery week', $week['notes']);
        self::assertCount(7, $week['days']);
        self::assertSame(['day' => 'Mon', 'date' => '2026-12-21', 'sports' => [], 'notes' => null], $week['days'][0]);
        self::assertSame(
            ['day' => 'Tue', 'date' => '2026-12-22', 'sports' => ['Bike' => 20], 'notes' => 'FTP ride: 6-8 x 5 min'],
            $week['days'][1],
        );
        self::assertSame(['Run' => 5], $week['days'][3]['sports']);
    }

    public function testGetWeekPlanOfAWeekWithoutAPlan(): void
    {
        $this->planRepository->method('findOneByAthleteAndIsoWeek')->willReturn(null);

        $week = $this->callTool('get-week-plan', ['year' => 2026, 'week' => 53]);

        self::assertSame('2026-12-28', $week['weekStart']);
        self::assertNull($week['notes']);
        self::assertSame('2027-01-03', $week['days'][6]['date']);
        self::assertSame([], $week['days'][6]['sports']);
        // decoded as arrays above: the JSON has an object, like a planned day's
        self::assertStringContainsString('"sports":{}', (string) $this->client->getResponse()->getContent());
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

    private static function plan(): StravaWeeklyPlan
    {
        $plan = new StravaWeeklyPlan(12345, new DateTimeImmutable('2026-12-21'));
        $plan->update(
            ['Tue' => ['Bike' => 20], 'Thu' => ['Run' => 5]],
            'Recovery week',
            ['Tue' => 'FTP ride: 6-8 x 5 min'],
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
    private function callTool(string $name, array $arguments, bool $structured = true): array
    {
        $token = FakeAuthorizationServer::token();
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

<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Service\Strava\ClientProvider;
use App\Service\Strava\StravaTokenManager;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function parse_str;
use function parse_url;
use function time;

use const PHP_URL_QUERY;

/** The Strava login: only allowed athletes connect, each as themselves. */
final class StravaConnectControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    private ClientProvider&MockObject $clientProvider;

    private StravaTokenManager&MockObject $tokenManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $router = self::getContainer()->get('router');
        self::assertInstanceOf(UrlGeneratorInterface::class, $router);

        // The real authorization URL (and its state); only the token exchange with Strava is mocked.
        $this->clientProvider = $this->getMockBuilder(ClientProvider::class)
            ->setConstructorArgs(['client-id', 'client-secret', $router])
            ->onlyMethods(['getAccessToken'])
            ->getMock();
        self::getContainer()->set(ClientProvider::class, $this->clientProvider);

        $this->tokenManager = $this->createMock(StravaTokenManager::class);
        self::getContainer()->set(StravaTokenManager::class, $this->tokenManager);
    }

    public function testAnAllowedAthleteConnectsAsThemselvesWithANewSessionId(): void
    {
        $state     = $this->startLogin();
        $sessionId = $this->sessionId();
        $this->clientProvider->method('getAccessToken')->with('the-code')->willReturn($this->tokenOf(67890));
        $this->tokenManager->expects($this->once())->method('store')->with(67890, $this->isInstanceOf(AccessToken::class));

        $this->client->request('GET', '/strava/connect/check?code=the-code&state=' . $state);

        self::assertResponseRedirects('/strava');
        self::assertNotSame($sessionId, $this->sessionId());

        // Connected: the connect page sends them on to their stats.
        $this->client->request('GET', '/strava/connect/entry');
        self::assertResponseRedirects('/strava');
    }

    public function testAnAthleteNotInTheListIsRejected(): void
    {
        $state = $this->startLogin();
        $this->clientProvider->method('getAccessToken')->willReturn($this->tokenOf(99999));
        $this->tokenManager->expects($this->never())->method('store');

        $this->client->request('GET', '/strava/connect/check?code=the-code&state=' . $state);

        self::assertResponseRedirects('/strava/connect/entry');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.notification', 'not allowed');
    }

    public function testAnotherBrowsersCodeIsRejected(): void
    {
        // Login CSRF: a link with someone else's code, without this browser's state.
        $this->startLogin();
        $this->clientProvider->expects($this->never())->method('getAccessToken');
        $this->tokenManager->expects($this->never())->method('store');

        $this->client->request('GET', '/strava/connect/check?code=their-code&state=their-state');
        self::assertResponseRedirects('/strava/connect/entry');

        $this->client->request('GET', '/strava/connect/check?code=their-code');
        self::assertResponseRedirects('/strava/connect/entry');
    }

    public function testLogoutThenConnectAsTheOtherAthlete(): void
    {
        $this->clientProvider
            ->method('getAccessToken')
            ->willReturnOnConsecutiveCalls($this->tokenOf(12345), $this->tokenOf(67890));
        $stored = [];
        $this->tokenManager->method('store')->willReturnCallback(static function (int $athleteId) use (&$stored): void {
            $stored[] = $athleteId;
        });

        $this->client->request('GET', '/strava/connect/check?code=a&state=' . $this->startLogin());
        $this->client->request('GET', '/strava/logout');
        self::assertResponseRedirects('/strava/connect/entry');
        $this->client->request('GET', '/strava/connect/check?code=b&state=' . $this->startLogin());

        self::assertResponseRedirects('/strava');
        self::assertSame([12345, 67890], $stored);
    }

    /** Opens the login, and returns the state it sent to Strava. */
    private function startLogin(): string
    {
        $this->client->request('GET', '/strava/connect');
        self::assertResponseStatusCodeSame(302);

        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertIsString($query['state'] ?? null);

        return $query['state'];
    }

    private function sessionId(): string|null
    {
        return $this->client->getCookieJar()->get('MOCKSESSID')?->getValue()
            ?? $this->client->getCookieJar()->get('PHPSESSID')?->getValue();
    }

    private function tokenOf(int $athleteId): AccessToken
    {
        return new AccessToken([
            'access_token' => 'access',
            'refresh_token' => 'refresh',
            'expires' => time() + 3600,
            'athlete' => ['id' => $athleteId],
        ]);
    }
}

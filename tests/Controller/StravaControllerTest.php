<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Model\Strava\WeeklyStat;
use App\Service\Strava\AthleteGuard;
use App\Service\Strava\StravaDataProvider;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;

final class StravaControllerTest extends WebTestCase
{
    /** @return array<string, array{string}> */
    public static function stravaPages(): array
    {
        return ['Progress' => ['/strava'], 'Plan' => ['/strava/plan']];
    }

    #[DataProvider('stravaPages')]
    public function testPagesArePrivate(string $path): void
    {
        $client = self::createClient();

        // No session: not connected to Strava.
        $client->request('GET', $path);

        self::assertResponseRedirects('/strava/connect/entry');
    }

    #[DataProvider('stravaPages')]
    public function testPagesRejectAnAthleteNotInTheList(string $path): void
    {
        $client = self::createClient();
        $this->connect($client, 99999);

        $client->request('GET', $path);

        self::assertResponseRedirects('/strava/connect/entry');
    }

    public function testStatsPageIsShownToAConnectedAthlete(): void
    {
        $client = self::createClient();
        $client->disableReboot();

        $stravaDataProvider = $this->createMock(StravaDataProvider::class);
        $stravaDataProvider
            ->expects($this->atLeastOnce())
            ->method('getStoredWeeklyStats')
            ->willReturn([new WeeklyStat((new DateTime('monday this week'))->format('Y-m-d'))]);
        // Viewing never calls Strava.
        $stravaDataProvider->expects($this->never())->method('refresh');
        $stravaDataProvider->expects($this->never())->method('reset');
        self::getContainer()->set(StravaDataProvider::class, $stravaDataProvider);
        $this->connect($client, 67890);

        $client->request('GET', '/strava');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('table');
        self::assertSelectorExists('[data-symfony--ux-react--react-component-value="StravaChart"]');
        self::assertSelectorTextContains('.tabs li.is-info a', 'Logout');
    }

    public function testLogoutLeavesOnlyTheConnectPage(): void
    {
        $client = self::createClient();
        $this->connect($client, 12345);

        $client->request('GET', '/strava/logout');
        self::assertResponseRedirects('/strava/connect/entry');

        $client->request('GET', '/strava');
        self::assertResponseRedirects('/strava/connect/entry');
    }

    private function connect(KernelBrowser $client, int $athleteId): void
    {
        $sessionFactory = self::getContainer()->get('session.factory');
        self::assertInstanceOf(SessionFactoryInterface::class, $sessionFactory);

        $session = $sessionFactory->createSession();
        $session->set(AthleteGuard::SESSION_KEY, $athleteId);
        $session->save();

        $client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
    }
}

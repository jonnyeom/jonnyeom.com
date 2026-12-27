<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\StravaRefreshStatsCommand;
use App\Entity\StravaWeeklyStat;
use App\Exception\Strava\AccessTokenMissing;
use App\Model\Strava\StravaActivityData;
use App\Service\Strava\AthleteGuard;
use App\Service\Strava\StravaDataProvider;
use DateTimeImmutable;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class StravaRefreshStatsCommandTest extends TestCase
{
    /** @var MockObject&StravaDataProvider */
    private MockObject $stravaDataProvider;

    protected function setUp(): void
    {
        $this->stravaDataProvider = $this->createMock(StravaDataProvider::class);
    }

    public function testRefreshesTheLatestWeek(): void
    {
        $thisWeek = new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-23'));
        $thisWeek->replaceActivities([
            StravaActivityData::fromStrava(['sport_type' => 'Run', 'distance' => 16093.4, 'start_date_local' => '2026-11-23T08:00:00Z']),
        ]);
        $thisWeek->setFiveWeekAverage(8046.7);

        $this->stravaDataProvider
            ->expects($this->once())
            ->method('refresh')
            ->with(12345)
            ->willReturn([$thisWeek, new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-16'))]);

        $tester = $this->runCommand('12345');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Refreshed 2 week(s) of Strava stats for athlete 12345', $tester->getDisplay());
        self::assertStringContainsString('This week: 10 mi', $tester->getDisplay());
        self::assertStringContainsString('5-week average 5 mi', $tester->getDisplay());
    }

    public function testNoActivities(): void
    {
        $this->stravaDataProvider->method('refresh')->willReturn([]);

        $tester = $this->runCommand('12345');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Strava returned no activities', $tester->getDisplay());
    }

    public function testFailsWithoutAthleteId(): void
    {
        $this->stravaDataProvider->expects($this->never())->method('refresh');

        $tester = $this->runCommand('');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('STRAVA_ATHLETE_IDS is not set', $tester->getDisplay());
    }

    public function testRefreshesEveryAllowedAthlete(): void
    {
        $this->stravaDataProvider
            ->expects($this->exactly(2))
            ->method('refresh')
            ->willReturnMap([
                [12345, [new StravaWeeklyStat(12345, new DateTimeImmutable('2026-11-23'))]],
                [67890, [new StravaWeeklyStat(67890, new DateTimeImmutable('2026-11-23'))]],
            ]);

        $tester = $this->runCommand('12345,67890');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('for athlete 12345', $tester->getDisplay());
        self::assertStringContainsString('for athlete 67890', $tester->getDisplay());
    }

    public function testSkipsAnAthleteWhoNeverConnected(): void
    {
        $this->stravaDataProvider
            ->method('refresh')
            ->willReturnCallback(static fn (int $athleteId): array => $athleteId === 12345
                ? throw new AccessTokenMissing()
                : [new StravaWeeklyStat($athleteId, new DateTimeImmutable('2026-11-23'))]);

        $tester = $this->runCommand('12345,67890');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('No Strava token is stored for athlete 12345', $tester->getDisplay());
        self::assertStringContainsString('for athlete 67890', $tester->getDisplay());
    }

    public function testFailsWhenStravaRejectsATokenButRefreshesTheOthers(): void
    {
        $this->stravaDataProvider
            ->expects($this->exactly(2))
            ->method('refresh')
            ->willReturnCallback(static fn (int $athleteId): array => $athleteId === 12345
                ? throw new IdentityProviderException('Bad Request', 400, [])
                : [new StravaWeeklyStat($athleteId, new DateTimeImmutable('2026-11-23'))]);

        $tester = $this->runCommand('12345,67890');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Strava rejected the token refresh of athlete 12345', $tester->getDisplay());
        self::assertStringContainsString('for athlete 67890', $tester->getDisplay());
    }

    public function testAnyOtherErrorFailsButRefreshesTheOthers(): void
    {
        $this->stravaDataProvider
            ->expects($this->exactly(2))
            ->method('refresh')
            ->willReturnCallback(static fn (int $athleteId): array => $athleteId === 12345
                ? throw new RuntimeException('[401] Authorization Error')
                : [new StravaWeeklyStat($athleteId, new DateTimeImmutable('2026-11-23'))]);

        $tester = $this->runCommand('12345,67890');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Could not refresh athlete 12345: [401] Authorization Error', $tester->getDisplay());
        self::assertStringContainsString('for athlete 67890', $tester->getDisplay());
    }

    /** @param array<string, mixed> $input */
    private function runCommand(string $allowedAthleteId, array $input = []): CommandTester
    {
        $tester = new CommandTester(new StravaRefreshStatsCommand($this->stravaDataProvider, new AthleteGuard($allowedAthleteId)));
        $tester->execute($input);

        return $tester;
    }
}

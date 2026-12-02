<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\StravaRecalculateStatsCommand;
use App\Model\Strava\WeeklyStat;
use App\Service\Strava\AthleteGuard;
use App\Service\Strava\StravaDataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class StravaRecalculateStatsCommandTest extends TestCase
{
    public function testRecalculatesTheStoredWeeksOfEveryAllowedAthlete(): void
    {
        $stravaDataProvider = $this->createMock(StravaDataProvider::class);
        $stravaDataProvider
            ->expects($this->exactly(2))
            ->method('recalculateStoredStats')
            ->willReturnMap([
                [12345, [new WeeklyStat('2026-11-23'), new WeeklyStat('2026-11-16')]],
                [67890, [new WeeklyStat('2026-11-23')]],
            ]);

        $tester = new CommandTester(new StravaRecalculateStatsCommand($stravaDataProvider, new AthleteGuard('12345,67890')));
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Recalculated 2 stored week(s) of Strava stats for athlete 12345', $tester->getDisplay());
        self::assertStringContainsString('Recalculated 1 stored week(s) of Strava stats for athlete 67890', $tester->getDisplay());
    }

    public function testFailsWithoutAthleteIds(): void
    {
        $stravaDataProvider = $this->createMock(StravaDataProvider::class);
        $stravaDataProvider->expects($this->never())->method('recalculateStoredStats');

        $tester = new CommandTester(new StravaRecalculateStatsCommand($stravaDataProvider, new AthleteGuard('')));
        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('STRAVA_ATHLETE_IDS is not set', $tester->getDisplay());
    }
}

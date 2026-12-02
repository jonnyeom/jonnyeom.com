<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\StravaRecalculateStatsCommand;
use App\Exception\Strava\AccessTokenMissing;
use App\Model\Strava\WeeklyStat;
use App\Service\Strava\StravaDataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class StravaRecalculateStatsCommandTest extends TestCase
{
    public function testRecalculatesTheStoredWeeks(): void
    {
        $stravaDataProvider = $this->createMock(StravaDataProvider::class);
        $stravaDataProvider
            ->expects($this->once())
            ->method('recalculateStoredStats')
            ->willReturn([new WeeklyStat('2026-11-23'), new WeeklyStat('2026-11-16')]);

        $tester = new CommandTester(new StravaRecalculateStatsCommand($stravaDataProvider));
        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Recalculated 2 stored week(s)', $tester->getDisplay());
    }

    public function testFailsWithoutAthleteId(): void
    {
        $stravaDataProvider = $this->createStub(StravaDataProvider::class);
        $stravaDataProvider->method('recalculateStoredStats')->willThrowException(new AccessTokenMissing());

        $tester = new CommandTester(new StravaRecalculateStatsCommand($stravaDataProvider));
        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('STRAVA_ATHLETE_ID is not set', $tester->getDisplay());
    }
}

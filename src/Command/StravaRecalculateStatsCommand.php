<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Strava\AthleteGuard;
use App\Service\Strava\StravaDataProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function count;
use function sprintf;

/**
 * Recalculates the stored weekly stats of every allowed athlete from their stored activities,
 * without calling Strava: run it after a change of how sports count (SportType::relativeDistance()).
 */
#[AsCommand(
    name: 'app:strava:recalculate-stats',
    description: 'Recalculates the stored Strava stats from the stored activities, without calling Strava.',
)]
final class StravaRecalculateStatsCommand extends Command
{
    public function __construct(
        private readonly StravaDataProvider $stravaDataProvider,
        private readonly AthleteGuard $athleteGuard,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io         = new SymfonyStyle($input, $output);
        $athleteIds = $this->athleteGuard->getAllowedAthleteIds();

        if ($athleteIds === []) {
            $io->error('STRAVA_ATHLETE_IDS is not set to any athlete ID.');

            return Command::FAILURE;
        }

        foreach ($athleteIds as $athleteId) {
            $weeklyStats = $this->stravaDataProvider->recalculateStoredStats($athleteId);
            $io->success(sprintf('Recalculated %d stored week(s) of Strava stats for athlete %d.', count($weeklyStats), $athleteId));
        }

        return Command::SUCCESS;
    }
}

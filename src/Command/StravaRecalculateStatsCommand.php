<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\Strava\AccessTokenMissing;
use App\Service\Strava\StravaDataProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function count;
use function sprintf;

/**
 * Recalculates the stored weekly stats from their stored activities, without calling Strava: run it
 * after a change of how sports count (SportType::relativeDistance()).
 */
#[AsCommand(
    name: 'app:strava:recalculate-stats',
    description: 'Recalculates the stored Strava stats from the stored activities, without calling Strava.',
)]
final class StravaRecalculateStatsCommand extends Command
{
    public function __construct(
        private readonly StravaDataProvider $stravaDataProvider,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $weeklyStats = $this->stravaDataProvider->recalculateStoredStats();
        } catch (AccessTokenMissing) {
            $io->error('STRAVA_ATHLETE_ID is not set to an athlete ID.');

            return Command::FAILURE;
        }

        $io->success(sprintf('Recalculated %d stored week(s) of Strava stats.', count($weeklyStats)));

        return Command::SUCCESS;
    }
}

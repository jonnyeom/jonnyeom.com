<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\Strava\AccessTokenMissing;
use App\Model\Strava\WeeklyStat;
use App\Service\Strava\AthleteGuard;
use App\Service\Strava\StravaDataProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

use function count;
use function round;
use function sprintf;

/**
 * Does what the Refresh button on /strava does, without a browser, for every allowed athlete:
 * fetches the latest week(s) from Strava, recalculates their stats and stores them.
 *
 * An allowed athlete who never connected is skipped with a warning; any other error (e.g. a token
 * Strava rejects) fails the command, after the other athletes are refreshed.
 */
#[AsCommand(
    name: 'app:strava:refresh-stats',
    description: 'Refreshes the latest week of Strava stats for every allowed athlete.',
)]
final class StravaRefreshStatsCommand extends Command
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

        $result = Command::SUCCESS;
        foreach ($athleteIds as $athleteId) {
            try {
                $weeklyStats = $this->stravaDataProvider->refreshLatestStats($athleteId);
            } catch (AccessTokenMissing) {
                $io->warning(sprintf('No Strava token is stored for athlete %d; they have to connect to Strava at /strava first.', $athleteId));

                continue;
            } catch (IdentityProviderException $e) {
                $io->error(sprintf('Strava rejected the token refresh of athlete %d: %s. They have to reconnect to Strava at /strava.', $athleteId, $e->getMessage()));
                $result = Command::FAILURE;

                continue;
            } catch (Throwable $e) {
                // E.g. Strava's API rejects the call: the other athletes are still refreshed.
                $io->error(sprintf('Could not refresh athlete %d: %s', $athleteId, $e->getMessage()));
                $result = Command::FAILURE;

                continue;
            }

            if ($weeklyStats === []) {
                $io->success(sprintf('Strava returned no activities for athlete %d; nothing to store.', $athleteId));

                continue;
            }

            $io->success(sprintf(
                'Refreshed %d week(s) of Strava stats for athlete %d. This week: %s mi (5-week average %s mi).',
                count($weeklyStats),
                $athleteId,
                $weeklyStats[0]->getTotalMiles(),
                round($weeklyStats[0]->getFiveWeekAverage() / WeeklyStat::METERS_PER_MILE, 1),
            ));
        }

        return $result;
    }
}

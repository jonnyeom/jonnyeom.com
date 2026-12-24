<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Exception\Strava\AccessTokenMissing;
use App\Model\Strava\WeeklyStat;
use App\Service\Strava\StravaDataProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Throwable;

use function count;

#[AsLiveComponent]
class WeeklyStatsTable extends AbstractController
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    private const int INITIAL_VISIBLE_WEEKS = 20;
    private const int LOAD_MORE_SIZE        = 10;

    /** Browser event after Refresh / Reset: the chart (StravaChart, outside this component) reloads. */
    public const string REFRESHED_EVENT = 'strava:refreshed';

    #[LiveProp(writable: true)]
    public int $visibleWeeks = self::INITIAL_VISIBLE_WEEKS;

    private string|null $error = null;

    /** @var array<int, WeeklyStat>|null */
    private array|null $weeklyStatsCache = null;

    private bool $loaded = false;

    /** Confirmation shown after a successful refresh. */
    private string|null $notice = null;

    /** Reset succeeded: a notification says so. */
    private bool $wasReset = false;

    /** Refresh or Reset failed (e.g. Strava is down): shown above the stored weeks, which stay. */
    private string|null $actionError = null;

    public function __construct(
        private readonly StravaDataProvider $stravaDataProvider,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Shows LOAD_MORE_SIZE more weeks; past the stored weeks, loads the missing ones from Strava.
     */
    #[LiveAction]
    public function loadMore(): RedirectResponse|null
    {
        $this->visibleWeeks += self::LOAD_MORE_SIZE;

        $missing = $this->visibleWeeks - count($this->getWeeklyStats());
        if ($this->error !== null || $missing <= 0) {
            return null;
        }

        try {
            $this->stravaDataProvider->loadOlderWeeks($missing);
        } catch (Throwable $e) {
            return $this->handleStravaActionError($e);
        }

        // The re-render reads the stored weeks again, now with the loaded ones.
        $this->loaded = false;

        return null;
    }

    /**
     * Fetches the latest week(s) from Strava and stores them; also run when the page opens. The
     * re-render then reads the stats from the database.
     */
    #[LiveAction]
    public function refresh(): RedirectResponse|null
    {
        try {
            $this->stravaDataProvider->refresh();
            $this->notice = 'Updated with fresh Strava data';
            $this->dispatchBrowserEvent(self::REFRESHED_EVENT);
        } catch (Throwable $e) {
            return $this->handleStravaActionError($e);
        }

        return null;
    }

    /**
     * Deletes the stored weeks and reloads the last months from Strava (older weeks load with "Load more").
     */
    #[LiveAction]
    public function reset(): RedirectResponse|null
    {
        try {
            $this->stravaDataProvider->reset();
            $this->wasReset = true;
            $this->dispatchBrowserEvent(self::REFRESHED_EVENT);
        } catch (Throwable $e) {
            return $this->handleStravaActionError($e);
        }

        return null;
    }

    public function wasReset(): bool
    {
        return $this->wasReset;
    }

    public function getNotice(): string|null
    {
        $this->load();

        return $this->error === null ? $this->notice : null;
    }

    /** @return array<int, WeeklyStat> */
    public function getWeeklyStats(): array
    {
        $this->load();

        return $this->weeklyStatsCache ?? [];
    }

    public function getActionError(): string|null
    {
        return $this->actionError;
    }

    public function getError(): string|null
    {
        $this->load();

        return $this->error;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }

        $this->loaded = true;

        try {
            // Read from the database only; Strava is called on refresh().
            $this->weeklyStatsCache = $this->stravaDataProvider->getStoredWeeklyStats($this->visibleWeeks);
        } catch (Throwable $e) {
            $this->handleError($e);
        }
    }

    /**
     * Refresh / Reset could not reach Strava (not connected, no stored token, or the token was
     * rejected): send the visitor to the connect page. Other errors are shown above the stored weeks.
     */
    private function handleStravaActionError(Throwable $e): RedirectResponse|null
    {
        if ($e instanceof AccessTokenMissing) {
            $this->addFlash('error', 'Connect to Strava to refresh the stats.');

            return $this->redirectToRoute('strava_connect_entry');
        }

        if ($e instanceof IdentityProviderException) {
            $this->addFlash('error', 'Strava access error: ' . $e->getMessage() . '. Please reconnect to Strava.');

            return $this->redirectToRoute('strava_connect_entry');
        }

        // The stored weeks stay shown. The details (e.g. a database error) only go to the log.
        $this->logger->error('Strava stats error: ' . $e->getMessage(), ['exception' => $e]);
        $this->actionError = 'Could not update the stats. Try again later.';

        return null;
    }

    private function handleError(Throwable $e): void
    {
        // Not connected is expected; token refresh failures are logged by StravaTokenManager.
        if (! $e instanceof AccessTokenMissing && ! $e instanceof IdentityProviderException) {
            $this->logger->error('Strava stats error: ' . $e->getMessage(), ['exception' => $e]);
        }

        $this->error = match (true) {
            $e instanceof AccessTokenMissing => 'No access token. Please connect to Strava.',
            $e instanceof IdentityProviderException => 'Strava access error: ' . $e->getMessage(),
            default => 'Application error: ' . $e->getMessage(),
        };

        $this->weeklyStatsCache = [];
        $this->loaded           = true;
    }
}

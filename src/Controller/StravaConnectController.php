<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Strava\AthleteGuard;
use App\Service\Strava\ClientProvider;
use App\Service\Strava\StravaTokenManager;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use function hash_equals;
use function is_string;

class StravaConnectController extends AbstractController
{
    /** The OAuth state sent to Strava, checked on the way back so nobody can log you in as them. */
    public const string STATE_SESSION_KEY = 'strava_oauth_state';

    public function __construct(
        private readonly ClientProvider $clientProvider,
        private readonly AthleteGuard $athleteGuard,
        private readonly StravaTokenManager $tokenManager,
    ) {
    }

    #[Route('/strava/connect/entry', name: 'strava_connect_entry')]
    public function connectEntry(Request $request): Response
    {
        // Already connected as an allowed athlete: no need to connect again.
        if ($this->athleteGuard->isConnected($request->getSession())) {
            return $this->redirectToRoute('strava_metrics');
        }

        return $this->render('strava/connect.html.twig', ['error' => 'No Access token :(']);
    }

    #[Route('/strava/connect', name: 'strava_connect_start')]
    public function connectAction(Request $request): Response
    {
        // Already connected as an allowed athlete: no need to connect again.
        if ($this->athleteGuard->isConnected($request->getSession())) {
            return $this->redirectToRoute('strava_metrics');
        }

        $oauth = $this->clientProvider->getOAuthClient();
        $url   = $oauth->getAuthorizationUrl([
            'scope' => ['read', 'activity:read'],
        ]);
        $request->getSession()->set(self::STATE_SESSION_KEY, $oauth->getState());

        return new RedirectResponse($url);
    }

    #[Route('/strava/connect/check', name: 'strava_connect_check')]
    public function connectCheckAction(Request $request, LoggerInterface $logger): Response
    {
        // Already connected as an allowed athlete: no need to connect again.
        if ($this->athleteGuard->isConnected($request->getSession())) {
            return $this->redirectToRoute('strava_metrics');
        }

        // The state must be the one this browser sent to Strava: else someone could log you in as
        // them with their code (login CSRF), and you'd edit their plan as your own.
        $state = $request->getSession()->remove(self::STATE_SESSION_KEY);
        if (! is_string($state) || $state === '' || ! hash_equals($state, $request->query->getString('state'))) {
            $this->addFlash('error', 'The Strava login expired. Please connect again.');

            return $this->redirectToRoute('strava_connect_entry');
        }

        // No code: e.g. the athlete pressed Cancel on Strava.
        if (! $code = $request->query->getString('code')) {
            return $this->redirectToRoute('strava_connect_entry');
        }

        try {
            $accessToken = $this->clientProvider->getAccessToken($code);
        } catch (Throwable $e) {
            // something went wrong!
            // probably you should return the reason to the user.
            $logger->error($e->getMessage());

            $this->addFlash(
                'error',
                'Strava access error: ' . $e->getMessage(),
            );

            return $this->redirectToRoute('strava_logout');
        }

        // Only the athletes of STRAVA_ATHLETE_IDS may connect.
        $athleteId = AthleteGuard::resolveAthleteId($accessToken);
        if ($athleteId === null || ! $this->athleteGuard->isAllowed($athleteId)) {
            $logger->warning('Rejected Strava connection from non-allowed athlete.', ['athlete_id' => $athleteId]);

            $this->addFlash('error', 'This Strava account is not allowed to connect to this site.');

            return $this->redirectToRoute('strava_connect_entry');
        }

        // The token is only stored in the database (also used by app:strava:refresh-stats);
        // the session just remembers which athlete is connected.
        $this->tokenManager->store($athleteId, $accessToken);

        // A new session ID on login, so a session ID planted before it can't be used to see the
        // athlete's data.
        $request->getSession()->migrate(true);
        $this->athleteGuard->connect($request->getSession(), $athleteId);

        return $this->redirectToRoute('strava_metrics');
    }

    #[Route('/strava/logout', name: 'strava_logout')]
    public function logoutAction(Request $request): Response
    {
        // A new, empty session: nothing of the athlete is left in it.
        $request->getSession()->invalidate();

        // The Strava pages are private: after logging out, only the connect page is left.
        return $this->redirectToRoute('strava_connect_entry');
    }
}

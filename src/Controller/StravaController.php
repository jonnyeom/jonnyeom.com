<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Strava\AthleteGuard;
use App\Service\Strava\WeeklyPlanManager;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class StravaController extends BaseController
{
    #[Route('/strava', name: 'strava_metrics')]
    public function stravaMetrics(Request $request, AthleteGuard $athleteGuard): Response
    {
        // Private: each connected athlete only sees their own stats.
        if ($athleteGuard->getConnectedAthleteIdFromRequest($request) === null) {
            return $this->redirectToRoute('strava_connect_entry');
        }

        $this->setSeoTitle('jonnyeom | Weekly running metrics');
        $this->setSeoDescription('Running metrics based on weekly mileage sourced from Strava');
        $this->setSeoKeywords('strava,running,metrics,mileage');

        return $this->render('strava/metrics.html.twig', ['currentWeek' => $this->currentWeek()]);
    }

    #[Route('/strava/plan', name: 'strava_plan')]
    public function stravaPlan(Request $request, AthleteGuard $athleteGuard): Response
    {
        // Private: each connected athlete only sees their own plan.
        if ($athleteGuard->getConnectedAthleteIdFromRequest($request) === null) {
            return $this->redirectToRoute('strava_connect_entry');
        }

        $this->setSeoTitle('jonnyeom | Weekly mileage plan');
        $this->setSeoDescription('Planned weekly mileage for running, biking, swimming and tennis');
        $this->setSeoKeywords('strava,running,plan,mileage');

        return $this->render('strava/plan.html.twig', ['currentWeek' => $this->currentWeek()]);
    }

    /** The Monday of the current week, for the chart of both pages (the plan API's currentWeek). */
    private function currentWeek(): string
    {
        return WeeklyPlanManager::weekStartOf(new DateTimeImmutable())->format('Y-m-d');
    }
}

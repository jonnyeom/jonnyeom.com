<?php

declare(strict_types=1);

namespace App\Controller;

use App\Exception\Strava\InvalidPlan;
use App\Model\Strava\IsoWeek;
use App\Service\Strava\AthleteGuard;
use App\Service\Strava\WeeklyPlanCsv;
use App\Service\Strava\WeeklyPlanManager;
use DateTimeImmutable;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function is_array;
use function is_string;
use function max;
use function min;
use function sprintf;
use function strlen;

/**
 * JSON API for the weekly mileage plans (Plan page).
 *
 * Private, like the Strava pages: every call (but the example CSV) needs the session to be connected
 * to Strava as an allowed athlete, and only reads or writes that athlete's plans. The session cookie
 * is SameSite=Lax, and writes only accept JSON / CSV bodies.
 */
#[Route('/api/strava/plans', name: 'strava_plan_api_', format: 'json')]
class StravaPlanApiController extends AbstractController
{
    private const int DEFAULT_WEEKS = 12;

    /** Covers the weeks "Load more" can add to the Plan page. */
    private const int MAX_WEEKS = 156;

    /** Weeks before the current one shown by default, to compare the plan with what was done. */
    private const int DEFAULT_PAST_WEEKS = 4;

    private const int MAX_IMPORT_BYTES = 1_000_000;

    public function __construct(
        private readonly WeeklyPlanManager $planManager,
        private readonly AthleteGuard $athleteGuard,
        private readonly WeeklyPlanCsv $planCsv,
    ) {
    }

    /**
     * GET /api/strava/plans?from=YYYY-MM-DD&weeks=N
     *
     * `from` defaults to 4 weeks before the current week and must be a Monday.
     */
    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $athleteId = $this->athleteGuard->getConnectedAthleteIdFromRequest($request);
        if ($athleteId === null) {
            return $this->notConnected();
        }

        try {
            $from = $this->fromParameter($request);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), Response::HTTP_BAD_REQUEST);
        }

        return $this->json([
            'currentWeek' => IsoWeek::weekStartOf()->format('Y-m-d'),
            'weeks' => $this->planManager->getWeeks($athleteId, $from, $this->weeksParameter($request)),
        ]);
    }

    /** GET /api/strava/plans.csv?from=YYYY-MM-DD&weeks=N: the plans as a CSV download, to open in a spreadsheet. */
    #[Route('.csv', name: 'export', methods: ['GET'], format: 'csv')]
    public function export(Request $request): Response
    {
        $athleteId = $this->athleteGuard->getConnectedAthleteIdFromRequest($request);
        if ($athleteId === null) {
            return $this->notConnected();
        }

        try {
            $from = $this->fromParameter($request);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), Response::HTTP_BAD_REQUEST);
        }

        return $this->csvDownload(
            $this->planCsv->export($this->planManager->getWeeks($athleteId, $from, $this->weeksParameter($request))),
            sprintf('strava-plan-%s.csv', $from->format('Y-m-d')),
        );
    }

    /**
     * GET /api/strava/plans/example.csv: a two-week example CSV to fill in and import, for the two
     * weeks after the download. Like any import, it replaces the plans of the weeks in it.
     */
    #[Route('/example.csv', name: 'example', methods: ['GET'], format: 'csv')]
    public function example(): Response
    {
        $firstWeek = IsoWeek::weekStartOf()->modify('+1 week');

        return $this->csvDownload($this->planCsv->example($firstWeek), 'strava-plan-example.csv');
    }

    /**
     * PUT /api/strava/plans/{weekStart}: creates or replaces the plan of the week.
     *
     * Body: {"days": {"Mon": {"Run": 5, "Bike": 20}, "Wed": {"Swim": 1}}, "notes": "Easy week",
     * "dayNotes": {"Wed": "Easy pace"}, "name": "FTP build phase 1 week 4", "dayNames": {"Wed": "FTP Ride"}}
     * Distances are miles of the sport itself; omitted days and sports are 0, omitted notes and names
     * none. An empty plan removes the week's plan.
     */
    #[Route('/{weekStart}', name: 'update', methods: ['PUT'])]
    public function update(string $weekStart, Request $request): JsonResponse
    {
        $athleteId = $this->athleteGuard->getConnectedAthleteIdFromRequest($request);
        if ($athleteId === null) {
            return $this->notConnected();
        }

        if ($request->getContentTypeFormat() !== 'json') {
            return $this->error('Send the plan as application/json.', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $payload  = $request->toArray(); // Invalid JSON is a 400.
        $days     = $payload['days'] ?? [];
        $notes    = $payload['notes'] ?? null;
        $dayNotes = $payload['dayNotes'] ?? [];
        $name     = $payload['name'] ?? null;
        $dayNames = $payload['dayNames'] ?? [];
        if (
            ! is_array($days)
            || ($notes !== null && ! is_string($notes))
            || ! is_array($dayNotes)
            || ($name !== null && ! is_string($name))
            || ! is_array($dayNames)
        ) {
            return $this->error(
                '"days", "dayNotes" and "dayNames" must be objects, "notes" and "name" strings.',
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            return $this->json($this->planManager->save(
                $athleteId,
                IsoWeek::parseWeekStart($weekStart),
                $days,
                $notes,
                $dayNotes,
                $name,
                $dayNames,
            ));
        } catch (InvalidPlan | InvalidArgumentException $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * POST /api/strava/plans/import with a text/csv body (the format of the export): every row
     * replaces that week's plan, an empty row clears it, weeks not in the CSV are left as they are.
     * All rows are validated before anything is saved.
     */
    #[Route('/import', name: 'import', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        $athleteId = $this->athleteGuard->getConnectedAthleteIdFromRequest($request);
        if ($athleteId === null) {
            return $this->notConnected();
        }

        if ($request->getContentTypeFormat() !== 'csv') {
            return $this->error('Send the plan as text/csv.', Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }

        $csv = $request->getContent();
        if (strlen($csv) > self::MAX_IMPORT_BYTES) {
            return $this->error('The CSV is too large.', Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        try {
            $plans = $this->planCsv->parse($csv);
        } catch (InvalidPlan $e) {
            return $this->error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($plans === []) {
            return $this->error('The CSV has no weeks.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['imported' => $this->planManager->saveMany($athleteId, $plans)]);
    }

    /**
     * The `from` query parameter (a Monday), by default 4 weeks before the current week.
     *
     * @throws InvalidArgumentException
     */
    private function fromParameter(Request $request): DateTimeImmutable
    {
        if ($request->query->has('from')) {
            return IsoWeek::parseWeekStart($request->query->getString('from'));
        }

        return IsoWeek::weekStartOf()->modify('-' . self::DEFAULT_PAST_WEEKS . ' weeks');
    }

    private function weeksParameter(Request $request): int
    {
        return max(1, min(self::MAX_WEEKS, $request->query->getInt('weeks', self::DEFAULT_WEEKS)));
    }

    private function notConnected(): JsonResponse
    {
        return $this->error('Connect to Strava to use your plan.', Response::HTTP_FORBIDDEN);
    }

    private function csvDownload(string $csv, string $filename): Response
    {
        $response = new Response($csv);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename));

        return $response;
    }

    private function error(string $message, int $status): JsonResponse
    {
        return $this->json(['error' => $message], $status);
    }
}

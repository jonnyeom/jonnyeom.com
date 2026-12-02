<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Strava\AthleteGuard;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;

final class StravaExtension
{
    public function __construct(
        private readonly AthleteGuard $athleteGuard,
        private readonly RequestStack $requestStack,
    ) {
    }

    /** Whether the visitor is connected to Strava as an allowed athlete. */
    #[AsTwigFunction('strava_connected')]
    public function isConnected(): bool
    {
        $request = $this->requestStack->getCurrentRequest();

        return $request !== null && $this->athleteGuard->getConnectedAthleteIdFromRequest($request) !== null;
    }
}

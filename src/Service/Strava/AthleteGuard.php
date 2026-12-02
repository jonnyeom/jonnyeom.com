<?php

declare(strict_types=1);

namespace App\Service\Strava;

use League\OAuth2\Client\Token\AccessTokenInterface;
use League\OAuth2\Client\Token\ResourceOwnerAccessTokenInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function ctype_digit;
use function explode;
use function filter_var;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function trim;

use const FILTER_VALIDATE_INT;

/**
 * Restricts the Strava integration to an allowlist of athletes, and remembers in the session which
 * of them is connected. Each athlete only ever sees and edits their own data.
 *
 * The allowed athlete IDs come from the STRAVA_ATHLETE_IDS environment variable, comma separated.
 * Entries that are not an athlete ID are ignored; if none is left, no athlete is allowed (fail closed).
 */
final readonly class AthleteGuard
{
    /**
     * The session only stores the verified athlete ID; the Strava token itself lives in the
     * database (see StravaTokenManager).
     */
    public const string SESSION_KEY = 'strava_athlete_id';

    /** Session key used before the token moved to the database; only ever removed now. */
    public const string LEGACY_TOKEN_SESSION_KEY = 'access_token';

    /** @var list<int> */
    private array $allowedAthleteIds;

    public function __construct(string $allowedAthleteIds)
    {
        $this->allowedAthleteIds = array_values(array_unique(array_filter(
            array_map(self::parseAthleteId(...), explode(',', $allowedAthleteIds)),
            static fn (int|null $id): bool => $id !== null,
        )));
    }

    public function isAllowed(mixed $athleteId): bool
    {
        $athleteId = self::parseAthleteId($athleteId);

        return $athleteId !== null && in_array($athleteId, $this->allowedAthleteIds, true);
    }

    /**
     * The athlete the session is connected as (who completed the Strava login), if still allowed.
     * Sessions from before the ID was an int hold it as a string.
     */
    public function getConnectedAthleteId(SessionInterface $session): int|null
    {
        $athleteId = self::parseAthleteId($session->get(self::SESSION_KEY));

        return $this->isAllowed($athleteId) ? $athleteId : null;
    }

    /** Like getConnectedAthleteId(), but doesn't start a session for a visitor without a session cookie. */
    public function getConnectedAthleteIdFromRequest(Request $request): int|null
    {
        return $request->hasPreviousSession() ? $this->getConnectedAthleteId($request->getSession()) : null;
    }

    public function isConnected(SessionInterface $session): bool
    {
        return $this->getConnectedAthleteId($session) !== null;
    }

    /** Call only for an allowed athlete, after their Strava login. */
    public function connect(SessionInterface $session, int $athleteId): void
    {
        $session->set(self::SESSION_KEY, $athleteId);
        $session->remove(self::LEGACY_TOKEN_SESSION_KEY);
    }

    public function disconnect(SessionInterface $session): void
    {
        $session->remove(self::SESSION_KEY);
        $session->remove(self::LEGACY_TOKEN_SESSION_KEY);
    }

    /** @return list<int> empty when no athlete is allowed */
    public function getAllowedAthleteIds(): array
    {
        return $this->allowedAthleteIds;
    }

    /**
     * Reads the athlete ID from a Strava token.
     *
     * Strava returns the athlete in the authorization_code token response (`athlete.id`),
     * but not on refresh, so this should be called on the initial token exchange.
     */
    public static function resolveAthleteId(AccessTokenInterface $accessToken): int|null
    {
        if ($accessToken instanceof ResourceOwnerAccessTokenInterface) {
            $ownerId = $accessToken->getResourceOwnerId();
            if ($ownerId !== null && $ownerId !== '') {
                return self::parseAthleteId($ownerId);
            }
        }

        $athlete = $accessToken->getValues()['athlete'] ?? null;

        return is_array($athlete) ? self::parseAthleteId($athlete['id'] ?? null) : null;
    }

    /** Strict: only plain digits, so a malformed ID is never read as another athlete's. */
    private static function parseAthleteId(mixed $athleteId): int|null
    {
        if (is_string($athleteId)) {
            $athleteId = trim($athleteId);
            if (! ctype_digit($athleteId)) {
                return null;
            }
        } elseif (! is_int($athleteId)) {
            return null;
        }

        $parsed = filter_var($athleteId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $parsed === false ? null : $parsed;
    }
}

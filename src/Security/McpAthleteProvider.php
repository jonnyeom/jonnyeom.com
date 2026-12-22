<?php

declare(strict_types=1);

namespace App\Security;

use App\Service\Strava\AthleteGuard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

use function explode;
use function sprintf;
use function trim;

/**
 * Loads the athlete of an access token from its "sub" claim (the Auth0 user), for the MCP firewall.
 *
 * Which Auth0 user is which athlete comes from MCP_ATHLETES: "subject=athleteId" pairs, comma
 * separated, e.g. "auth0|65f1c2=12345678". An unknown subject, or an athlete no longer allowed
 * (STRAVA_ATHLETE_IDS), can't authenticate.
 *
 * @implements UserProviderInterface<McpAthlete>
 */
final readonly class McpAthleteProvider implements UserProviderInterface
{
    /** @var array<string, string> athlete IDs by subject */
    private array $athletes;

    public function __construct(
        #[Autowire(env: 'MCP_ATHLETES')]
        string $athletes,
        private AthleteGuard $athleteGuard,
    ) {
        $bySubject = [];
        foreach (explode(',', $athletes) as $pair) {
            [$subject, $athleteId] = explode('=', $pair, 2) + [1 => ''];
            if (trim($subject) === '') {
                continue;
            }

            $bySubject[trim($subject)] = trim($athleteId);
        }

        $this->athletes = $bySubject;
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $athleteId = $this->athletes[$identifier] ?? null;
        if ($identifier === '' || $athleteId === null || ! $this->athleteGuard->isAllowed($athleteId)) {
            $exception = new UserNotFoundException(sprintf('No allowed athlete for "%s".', $identifier));
            $exception->setUserIdentifier($identifier);

            throw $exception;
        }

        return new McpAthlete($identifier, (int) $athleteId);
    }

    /** The MCP firewall is stateless: nothing to refresh. */
    public function refreshUser(UserInterface $user): UserInterface
    {
        throw new UnsupportedUserException('MCP users are not stored in a session.');
    }

    public function supportsClass(string $class): bool
    {
        return $class === McpAthlete::class;
    }
}

<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The user of an MCP request: the Strava athlete an access token of the authorization server
 * (Auth0) was issued for. The MCP tools only read this athlete's data.
 */
final readonly class McpAthlete implements UserInterface
{
    public function __construct(
        /** @var non-empty-string the "sub" claim of the access token */
        private string $subject,
        private int $athleteId,
    ) {
    }

    public function getAthleteId(): int
    {
        return $this->athleteId;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return ['ROLE_MCP'];
    }

    public function getUserIdentifier(): string
    {
        return $this->subject;
    }
}

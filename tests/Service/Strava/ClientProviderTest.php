<?php

declare(strict_types=1);

namespace App\Tests\Service\Strava;

use App\Service\Strava\ClientProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ClientProviderTest extends TestCase
{
    public function testGetApiClientReturnsAFreshClientPerCall(): void
    {
        $provider = new ClientProvider(
            'client-id',
            'client-secret',
            $this->createMock(UrlGeneratorInterface::class),
        );

        $first  = $provider->getAPIClient('token-one');
        $second = $provider->getAPIClient('token-two');

        self::assertNotSame($first, $second);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Symfony\Component\HttpClient\Response\MockResponse;

use function file_get_contents;
use function json_encode;
use function time;

use const JSON_THROW_ON_ERROR;

/**
 * Stands in for Auth0 in the tests: answers the MCP firewall's discovery and JWKS requests
 * (framework.http_client.mock_response_factory) and issues access tokens signed with a test key.
 */
final class FakeAuthorizationServer
{
    public const string ISSUER   = 'https://auth.test/';
    public const string AUDIENCE = 'http://localhost/mcp';

    public function __invoke(string $method, string $url): MockResponse
    {
        return match ($url) {
            self::ISSUER . '.well-known/openid-configuration' => self::json([
                'issuer' => self::ISSUER,
                'jwks_uri' => self::ISSUER . '.well-known/jwks.json',
            ]),
            self::ISSUER . '.well-known/jwks.json' => self::json(['keys' => [self::key()->toPublic()]]),
            default => new MockResponse('', ['http_code' => 404]),
        };
    }

    /**
     * An RFC 9068 access token for this server (the "auth0|athlete" user, with the plan:read scope),
     * with the given claims changed; signed with the given key instead of the server's to forge one.
     *
     * @param array<string, mixed> $claims
     */
    public static function token(array $claims = [], string $type = 'at+jwt', JWK|null $key = null): string
    {
        $claims += [
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'sub' => 'auth0|athlete',
            'scope' => 'plan:read',
            'iat' => time(),
            'exp' => time() + 3600,
        ];

        $jws = (new JWSBuilder(new AlgorithmManager([new RS256()])))
            ->withPayload(json_encode($claims, JSON_THROW_ON_ERROR))
            ->addSignature($key ?? self::key(), ['alg' => 'RS256', 'kid' => 'test-key', 'typ' => $type])
            ->build();

        return (new CompactSerializer())->serialize($jws);
    }

    private static function key(): JWK
    {
        return JWK::createFromJson((string) file_get_contents(__DIR__ . '/../Fixtures/mcp-test-key.jwk.json'));
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), [
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }
}

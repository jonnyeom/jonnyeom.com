<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use function sprintf;

final class DefaultControllerTest extends WebTestCase
{
    #[DataProvider('getPublicUrls')]
    public function testPublicUrls(string $url): void
    {
        $client = self::createClient();
        $client->request('GET', $url);

        $this->assertResponseIsSuccessful(sprintf('The %s public URL loads correctly.', $url));
    }

    /** @return array<array{string}> */
    public static function getPublicUrls(): array
    {
        return [
            ['/'],
            ['/projects'],
            ['/writing'],
            ['/about'],
            ['/apps'],
            ['/medical'],
        ];
    }

    public function testAppsPageLinksToYourBuild(): void
    {
        $client  = self::createClient();
        $crawler = $client->request('GET', '/apps');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('nav.menu .tabs li.is-active a', 'Apps');

        $link = $crawler->selectLink('Your Build');
        $this->assertCount(1, $link);
        $this->assertSame('https://trainingbuild.app', $link->attr('href'));
    }
}

<?php

declare(strict_types=1);

namespace App;

use Rami\SeoBundle\Sitemap\SitemapInterface;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * rami/seo-bundle unconditionally registers sitemap services that require Doctrine's ManagerRegistry and
     * Messenger's MessageBusInterface. Drop them before MessengerPass registers the handler; remove this if
     * rami/seo-bundle ever makes sitemaps optional.
     */
    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                $container->removeAlias(SitemapInterface::class);
                $container->removeDefinition('seo.sitemap');
                $container->removeDefinition('seo.generate.site.map');
                $container->removeDefinition('seo.generate.sitemap.message');
                $container->removeDefinition('seo.update.sitemap.event');
            }
        }, PassConfig::TYPE_BEFORE_OPTIMIZATION, 100);
    }
}

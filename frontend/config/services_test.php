<?php

declare(strict_types=1);

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function(ContainerConfigurator $configurator): void
{
    $services = $configurator->services();

    $services->defaults()
        ->autoconfigure()
        ->autowire()
        ->public();

    // Rate limiters in memory: no Redis in CI, a fresh state for every test (new kernel),
    // and kept across requests of one test (not tagged kernel.reset, unlike cache pools)
    $services->set('cache.rate_limiter', ArrayAdapter::class)
        ->autoconfigure(false);

    // Data fixtures
    $services->load('Terlicko\\Web\\Tests\\DataFixtures\\', __DIR__ . '/../tests/DataFixtures/{*.php}');
};

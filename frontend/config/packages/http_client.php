<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('framework', [
        'http_client' => [
            'scoped_clients' => [
                'strapi.client' => [
                    'auth_bearer' => '%strapi.api_key%',
                    'base_uri' => '%strapi.api_uri%',
                    'headers' => [
                        'Accept' => 'application/json',
                    ],
                ],
                'openai.client' => [
                    'auth_bearer' => '%openai.api_key%',
                    'base_uri' => 'https://api.openai.com/v1/',
                    'headers' => [
                        'Content-Type' => 'application/json',
                    ],
                    'timeout' => 60.0,
                ],
            ],
        ],
    ]);
};

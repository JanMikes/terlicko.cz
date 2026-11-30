<?php declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;

return static function (ContainerConfigurator $containerConfigurator): void {
    $containerConfigurator->extension('framework', [
        'messenger' => [
            'buses' => [
                'command_bus' => [
                    'middleware' => [
                        ['id' => 'doctrine_transaction'],
                    ],
                ],
            ],
            'failure_transport' => 'failed',
            'transports' => [
                'sync' => [
                    'dsn' => 'sync://',
                ],
                'failed' => [
                    'dsn' => 'doctrine://default?queue_name=failed',
                ],
                'async' => [
                    'dsn' => '%env(MESSENGER_TRANSPORT_DSN)%',
                    'options' => [
                        'auto_setup' => false,
                        'use_notify' => true,
                        'check_delayed_interval' => 2000,
                    ],
                ],
            ],
            'routing' => [
                'Terlicko\Web\Events\*' => ['senders' => ['async']],
                SendEmailMessage::class => ['senders' => ['async']],
            ],
        ],
    ]);
};

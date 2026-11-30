<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Kernel;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use Terlicko\Web\SymfonyApplicationKernel;

/**
 * The test suite otherwise only boots the `test` environment, so a config error that
 * only exists in prod (config/packages/prod/*, when@prod, a Symfony upgrade removing a
 * config method) would first surface when building the release image after merge.
 * This compiles the real prod container and lints it, like the image build does.
 */
final class ProdKernelBootTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/terlicko-prod-boot-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDir);
    }

    public function testProdContainerCompilesAndLints(): void
    {
        $cacheDir = $this->cacheDir;
        $kernel = new class ('prod', false, $cacheDir) extends SymfonyApplicationKernel {
            public function __construct(string $environment, bool $debug, private readonly string $testCacheDir)
            {
                parent::__construct($environment, $debug);
            }

            public function getCacheDir(): string
            {
                return $this->testCacheDir . '/cache';
            }

            public function getBuildDir(): string
            {
                return $this->testCacheDir . '/build';
            }

            public function getLogDir(): string
            {
                return $this->testCacheDir . '/log';
            }
        };

        // Application::run() boots the kernel = compiles the prod container from scratch
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $output = new BufferedOutput();

        $exitCode = $application->run(new ArrayInput(['command' => 'lint:container']), $output);

        self::assertSame(0, $exitCode, $output->fetch());
        self::assertSame('prod', $kernel->getContainer()->getParameter('kernel.environment'));
    }
}

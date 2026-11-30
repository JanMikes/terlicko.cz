<?php

declare(strict_types=1);

namespace Terlicko\Web\Tests\Services;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Terlicko\Web\Services\PrometheusTextfileWriter;

final class PrometheusTextfileWriterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/terlicko-textfile-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testReplacesFileWorldReadableAndLeavesNoTempFile(): void
    {
        $path = $this->dir . '/terlicko_ai_eval.prom';
        file_put_contents($path, "old\n");

        (new PrometheusTextfileWriter())->write($path, "terlicko_ai_eval_questions_total{model=\"m\"} 3\n");

        self::assertSame("terlicko_ai_eval_questions_total{model=\"m\"} 3\n", file_get_contents($path));
        self::assertSame(0644, fileperms($path) & 0777);
        self::assertSame(['terlicko_ai_eval.prom'], array_values(array_diff((array) scandir($this->dir), ['.', '..'])));
    }

    public function testMissingDirectoryFails(): void
    {
        $this->expectException(\RuntimeException::class);

        (new PrometheusTextfileWriter())->write($this->dir . '/missing/x.prom', 'x');
    }
}

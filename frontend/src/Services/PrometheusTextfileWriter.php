<?php

declare(strict_types=1);

namespace Terlicko\Web\Services;

/**
 * Writes a node_exporter textfile-collector file atomically: the content goes to a temp
 * file in the SAME directory (rename is atomic only within one filesystem, and the target
 * dir is typically a bind mount), then it is renamed over the target. The temp name does
 * not end in ".prom", so the collector never scrapes a half-written file.
 */
final class PrometheusTextfileWriter
{
    public function write(string $path, string $content): void
    {
        $dir = \dirname($path);
        if (!is_dir($dir)) {
            throw new \RuntimeException("Metrics directory $dir does not exist");
        }

        $tmp = $dir . '/.' . basename($path) . '.tmp-' . bin2hex(random_bytes(4));

        try {
            if (file_put_contents($tmp, $content) !== \strlen($content)) {
                throw new \RuntimeException("Cannot write $tmp");
            }
            // The collector (Alloy) does not run as the writer: make it world-readable
            chmod($tmp, 0644);
            if (!rename($tmp, $path)) {
                throw new \RuntimeException("Cannot rename $tmp to $path");
            }
        } finally {
            if (file_exists($tmp)) {
                @unlink($tmp);
            }
        }
    }
}

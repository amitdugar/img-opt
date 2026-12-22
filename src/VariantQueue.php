<?php

declare(strict_types=1);

namespace ImgOpt;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

/**
 * File-based list of images whose variants still have to be generated.
 *
 * One small JSON file per image, so page renders can add to it without locking and without
 * needing a database or queue server.
 *
 * @internal Use ImageService::enqueue() and ImageService::generatePending()
 */
final class VariantQueue
{
    /** How long a job that failed (or crashed the worker) is left alone before it may be retried. */
    private const RETRY_AFTER = 86400;

    private Filesystem $fs;

    /**
     * @param string $baseRoot Sources under this root are stored relative to it, because the
     *                         queue may live in a web-readable directory
     */
    public function __construct(private string $directory, private string $baseRoot = '')
    {
        $this->fs = new Filesystem();
    }

    /**
     * @param int[] $widths
     * @param string[] $formats
     */
    public function push(string $source, array $widths, array $formats): void
    {
        $source = Path::canonicalize($source);
        $relative = $this->baseRoot !== '' && str_starts_with($source, $this->baseRoot . '/');
        $job = json_encode([
            'source' => $relative ? substr($source, strlen($this->baseRoot) + 1) : $source,
            'relative' => $relative,
            'widths' => array_values($widths),
            'formats' => array_values($formats),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        // The mtime is part of the name, so replacing a broken image retries it at once.
        $file = $this->directory . '/' . sha1($job . '|' . (@filemtime($source) ?: 0)) . '.json';
        if (is_file($file)) {
            return;
        }
        $failedAt = @filemtime($file . '.failed');
        if ($failedAt !== false && $failedAt > time() - self::RETRY_AFTER) {
            return;
        }

        $this->fs->dumpFile($file, $job);
    }

    /**
     * Run up to $limit jobs, oldest first. Returns at once if another process is already at it.
     *
     * @param callable(string, int[], string[]): bool $handler Returns whether the job succeeded
     *
     * @return array{done:int,failed:int}
     */
    public function drain(callable $handler, int $limit): array
    {
        $result = ['done' => 0, 'failed' => 0];
        if (!is_dir($this->directory)) {
            return $result;
        }

        $lock = fopen($this->directory . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return $result;
        }

        try {
            $files = [];
            foreach (glob($this->directory . '/*.json') ?: [] as $file) {
                $files[$file] = (int) @filemtime($file);
            }
            asort($files);

            foreach (array_slice(array_keys($files), 0, max(0, $limit)) as $file) {
                // Mark it failed first: if this image crashes the process, the next run moves on.
                $failed = $file . '.failed';
                $this->fs->rename($file, $failed, true);
                touch($failed);

                $job = json_decode((string) file_get_contents($failed), true);
                $ok = is_array($job) && isset($job['source'], $job['relative'], $job['widths'], $job['formats'])
                    && $handler($job['relative'] ? $this->baseRoot . '/' . $job['source'] : $job['source'], $job['widths'], $job['formats']);

                if ($ok) {
                    $this->fs->remove($failed);
                }
                $result[$ok ? 'done' : 'failed']++;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $result;
    }
}

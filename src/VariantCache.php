<?php

declare(strict_types=1);

namespace ImgOpt;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final class VariantCache
{
    /** Bump when the encoder's output changes, so variants made by older releases aren't reused. */
    private const ENCODER_VERSION = 2;

    private string $cacheRoot;
    private string $baseRoot;
    private Filesystem $fs;

    /**
     * @param string $baseRoot Optional root the source paths live under. When set, the cache
     *                         identity is derived from the path relative to this root, so the
     *                         same image yields the same variant name regardless of where the
     *                         project is checked out on disk. Leave empty to use the full path.
     */
    public function __construct(string $cacheRoot, ?Filesystem $fs = null, string $baseRoot = '')
    {
        $this->cacheRoot = rtrim($cacheRoot, '/');
        $this->fs = $fs ?? new Filesystem();
        $this->baseRoot = rtrim(Path::canonicalize($baseRoot), '/');
    }

    public function getPath(string $source, int $width, string $format, int $quality): string
    {
        $hash = $this->hash($source, $width, $format, $quality);
        $ext = strtolower($format);
        $readable = $this->readableName($source);
        $basename = sprintf('%s-w%d-q%d-%s.%s', $readable, $width, $quality, $hash, $ext);
        return $this->cacheRoot . '/' . $basename;
    }

    public function ensureDirectory(): void
    {
        if (!$this->fs->exists($this->cacheRoot)) {
            $this->fs->mkdir($this->cacheRoot, 0775);
        }
    }

    /**
     * Cached variants that no longer belong to any of the given sources, because the source was
     * changed or deleted, or an older release made them. Other files are never listed.
     *
     * @param iterable<string> $sources Every image variants may have been made from
     *
     * @return list<string>
     */
    public function stale(iterable $sources): array
    {
        $byName = [];
        foreach ($sources as $source) {
            $byName[$this->readableName($source)][] = $source;
        }

        $stale = [];
        foreach (is_dir($this->cacheRoot) ? scandir($this->cacheRoot) : [] as $file) {
            if (!preg_match('/^(.+)-w(\d+)-q(\d+)-[0-9a-f]{16}\.(avif|webp|jpeg|png)$/', $file, $m)) {
                continue;
            }
            $path = $this->cacheRoot . '/' . $file;
            foreach ($byName[$m[1]] ?? [] as $source) {
                if ($this->getPath($source, (int) $m[2], $m[4], (int) $m[3]) === $path) {
                    continue 2;
                }
            }
            $stale[] = $path;
        }

        return $stale;
    }

    private function hash(string $source, int $width, string $format, int $quality): string
    {
        // filemtime() contacts the server for some URL schemes, ftp for example.
        $mtime = str_contains($source, '://') ? 0 : (@filemtime($source) ?: 0);
        $identity = $this->relativeIdentity($source);
        $payload = implode('|', [self::ENCODER_VERSION, $identity, $mtime, $width, strtolower($format), $quality]);
        return substr(sha1($payload), 0, 16);
    }

    /**
     * Path used to identify the source for hashing. Relative to baseRoot when the source lives
     * under it (so names are stable across checkout locations); otherwise the cleaned full path.
     */
    private function relativeIdentity(string $source): string
    {
        $clean = Path::canonicalize(preg_split('/[?#]/', $source, 2)[0] ?? $source);
        if ($this->baseRoot !== '' && str_starts_with($clean, $this->baseRoot . '/')) {
            return ltrim(substr($clean, strlen($this->baseRoot)), '/');
        }

        return $clean;
    }

    private function readableName(string $source): string
    {
        $clean = preg_split('/[?#]/', $source, 2)[0] ?? $source;
        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        $base = pathinfo($clean, PATHINFO_FILENAME);
        $parent = basename(dirname($clean));

        $parts = [];
        if ($parent !== '' && $parent !== '.' && $parent !== DIRECTORY_SEPARATOR) {
            $parts[] = $parent;
        }
        if ($base !== '') {
            $parts[] = $base;
        } elseif ($ext !== '') {
            $parts[] = $ext;
        } else {
            $parts[] = 'image';
        }

        $name = implode('-', $parts);
        $name = strtolower($name);
        $name = preg_replace('/[^a-z0-9._-]+/', '-', $name) ?? 'image';
        $name = trim($name, '-.');

        return $name !== '' ? $name : 'image';
    }
}

<?php

declare(strict_types=1);

namespace ImgOpt;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

final class ImageService
{
    private Config $config;
    private Capabilities $capabilities;
    private VariantCache $cache;
    private ImageProcessor $processor;
    private Filesystem $fs;
    private VariantQueue $queue;

    public function __construct(Config $config, ?Capabilities $capabilities = null, ?VariantCache $cache = null, ?ImageProcessor $processor = null, ?Filesystem $fs = null)
    {
        $this->config = $config;
        $this->capabilities = $capabilities ?? new Capabilities();
        $this->cache = $cache ?? new VariantCache($config->cacheRoot, null, $config->publicRoot);
        $this->processor = $processor ?? new ImageProcessor($config, $this->capabilities);
        $this->fs = $fs ?? new Filesystem();
        $this->queue = new VariantQueue($config->cacheRoot . '/.queue', $config->publicRoot);
        $this->cache->ensureDirectory();
    }

    /**
     * Ensure a cached variant exists and return its path.
     *
     * @param bool $force Re-encode even if cached. The old file stays until the new one is ready.
     */
    public function ensureVariant(string $source, int $width, string $acceptHeader = '', ?string $forceFormat = null, bool $force = false): string
    {
        if ($this->isPassthrough($source)) {
            return $source;
        }

        [$target, $format, $quality, $safeWidth] = $this->resolveTarget($source, $width, $acceptHeader, $forceFormat);
        if (!$force && $this->fs->exists($target)) {
            return $target;
        }

        $this->processor->generate($source, $safeWidth, $format, $target, $quality);
        return $target;
    }

    /**
     * Ensure several variants exist, decoding the source only once.
     *
     * Doesn't throw: failures are reported per variant. Widths that end up equal after limiting
     * them to the source size give one variant.
     *
     * @param int[] $widths
     * @param string[] $formats avif, webp, jpeg, png, or "original" for the source's own format
     *
     * @return list<array{path:string,format:string,width:int,created:bool,error:?\Throwable}>
     */
    public function ensureVariants(string $source, array $widths, array $formats, bool $force = false): array
    {
        if ($this->isPassthrough($source)) {
            return [];
        }

        $plan = [];
        foreach ($this->plan($source, $widths, $formats) as $variants) {
            foreach ($variants as $variant) {
                $plan[$variant['path']] = $variant;
            }
        }
        $todo = $force ? $plan : array_filter($plan, static fn (array $v): bool => !is_file($v['path']));

        $errors = [];
        if ($todo !== []) {
            try {
                $errors = $this->processor->generateAll($source, array_values($todo));
            } catch (\Throwable $e) {
                $errors = array_fill_keys(array_keys($todo), $e);
            }
        }

        $result = [];
        foreach ($plan as $path => $variant) {
            $error = $errors[$path] ?? null;
            $result[] = [
                'path' => $path,
                'format' => $variant['format'],
                'width' => $variant['width'],
                'created' => isset($todo[$path]) && $error === null,
                'error' => $error,
            ];
        }

        return $result;
    }

    /**
     * Where variants are (or would be) cached, per requested format and real width. NEVER generates.
     *
     * @param int[] $widths
     * @param string[] $formats
     *
     * @return array<string,array<int,string>>
     */
    public function variantPaths(string $source, array $widths, array $formats): array
    {
        return array_map(
            static fn (array $variants): array => array_column($variants, 'path', 'width'),
            $this->plan($source, $widths, $formats),
        );
    }

    /**
     * Queue variants for generatePending(). Safe to call while rendering: it's cheap, adding the
     * same work twice has no effect, and a queue that can't be written is logged, not thrown.
     *
     * @param int[] $widths
     * @param string[] $formats
     */
    public function enqueue(string $source, array $widths, array $formats): void
    {
        if ($this->isPassthrough($source) || !is_file($source)) {
            return;
        }

        try {
            $this->queue->push($source, $widths, $formats);
        } catch (\Throwable $e) {
            error_log('img-opt: could not queue variants: ' . $e->getMessage());
        }
    }

    /**
     * Generate queued variants. Call it from cron or a worker. Overlapping calls are harmless.
     *
     * @param int $limit Most images to handle in this call
     *
     * @return array{done:int,failed:int} Number of images. Failed ones are retried after a day,
     *                                    or as soon as the file changes, if a page asks again
     */
    public function generatePending(int $limit = 50): array
    {
        return $this->queue->drain(function (string $source, array $widths, array $formats): bool {
            if (!is_file($source)) {
                return true; // Deleted since it was queued, so there is nothing left to do.
            }

            $errors = array_filter(array_column($this->ensureVariants($source, $widths, $formats), 'error'));
            foreach (array_unique(array_map(static fn (\Throwable $e): string => $e->getMessage(), $errors)) as $message) {
                error_log(sprintf('img-opt: %s: %s', $source, $message));
            }

            return $errors === [];
        }, $limit);
    }

    public function isDeferred(): bool
    {
        return $this->config->deferGeneration;
    }

    /** Whether the source is served as it is: SVGs, and remote URLs, which are never fetched. */
    public function isPassthrough(string $source): bool
    {
        return $this->isSvg($source) || str_contains($source, '://');
    }

    /** The source's own format, or JPEG if it isn't one we write. */
    public function originalFormat(string $source): string
    {
        $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));

        return in_array($ext, ['avif', 'webp', 'png'], true) ? $ext : 'jpeg';
    }

    /**
     * Ensure a cached variant exists and return its public (web/CDN) URL.
     *
     * Equivalent to publicPath(ensureVariant(...)); use this when you need the URL to serve
     * rather than the filesystem path, so the generated file and the URL never diverge.
     */
    public function ensureUrl(string $source, int $width, string $acceptHeader = '', ?string $forceFormat = null): string
    {
        return $this->publicPath($this->ensureVariant($source, $width, $acceptHeader, $forceFormat));
    }

    /**
     * Public URL of an ALREADY-CACHED variant, or null if it hasn't been generated yet.
     * NEVER generates (unlike ensureUrl()/ensureVariant()).
     *
     * For hot paths that render many images and must not pay generation cost (e.g. a
     * 400-item product grid) — callers fall back to the original on null. The target is keyed
     * exactly the way ensureVariant() keys it (same format/quality/width clamping), so a hit
     * here guarantees the file ensureVariant() would have produced.
     */
    public function warmedUrl(string $source, int $width, string $acceptHeader = '', ?string $forceFormat = null): ?string
    {
        // SVGs and remote URLs are served as they are, so they are always "warm".
        if ($this->isPassthrough($source)) {
            return $this->publicPath($source);
        }

        [$target] = $this->resolveTarget($source, $width, $acceptHeader, $forceFormat);
        return is_file($target) ? $this->publicPath($target) : null;
    }

    /**
     * Path the variant is (or would be) cached at. NEVER generates.
     */
    public function variantPath(string $source, int $width, string $acceptHeader = '', ?string $forceFormat = null): string
    {
        return $this->isPassthrough($source) ? $source : $this->resolveTarget($source, $width, $acceptHeader, $forceFormat)[0];
    }

    /**
     * Width a variant really gets: the requested width, limited by max_width and the source size.
     */
    public function variantWidth(string $source, int $width): int
    {
        return $this->clampWidth($source, $width);
    }

    /**
     * @param int[] $widths
     * @param string[] $formats
     *
     * @return array<string,list<array{path:string,format:string,quality:int,width:int}>> By requested format
     */
    private function plan(string $source, array $widths, array $formats): array
    {
        [$sourceWidth] = ImageSize::read($source);
        $widths = array_unique(array_map(fn (int $w): int => $this->limitWidth($w, $sourceWidth), $widths));

        $plan = [];
        foreach ($formats as $requested) {
            $format = $this->normalizeFormat($requested === 'original' ? $this->originalFormat($source) : $requested, $source);
            $quality = $this->qualityFor($format);
            $plan[$requested] = [];
            foreach ($widths as $width) {
                $path = $this->cache->getPath($source, $width, $format, $quality);
                $plan[$requested][] = ['path' => $path, 'format' => $format, 'quality' => $quality, 'width' => $width];
            }
        }

        return $plan;
    }

    /**
     * Resolve the cache target for a source the exact same way generation does, so lookups and
     * writes always agree on the filename.
     *
     * @return array{0:string,1:string,2:int,3:int} [targetPath, format, quality, clampedWidth]
     */
    private function resolveTarget(string $source, int $width, string $acceptHeader, ?string $forceFormat): array
    {
        $format = $forceFormat ? strtolower($forceFormat) : $this->capabilities->bestFormatForAccept($acceptHeader);
        if (!$forceFormat && $format === 'jpeg') {
            // No modern format was negotiated: a PNG source stays PNG, to keep its transparency.
            $format = $this->legacyFormat($source);
        }
        $format = $this->normalizeFormat($format, $source);
        $quality = $this->qualityFor($format);
        $safeWidth = $this->clampWidth($source, $width);
        $target = $this->cache->getPath($source, $safeWidth, $format, $quality);

        return [$target, $format, $quality, $safeWidth];
    }

    public function supportsFormat(string $format): bool
    {
        if (!$this->capabilities->isImagickAvailable()) {
            return false;
        }

        $fmt = strtolower($format);
        if (in_array($fmt, ['jpeg', 'jpg', 'png'], true)) {
            return true;
        }

        return $this->capabilities->supports($fmt);
    }

    public function publicPath(string $absolutePath): string
    {
        $publicRoot = rtrim($this->config->publicRoot ?? '', '/');
        $cdnBase = rtrim($this->config->cdnBase ?? '', '/');
        if ($absolutePath === '') {
            return $absolutePath;
        }

        if (preg_match('#^https?://#i', $absolutePath)) {
            return $absolutePath;
        }

        $absolutePath = Path::canonicalize($absolutePath);
        if ($publicRoot !== '' && str_starts_with($absolutePath, $publicRoot . '/')) {
            $web = '/' . ltrim(substr($absolutePath, strlen($publicRoot)), '/');
            return $cdnBase !== '' ? $cdnBase . $web : $web;
        }

        if ($publicRoot !== '' && $absolutePath === $publicRoot) {
            return $cdnBase !== '' ? $cdnBase . '/' : '/';
        }

        if ($absolutePath[0] === '/') {
            return $cdnBase !== '' ? $cdnBase . $absolutePath : $absolutePath;
        }

        return $absolutePath;
    }

    /**
     * Determine best quality for format.
     */
    private function qualityFor(string $format): int
    {
        $key = strtolower($format);
        return $this->config->quality[$key] ?? 80;
    }

    private function normalizeFormat(string $format, string $source): string
    {
        $fmt = strtolower($format);
        $allowed = ['avif', 'webp', 'jpeg', 'jpg', 'png'];

        if (!in_array($fmt, $allowed, true)) {
            $fmt = $this->legacyFormat($source);
        }

        // Fall back if not supported
        if ($fmt === 'avif' && !$this->capabilities->supports('AVIF')) {
            $fmt = 'webp';
        }
        if ($fmt === 'webp' && !$this->capabilities->supports('WEBP')) {
            $fmt = $this->legacyFormat($source);
        }

        if ($fmt === 'jpg') {
            $fmt = 'jpeg';
        }

        return $fmt;
    }

    /** Format every browser can show: PNG for PNG sources, JPEG for the rest. */
    private function legacyFormat(string $source): string
    {
        return strtolower(pathinfo($source, PATHINFO_EXTENSION)) === 'png' ? 'png' : 'jpeg';
    }

    private function clampWidth(string $source, int $requested): int
    {
        return $this->limitWidth($requested, ImageSize::read($source)[0]);
    }

    private function limitWidth(int $requested, int $sourceWidth): int
    {
        $max = $this->config->maxWidth;
        $req = $requested > 0 ? $requested : 0;
        if ($max > 0 && ($req === 0 || $req > $max)) {
            $req = $max;
        }

        // Do not upscale
        if ($sourceWidth > 0 && $req > $sourceWidth) {
            $req = $sourceWidth;
        }

        return $req;
    }

    private function isSvg(string $source): bool
    {
        $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        return $ext === 'svg' || $ext === 'svgz';
    }
}

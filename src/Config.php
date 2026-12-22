<?php

declare(strict_types=1);

namespace ImgOpt;

use Symfony\Component\Filesystem\Path;

final class Config
{
    public const DEFAULT_BREAKPOINTS = [480, 768, 1080, 1440, 1920];
    public const DEFAULT_MAX_PIXELS = 100_000_000;

    public string $cacheRoot;
    public string $publicRoot;
    public string $cdnBase;
    public array $breakpoints;
    public array $quality; // ['avif' => int, 'webp' => int, 'jpeg' => int, 'png' => int]
    public int $maxWidth;
    /** Queue missing variants instead of encoding them while rendering markup. */
    public bool $deferGeneration = false;
    /** Refuse sources with more pixels than this, as decoding needs memory per pixel (0 = no limit). */
    public int $maxPixels = self::DEFAULT_MAX_PIXELS;

    /**
     * @param array{
     *   cache_root?:string,
     *   public_root?:string,
     *   cdn_base?:string,
     *   breakpoints?:int[],
     *   quality?:array{avif?:int,webp?:int,jpeg?:int,png?:int},
     *   max_width?:int,
     *   defer_generation?:bool,
     *   max_pixels?:int
     * } $options
     */
    public static function fromArray(array $options): self
    {
        $instance = new self();
        // One spelling for each root. Otherwise a path such as /app/config/../public never matches.
        $instance->cacheRoot = rtrim(Path::canonicalize($options['cache_root'] ?? sys_get_temp_dir() . '/img-opt-cache'), '/');
        $instance->publicRoot = rtrim(Path::canonicalize($options['public_root'] ?? ''), '/');
        $instance->cdnBase = rtrim($options['cdn_base'] ?? '', '/');
        $instance->breakpoints = array_values(array_unique(array_map('intval', $options['breakpoints'] ?? self::DEFAULT_BREAKPOINTS)));
        sort($instance->breakpoints);

        $quality = $options['quality'] ?? [];
        $instance->quality = [
            'avif' => isset($quality['avif']) ? (int) $quality['avif'] : 42,
            'webp' => isset($quality['webp']) ? (int) $quality['webp'] : 80,
            'jpeg' => isset($quality['jpeg']) ? (int) $quality['jpeg'] : 82,
            'png'  => isset($quality['png']) ? (int) $quality['png'] : 0, // imagick ignores quality for png compression level
        ];

        $instance->maxWidth = isset($options['max_width']) ? (int) $options['max_width'] : 0;
        $instance->deferGeneration = (bool) ($options['defer_generation'] ?? false);
        $instance->maxPixels = (int) ($options['max_pixels'] ?? self::DEFAULT_MAX_PIXELS);

        return $instance;
    }
}

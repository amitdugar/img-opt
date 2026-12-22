<?php

declare(strict_types=1);

namespace ImgOpt;

final class TagHelper
{
    private ImageService $service;

    public function __construct(ImageService $service)
    {
        $this->service = $service;
    }

    /**
     * Build a <picture> tag with srcset for the given widths.
     *
     * With `defer_generation` on, this never encodes anything: a format is only offered once all
     * its widths are cached, the original is served until then, and missing variants are queued.
     *
     * @param int[] $widths
     * @param array<string,string|int> $imgAttributes Override or extend the <img> attributes
     */
    public function picture(string $sourcePath, array $widths, string $acceptHeader = '', string $sizes = '100vw', array $imgAttributes = []): string
    {
        $sourceUrl = $this->service->publicPath($sourcePath);
        if ($this->service->isPassthrough($sourcePath)) {
            return sprintf('<img %s>', $this->attributes($imgAttributes + ['src' => $sourceUrl, 'loading' => 'lazy']));
        }

        $widths = array_values(array_unique(array_filter(array_map('intval', $widths), static fn (int $w): bool => $w > 0)));
        sort($widths);

        $accept = strtolower($acceptHeader);
        $modern = array_filter(
            ['avif', 'webp'],
            fn (string $format): bool => ($accept === '' || str_contains($accept, 'image/' . $format)) && $this->service->supportsFormat($format),
        );
        $fallback = $this->service->originalFormat($sourcePath);

        $srcsets = $widths === [] ? [] : $this->srcsets($sourcePath, $widths, array_values(array_unique([...$modern, $fallback])));

        $sources = '';
        foreach ($modern as $format) {
            if (isset($srcsets[$format])) {
                $sources .= sprintf('<source srcset="%s"%s type="image/%s">', $this->escape($this->srcset($srcsets[$format])), $this->sizes($sizes), $format);
            }
        }

        $urls = $srcsets[$fallback] ?? [];
        $defaults = [
            'srcset' => $this->srcset($urls),
            'sizes' => $urls === [] ? '' : $sizes,
            'src' => $urls === [] ? $sourceUrl : end($urls),
            'loading' => 'lazy',
        ];
        if (!isset($imgAttributes['width']) && !isset($imgAttributes['height'])) {
            $defaults += $this->dimensions($sourcePath, $widths);
        }

        return sprintf('<picture>%s<img %s></picture>', $sources, $this->attributes(array_merge($defaults, $imgAttributes)));
    }

    /**
     * URLs per format and real width, holding only formats for which every width is available.
     *
     * @param int[] $widths
     * @param string[] $formats
     *
     * @return array<string,array<int,string>>
     */
    private function srcsets(string $sourcePath, array $widths, array $formats): array
    {
        if (!$this->service->isDeferred()) {
            foreach ($this->service->ensureVariants($sourcePath, $widths, $formats) as $variant) {
                if ($variant['error'] !== null) {
                    // One broken upload must not take down the page: the original is served instead.
                    error_log(sprintf('img-opt: %s: %s', $sourcePath, $variant['error']->getMessage()));
                    break;
                }
            }
        }

        $srcsets = [];
        $missing = [];
        foreach ($this->service->variantPaths($sourcePath, $widths, $formats) as $format => $paths) {
            if (array_filter($paths, is_file(...)) === $paths) {
                $srcsets[$format] = array_map($this->service->publicPath(...), $paths);
            } else {
                $missing[] = $format;
            }
        }
        if ($missing !== [] && $this->service->isDeferred()) {
            $this->service->enqueue($sourcePath, $widths, $missing);
        }

        return $srcsets;
    }

    /** @param array<int,string> $urls Keyed by width */
    private function srcset(array $urls): string
    {
        return implode(', ', array_map(static fn (int $w, string $url): string => $url . ' ' . $w . 'w', array_keys($urls), $urls));
    }

    private function sizes(string $sizes): string
    {
        return $sizes === '' ? '' : sprintf(' sizes="%s"', $this->escape($sizes));
    }

    /**
     * Size of the largest variant, so browsers can reserve space before the image loads.
     *
     * @param int[] $widths
     *
     * @return array{width?:int,height?:int}
     */
    private function dimensions(string $sourcePath, array $widths): array
    {
        [$width, $height] = ImageSize::read($sourcePath);
        if ($width === 0 || $height === 0) {
            return [];
        }

        $shown = $widths === [] ? $width : $this->service->variantWidth($sourcePath, max($widths));

        return ['width' => $shown, 'height' => max(1, (int) round($shown * $height / $width))];
    }

    /** @param array<string,string|int|null> $attrs */
    private function attributes(array $attrs): string
    {
        $pairs = [];
        foreach ($attrs as $key => $value) {
            // An empty alt marks a decorative image. Other empty attributes have no use.
            if ($value === null || ($value === '' && $key !== 'alt')) {
                continue;
            }
            $pairs[] = sprintf('%s="%s"', $this->escape((string) $key), $this->escape((string) $value));
        }

        return implode(' ', $pairs);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES);
    }
}

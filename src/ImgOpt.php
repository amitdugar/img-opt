<?php

declare(strict_types=1);

namespace ImgOpt;

use Symfony\Component\Filesystem\Path;

final class ImgOpt
{
    private ImageService $service;
    private TagHelper $helper;
    private ?CloudflareImage $cloudflare;
    private bool $useCloudflare;
    private string $publicPath;

    public function __construct(ImageService $service, string $publicPath, ?CloudflareImage $cloudflare = null, bool $useCloudflare = false)
    {
        $this->service = $service;
        $this->helper = new TagHelper($service);
        $this->publicPath = rtrim(Path::canonicalize($publicPath), '/');
        $this->cloudflare = $cloudflare;
        $this->useCloudflare = $useCloudflare;
    }

    public static function fromConfig(Config $config, string $publicPath, bool $useCloudflare = false, ?CloudflareImage $cloudflare = null): self
    {
        $config->publicRoot = rtrim(Path::canonicalize($publicPath), '/');
        $service = new ImageService($config);

        if ($useCloudflare && $cloudflare === null) {
            $cloudflare = new CloudflareImage($publicPath, null, 85, true);
        }

        return new self($service, $publicPath, $cloudflare, $useCloudflare);
    }

    /**
     * Build an image tag using Cloudflare when enabled, otherwise local variants.
     *
     * @param string $sourcePath Web path (/img/a.jpg) or absolute path under the public root
     * @param int[] $widths
     * @param array<string,string> $imgAttributes
     */
    public function picture(string $sourcePath, array $widths, string $acceptHeader = '', string $sizes = '100vw', array $imgAttributes = [], ?int $default = null): string
    {
        if ($this->useCloudflare && $this->cloudflare !== null) {
            $webPath = $this->toWebPath($sourcePath);
            if ($webPath !== null) {
                $defaultWidth = $default ?? ($widths ? max($widths) : 600);
                return $this->cloudflare->img($webPath, $widths, $imgAttributes, (int) $defaultWidth);
            }
        }

        $localPath = $this->toLocalPath($sourcePath);
        return $this->helper->picture($localPath, $widths, $acceptHeader, $sizes, $imgAttributes);
    }

    /**
     * Generate the variants that picture() queued (`defer_generation`). Call it from cron.
     *
     * @return array{done:int,failed:int} Number of images
     */
    public function generatePending(int $limit = 50): array
    {
        return $this->service->generatePending($limit);
    }

    private function toWebPath(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        // Check the public root first: absolute filesystem paths start with a slash as well.
        if ($this->isUnderPublicPath($path)) {
            return substr(Path::canonicalize($path), strlen($this->publicPath));
        }

        if ($path[0] === '/') {
            return $path;
        }

        return null;
    }

    private function toLocalPath(string $path): string
    {
        if ($path === '') {
            return $path;
        }

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        $local = Path::canonicalize($this->isUnderPublicPath($path) ? $path : $this->publicPath . '/' . ltrim($path, '/'));
        if (!Path::isBasePath($this->publicPath, $local)) {
            throw new \InvalidArgumentException(sprintf('Image path leaves the public root: %s', $path));
        }

        return $local;
    }

    private function isUnderPublicPath(string $path): bool
    {
        return $this->publicPath !== '' && str_starts_with(Path::canonicalize($path), $this->publicPath . '/');
    }
}

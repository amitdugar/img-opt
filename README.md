# ImgOpt (PHP)

Reusable PHP helpers for image delivery and batch conversion with AVIF/WebP support. Includes:
- In-app service to generate cached variants (resize + format negotiation)
- `<picture>` helper for srcset generation
- CLI tool for one-time/bulk conversion
- Cloudflare helper for /cdn-cgi/image URLs and dev fallback

Namespace: `ImgOpt`. Dependencies: PHP 8.4+, `ext-imagick`, Symfony Console/Filesystem/Finder.
Versioning: Semantic Versioning (SemVer) via git tags (e.g., `0.0.1`).

## Install
```bash
composer require amitdugar/img-opt
```

To upgrade from 0.2, follow the [upgrade steps](CHANGELOG.md#how-to-upgrade-from-02). Version 0.3 needs a CSS rule and new variants.

## Quick start (PHP)
```php
use ImgOpt\Config;
use ImgOpt\ImgOpt;

$config = Config::fromArray([
    'cache_root' => __DIR__ . '/public/_imgcache',
    'public_root' => __DIR__ . '/public',
    'cdn_base' => getenv('CDN_BASE') ?: '',
    'defer_generation' => true, // never encode while a page renders
]);

$imgopt = ImgOpt::fromConfig(
    $config,
    publicPath: __DIR__ . '/public',
    useCloudflare: getenv('CF_ENABLED') === '1'
);

// Generate variants and emit a <picture> tag with srcset
echo $imgopt->picture(
    '/img/photo.jpg', // or an absolute path under the public root
    [480, 768, 1080, 1600],
    $_SERVER['HTTP_ACCEPT'] ?? '',
    '100vw',
    ['alt' => 'Sample photo']
);
```

The helper emits a `<picture>` with AVIF and WebP sources, and an `<img>` in the original format. If Imagick or the `Accept` header does not support a format, the helper leaves it out.

The `<img>` has `width` and `height` attributes, so the page does not jump while images load. Add this CSS to keep images responsive:

```css
img { max-width: 100%; height: auto; }
```

For the main image at the top of a page, turn lazy loading off:

```php
echo $imgopt->picture('/img/hero.jpg', [768, 1440, 1920], $_SERVER['HTTP_ACCEPT'] ?? '', '100vw', [
    'alt' => 'Hero',
    'loading' => 'eager',
    'fetchpriority' => 'high',
]);
```

### Options for `Config::fromArray()`

| Name | Type | Description | Default |
|---|---|---|---|
| `cache_root` | string | Directory for variants | `<system temp>/img-opt-cache` |
| `public_root` | string | Web root. `ImgOpt::fromConfig()` sets it from `publicPath`. | `''` |
| `cdn_base` | string | Host to put before URLs, such as `https://cdn.example.com` | `''` |
| `quality` | array | Quality per format | `avif` 42, `webp` 80, `jpeg` 82 |
| `max_width` | int | Largest variant width. `0` means no limit. | `0` |
| `max_pixels` | int | Largest source size in pixels. `0` means no limit. | `100000000` |
| `defer_generation` | bool | Queue missing variants instead of encoding them during a page render | `false` |

## Generate variants outside page renders

Encoding one large photo takes seconds. With `defer_generation` on, `picture()` serves the original and queues the missing variants. Later renders use the variants.

1. Set `defer_generation` to `true`.
2. Create a script that builds `$imgopt` with the same config as your app:
   ```php
   $result = $imgopt->generatePending(limit: 50);
   echo "Done: {$result['done']}, failed: {$result['failed']}\n";
   ```
3. Run the script from cron every minute, as the same user as PHP. Overlapping runs do not conflict.

The queue is in `<cache_root>/.queue`. The script writes failures to the PHP error log. A failed image is queued again after a day, or when the file changes.

To fill the cache on deploy, run the [CLI](#cli-bulk-conversion).

## Cloudflare Image Resizing helper
If `useCloudflare` is enabled in `ImgOpt::fromConfig`, the same `$imgopt->picture()` call will emit Cloudflare URLs instead of local variants.
```php
use ImgOpt\CloudflareImage;

$cf = new CloudflareImage(
    publicPath: __DIR__ . '/public',           // local public root (for size checks)
    cacheFile: __DIR__ . '/storage/image-sizes.json', // intrinsic-size cache (optional)
    defaultQuality: 85,
    enabled: true                               // set false in dev to bypass CF
);

echo $cf->img(
    '/img/photo.jpg',
    [480, 768, 1080, 1600],                     // widths for srcset (will clamp to intrinsic)
    ['alt' => 'Sample photo', 'class' => 'img-fluid'],
    default: 800
);
```
- Builds `/cdn-cgi/image/...` URLs when enabled. In dev/disabled mode, falls back to a local `<picture>` and will use adjacent `.avif`/`.webp` files if they exist.
- Caches the sizes of local images in a JSON file.
- Helper avoids upscaling and auto-adds `width`/`height` for layout stability.

## CLI (bulk conversion)
```bash
vendor/bin/img-opt public/img \
  --public-root public \
  --cache-dir public/_imgcache \
  --widths 480,768,1080,1600 \
  --formats avif,webp,original
```

This command makes every variant that `picture()` needs for those widths. The CLI scans PNG and JPEG files in the folder and its subfolders. It skips variants that exist.

The app finds these variants only if the public root, cache directory, widths and quality values match the app config.

| Option | Description | Default |
|---|---|---|
| `--widths` | Comma list of widths | One variant at `--max-width` |
| `--max-width` | Largest variant width. `0` means no limit. | `0` |
| `--formats` | Comma list of `avif`, `webp`, `jpeg`, `png`, `original`. `original` is the format of each source. | `avif,webp` |
| `--q-avif`, `--q-webp`, `--q-jpeg` | Quality per format | `42`, `80`, `82` |
| `--public-root` | Public root of the app | The scanned folder |
| `--cache-dir` | Directory for variants | `<folder>/_imgcache` |
| `--max-pixels` | Largest source size in pixels. `0` means no limit. | `100000000` |
| `--force`, `-f` | Encode variants again | Off |
| `--dry-run`, `-d` | Show counts and write nothing | Off |
| `--prune` | Delete stale variants and convert nothing | Off |

The exit code is `1` if a file fails, and `2` if an option is invalid.

### Delete stale variants
```bash
vendor/bin/img-opt public --prune --cache-dir public/_imgcache --dry-run
```
A variant is stale if its source changed or no longer exists under the public root. Check the count, then run the command again without `--dry-run`. If a CDN or page cache serves old HTML, clear it first.

If your sources are outside the public root, do not use `--prune`. It treats their variants as stale.

## Security
- ImgOpt checks the file signature and accepts JPEG, PNG, GIF, WebP, AVIF, HEIC, TIFF and BMP. It refuses other content, such as a PostScript or SVG file named `photo.jpg`.
- ImgOpt decodes the first frame of an animation only.
- `ImgOpt::picture()` throws `InvalidArgumentException` if a path leaves the public root.
- ImgOpt does not fetch remote URLs. `picture()` emits a plain `<img>` for them.
- Variants contain no EXIF data, so camera details and GPS positions are not published. Originals keep their EXIF data. With `defer_generation` on, visitors get the original until its variants exist.
- ImgOpt serves SVG files unchanged. An SVG can contain scripts, so clean SVG uploads before you store them.

## Design notes
- AVIF/WebP capability is auto-detected from Imagick. If AVIF is missing, it falls back to WebP → JPEG/PNG, and if the `Accept` header is empty it still prefers AVIF/WebP when available.
- Cache keys include the source path + mtime + width + format + quality, so updates to the original regenerate variants.
- ImgOpt applies EXIF rotation, strips metadata and keeps RGB colour profiles. JPEG variants of transparent images get a white background.
- Width requests are clamped to avoid upscaling and can be capped via `max_width`.
- Minimal, maintained dependencies: Symfony Console/Filesystem/Finder; image work uses `ext-imagick`.

## Troubleshooting
- Ensure Imagick is built with WebP/AVIF: `php -r "var_dump((new Imagick())->queryFormats('WEBP'));"`
- If AVIF is unavailable, install `libheif` + rebuild Imagick (varies by distro). The library will automatically downgrade formats.

## SVG optimization (optional)
If you want smaller SVGs, consider running [SVGO](https://github.com/svg/svgo) as a separate step (SVGs are served as-is and not converted by ImgOpt).

Example (one-off):
```
npx svgo -f public/assets/img -r
```

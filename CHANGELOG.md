# Changelog

## 0.3.0 (2026-12-22)

### How to upgrade from 0.2

You need PHP 8.4 or later. Replace the paths, widths and quality values below with the ones your app uses.

1. Update the package. A `^0.2` constraint does not install 0.3.
   ```bash
   composer require amitdugar/img-opt:^0.3
   ```
2. Add this CSS. Local `<img>` tags now have `width` and `height` attributes, and images can look stretched without it.
   ```css
   img { max-width: 100%; height: auto; }
   ```
3. Generate the variants again on each server. Variant names change, so ImgOpt does not use the old files.
   ```bash
   vendor/bin/img-opt public/img --public-root public --cache-dir public/_imgcache --widths 480,768,1080,1600 --formats avif,webp,original
   ```
4. Clear any page cache or CDN cache that holds old HTML.
5. Count the old variants. If your sources are outside the public root, skip this step and the next one.
   ```bash
   vendor/bin/img-opt public --prune --cache-dir public/_imgcache --dry-run
   ```
6. Delete the old variants.
   ```bash
   vendor/bin/img-opt public --prune --cache-dir public/_imgcache
   ```
7. Open a page with images. Check that each `srcset` URL loads and that no image looks stretched.

Optional: to stop encoding during page renders, [turn on `defer_generation`](README.md#generate-variants-outside-page-renders). It needs a cron job and is off by default.

### Code that may need changes

| If your code | Change in 0.3 |
|---|---|
| Calls `warmedUrl()` | It returns `null` until step 3 is done. |
| Catches exceptions from `TagHelper::picture()` or `ImgOpt::picture()` for broken images | Both serve the original and log an error. |
| Passes paths with `../` to `ImgOpt::picture()` | It throws `InvalidArgumentException` if the path leaves the public root. |
| Passes remote URLs to `picture()` | It emits a plain `<img>` and makes no variants. |
| Uses sources over 100 megapixels | ImgOpt refuses them. Raise `max_pixels` to allow them. |
| Uses sources other than JPEG, PNG, GIF, WebP, AVIF, HEIC, TIFF or BMP | ImgOpt refuses them. SVG files are still served unchanged. |
| Expects JPEG for PNG sources if the browser accepts neither AVIF nor WebP | `ensureVariant()` and `ensureUrl()` return PNG. |
| Runs the CLI in a deploy script | It exits with code `1` if a file fails. |

### Security
- Refuse files that are not raster images, whatever their extension. Earlier versions pass a PostScript file named `.jpg` to Ghostscript.
- Refuse images over `max_pixels`.
- Decode the first frame of an animation only.
- Refuse paths that leave the public root.
- Escape image paths in Cloudflare and fallback markup.
- Require `symfony/filesystem` versions with the fix for CVE-2026-135803.

### Added
- `defer_generation` option, `ImgOpt::generatePending()` and `ImageService::generatePending()`.
- `ImageService::ensureVariants()`, `variantPaths()`, `variantPath()` and `variantWidth()`.
- CLI options `--widths`, `--public-root`, `--q-jpeg`, `--max-pixels` and `--prune`, and the `original` format.
- Tests.

### Changed
- Decode each source once for all its variants, and resize once per width.
- Keep RGB colour profiles.
- Write variants atomically.

### Fixed
- Apply EXIF rotation.
- Keep PNG transparency if the browser accepts neither AVIF nor WebP.
- Accept absolute paths under the public root in `ImgOpt::picture()`.
- List real widths in `srcset`.
- Stop escaping `&` twice in URLs.
- Find files with uppercase extensions in the CLI.

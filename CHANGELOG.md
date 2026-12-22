# Changelog

## Unreleased

### Before you upgrade
- PHP 8.4 is the minimum version.
- Variant names change. ImgOpt generates each variant again. Run the CLI on deploy, then run it with `--prune` to delete the old files.
- `<img>` tags have `width` and `height` attributes. Add `img { max-width: 100%; height: auto; }` to your CSS. To set your own size, pass `width` or `height`.
- `picture()` serves the original and logs an error if an image is broken. Earlier versions throw an exception.
- `ImgOpt::picture()` throws `InvalidArgumentException` if a path leaves the public root.
- The CLI exits with code `1` if a file fails.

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

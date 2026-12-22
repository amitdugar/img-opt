<?php

declare(strict_types=1);

namespace ImgOpt;

/**
 * Reads image dimensions as displayed, i.e. after the EXIF orientation is applied.
 *
 * Only headers are read, so this is cheap enough for hot paths, and ext-exif isn't needed.
 *
 * @internal
 */
final class ImageSize
{
    /**
     * @return array{0:int,1:int} [width, height], or [0, 0] when the size can't be read
     */
    public static function read(string $path): array
    {
        $info = [];
        $size = @getimagesize($path, $info);
        if ($size === false) {
            return [0, 0];
        }

        // Orientations 5-8 are the ones that turn the image by 90 degrees.
        $orientation = isset($info['APP1']) ? self::orientation($info['APP1']) : 1;

        return $orientation >= 5 && $orientation <= 8 ? [$size[1], $size[0]] : [$size[0], $size[1]];
    }

    /** Orientation tag (0x0112) from the first IFD of an EXIF segment; 1 when absent. */
    private static function orientation(string $app1): int
    {
        if (!str_starts_with($app1, "Exif\0\0")) {
            return 1;
        }

        $tiff = substr($app1, 6);
        [$short, $long] = match (substr($tiff, 0, 2)) {
            'II' => ['v', 'V'],
            'MM' => ['n', 'N'],
            default => [null, null],
        };
        if ($short === null || strlen($tiff) < 8) {
            return 1;
        }

        $ifd = unpack($long, $tiff, 4)[1];
        if (strlen($tiff) < $ifd + 2) {
            return 1;
        }

        $count = unpack($short, $tiff, $ifd)[1];
        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if (strlen($tiff) < $entry + 12) {
                return 1;
            }
            if (unpack($short, $tiff, $entry)[1] === 0x0112) {
                return unpack($short, $tiff, $entry + 8)[1];
            }
        }

        return 1;
    }
}

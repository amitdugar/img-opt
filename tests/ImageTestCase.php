<?php

declare(strict_types=1);

namespace ImgOpt\Tests;

use Imagick;
use ImagickPixel;
use ImgOpt\Config;
use ImgOpt\ImageService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Gives each test its own public root, plus helpers that make sample images. */
abstract class ImageTestCase extends TestCase
{
    protected string $public;

    protected function setUp(): void
    {
        $this->public = sys_get_temp_dir() . '/img-opt-test-' . bin2hex(random_bytes(6)) . '/public';
        mkdir($this->public . '/img', 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove(dirname($this->public));
    }

    /** @param array<string,mixed> $options */
    protected function config(array $options = []): Config
    {
        return Config::fromArray($options + ['cache_root' => $this->public . '/_c', 'public_root' => $this->public]);
    }

    protected function service(): ImageService
    {
        return new ImageService($this->config());
    }

    protected function image(string $name, int $width = 600, int $height = 300, string $color = 'red'): string
    {
        $path = $this->public . '/img/' . $name;
        $image = new Imagick();
        $image->newImage($width, $height, new ImagickPixel($color));
        $image->setImageFormat(strtolower(pathinfo($name, PATHINFO_EXTENSION)));
        file_put_contents($path, $image->getImageBlob());

        return $path;
    }

    /** A 600x300 JPEG whose EXIF tag says it must be turned to be shown as 300x600. */
    protected function rotatedJpeg(string $name, bool $littleEndian = false): string
    {
        $path = $this->image($name);
        $jpeg = (string) file_get_contents($path);
        $tiff = $littleEndian
            ? "II\x2a\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00\x00\x00\x00\x00"
            : "MM\x00\x2a\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00";
        $exif = "Exif\0\0" . $tiff;
        file_put_contents($path, substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

        return $path;
    }
}

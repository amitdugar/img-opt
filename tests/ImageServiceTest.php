<?php

declare(strict_types=1);

namespace ImgOpt\Tests;

use Imagick;
use ImgOpt\ImageSize;
use PHPUnit\Framework\Attributes\TestWith;

final class ImageServiceTest extends ImageTestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testExifRotationIsApplied(bool $littleEndian): void
    {
        $source = $this->rotatedJpeg('phone.jpg', $littleEndian);

        $variant = new Imagick($this->service()->ensureVariant($source, 150, '', 'jpeg'));

        self::assertSame([150, 300], [$variant->getImageWidth(), $variant->getImageHeight()]);
        self::assertSame(300, $this->service()->variantWidth($source, 5000));
    }

    public function testPngStaysPngWithoutModernFormatSupport(): void
    {
        $source = $this->image('logo.png', color: 'transparent');

        $variant = new Imagick($this->service()->ensureVariant($source, 100, 'image/png,*/*'));

        self::assertSame('PNG', $variant->getImageFormat());
        self::assertEquals(0, $variant->getImagePixelColor(5, 5)->getColorValue(Imagick::COLOR_ALPHA));
    }

    public function testTransparencyBecomesWhiteInJpeg(): void
    {
        $source = $this->image('logo.png', color: 'transparent');

        $variant = new Imagick($this->service()->ensureVariant($source, 100, '', 'jpeg'));

        self::assertGreaterThan(0.98, $variant->getImagePixelColor(5, 5)->getColorValue(Imagick::COLOR_RED));
    }

    public function testRgbColourProfileIsKeptWithoutExif(): void
    {
        $source = $this->image('photo.jpg');
        $tiff = "MM\x00\x2a\x00\x00\x00\x08\x00\x01\x01\x0f\x00\x02\x00\x00\x00\x0b\x00\x00\x00\x1a\x00\x00\x00\x00SECRET-CAM\0";
        $exif = "Exif\0\0" . $tiff;
        // An otherwise empty ICC profile: 128-byte header plus a zero tag count.
        $icc = pack('N', 132) . "\0\0\0\0" . "\x02\x10\0\0" . 'mntrRGB XYZ ' . str_repeat("\0", 12) . 'acsp' . str_repeat("\0", 92);
        $app2 = "ICC_PROFILE\0\x01\x01" . $icc;
        $jpeg = (string) file_get_contents($source);
        file_put_contents($source, substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . "\xff\xe2" . pack('n', strlen($app2) + 2) . $app2 . substr($jpeg, 2));

        $variant = $this->service()->ensureVariant($source, 100, '', 'jpeg');

        self::assertStringContainsString($icc, (string) file_get_contents($variant));

        $png = $this->service()->ensureVariant($source, 100, '', 'png');
        self::assertStringContainsString('iCCP', (string) file_get_contents($png));
        self::assertSame([], (new Imagick($png))->getImageProperties('exif:*'));
    }

    #[TestWith(['photo.jpg'])]
    #[TestWith(['photo.png'])]
    public function testFileContentsMatchTheExtension(string $name): void
    {
        foreach ($this->service()->ensureVariants($this->image($name), [100, 200], ['avif', 'webp', 'jpeg', 'png']) as $variant) {
            self::assertNull($variant['error']);
            self::assertSame(pathinfo($variant['path'], PATHINFO_EXTENSION), ImageSize::decoder($variant['path']));
        }
    }

    public function testNoTemporaryFilesAreLeftBehind(): void
    {
        $variant = $this->service()->ensureVariant($this->image('photo.jpg'), 100, '', 'jpeg');

        self::assertSame([$variant], glob($this->public . '/_c/{,.}[!.]*', GLOB_BRACE));
    }

    public function testVariantPathMatchesGeneratedFileWithoutGenerating(): void
    {
        $source = $this->image('photo.jpg');
        $path = $this->service()->variantPath($source, 100, '', 'jpeg');

        self::assertFileDoesNotExist($path);
        self::assertSame($path, $this->service()->ensureVariant($source, 100, '', 'jpeg'));
    }
}

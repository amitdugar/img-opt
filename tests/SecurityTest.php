<?php

declare(strict_types=1);

namespace ImgOpt\Tests;

use Imagick;
use ImgOpt\Capabilities;
use ImgOpt\CloudflareImage;
use ImgOpt\ImageProcessor;
use ImgOpt\ImageService;
use ImgOpt\ImgOpt;
use PHPUnit\Framework\Attributes\TestWith;

final class SecurityTest extends ImageTestCase
{
    #[TestWith(['<svg xmlns="http://www.w3.org/2000/svg" width="9" height="9"/>'])]
    #[TestWith(["%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 9 9\nshowpage\n"])]
    #[TestWith(["push graphic-context\nviewbox 0 0 9 9\npop graphic-context\n"])]
    public function testDisguisedFilesNeverReachImagick(string $content): void
    {
        $path = $this->public . '/img/upload.jpg';
        file_put_contents($path, $content);

        $this->expectExceptionMessage('Not a supported image');
        $this->service()->ensureVariant($path, 100, '', 'png');
    }

    public function testImagesOverThePixelLimitAreRefused(): void
    {
        $service = new ImageService($this->config(['max_pixels' => 1000]));

        $this->expectExceptionMessage('max_pixels');
        $service->ensureVariant($this->image('big.png'), 100, '', 'png');
    }

    #[TestWith(['/../secret.jpg'])]
    #[TestWith(['/img/../../secret.jpg'])]
    public function testPathsCannotLeaveThePublicRoot(string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ImgOpt::fromConfig($this->config(), $this->public)->picture($path, [100]);
    }

    public function testCloudflareHelperIgnoresSiblingDirectories(): void
    {
        mkdir($this->public . '-old');
        rename($this->image('x.jpg'), $this->public . '-old/x.jpg');

        self::assertStringNotContainsString('height="300"', (new CloudflareImage($this->public))->img('/../public-old/x.jpg'));
    }

    public function testRemoteUrlsAreNotFetched(): void
    {
        $html = ImgOpt::fromConfig($this->config(), $this->public)->picture('https://example.test/a.jpg', [100]);

        self::assertSame('<img src="https://example.test/a.jpg" loading="lazy">', $html);
    }

    public function testOnlyTheFirstFrameIsUsed(): void
    {
        $gif = new Imagick();
        foreach (['red', 'blue'] as $color) {
            $gif->newImage(20, 20, $color);
            $gif->setImageFormat('gif');
        }
        file_put_contents($this->public . '/img/a.gif', $gif->getImagesBlob());

        $variant = new Imagick($this->service()->ensureVariant($this->public . '/img/a.gif', 20, '', 'png'));

        $load = new \ReflectionMethod(ImageProcessor::class, 'load');
        $decoded = $load->invoke(new ImageProcessor($this->config(), new Capabilities()), $this->public . '/img/a.gif');
        self::assertSame(1, $decoded->getNumberImages());
        self::assertEqualsWithDelta(1.0, $variant->getImagePixelColor(1, 1)->getColorValue(Imagick::COLOR_RED), 0.01);
    }

    #[TestWith(['a%d.jpg'])]
    #[TestWith(['a[1].jpg'])]
    #[TestWith(['msl:a.jpg'])]
    public function testSpecialCharactersInNamesAreHarmless(string $name): void
    {
        self::assertFileExists($this->service()->ensureVariant($this->image($name), 100, '', 'jpeg'));
    }
}

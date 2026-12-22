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

    public function testPixelLimitUsesTheSizeTheDecoderSees(): void
    {
        // The GIF header claims 1x1, but its only frame is 200x200.
        $path = $this->image('liar.gif', 200, 200);
        $gif = (string) file_get_contents($path);
        file_put_contents($path, substr_replace($gif, pack('vv', 1, 1), 6, 4));
        $service = new ImageService($this->config(['max_pixels' => 1000]));

        $this->expectExceptionMessage('max_pixels');
        $service->ensureVariant($path, 100, '', 'png');
    }

    #[TestWith(['http'])]
    #[TestWith(['ftp'])]
    public function testNoServiceMethodOpensAUrl(string $scheme): void
    {
        stream_wrapper_unregister($scheme);
        stream_wrapper_register($scheme, RecordingStream::class);
        RecordingStream::$opened = [];
        try {
            $url = $scheme . '://internal.test/a.jpg';
            $service = $this->service();
            self::assertSame($url, $service->ensureVariant($url, 100));
            self::assertSame($url, $service->ensureUrl($url, 100));
            self::assertSame($url, $service->warmedUrl($url, 100));
            self::assertSame($url, $service->variantPath($url, 100));
            $service->variantPaths($url, [100], ['jpeg']);
            $service->variantWidth($url, 100);
            $service->ensureVariants($url, [100], ['jpeg']);
            $service->enqueue($url, [100], ['jpeg']);
        } finally {
            stream_wrapper_restore($scheme);
        }

        self::assertSame([], RecordingStream::$opened);
    }

    public function testPublicRootWithDotSegmentsDoesNotLeakIntoUrls(): void
    {
        $this->image('photo.jpg');
        $root = $this->public . '/../public';
        $config = \ImgOpt\Config::fromArray(['cache_root' => $root . '/_c', 'public_root' => $root]);
        $imgOpt = ImgOpt::fromConfig($config, $root);

        foreach (['/img/photo.jpg', $root . '/img/photo.jpg', $this->public . '/img/photo.jpg'] as $path) {
            $html = $imgOpt->picture($path, [100], 'image/none');
            self::assertStringNotContainsString(dirname($this->public), $html);
            self::assertStringContainsString('src="/_c/', $html);
        }

        // Direct service use, with either spelling of the path.
        $service = new ImageService($config);
        self::assertSame('/img/a.svg', $service->publicPath($root . '/img/a.svg'));
        self::assertSame('/img/a.svg', $service->publicPath($this->public . '/img/a.svg'));
    }
}

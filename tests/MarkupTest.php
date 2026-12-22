<?php

declare(strict_types=1);

namespace ImgOpt\Tests;

use ImgOpt\CloudflareImage;
use ImgOpt\ImgOpt;
use ImgOpt\TagHelper;
use PHPUnit\Framework\Attributes\TestWith;

final class MarkupTest extends ImageTestCase
{
    public function testAbsoluteAndWebPathsGiveTheSameMarkup(): void
    {
        $this->image('photo.jpg');

        foreach ([false, true] as $cloudflare) {
            $imgOpt = ImgOpt::fromConfig($this->config(), $this->public, $cloudflare);
            $fromAbsolute = $imgOpt->picture($this->public . '/img/photo.jpg', [300], 'image/none');

            self::assertSame($imgOpt->picture('/img/photo.jpg', [300], 'image/none'), $fromAbsolute);
            self::assertStringNotContainsString($this->public, $fromAbsolute);
        }
    }

    public function testSrcsetStatesRealWidths(): void
    {
        $html = (new TagHelper($this->service()))->picture($this->image('small.jpg'), [300, 1200, 1600], 'image/none');

        preg_match_all('/ (\d+)w/', $html, $matches);
        self::assertSame(['300', '600'], $matches[1]);
    }

    public function testCloudflareSrcsetIncludesTheSourceWidth(): void
    {
        $this->image('small.jpg');

        $html = (new CloudflareImage($this->public))->img('/img/small.jpg', [300, 1200, 1600]);

        preg_match_all('/ (\d+)w/', $html, $matches);
        self::assertSame(['300', '600'], $matches[1]);
    }

    public function testCloudflareReportsDisplayedSize(): void
    {
        $this->rotatedJpeg('phone.jpg');

        $html = (new CloudflareImage($this->public))->img('/img/phone.jpg');

        self::assertStringContainsString('width="300" height="600"', $html);
    }

    public function testUrlsAreEscapedOnce(): void
    {
        $helper = new TagHelper($this->service());
        self::assertStringContainsString('src="/img/a&amp;b.svg"', $helper->picture($this->public . '/img/a&b.svg', [300]));

        $cdn = new TagHelper(new \ImgOpt\ImageService($this->config(['cdn_base' => 'https://cdn.test/?a=1&b='])));
        $html = $cdn->picture($this->image('photo.jpg'), [300], 'image/webp');
        self::assertStringContainsString('a=1&amp;b=', $html);
        self::assertStringNotContainsString('&amp;amp;', $html);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCloudflarePathCannotInjectAttributes(bool $enabled): void
    {
        $html = (new CloudflareImage($this->public, enabled: $enabled))->img('/img/x"onerror="alert(1).jpg', [300]);

        self::assertStringNotContainsString('"onerror=', $html);
        self::assertStringContainsString('&quot;onerror=', $html);
    }

    public function testDimensionsMatchTheLargestVariant(): void
    {
        $helper = new TagHelper($this->service());
        $source = $this->image('photo.jpg');

        self::assertStringContainsString('width="200" height="100"', $helper->picture($source, [100, 200], 'image/none'));
        $custom = $helper->picture($source, [100], 'image/none', '100vw', ['width' => 50, 'alt' => '']);
        self::assertStringContainsString('width="50"', $custom);
        self::assertStringNotContainsString('height=', $custom);
        self::assertStringContainsString('alt=""', $custom);
    }

    public function testBrokenImageDoesNotBreakThePage(): void
    {
        file_put_contents($this->public . '/img/bad.jpg', 'junk');
        $log = ini_set('error_log', '/dev/null');
        try {
            $html = (new TagHelper($this->service()))->picture($this->public . '/img/bad.jpg', [100], 'image/none');
        } finally {
            ini_set('error_log', (string) $log);
        }

        self::assertStringContainsString('src="/img/bad.jpg"', $html);
    }
}

<?php

declare(strict_types=1);

namespace ImgOpt\Tests;

use ImgOpt\ImgOpt;

final class DeferredTest extends ImageTestCase
{
    private function imgOpt(): ImgOpt
    {
        return ImgOpt::fromConfig($this->config(['defer_generation' => true]), $this->public);
    }

    public function testRenderServesTheOriginalUntilTheQueueHasRun(): void
    {
        $this->image('photo.jpg');

        $before = $this->imgOpt()->picture('/img/photo.jpg', [100, 200], 'image/none');
        self::assertStringContainsString('src="/img/photo.jpg"', $before);
        self::assertStringNotContainsString('srcset', $before);
        self::assertSame([], glob($this->public . '/_c/*'));

        self::assertSame(['done' => 1, 'failed' => 0], $this->imgOpt()->generatePending());

        $after = $this->imgOpt()->picture('/img/photo.jpg', [100, 200], 'image/none');
        self::assertStringContainsString('100w', $after);
        self::assertStringContainsString('200w', $after);
        self::assertSame(['done' => 0, 'failed' => 0], $this->imgOpt()->generatePending());
    }

    public function testRepeatedRendersQueueOneJobWithoutServerPaths(): void
    {
        $this->image('photo.jpg');
        for ($i = 0; $i < 3; $i++) {
            $this->imgOpt()->picture('/img/photo.jpg', [100], 'image/none');
        }

        $jobs = glob($this->public . '/_c/.queue/*.json');
        self::assertCount(1, $jobs);
        self::assertStringNotContainsString($this->public, (string) file_get_contents($jobs[0]));
    }

    public function testLimitIsRespected(): void
    {
        foreach (['a.jpg', 'b.jpg', 'c.jpg'] as $name) {
            $this->image($name);
            $this->imgOpt()->picture('/img/' . $name, [100], 'image/none');
        }

        self::assertSame(2, $this->imgOpt()->generatePending(2)['done']);
        self::assertSame(1, $this->imgOpt()->generatePending(2)['done']);
    }

    public function testBrokenImageIsNotRetriedUntilItChanges(): void
    {
        $log = ini_set('error_log', '/dev/null');
        try {
            $path = $this->public . '/img/bad.jpg';
            file_put_contents($path, 'junk');
            touch($path, time() - 100);
            $this->imgOpt()->picture('/img/bad.jpg', [100], 'image/none');
            self::assertSame(['done' => 0, 'failed' => 1], $this->imgOpt()->generatePending());

            $this->imgOpt()->picture('/img/bad.jpg', [100], 'image/none');
            self::assertSame(['done' => 0, 'failed' => 0], $this->imgOpt()->generatePending());

            $this->image('bad.jpg');
            clearstatcache();
            $this->imgOpt()->picture('/img/bad.jpg', [100], 'image/none');
            self::assertSame(['done' => 1, 'failed' => 0], $this->imgOpt()->generatePending());
        } finally {
            ini_set('error_log', (string) $log);
        }
    }
}

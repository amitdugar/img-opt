<?php

declare(strict_types=1);

namespace ImgOpt\Tests;

use ImgOpt\Console\ImgOptCommand;
use ImgOpt\ImageService;
use ImgOpt\ImgOpt;
use Symfony\Component\Console\Tester\CommandTester;

final class ImgOptCommandTest extends ImageTestCase
{
    /** @param array<string,mixed> $options */
    private function runCommand(array $options): CommandTester
    {
        $tester = new CommandTester(new ImgOptCommand());
        $tester->execute($options + ['folder' => $this->public . '/img', '--cache-dir' => $this->public . '/_c']);

        return $tester;
    }

    public function testAppFindsVariantsMadeFromASubfolder(): void
    {
        $source = $this->image('photo.jpg');

        $this->runCommand(['--public-root' => $this->public, '--max-width' => '1000', '--formats' => 'jpeg'])->assertCommandIsSuccessful();

        $app = new ImageService($this->config());
        self::assertNotNull($app->warmedUrl($source, 1000, '', 'jpeg'));
    }

    public function testFormatsAreCaseInsensitiveAndCounted(): void
    {
        $this->image('photo.JPG');

        $tester = $this->runCommand(['--formats' => 'JPG,png']);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('JPEG=1, PNG=1', $tester->getDisplay());
    }

    public function testUnknownFormatIsRejected(): void
    {
        self::assertSame(2, $this->runCommand(['--formats' => 'bmp'])->getStatusCode());
    }

    public function testFailedFileGivesNonZeroExitAndIsListed(): void
    {
        file_put_contents($this->public . '/img/bad.jpg', 'junk');

        $tester = $this->runCommand(['--formats' => 'jpeg']);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('bad.jpg', $tester->getDisplay());
    }

    public function testSecondRunSkipsAndIgnoresItsOwnOutput(): void
    {
        $this->image('photo.jpg');
        $options = ['--formats' => 'jpeg', '--cache-dir' => $this->public . '/img/_imgcache'];
        $this->runCommand($options);

        $display = $this->runCommand($options)->getDisplay();

        self::assertStringContainsString('Processed : 1', $display);
        self::assertStringContainsString('Skipped   : 1', $display);
        self::assertStringContainsString('JPEG=1', $this->runCommand($options + ['--force' => true])->getDisplay());
    }

    public function testOneRunWarmsEverythingAPageNeeds(): void
    {
        $this->image('photo.jpg');
        $this->image('logo.png');

        $this->runCommand(['--public-root' => $this->public, '--widths' => '100,200,5000', '--formats' => 'original'])->assertCommandIsSuccessful();

        $app = ImgOpt::fromConfig($this->config(['defer_generation' => true]), $this->public);
        foreach (['photo.jpg', 'logo.png'] as $name) {
            self::assertStringContainsString('600w', $app->picture('/img/' . $name, [100, 200, 5000], 'image/none'));
        }
    }

    public function testInvalidWidthsAreRejected(): void
    {
        self::assertSame(2, $this->runCommand(['--widths' => '100,wide'])->getStatusCode());
    }

    public function testDryRunCountsWithoutWriting(): void
    {
        $this->image('photo.jpg');

        $tester = $this->runCommand(['--formats' => 'jpeg', '--widths' => '100,200', '--dry-run' => true]);

        self::assertStringContainsString('JPEG=2', $tester->getDisplay());
        self::assertSame([], glob($this->public . '/_c/*'));
    }

    public function testPruneDeletesOnlyStaleVariants(): void
    {
        $service = new ImageService($this->config());
        $kept = $service->ensureVariant($this->image('kept.jpg'), 100, '', 'jpeg');
        $changed = $service->ensureVariant($source = $this->image('changed.jpg'), 100, '', 'jpeg');
        $deleted = $service->ensureVariant($gone = $this->image('gone.jpg'), 100, '', 'jpeg');
        touch($source, time() - 1000);
        unlink($gone);
        file_put_contents($foreign = $this->public . '/_c/notes.jpeg', 'x');
        clearstatcache();
        $options = ['--public-root' => $this->public, '--prune' => true];

        $this->runCommand($options + ['--dry-run' => true]);
        self::assertFileExists($deleted);

        $this->runCommand($options)->assertCommandIsSuccessful();
        self::assertFileExists($kept);
        self::assertFileExists($foreign);
        self::assertFileDoesNotExist($changed);
        self::assertFileDoesNotExist($deleted);
    }
}

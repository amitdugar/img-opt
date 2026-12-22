<?php

declare(strict_types=1);

namespace ImgOpt\Tests;

use ImgOpt\Console\ImgOptCommand;
use ImgOpt\ImageService;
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
}

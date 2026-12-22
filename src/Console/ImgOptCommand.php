<?php

declare(strict_types=1);

namespace ImgOpt\Console;

use ImgOpt\Capabilities;
use ImgOpt\Config;
use ImgOpt\ImageProcessor;
use ImgOpt\ImageService;
use ImgOpt\VariantCache;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Finder\Finder;

#[AsCommand(name: 'img-opt')]
final class ImgOptCommand extends Command
{
    private const LABELS = ['avif' => 'AVIF', 'webp' => 'WebP', 'jpeg' => 'JPEG', 'png' => 'PNG'];
    private const FORMATS = ['avif', 'webp', 'jpeg', 'png', 'original'];

    protected function configure(): void
    {
        $this
            ->setName('img-opt')
            ->setDescription('Batch convert PNG/JPG to AVIF + WebP with freshness checks.')
            ->addArgument('folder', InputArgument::REQUIRED, 'Folder to scan')
            ->addOption('max-width', null, InputOption::VALUE_REQUIRED, 'Never make variants wider than this (0 = no limit)', '0')
            ->addOption('widths', null, InputOption::VALUE_REQUIRED, 'Comma list of widths to make, e.g. 480,768,1080 (default: one variant at max-width)', '')
            ->addOption('q-avif', null, InputOption::VALUE_REQUIRED, 'AVIF quality', '42')
            ->addOption('q-webp', null, InputOption::VALUE_REQUIRED, 'WebP quality', '80')
            ->addOption('q-jpeg', null, InputOption::VALUE_REQUIRED, 'JPEG quality', '82')
            ->addOption('formats', null, InputOption::VALUE_REQUIRED, 'Comma list: avif,webp,jpeg,png, or original for the format of each source', 'avif,webp')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Re-encode even if outputs are fresh')
            ->addOption('dry-run', 'd', InputOption::VALUE_NONE, 'Show actions without writing files')
            ->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'Cache/output directory (default: <folder>/_imgcache)', '')
            ->addOption('public-root', null, InputOption::VALUE_REQUIRED, 'Public root the app is configured with, so it finds these variants (default: <folder>)', '')
            ->addOption('max-pixels', null, InputOption::VALUE_REQUIRED, 'Refuse larger images (0 = no limit)', (string) Config::DEFAULT_MAX_PIXELS)
            ->addOption('prune', null, InputOption::VALUE_NONE, 'Only delete cached variants whose source under the public root changed or is gone')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $folder = (string) $input->getArgument('folder');
        $maxWidth = (int) $input->getOption('max-width');
        $qAvif = (int) $input->getOption('q-avif');
        $qWebp = (int) $input->getOption('q-webp');
        $qJpeg = (int) $input->getOption('q-jpeg');
        $formats = $this->parseFormats((string) $input->getOption('formats'));
        $force = (bool) $input->getOption('force');
        $dryRun = (bool) $input->getOption('dry-run');
        $cacheDir = (string) $input->getOption('cache-dir');

        if (!is_dir($folder)) {
            $io->error(sprintf('Folder not found: %s', $folder));
            return Command::FAILURE;
        }

        $unknown = array_diff($formats, self::FORMATS);
        if ($formats === [] || $unknown !== []) {
            $io->error(sprintf('Invalid --formats value. Use a comma list of: %s', implode(', ', self::FORMATS)));
            return Command::INVALID;
        }

        $widths = array_filter(array_map('trim', explode(',', (string) $input->getOption('widths'))), static fn (string $w): bool => $w !== '');
        if (array_filter($widths, static fn (string $w): bool => !ctype_digit($w) || (int) $w === 0) !== []) {
            $io->error('Invalid --widths value. Use a comma list of positive numbers, such as 480,768,1080');
            return Command::INVALID;
        }
        $widths = $widths === [] ? [max(0, $maxWidth)] : array_map('intval', $widths);

        // Made absolute without resolving symlinks, because the app doesn't resolve them either
        // and variant names depend on the source path relative to the public root.
        $cwd = getcwd() ?: '/';
        $folder = Path::makeAbsolute($folder, $cwd);
        $publicRoot = (string) $input->getOption('public-root');
        $publicRoot = $publicRoot === '' ? $folder : Path::makeAbsolute($publicRoot, $cwd);
        if (!Path::isBasePath($publicRoot, $folder)) {
            $io->error(sprintf('Folder %s is not inside the public root %s', $folder, $publicRoot));
            return Command::INVALID;
        }
        $cacheDir = $cacheDir === '' ? $folder . '/_imgcache' : Path::makeAbsolute($cacheDir, $cwd);

        if ($input->getOption('prune')) {
            return $this->prune($io, $publicRoot, $cacheDir, $dryRun);
        }

        $caps = new Capabilities();
        $supportedFormats = array_filter($formats, fn (string $fmt): bool => $this->isAllowed($fmt, $caps));
        foreach (array_diff($formats, $supportedFormats) as $fmt) {
            $io->warning(sprintf('Imagick cannot write %s here; skipping it.', strtoupper($fmt)));
        }
        if ($supportedFormats === []) {
            $io->error('None of the requested formats are supported.');
            return Command::FAILURE;
        }

        $config = Config::fromArray([
            'cache_root' => $cacheDir,
            'public_root' => $publicRoot,
            'max_width' => $maxWidth,
            'quality' => ['avif' => $qAvif, 'webp' => $qWebp, 'jpeg' => $qJpeg],
            'max_pixels' => (int) $input->getOption('max-pixels'),
        ]);
        // Go through the service, so names and widths always match what the app looks up.
        $service = new ImageService($config, $caps, null, new ImageProcessor($config, $caps));

        $finder = new Finder();
        $finder->files()
            ->in($folder)
            ->ignoreUnreadableDirs()
            ->ignoreVCS(true)
            ->name('/\.(png|jpe?g)$/i')
            // JPEG/PNG variants must not become sources on the next run.
            ->filter(static fn (\SplFileInfo $file): bool => !Path::isBasePath($cacheDir, $file->getPathname()));

        $total = $finder->count();
        $created = array_fill_keys(array_diff($supportedFormats, ['original']), 0);
        $skipped = 0;
        $bad = 0;
        $errors = [];
        $io->progressStart($total);

        foreach ($finder as $file) {
            $io->progressAdvance();
            $src = $file->getPathname();
            if (!is_readable($src)) {
                $bad++;
                $errors[] = sprintf('%s: not readable', $src);
                continue;
            }

            if ($dryRun) {
                foreach ($service->variantPaths($src, $widths, $supportedFormats) as $paths) {
                    foreach ($paths as $path) {
                        if (!$force && is_file($path)) {
                            $skipped++;
                        } else {
                            $fmt = pathinfo($path, PATHINFO_EXTENSION);
                            $created[$fmt] = ($created[$fmt] ?? 0) + 1;
                        }
                    }
                }
                continue;
            }

            foreach ($service->ensureVariants($src, $widths, $supportedFormats, $force) as $variant) {
                if ($variant['error'] !== null) {
                    $bad++;
                    $errors[] = sprintf('%s (%s, %dw): %s', $src, $variant['format'], $variant['width'], $variant['error']->getMessage());
                } elseif ($variant['created']) {
                    $created[$variant['format']] = ($created[$variant['format']] ?? 0) + 1;
                } else {
                    $skipped++;
                }
            }
        }

        $io->progressFinish();

        $io->writeln('');
        $io->section('Summary');
        $io->listing([
            sprintf('Processed : %d', $total),
            sprintf('Created   : %s', implode(', ', array_map(
                static fn (string $fmt, int $n): string => sprintf('%s=%d', self::LABELS[$fmt], $n),
                array_keys($created),
                $created,
            ))),
            sprintf('Skipped   : %d', $skipped),
            sprintf('Failed    : %d', $bad),
            sprintf('Cache dir : %s', $cacheDir),
        ]);
        if ($errors !== []) {
            $io->section('Errors (first 10)');
            $io->listing(array_slice($errors, 0, 10));
        }

        return $bad > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function prune(SymfonyStyle $io, string $publicRoot, string $cacheDir, bool $dryRun): int
    {
        // Links are followed, because a variant may belong to an image behind one (public/storage).
        $finder = (new Finder())->files()->in($publicRoot)->followLinks()->ignoreUnreadableDirs()
            ->name('/\.(png|jpe?g|webp|avif|gif|heic|heif|tiff?|bmp)$/i')
            ->filter(static fn (\SplFileInfo $file): bool => !Path::isBasePath($cacheDir, $file->getPathname()));
        $sources = (static function () use ($finder): \Generator {
            foreach ($finder as $file) {
                yield $file->getPathname();
            }
        })();

        $stale = (new VariantCache($cacheDir, null, $publicRoot))->stale($sources);
        $bytes = array_sum(array_map(static fn (string $path): int => (int) @filesize($path), $stale));
        if (!$dryRun) {
            (new Filesystem())->remove($stale);
        }
        $io->success(sprintf('%s %d stale variants (%.1f MB) in %s', $dryRun ? 'Would delete' : 'Deleted', count($stale), $bytes / 1e6, $cacheDir));

        return Command::SUCCESS;
    }

    /** @return list<string> */
    private function parseFormats(string $list): array
    {
        $formats = array_filter(array_map('trim', explode(',', strtolower($list))));
        $formats = array_map(static fn (string $fmt): string => $fmt === 'jpg' ? 'jpeg' : $fmt, $formats);

        return array_values(array_unique($formats));
    }

    private function isAllowed(string $fmt, Capabilities $caps): bool
    {
        return in_array($fmt, ['jpeg', 'png', 'original'], true) ? $caps->isImagickAvailable() : $caps->supports($fmt);
    }
}

<?php

declare(strict_types=1);

namespace ImgOpt;

use Imagick;
use ImagickException;
use Symfony\Component\Filesystem\Filesystem;

final class ImageProcessor
{
    private Capabilities $capabilities;
    private Config $config;

    public function __construct(Config $config, Capabilities $capabilities)
    {
        $this->config = $config;
        $this->capabilities = $capabilities;
    }

    /**
     * Generate a variant and write it to target path.
     *
     * @throws ImagickException
     */
    public function generate(string $source, int $targetWidth, string $format, string $targetPath, int $quality): void
    {
        $errors = $this->generateAll($source, [
            ['width' => $targetWidth, 'format' => $format, 'path' => $targetPath, 'quality' => $quality],
        ]);
        foreach ($errors as $error) {
            throw $error;
        }
    }

    /**
     * Generate several variants while decoding the source once and resizing once per width.
     *
     * @param list<array{width:int,format:string,path:string,quality:int}> $variants
     *
     * @return array<string,\Throwable> Variants that failed, keyed by path
     *
     * @throws \Throwable When the source itself can't be used
     */
    public function generateAll(string $source, array $variants): array
    {
        if (!$this->capabilities->isImagickAvailable()) {
            throw new \RuntimeException('Imagick not available.');
        }
        $image = $this->load($source);
        // Apply the EXIF rotation before stripping the tag that describes it.
        $image->autoOrient();
        $this->stripMetadata($image);

        $byWidth = [];
        foreach ($variants as $variant) {
            $byWidth[$variant['width']][] = $variant;
        }

        $errors = [];
        foreach ($byWidth as $width => $group) {
            $resized = clone $image;
            if ($width > 0 && $image->getImageWidth() > $width) {
                $height = max(1, (int) round($width * $image->getImageHeight() / $image->getImageWidth()));
                $resized->resizeImage($width, $height, Imagick::FILTER_LANCZOS, 1);
            }

            foreach ($group as $variant) {
                $encoded = clone $resized;
                try {
                    $this->encode($encoded, $variant['format'], $variant['quality']);
                    // dumpFile() writes to a temp file and renames it, so readers never see a partial image.
                    (new Filesystem())->dumpFile($variant['path'], $encoded->getImageBlob());
                } catch (\Throwable $e) {
                    $errors[$variant['path']] = $e;
                } finally {
                    $encoded->clear();
                }
            }
            $resized->clear();
        }
        $image->clear();

        return $errors;
    }

    /** Decode the first frame, after checking the file type and size. */
    private function load(string $source): Imagick
    {
        if (str_contains($source, '://') || !is_file($source)) {
            throw new \RuntimeException(sprintf('Image not found: %s', $source));
        }
        $decoder = ImageSize::decoder($source);
        if ($decoder === null) {
            throw new \RuntimeException(sprintf('Not a supported image: %s', $source));
        }

        // Read from memory, because Imagick gives characters such as "%d" and ":" in paths a meaning.
        $data = (string) file_get_contents($source);

        if ($this->config->maxPixels > 0) {
            // Ask the decoder that does the work. File headers can claim a smaller size.
            $header = new Imagick();
            $header->setFilename($decoder . ':image[0]');
            $header->pingImageBlob($data);
            $page = $header->getImagePage();
            $width = max($header->getImageWidth(), $page['width']);
            $height = max($header->getImageHeight(), $page['height']);
            $header->clear();
            if ($width * $height > $this->config->maxPixels) {
                throw new \RuntimeException(sprintf('Image is %dx%d, over the max_pixels limit of %d: %s', $width, $height, $this->config->maxPixels, $source));
            }
        }

        // "[0]" stops an animation with many frames from using up memory and time. Imagick
        // ignores it in the second argument of readImageBlob().
        $image = new Imagick();
        $image->setFilename($decoder . ':image[0]');
        $image->readImageBlob($data);
        // A leftover "jpeg:" prefix makes Imagick write JPEG data, whatever format is set later.
        $image->setFilename('');
        $image->setImageFilename('');

        return $image;
    }

    /**
     * Strip metadata but keep an RGB colour profile: without it, wide-gamut photos shift colour.
     */
    private function stripMetadata(Imagick $image): void
    {
        if ($image->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
            $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
            $image->stripImage();
            return;
        }

        $icc = $image->getImageProfiles('icc', true)['icc'] ?? '';
        $image->stripImage();

        // Bytes 16-19 of an ICC header name the colour space the profile applies to.
        if (substr($icc, 16, 4) === 'RGB ' && $image->getImageColorspace() !== Imagick::COLORSPACE_GRAY) {
            $image->profileImage('icc', $icc);
            // stripImage() also tells the PNG writer to leave out the profile (iCCP). Exclude the
            // other chunks only. Listing zTXt drops iCCP as well.
            $image->setImageArtifact('png:exclude-chunk', 'bKGD,caNv,cHRM,eXIf,gAMA,sRGB,tEXt,iTXt,date');
            // EXIF values (camera, GPS) survive stripImage() as properties and would end up in zTXt.
            foreach ($image->getImageProperties('*', false) as $property) {
                $image->deleteImageProperty($property);
            }
        }
    }

    private function encode(Imagick $image, string $format, int $quality): void
    {
        $fmt = strtolower($format);
        if (in_array($fmt, ['jpeg', 'jpg'], true) && $image->getImageAlphaChannel()) {
            // JPEG has no transparency. Without this, transparent pixels turn black.
            $image->setImageBackgroundColor('white');
            $image->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
        }
        $image->setImageFormat($fmt);

        switch ($fmt) {
            case 'avif':
                $image->setOption('heic:encode-alpha', 'true');
                $image->setImageCompressionQuality($quality);
                break;
            case 'webp':
                $image->setImageCompressionQuality($quality);
                $image->setOption('webp:method', '6');
                break;
            case 'jpeg':
            case 'jpg':
                $image->setImageCompressionQuality($quality);
                $image->setInterlaceScheme(Imagick::INTERLACE_JPEG);
                break;
            case 'png':
                // quality not always respected for PNG; keep defaults
                break;
            default:
                throw new \InvalidArgumentException("Unsupported format: {$format}");
        }
    }
}

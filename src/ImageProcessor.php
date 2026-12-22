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
        if (!$this->capabilities->isImagickAvailable()) {
            throw new \RuntimeException('Imagick not available.');
        }

        $image = new Imagick($source);
        // Apply the EXIF rotation before stripping the tag that describes it.
        $image->autoOrient();
        $this->stripMetadata($image);

        $resizeWidth = $targetWidth > 0 ? $targetWidth : 0;
        if ($resizeWidth > 0 && $image->getImageWidth() > $resizeWidth) {
            $ratio = $image->getImageHeight() / $image->getImageWidth();
            $resizeHeight = (int) round($resizeWidth * $ratio);
            $image->resizeImage($resizeWidth, $resizeHeight, Imagick::FILTER_LANCZOS, 1);
        }

        $this->encode($image, $format, $quality);
        // dumpFile() writes to a temp file and renames it, so readers never see a partial image.
        (new Filesystem())->dumpFile($targetPath, $image->getImageBlob());
        $image->clear();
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
            // other chunks only; zTXt can't be listed, because that drops iCCP as well.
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
            // JPEG has no transparency; without this, transparent pixels turn black.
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

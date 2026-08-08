<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Image;

use Tomizer\Domain\Exception\SourceUnavailable;
use Tomizer\Domain\Port\ImageProcessor;

/**
 * Normaliza portadas con Imagick.
 *
 * 1600 px de lado largo cubre de sobra una pantalla de tablet sin inflar el
 * cbz: los originales de MangaDex rondan 1400x2000 y 1,6 MB en PNG, y quedan
 * en torno a 300 KB tras pasar por aquí. Se procesa una imagen cada vez, así
 * que el pico de memoria es el de una sola.
 */
final class ImagickProcessor implements ImageProcessor
{
    public function toJpeg(string $raw, int $maxSide = 1600, int $quality = 90): string
    {
        if ($raw === '') {
            throw new SourceUnavailable('La imagen descargada está vacía');
        }

        $image = new \Imagick();
        try {
            $image->readImageBlob($raw);
            // Los PNG/WebP con transparencia quedarían con fondo negro al
            // pasar a JPEG; se aplanan sobre blanco, que es lo que espera
            // cualquiera al ver una portada.
            $image->setImageBackgroundColor('white');
            $image = $image->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            $image->setImageColorspace(\Imagick::COLORSPACE_SRGB);

            $width = $image->getImageWidth();
            $height = $image->getImageHeight();
            if ($maxSide > 0 && max($width, $height) > $maxSide) {
                // bestfit conserva la proporción; una portada deformada canta
                // muchísimo en la parrilla del lector.
                $image->resizeImage($maxSide, $maxSide, \Imagick::FILTER_LANCZOS, 1, true);
            }

            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality($quality);
            // El perfil de color y los metadatos EXIF no aportan nada en una
            // portada y a veces pesan más que la propia imagen.
            $image->stripImage();

            return $image->getImageBlob();
        } catch (\ImagickException $e) {
            throw new SourceUnavailable('No se pudo procesar la imagen: ' . $e->getMessage(), 0, $e);
        } finally {
            $image->clear();
        }
    }
}

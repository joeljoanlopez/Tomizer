<?php

declare(strict_types=1);

namespace Tomizer\Domain\Port;

/**
 * Normalización de portadas.
 *
 * Las fuentes mezclan PNG, JPEG y WebP, y algunos lectores solo miran la
 * extensión del fichero dentro del cbz; por eso todo acaba en JPEG.
 */
interface ImageProcessor
{
    /**
     * @param int $maxSide 0 para no reescalar
     */
    public function toJpeg(string $raw, int $maxSide = 1600, int $quality = 90): string;
}

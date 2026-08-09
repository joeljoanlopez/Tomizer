<?php

declare(strict_types=1);

namespace Tomizer\Domain\Port;

use Tomizer\Domain\Model\MapSource;
use Tomizer\Domain\Model\VolumeMapping;

/**
 * Una fuente de reparto capítulo -> tomo.
 *
 * Puerto secundario con varias implementaciones intercambiables (Wikipedia,
 * MangaDex, manual). El caso de uso elige por `supports()`, así que añadir una
 * cuarta fuente no obliga a tocar ni el dominio ni los casos de uso.
 */
interface VolumeMapProvider
{
    public function supports(MapSource $source): bool;

    /**
     * @param string|null $ref artículo de Wikipedia, uuid de MangaDex o rango manual
     */
    public function resolve(?string $ref, string $language = 'en', ?int $listIndex = null): VolumeMapping;
}

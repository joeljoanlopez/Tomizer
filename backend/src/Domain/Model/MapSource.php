<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

/**
 * De dónde sale el reparto capítulo -> tomo.
 *
 * El orden de la enumeración es el de fiabilidad, y está razonado:
 *
 * - Wikipedia es el índice de contenidos del tankōbon publicado, con
 *   referencia a la web de la editorial. Es el dato bueno.
 * - MangaDex lo etiqueta cada grupo de scanlation al subir el capítulo, así
 *   que suele estar incompleto e incoherente entre grupos.
 * - Manual es el último recurso cuando ninguna de las dos tiene el título.
 */
enum MapSource: string
{
    case Wikipedia = 'wikipedia';
    case MangaDex = 'mangadex';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Wikipedia => 'índice oficial de tomos (Wikipedia)',
            self::MangaDex => 'volúmenes etiquetados en MangaDex',
            self::Manual => 'rango introducido a mano',
        };
    }

    public static function tryFromLabel(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }
}

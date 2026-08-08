<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

/**
 * Qué hace el job.
 *
 * `Covers` existe porque volver a empaquetar significa redescargar todas las
 * páginas -- horas en una serie larga -- cuando lo único que cambia es una
 * imagen por tomo.
 */
enum JobKind: string
{
    case Bundle = 'bundle';
    case Covers = 'covers';
}

<?php

declare(strict_types=1);

namespace Tomizer\Domain\Exception;

/**
 * El mapeo pedido no se puede construir por culpa de la entrada del usuario.
 *
 * Se distingue de `SourceUnavailable` porque la capa HTTP las traduce a
 * códigos distintos: esta es 400 (culpa del cliente), la otra 502 (culpa de
 * una API externa).
 */
final class InvalidVolumeMap extends \RuntimeException
{
}

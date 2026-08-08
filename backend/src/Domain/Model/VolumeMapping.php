<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

/**
 * Un `VolumeMap` junto con su procedencia y lo que hubo que advertir al
 * resolverlo.
 *
 * Los avisos viajan con el mapa a propósito: la vista previa que ve el usuario
 * y lo que se empaqueta salen del mismo sitio, así que si la fuente tiene un
 * problema (tomos sin numerar, numeración incoherente) tiene que verse antes
 * de lanzar un empaquetado de horas, no después.
 */
final class VolumeMapping
{
    /**
     * @param list<string> $warnings
     * @param array<string, array{original: ?string, licensed: ?string}> $isbns
     * @param list<array{index: int, title: string, volumes: int, chapters: int, coherent: bool}> $availableLists
     */
    public function __construct(
        public readonly VolumeMap $map,
        public readonly MapSource $source,
        public readonly ?string $ref = null,
        public readonly ?string $url = null,
        public readonly array $warnings = [],
        public readonly array $isbns = [],
        public readonly ?int $listIndex = null,
        public readonly ?string $listTitle = null,
        public readonly array $availableLists = [],
    ) {
    }
}

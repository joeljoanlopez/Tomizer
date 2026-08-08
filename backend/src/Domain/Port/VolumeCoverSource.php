<?php

declare(strict_types=1);

namespace Tomizer\Domain\Port;

/**
 * Una fuente capaz de dar la portada de un tomo concreto.
 *
 * Puerto secundario. Cada implementación se declara para una serie con
 * `prepare()` -- ahí es donde hace las llamadas de índice, que son baratas --
 * y después responde tomo a tomo. Las imágenes se descargan bajo demanda, una
 * cada vez: el backend está limitado en memoria y una serie larga tiene 100+
 * tomos.
 */
interface VolumeCoverSource
{
    /**
     * Nombre corto para el log ("MangaDex", "OpenLibrary").
     */
    public function name(): string;

    /**
     * Carga los índices necesarios. No debe descargar imágenes.
     *
     * @param array<string, mixed> $context mangadexId, language, isbns, ...
     * @return string|null descripción de la cobertura encontrada, para el log
     */
    public function prepare(array $context): ?string;

    /**
     * @return array{0: string, 1: string}|null [jpeg, etiqueta de origen]
     */
    public function coverFor(string $volume): ?array;
}

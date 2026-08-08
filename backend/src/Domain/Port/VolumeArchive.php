<?php

declare(strict_types=1);

namespace Tomizer\Domain\Port;

use Tomizer\Domain\Model\Manga;

/**
 * Escritura y modificación de los ficheros de volumen (cbz).
 *
 * Puerto secundario: el dominio decide QUÉ va en cada tomo, no en qué formato
 * de archivo acaba. Cambiar cbz por otra cosa es escribir otro adaptador.
 */
interface VolumeArchive
{
    /**
     * Directorio de salida de una serie, creándolo si hace falta.
     */
    public function directoryFor(Manga $manga): string;

    public function pathFor(Manga $manga, string $volume): string;

    /**
     * Escribe el volumen completo de forma atómica.
     *
     * @param iterable<array{0: string, 1: string}> $pages [contenido, content-type]
     * @return int número de páginas escritas, sin contar la portada
     */
    public function write(
        string $destination,
        ?string $coverJpeg,
        iterable $pages,
        string $comicInfoXml,
    ): int;

    /**
     * Sustituye solo la portada de un volumen ya escrito, conservando el resto.
     */
    public function replaceCover(string $path, string $coverJpeg): void;

    /**
     * Volúmenes ya generados de una serie, por etiqueta de tomo.
     *
     * @return array<string, string> volumen => ruta
     */
    public function existingVolumes(Manga $manga): array;

    /**
     * Ficheros del directorio que no siguen el esquema de nombres y por tanto
     * no se tocan. Se reportan para que el usuario sepa qué se ha ignorado.
     *
     * @return list<string>
     */
    public function unrecognisedFiles(Manga $manga): array;
}

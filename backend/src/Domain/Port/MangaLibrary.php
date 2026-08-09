<?php

declare(strict_types=1);

namespace Tomizer\Domain\Port;

use Tomizer\Domain\Model\Chapter;
use Tomizer\Domain\Model\Manga;

/**
 * La biblioteca local que ya tiene los capítulos descargados (Suwayomi).
 *
 * Puerto secundario. El dominio nunca supone cómo se guardan las páginas en
 * disco: el layout varía según la fuente (cbz por capítulo, carpeta de
 * imágenes, con o sin subcarpeta) y no es un contrato estable. Este puerto sí.
 */
interface MangaLibrary
{
    /**
     * @return list<Manga>
     */
    public function listDownloaded(): array;

    public function find(int $mangaId): Manga;

    /**
     * @return list<Chapter>
     */
    public function downloadedChapters(int $mangaId): array;

    /**
     * @return array{0: string, 1: string} [contenido, content-type]
     */
    public function pageBytes(int $mangaId, int $sourceOrder, int $pageIndex): array;

    /**
     * @return array{0: string, 1: string} [contenido, content-type]
     */
    public function thumbnailBytes(int $mangaId): array;
}

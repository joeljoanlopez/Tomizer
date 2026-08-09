<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

/**
 * Una serie tal y como la conoce la biblioteca local (Suwayomi).
 *
 * `mangadexId` es opcional porque solo se puede deducir cuando la fuente de
 * Suwayomi es MangaDex; con cualquier otra fuente lo aporta el usuario al
 * buscar la serie, y sin él se pierden las portadas por tomo.
 */
final class Manga
{
    /**
     * @param list<string> $genres
     */
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly ?string $author = null,
        public readonly ?string $artist = null,
        public readonly ?string $description = null,
        public readonly array $genres = [],
        public readonly ?string $status = null,
        public readonly ?string $realUrl = null,
        public readonly ?string $sourceName = null,
        public readonly ?string $language = null,
        public readonly ?string $mangadexId = null,
        public readonly int $downloadedChapters = 0,
    ) {
    }

    /**
     * Nombre de fichero seguro en cualquier sistema de ficheros. Se usa tanto
     * para el directorio de la serie como para el nombre de cada cbz, así que
     * tiene que dar exactamente lo mismo en los dos sitios.
     */
    public function safeTitle(): string
    {
        return trim((string) preg_replace('#[\\\\/:*?"<>|]#', '_', $this->title));
    }

    public function withMangadexId(?string $mangadexId): self
    {
        return new self(
            $this->id,
            $this->title,
            $this->author,
            $this->artist,
            $this->description,
            $this->genres,
            $this->status,
            $this->realUrl,
            $this->sourceName,
            $this->language,
            $mangadexId ?? $this->mangadexId,
            $this->downloadedChapters,
        );
    }
}

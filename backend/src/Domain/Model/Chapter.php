<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

/**
 * Un capítulo ya descargado en la biblioteca local.
 *
 * `sourceOrder` es la posición del capítulo dentro de su fuente, que es lo que
 * la API de Suwayomi usa para pedir páginas -- no el id, que no sirve para eso.
 */
final class Chapter
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?float $number,
        public readonly int $pageCount,
        public readonly int $sourceOrder,
        public readonly ?string $scanlator = null,
    ) {
    }

    /**
     * Los capítulos sin número o con número negativo no se pueden mapear a
     * ningún tomo; quien llama los reporta en vez de colarlos en uno.
     */
    public function hasUsableNumber(): bool
    {
        return $this->number !== null && $this->number >= 0;
    }

    public function canonicalNumber(): ?string
    {
        return $this->hasUsableNumber() ? ChapterNumber::format($this->number) : null;
    }
}

<?php

declare(strict_types=1);

namespace Tomizer\Domain\Service;

use Tomizer\Domain\Model\Manga;
use Tomizer\Domain\Model\MapSource;

/**
 * Genera el `ComicInfo.xml` que leen Kavita, Komga y Calibre.
 *
 * Dominio y no infraestructura porque decide QUÉ metadatos describen un tomo,
 * que es una regla del negocio, no un detalle de transporte.
 */
final class ComicInfoBuilder
{
    public function build(
        Manga $manga,
        string $volume,
        int $pageCount,
        string $language,
        ?string $mangadexId = null,
        ?MapSource $mapSource = null,
        ?string $mapRef = null,
    ): string {
        $webUrl = $mangadexId !== null
            ? "https://mangadex.org/title/{$mangadexId}"
            : ($manga->realUrl ?? '');

        $parts = ['<?xml version="1.0" encoding="utf-8"?>', '<ComicInfo>'];
        $parts[] = $this->tag('Series', $manga->title);
        $parts[] = $this->tag('Volume', $volume);
        $parts[] = $this->tag('Number', $volume);

        if ($manga->description !== null && $manga->description !== '') {
            $parts[] = $this->tag('Summary', $manga->description);
        }
        if ($manga->author !== null && $manga->author !== '') {
            $parts[] = $this->tag('Writer', $manga->author);
        }
        if ($manga->artist !== null && $manga->artist !== '') {
            $parts[] = $this->tag('Penciller', $manga->artist);
        }
        if ($manga->genres !== []) {
            $parts[] = $this->tag('Genre', implode(', ', $manga->genres));
        }
        if ($language !== '') {
            $parts[] = $this->tag('LanguageISO', $language);
        }
        if ($webUrl !== '') {
            $parts[] = $this->tag('Web', $webUrl);
        }
        if ($mapSource !== null) {
            // Queda registrado de dónde salió el reparto de capítulos, que es
            // lo primero que se quiere saber si un tomo sale con capítulos
            // raros.
            $note = 'Capítulos asignados según ' . $mapSource->label();
            if ($mapRef !== null && $mapRef !== '') {
                $note .= ": {$mapRef}";
            }
            $parts[] = $this->tag('Notes', $note);
        }

        $parts[] = $this->tag('PageCount', (string) $pageCount);
        $parts[] = $this->tag('Manga', 'YesAndRightToLeft');
        $parts[] = '</ComicInfo>';

        return implode("\n", $parts);
    }

    /**
     * Actualiza `<PageCount>` sin regenerar el XML.
     *
     * Reescribirlo entero perdería campos que el cbz original tuviera y que no
     * se puedan reconstruir (p.ej. el `<Notes>` de una fuente de mapeo que ya
     * no se conoce), así que se toca solo lo que cambia.
     */
    public function withPageCount(string $comicInfoXml, int $pageCount): string
    {
        return (string) preg_replace(
            '#<PageCount>\s*\d+\s*</PageCount>#',
            "<PageCount>{$pageCount}</PageCount>",
            $comicInfoXml,
            1,
        );
    }

    private function tag(string $name, string $value): string
    {
        return sprintf('  <%s>%s</%s>', $name, htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8'), $name);
    }
}

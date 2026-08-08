<?php

declare(strict_types=1);

namespace Tomizer\Application;

use Tomizer\Domain\Exception\InvalidVolumeMap;
use Tomizer\Domain\Model\Chapter;
use Tomizer\Domain\Model\ChapterNumber;
use Tomizer\Domain\Model\Manga;
use Tomizer\Domain\Model\MapSource;
use Tomizer\Domain\Model\VolumeMap;
use Tomizer\Domain\Port\JobLog;
use Tomizer\Domain\Port\MangaLibrary;
use Tomizer\Domain\Port\VolumeArchive;
use Tomizer\Domain\Service\ComicInfoBuilder;

/**
 * Empaqueta en un cbz por tomo los capítulos que la biblioteca ya tiene.
 *
 * Nunca descarga nada nuevo ni borra lo que ya está: las páginas se leen por
 * el puerto `MangaLibrary`, así que este caso de uso no depende de cómo
 * organice sus carpetas el servidor de descargas.
 */
final class BundleVolumes
{
    public function __construct(
        private readonly MangaLibrary $library,
        private readonly VolumeArchive $archive,
        private readonly ComicInfoBuilder $comicInfo,
        private readonly BuildCoverResolver $buildCoverResolver,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(BundleRequest $request, JobLog $log): array
    {
        if ($request->volumeMap->isEmpty()) {
            throw new InvalidVolumeMap('El mapeo de volúmenes está vacío');
        }

        $manga = $this->library->find($request->mangaId)->withMangadexId($request->mangadexId);
        $chapters = $this->library->downloadedChapters($manga->id);

        /** @var array<string, Chapter> $byNumber */
        $byNumber = [];
        $unmatched = [];
        foreach ($chapters as $chapter) {
            $number = $chapter->canonicalNumber();
            if ($number === null) {
                $unmatched[] = $chapter->name;
                continue;
            }
            $byNumber[$number] = $chapter;
        }

        $log->write(sprintf(
            '%s: %d capítulo(s) descargado(s) en la biblioteca.',
            $manga->title,
            count($byNumber),
        ));
        if ($request->mapSource !== null) {
            $log->write(
                'Mapeo capítulo→volumen: ' . $request->mapSource->value
                . ($request->mapRef !== null ? " ({$request->mapRef})" : ''),
            );
        }

        $volumeMap = $request->volumeMap;
        if (!$request->exactMatch) {
            $before = $volumeMap->totalChapters();
            $volumeMap = $volumeMap->bucketByRange(ChapterNumber::sortAll(array_keys($byNumber)));
            $added = $volumeMap->totalChapters() - $before;
            if ($added > 0) {
                $log->write("{$added} capítulo(s) extra asignados por rango (no estaban en el índice de la fuente).");
            }
        }

        $resolver = ($this->buildCoverResolver)(
            $manga,
            $request->language,
            $request->mapSource,
            $request->mapRef,
            $request->listIndex,
            $log,
        );

        $results = [];
        $usedChapters = [];

        foreach ($volumeMap->volumeLabels() as $volume) {
            $selected = [];
            $missing = [];
            foreach ($volumeMap->chaptersOf($volume) as $number) {
                if (isset($byNumber[$number])) {
                    $selected[] = $byNumber[$number];
                    $usedChapters[$number] = true;
                } else {
                    $missing[] = $number;
                }
            }

            if ($selected === []) {
                $results[] = ['volume' => $volume, 'status' => 'sin_capitulos', 'missing' => $missing];
                $log->write("Volumen {$volume}: ningún capítulo descargado todavía, se omite.");
                continue;
            }

            $destination = $this->archive->pathFor($manga, $volume);
            $log->write(sprintf(
                'Volumen %s: empaquetando %d capítulo(s) -> %s',
                $volume,
                count($selected),
                basename($destination),
            ));

            // Una portada por tomo, resuelta aquí dentro: sacarla del bucle
            // era lo que hacía que todos los volúmenes salieran con la misma.
            $cover = $resolver->coverFor($volume);
            $log->write("Volumen {$volume}: portada {$cover->source}");

            $pageCount = $this->archive->write(
                $destination,
                $cover->jpeg,
                $this->pagesOf($manga, $selected, $volume, $log),
                // El ComicInfo se escribe con el recuento definitivo, que
                // incluye la portada porque también es una imagen del zip.
                $this->comicInfo->build(
                    $manga,
                    $volume,
                    $this->expectedPageCount($selected, $cover->exists()),
                    $request->language,
                    $manga->mangadexId,
                    $request->mapSource,
                    $request->mapRef,
                ),
            );

            $results[] = [
                'volume' => $volume,
                'status' => $missing === [] ? 'ok' : 'incompleto',
                'output' => $destination,
                'pages' => $pageCount,
                'missing' => $missing,
                'cover_source' => $cover->source,
            ];
        }

        $leftover = $volumeMap->chaptersNotCovered(ChapterNumber::sortAll(array_keys($byNumber)));
        if ($leftover !== []) {
            $log->write('Capítulos descargados que no caen en ningún tomo: ' . implode(', ', $leftover));
        }
        if ($unmatched !== []) {
            $log->write('Capítulos sin número reconocible, no empaquetados: ' . implode(', ', $unmatched));
        }

        return [
            'manga_title' => $manga->title,
            'map_source' => $request->mapSource?->value,
            'map_ref' => $request->mapRef,
            'volumes' => $results,
            'unmatched_chapters' => $unmatched,
            'chapters_not_in_any_volume' => $leftover,
        ];
    }

    /**
     * Generador: las páginas se piden y se escriben de una en una en vez de
     * cargar el tomo entero en memoria. Un tomo son ~180 imágenes y el proceso
     * tiene el límite de memoria muy justo.
     *
     * @param list<Chapter> $chapters
     * @return \Generator<array{0: string, 1: string}>
     */
    private function pagesOf(Manga $manga, array $chapters, string $volume, JobLog $log): \Generator
    {
        foreach ($chapters as $chapter) {
            $log->write(sprintf(
                '  Volumen %s: capítulo %s (%d páginas)...',
                $volume,
                $chapter->canonicalNumber() ?? $chapter->name,
                $chapter->pageCount,
            ));
            for ($page = 0; $page < $chapter->pageCount; $page++) {
                yield $this->library->pageBytes($manga->id, $chapter->sourceOrder, $page);
            }
        }
    }

    /**
     * @param list<Chapter> $chapters
     */
    private function expectedPageCount(array $chapters, bool $hasCover): int
    {
        return array_sum(array_map(static fn (Chapter $c) => $c->pageCount, $chapters)) + ($hasCover ? 1 : 0);
    }
}

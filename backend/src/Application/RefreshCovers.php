<?php

declare(strict_types=1);

namespace Tomizer\Application;

use Tomizer\Domain\Exception\InvalidVolumeMap;
use Tomizer\Domain\Port\JobLog;
use Tomizer\Domain\Port\MangaLibrary;
use Tomizer\Domain\Port\VolumeArchive;

/**
 * Rehace solo la portada de los cbz ya generados.
 *
 * Existe porque volver a empaquetar significa redescargar todas las páginas
 * -- horas en una serie larga -- cuando lo único que cambia es una imagen por
 * tomo. Los tomos se descubren de los ficheros que hay en disco, así que no
 * hace falta ningún mapeo de capítulos.
 */
final class RefreshCovers
{
    public function __construct(
        private readonly MangaLibrary $library,
        private readonly VolumeArchive $archive,
        private readonly BuildCoverResolver $buildCoverResolver,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(BundleRequest $request, JobLog $log): array
    {
        $manga = $this->library->find($request->mangaId)->withMangadexId($request->mangadexId);

        $existing = $this->archive->existingVolumes($manga);
        if ($existing === []) {
            throw new InvalidVolumeMap(sprintf(
                'No se encontró ningún volumen con el nombre «%s Vol. N.cbz» en %s',
                $manga->safeTitle(),
                $this->archive->directoryFor($manga),
            ));
        }

        $log->write(sprintf(
            '%s: %d volumen(es) ya generados en %s.',
            $manga->title,
            count($existing),
            $this->archive->directoryFor($manga),
        ));

        $skipped = $this->archive->unrecognisedFiles($manga);
        if ($skipped !== []) {
            $log->write(sprintf(
                'Se ignoran %d fichero(s) que no siguen el esquema de nombres: %s',
                count($skipped),
                implode(', ', $skipped),
            ));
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
        foreach ($existing as $volume => $path) {
            $cover = $resolver->coverFor((string) $volume);
            if (!$cover->exists()) {
                $log->write("Volumen {$volume}: sin portada disponible, se deja el fichero como estaba.");
                $results[] = ['volume' => $volume, 'status' => 'sin_portada', 'output' => $path];
                continue;
            }

            try {
                $this->archive->replaceCover($path, (string) $cover->jpeg);
            } catch (\Throwable $e) {
                // Un cbz corrupto no debe abortar los demás.
                $log->write(sprintf(
                    'Volumen %s: ERROR al reescribir %s (%s), se deja como estaba.',
                    $volume,
                    basename($path),
                    $e->getMessage(),
                ));
                $results[] = [
                    'volume' => $volume,
                    'status' => 'error',
                    'output' => $path,
                    'error' => $e->getMessage(),
                ];
                continue;
            }

            $log->write(sprintf('Volumen %s: portada %s -> %s', $volume, $cover->source, basename($path)));
            $results[] = [
                'volume' => $volume,
                'status' => 'ok',
                'output' => $path,
                'cover_source' => $cover->source,
            ];
        }

        return [
            'manga_title' => $manga->title,
            'map_source' => $request->mapSource?->value,
            'map_ref' => $request->mapRef,
            'volumes' => $results,
            'skipped_files' => $skipped,
        ];
    }
}

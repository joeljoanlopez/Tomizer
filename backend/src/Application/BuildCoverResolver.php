<?php

declare(strict_types=1);

namespace Tomizer\Application;

use Tomizer\Domain\Model\Manga;
use Tomizer\Domain\Model\MapSource;
use Tomizer\Domain\Port\ImageProcessor;
use Tomizer\Domain\Port\JobLog;
use Tomizer\Domain\Port\MangaLibrary;
use Tomizer\Domain\Port\VolumeCoverSource;
use Tomizer\Domain\Service\CoverResolver;
use Tomizer\Infrastructure\Http\HttpClient;
use Tomizer\Infrastructure\MangaDex\MangaDexClient;

/**
 * Arma el `CoverResolver` con las fuentes ya contextualizadas para una serie.
 *
 * Vive en la capa de aplicación porque combina varios puertos y necesita el
 * contexto del caso de uso (qué mapeo se usó, en qué idioma), pero la lógica
 * de la cadena en sí es dominio.
 */
final class BuildCoverResolver
{
    /**
     * @param list<VolumeCoverSource> $coverSources en orden de preferencia
     */
    public function __construct(
        private readonly array $coverSources,
        private readonly MangaLibrary $library,
        private readonly MangaDexClient $mangadex,
        private readonly HttpClient $http,
        private readonly ImageProcessor $images,
        private readonly ResolveVolumeMap $resolveVolumeMap,
    ) {
    }

    public function __invoke(
        Manga $manga,
        string $language,
        ?MapSource $mapSource,
        ?string $mapRef,
        ?int $listIndex,
        JobLog $log,
    ): CoverResolver {
        $resolver = new CoverResolver(
            $this->coverSources,
            fn (): ?string => $this->seriesCover($manga, $log),
            $log,
        );

        $resolver->prepare([
            'mangadexId' => $manga->mangadexId,
            'language' => $language,
            'isbns' => $this->isbnsFor($mapSource, $mapRef, $language, $listIndex, $log),
        ]);

        return $resolver;
    }

    /**
     * Los ISBN solo los publica Wikipedia, y solo se puede releer el artículo
     * si el mapeo vino de ahí. `MediaWikiClient` cachea, así que en la
     * práctica esto no supone una petición extra.
     *
     * @return array<string, array{original: ?string, licensed: ?string}>
     */
    private function isbnsFor(
        ?MapSource $mapSource,
        ?string $mapRef,
        string $language,
        ?int $listIndex,
        JobLog $log,
    ): array {
        if ($mapSource !== MapSource::Wikipedia || $mapRef === null || $mapRef === '') {
            return [];
        }

        try {
            return ($this->resolveVolumeMap)(MapSource::Wikipedia, $mapRef, $language, $listIndex)->isbns;
        } catch (\Throwable $e) {
            $log->write('Aviso: no se pudieron leer los ISBN de Wikipedia (' . $e->getMessage() . ').');

            return [];
        }
    }

    /**
     * Último recurso: la portada del título. Primero la de MangaDex, que está
     * en mejor resolución, y si no la miniatura de la biblioteca local.
     */
    private function seriesCover(Manga $manga, JobLog $log): ?string
    {
        if ($manga->mangadexId !== null) {
            try {
                $url = $this->mangadex->seriesCoverUrl($manga->mangadexId);
                if ($url !== null) {
                    $response = $this->http->get($url, [], 30);
                    if ($response['status'] === 200) {
                        return $this->images->toJpeg($response['body']);
                    }
                }
            } catch (\Throwable $e) {
                $log->write(
                    'Aviso: no se pudo obtener la portada de MangaDex (' . $e->getMessage()
                    . '), se prueba con la de la biblioteca local.',
                );
            }
        }

        try {
            [$raw] = $this->library->thumbnailBytes($manga->id);

            return $this->images->toJpeg($raw);
        } catch (\Throwable $e) {
            $log->write('Aviso: no se pudo obtener ninguna portada (' . $e->getMessage() . ').');

            return null;
        }
    }
}

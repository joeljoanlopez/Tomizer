<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Http\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Tomizer\Application\BundleRequest;
use Tomizer\Application\ResolveVolumeMap;
use Tomizer\Domain\Exception\InvalidVolumeMap;
use Tomizer\Domain\Model\ChapterNumber;
use Tomizer\Domain\Model\JobKind;
use Tomizer\Domain\Model\MapSource;
use Tomizer\Domain\Model\VolumeMap;
use Tomizer\Domain\Model\VolumeMapping;
use Tomizer\Domain\Port\JobRepository;
use Tomizer\Domain\Port\MangaLibrary;
use Tomizer\Infrastructure\Http\Json;

final class VolumeController
{
    public function __construct(
        private readonly ResolveVolumeMap $resolveVolumeMap,
        private readonly JobRepository $jobs,
        private readonly MangaLibrary $library,
    ) {
    }

    /**
     * Mapeo capítulo→volumen de la fuente pedida.
     *
     * Mismo camino que usa el job al empaquetar, así que la tabla que ve el
     * usuario es exactamente el mapeo que se aplicará.
     */
    public function map(Request $request, Response $response): Response
    {
        $params = $request->getQueryParams();
        $source = MapSource::tryFromLabel($params['source'] ?? null);
        if ($source === null) {
            return Json::error($response, "Fuente de mapeo desconocida: " . ($params['source'] ?? ''), 400);
        }

        $ref = trim((string) ($params['ref'] ?? ''));
        if ($ref === '') {
            return Json::error(
                $response,
                "Falta 'ref' (artículo de Wikipedia, id de MangaDex o rango manual)",
                400,
            );
        }

        $mapping = ($this->resolveVolumeMap)(
            $source,
            $ref,
            (string) ($params['language'] ?? 'en'),
            isset($params['list_index']) ? (int) $params['list_index'] : null,
        );

        return Json::write($response, $this->mappingToArray($mapping));
    }

    public function bundle(Request $request, Response $response): Response
    {
        $payload = (array) $request->getParsedBody();

        $mangaId = (int) ($payload['manga_id'] ?? 0);
        if ($mangaId <= 0) {
            return Json::error($response, "'manga_id' es obligatorio", 400);
        }

        $manga = $this->library->find($mangaId);
        $mangadexId = $payload['mangadex_id'] ?? $manga->mangadexId;
        $language = (string) ($payload['language'] ?? 'en');
        $mapSource = MapSource::tryFromLabel($payload['map_source'] ?? null);
        $mapRef = $payload['map_ref'] ?? null;
        $listIndex = isset($payload['list_index']) ? (int) $payload['list_index'] : null;

        // El frontend manda el mapa que el usuario tiene delante (ya editado si
        // lo ha tocado). Solo se resuelve aquí cuando no lo manda, para
        // clientes que llamen a la API a pelo.
        $rawMap = $payload['volume_map'] ?? null;
        if (is_array($rawMap) && $rawMap !== []) {
            $volumeMap = new VolumeMap($rawMap);
        } else {
            if ($mapSource === null) {
                return Json::error($response, "Indica 'volume_map' o 'map_source'", 400);
            }
            $resolved = ($this->resolveVolumeMap)(
                $mapSource,
                $mapRef ?? ($mapSource === MapSource::MangaDex ? $mangadexId : null),
                $language,
                $listIndex,
            );
            $volumeMap = $resolved->map;
            $mapRef = $resolved->ref ?? $mapRef;
        }

        $volumeMap = $volumeMap->withoutEmptyVolumes();
        if ($volumeMap->isEmpty()) {
            throw new InvalidVolumeMap('El mapeo de volúmenes está vacío');
        }

        $bundleRequest = new BundleRequest(
            mangaId: $mangaId,
            volumeMap: $volumeMap,
            mangadexId: $mangadexId,
            language: $language,
            mapSource: $mapSource,
            mapRef: $mapRef,
            listIndex: $listIndex,
            exactMatch: (bool) ($payload['exact_match'] ?? false),
        );

        $job = $this->jobs->create(JobKind::Bundle, $manga->title, $bundleRequest->toOptions());

        return Json::write($response, $job->toArray(), 201);
    }

    /**
     * Mismo payload que `bundle` pero sin `volume_map`: los tomos se descubren
     * de los ficheros que ya hay en disco.
     */
    public function refreshCovers(Request $request, Response $response): Response
    {
        $payload = (array) $request->getParsedBody();

        $mangaId = (int) ($payload['manga_id'] ?? 0);
        if ($mangaId <= 0) {
            return Json::error($response, "'manga_id' es obligatorio", 400);
        }

        $manga = $this->library->find($mangaId);
        $bundleRequest = new BundleRequest(
            mangaId: $mangaId,
            volumeMap: new VolumeMap(),
            mangadexId: $payload['mangadex_id'] ?? $manga->mangadexId,
            language: (string) ($payload['language'] ?? 'en'),
            mapSource: MapSource::tryFromLabel($payload['map_source'] ?? null),
            mapRef: $payload['map_ref'] ?? null,
            listIndex: isset($payload['list_index']) ? (int) $payload['list_index'] : null,
        );

        $job = $this->jobs->create(JobKind::Covers, $manga->title, $bundleRequest->toOptions());

        return Json::write($response, $job->toArray(), 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function mappingToArray(VolumeMapping $mapping): array
    {
        $rows = [];
        foreach ($mapping->map->volumeLabels() as $volume) {
            $chapters = $mapping->map->chaptersOf($volume);
            $rows[] = [
                'volume' => $volume,
                'count' => count($chapters),
                'first_chapter' => $chapters[0] ?? null,
                'last_chapter' => $chapters === [] ? null : $chapters[count($chapters) - 1],
                'chapters' => $chapters,
            ];
        }

        return [
            'source' => $mapping->source->value,
            'ref' => $mapping->ref,
            'url' => $mapping->url,
            'list_index' => $mapping->listIndex,
            'list_title' => $mapping->listTitle,
            'available_lists' => $mapping->availableLists,
            'warnings' => $mapping->warnings,
            'volumes' => $rows,
        ];
    }
}

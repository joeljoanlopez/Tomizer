<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\MangaDex;

use Tomizer\Domain\Exception\InvalidVolumeMap;
use Tomizer\Domain\Model\MapSource;
use Tomizer\Domain\Model\VolumeMap;
use Tomizer\Domain\Model\VolumeMapping;
use Tomizer\Domain\Port\VolumeMapProvider;

/**
 * Mapeo capítulo -> tomo de MangaDex, como respaldo de Wikipedia.
 *
 * Los capítulos que MangaDex deja sin volumen van al pseudo-volumen "none" y
 * aquí se descartan, porque no se puede saber a qué tomo pertenecen.
 */
final class MangaDexVolumeMapProvider implements VolumeMapProvider
{
    public function __construct(private readonly MangaDexClient $client)
    {
    }

    public function supports(MapSource $source): bool
    {
        return $source === MapSource::MangaDex;
    }

    public function resolve(?string $ref, string $language = 'en', ?int $listIndex = null): VolumeMapping
    {
        if ($ref === null || trim($ref) === '') {
            throw new InvalidVolumeMap('Falta el id de MangaDex');
        }

        $info = $this->client->chapterInfo($ref, $language);

        $volumes = [];
        foreach ($info['volumes'] as $volume) {
            if ($volume['volume'] === 'none' || $volume['chapters'] === []) {
                continue;
            }
            $volumes[$volume['volume']] = $volume['chapters'];
        }

        if ($volumes === []) {
            throw new InvalidVolumeMap(sprintf(
                'MangaDex no tiene ningún capítulo con volumen asignado para este título en el '
                . 'idioma %s. Prueba con Wikipedia o con un rango manual.',
                var_export($language, true),
            ));
        }

        return new VolumeMapping(
            map: new VolumeMap($volumes),
            source: MapSource::MangaDex,
            ref: $ref,
            url: "https://mangadex.org/title/{$ref}",
        );
    }
}

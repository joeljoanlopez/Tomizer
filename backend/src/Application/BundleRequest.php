<?php

declare(strict_types=1);

namespace Tomizer\Application;

use Tomizer\Domain\Model\MapSource;
use Tomizer\Domain\Model\VolumeMap;

/**
 * Entrada de `BundleVolumes` y `RefreshCovers`.
 *
 * Objeto explícito en vez de ocho argumentos sueltos porque es lo que se
 * serializa en las opciones del job y se vuelve a hidratar en el worker: tener
 * la conversión en un solo sitio evita que HTTP y worker se desincronicen.
 */
final class BundleRequest
{
    public function __construct(
        public readonly int $mangaId,
        public readonly VolumeMap $volumeMap,
        public readonly ?string $mangadexId = null,
        public readonly string $language = 'en',
        public readonly ?MapSource $mapSource = null,
        public readonly ?string $mapRef = null,
        public readonly ?int $listIndex = null,
        public readonly bool $exactMatch = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toOptions(): array
    {
        return [
            'manga_id' => $this->mangaId,
            'volume_map' => $this->volumeMap->toArray(),
            'mangadex_id' => $this->mangadexId,
            'language' => $this->language,
            'map_source' => $this->mapSource?->value,
            'map_ref' => $this->mapRef,
            'list_index' => $this->listIndex,
            'exact_match' => $this->exactMatch,
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function fromOptions(array $options): self
    {
        return new self(
            mangaId: (int) $options['manga_id'],
            volumeMap: new VolumeMap($options['volume_map'] ?? []),
            mangadexId: $options['mangadex_id'] ?? null,
            language: (string) ($options['language'] ?? 'en'),
            mapSource: MapSource::tryFromLabel($options['map_source'] ?? null),
            mapRef: $options['map_ref'] ?? null,
            listIndex: isset($options['list_index']) ? (int) $options['list_index'] : null,
            exactMatch: (bool) ($options['exact_match'] ?? false),
        );
    }
}

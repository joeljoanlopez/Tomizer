<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Manual;

use Tomizer\Domain\Model\MapSource;
use Tomizer\Domain\Model\VolumeMapping;
use Tomizer\Domain\Port\VolumeMapProvider;
use Tomizer\Domain\Service\ManualRangeParser;

final class ManualVolumeMapProvider implements VolumeMapProvider
{
    public function __construct(private readonly ManualRangeParser $parser)
    {
    }

    public function supports(MapSource $source): bool
    {
        return $source === MapSource::Manual;
    }

    public function resolve(?string $ref, string $language = 'en', ?int $listIndex = null): VolumeMapping
    {
        return new VolumeMapping(
            map: $this->parser->parse($ref ?? ''),
            source: MapSource::Manual,
        );
    }
}

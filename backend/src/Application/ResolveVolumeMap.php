<?php

declare(strict_types=1);

namespace Tomizer\Application;

use Tomizer\Domain\Exception\InvalidVolumeMap;
use Tomizer\Domain\Model\MapSource;
use Tomizer\Domain\Model\VolumeMapping;
use Tomizer\Domain\Port\VolumeMapProvider;

/**
 * Único punto donde se decide de dónde sale el mapeo.
 *
 * Que la vista previa que ve el usuario y lo que se empaqueta salgan de aquí
 * los dos no es casualidad: cuando eran caminos distintos, la tabla que se
 * mostraba no era la que se aplicaba.
 */
final class ResolveVolumeMap
{
    /**
     * @param list<VolumeMapProvider> $providers
     */
    public function __construct(private readonly array $providers)
    {
    }

    public function __invoke(
        MapSource $source,
        ?string $ref = null,
        string $language = 'en',
        ?int $listIndex = null,
    ): VolumeMapping {
        foreach ($this->providers as $provider) {
            if ($provider->supports($source)) {
                return $provider->resolve($ref, $language, $listIndex);
            }
        }

        throw new InvalidVolumeMap("Fuente de mapeo desconocida: {$source->value}");
    }
}

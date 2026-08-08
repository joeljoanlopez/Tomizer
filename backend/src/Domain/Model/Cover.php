<?php

declare(strict_types=1);

namespace Tomizer\Domain\Model;

/**
 * Portada resuelta para un tomo, junto con de dónde salió.
 *
 * La procedencia no es decorativa: es lo que permite ver en el log qué tomos
 * se han quedado con la portada genérica de la serie. Sin ella, un volumen sin
 * portada propia pasa desapercibido, que es exactamente el bug que motivó toda
 * esta cadena de fuentes.
 */
final class Cover
{
    private function __construct(
        public readonly ?string $jpeg,
        public readonly string $source,
        public readonly bool $isVolumeSpecific,
    ) {
    }

    public static function fromVolumeSource(string $jpeg, string $source): self
    {
        return new self($jpeg, $source, true);
    }

    public static function fromSeriesFallback(string $jpeg): self
    {
        return new self($jpeg, 'genérica de la serie (no se encontró la portada de este tomo)', false);
    }

    public static function none(): self
    {
        return new self(null, 'no disponible', false);
    }

    public function exists(): bool
    {
        return $this->jpeg !== null;
    }
}

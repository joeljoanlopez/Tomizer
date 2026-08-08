<?php

declare(strict_types=1);

namespace Tomizer\Domain\Service;

use Tomizer\Domain\Model\Cover;
use Tomizer\Domain\Port\JobLog;
use Tomizer\Domain\Port\VolumeCoverSource;

/**
 * Recorre las fuentes de portada en orden hasta que una responde.
 *
 * Ni MangaDex ni la biblioteca local dan la portada de un tomo por la vía
 * obvia: la portada "del manga" es la primaria de la serie (la del tomo 1) y
 * el thumbnail es del título entero. Usar cualquiera de las dos deja los N
 * volúmenes con la misma imagen -- que fue exactamente el bug original.
 *
 * Este servicio es dominio puro: recibe las fuentes ya construidas por
 * inyección y no sabe qué API hay detrás de cada una. Añadir una cuarta fuente
 * es registrarla en el orden que toque, sin tocar esta clase.
 */
final class CoverResolver
{
    /** @var list<VolumeCoverSource> */
    private array $sources;

    private ?Cover $seriesFallback = null;
    private bool $seriesFallbackTried = false;

    /**
     * @param list<VolumeCoverSource> $sources en orden de preferencia
     * @param callable():?string $seriesCoverProvider último recurso, perezoso
     */
    public function __construct(
        array $sources,
        private readonly mixed $seriesCoverProvider,
        private readonly JobLog $log,
    ) {
        $this->sources = $sources;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function prepare(array $context): void
    {
        $summaries = [];
        foreach ($this->sources as $source) {
            try {
                $summary = $source->prepare($context);
                if ($summary !== null) {
                    $summaries[] = $summary;
                }
            } catch (\Throwable $e) {
                // Una fuente que no carga su índice no debe impedir que las
                // demás lo intenten.
                $this->log->write(sprintf('Aviso: %s no está disponible (%s).', $source->name(), $e->getMessage()));
            }
        }

        $this->log->write(
            $summaries === []
                ? 'Aviso: no hay ninguna portada por tomo disponible; se usará la de la serie en todos.'
                : 'Portadas por tomo disponibles: ' . implode('; ', $summaries) . '.',
        );
    }

    public function coverFor(string $volume): Cover
    {
        foreach ($this->sources as $source) {
            try {
                $found = $source->coverFor($volume);
            } catch (\Throwable $e) {
                // Nunca propaga: una portada que falla no debe tumbar el
                // empaquetado entero de una serie de 100 tomos.
                $this->log->write(sprintf('  Aviso: %s falló para el tomo %s (%s).', $source->name(), $volume, $e->getMessage()));
                continue;
            }
            if ($found !== null) {
                return Cover::fromVolumeSource($found[0], $found[1]);
            }
        }

        return $this->seriesFallback();
    }

    private function seriesFallback(): Cover
    {
        if (!$this->seriesFallbackTried) {
            $this->seriesFallbackTried = true;
            try {
                $jpeg = ($this->seriesCoverProvider)();
                $this->seriesFallback = $jpeg === null ? Cover::none() : Cover::fromSeriesFallback($jpeg);
            } catch (\Throwable $e) {
                $this->log->write(sprintf('Aviso: no se pudo obtener ninguna portada (%s).', $e->getMessage()));
                $this->seriesFallback = Cover::none();
            }
        }

        return $this->seriesFallback ?? Cover::none();
    }
}

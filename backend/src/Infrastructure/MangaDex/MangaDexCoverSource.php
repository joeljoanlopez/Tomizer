<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\MangaDex;

use Tomizer\Domain\Exception\SourceUnavailable;
use Tomizer\Domain\Model\ChapterNumber;
use Tomizer\Domain\Port\ImageProcessor;
use Tomizer\Domain\Port\VolumeCoverSource;
use Tomizer\Infrastructure\Http\HttpClient;

/**
 * Portadas por tomo de MangaDex: el primer eslabón y el que más cubre.
 *
 * `/cover` es el único endpoint cuyos `cover_art` traen `attributes.volume`.
 * La cobertura varía mucho por idioma, así que se prueban varios en orden:
 * primero el original de la serie (el set más completo y consistente: Chainsaw
 * Man tiene 23 tomos en `ja` frente a 12 en `en`), después el idioma con el
 * que se empaqueta, y por último cualquier otro que tenga ese tomo.
 */
final class MangaDexCoverSource implements VolumeCoverSource
{
    /** @var array<string, array<string, string>> locale => volumen => url */
    private array $covers = [];

    /** @var list<string> */
    private array $localeOrder = [];

    public function __construct(
        private readonly MangaDexClient $client,
        private readonly HttpClient $http,
        private readonly ImageProcessor $images,
    ) {
    }

    public function name(): string
    {
        return 'MangaDex';
    }

    public function prepare(array $context): ?string
    {
        $mangadexId = $context['mangadexId'] ?? null;
        if (!is_string($mangadexId) || $mangadexId === '') {
            return null;
        }

        $this->covers = $this->client->volumeCovers($mangadexId);
        if ($this->covers === []) {
            return null;
        }

        $this->localeOrder = $this->buildLocaleOrder(
            $this->client->originalLanguage($mangadexId),
            (string) ($context['language'] ?? 'en'),
            array_keys($this->covers),
        );

        $breakdown = [];
        foreach ($this->localeOrder as $locale) {
            $breakdown[] = $locale . ':' . count($this->covers[$locale]);
        }

        return sprintf('%d en MangaDex (%s)', array_sum(array_map('count', $this->covers)), implode(', ', $breakdown));
    }

    public function coverFor(string $volume): ?array
    {
        $key = ChapterNumber::format($volume) ?? $volume;

        foreach ($this->localeOrder as $locale) {
            $url = $this->covers[$locale][$key] ?? null;
            if ($url === null) {
                continue;
            }

            $response = $this->http->get($url, [], 30);
            if ($response['status'] !== 200) {
                throw new SourceUnavailable("No se pudo descargar {$url} ({$response['status']})");
            }

            return [$this->images->toJpeg($response['body']), "MangaDex ({$locale})"];
        }

        return null;
    }

    /**
     * Idioma original primero, luego el de empaquetado, luego el resto
     * ordenado para que dos ejecuciones den lo mismo.
     *
     * @param list<string> $available
     * @return list<string>
     */
    private function buildLocaleOrder(?string $originalLanguage, string $language, array $available): array
    {
        $order = [];
        foreach ([$originalLanguage, $language] as $candidate) {
            if (is_string($candidate) && $candidate !== '' && !in_array($candidate, $order, true)) {
                $order[] = $candidate;
            }
        }

        $rest = array_values(array_diff($available, $order));
        sort($rest);

        // Solo los que existen: pedir un locale sin portadas no rompe, pero
        // ensucia el resumen que se escribe en el log.
        return array_values(array_filter(
            [...$order, ...$rest],
            fn (string $locale) => isset($this->covers[$locale]),
        ));
    }
}

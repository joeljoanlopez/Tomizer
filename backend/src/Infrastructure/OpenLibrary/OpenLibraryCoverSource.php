<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\OpenLibrary;

use Tomizer\Domain\Model\ChapterNumber;
use Tomizer\Domain\Port\ImageProcessor;
use Tomizer\Domain\Port\VolumeCoverSource;
use Tomizer\Infrastructure\Http\HttpClient;

/**
 * Portada por ISBN, como respaldo de MangaDex.
 *
 * La misma plantilla de la que sale el índice de capítulos publica el ISBN de
 * cada tomo, así que cuando el mapeo viene de Wikipedia se tienen gratis. La
 * resolución es menor que la de MangaDex, pero cubre tomos que allí no están.
 */
final class OpenLibraryCoverSource implements VolumeCoverSource
{
    /**
     * ISBN japonés primero: casa con las portadas del tankōbon original, que
     * es lo que también se prioriza en MangaDex. Mezclar ediciones dentro de
     * una misma serie queda peor que mantener una sola.
     */
    private const ISBN_FIELDS = [
        'original' => 'ISBN original',
        'licensed' => 'ISBN de la edición traducida',
    ];

    /** @var array<string, array{original: ?string, licensed: ?string}> */
    private array $isbns = [];

    public function __construct(
        private readonly HttpClient $http,
        private readonly ImageProcessor $images,
        private readonly string $baseUrl,
    ) {
    }

    public function name(): string
    {
        return 'OpenLibrary';
    }

    public function prepare(array $context): ?string
    {
        $isbns = $context['isbns'] ?? [];
        $this->isbns = is_array($isbns) ? $isbns : [];

        return $this->isbns === [] ? null : sprintf('%d ISBN en Wikipedia', count($this->isbns));
    }

    public function coverFor(string $volume): ?array
    {
        $key = ChapterNumber::format($volume) ?? $volume;
        $available = $this->isbns[$key] ?? [];

        foreach (self::ISBN_FIELDS as $field => $label) {
            $isbn = $available[$field] ?? null;
            if (!is_string($isbn) || $isbn === '') {
                continue;
            }

            // `default=false` hace que responda 404 en vez de servir una imagen
            // placeholder, así que un no-200 es un fallo limpio y no una
            // portada falsa que acabaría en el cbz.
            $url = rtrim($this->baseUrl, '/') . "/b/isbn/{$isbn}-L.jpg?default=false";
            $response = $this->http->get($url, [], 30);
            if ($response['status'] !== 200 || $response['body'] === '') {
                continue;
            }

            return [$this->images->toJpeg($response['body']), "OpenLibrary ({$label} {$isbn})"];
        }

        return null;
    }
}

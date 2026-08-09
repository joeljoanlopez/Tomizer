<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure;

final class Settings
{
    public function __construct(
        public readonly string $configDir,
        public readonly string $mangaOutDir,
        public readonly string $suwayomiBaseUrl,
        public readonly string $mangadexApi,
        public readonly string $mangadexUploads,
        public readonly string $wikipediaApi,
        public readonly string $openLibraryCovers,
        public readonly string $userAgent,
    ) {
    }

    public static function fromEnvironment(): self
    {
        return new self(
            configDir: self::env('TOMIZER_CONFIG_DIR', '/config'),
            mangaOutDir: self::env('MANGA_OUT_DIR', '/manga-out'),
            suwayomiBaseUrl: self::env('SUWAYOMI_BASE_URL', 'http://suwayomi:4567'),
            mangadexApi: self::env('MANGADEX_API', 'https://api.mangadex.org'),
            mangadexUploads: self::env('MANGADEX_UPLOADS', 'https://uploads.mangadex.org'),
            wikipediaApi: self::env('WIKIPEDIA_API', 'https://en.wikipedia.org/w/api.php'),
            openLibraryCovers: self::env('OPENLIBRARY_COVERS', 'https://covers.openlibrary.org'),
            // La API de MediaWiki rechaza con 403 las peticiones sin
            // User-Agent descriptivo (política de Wikimedia), así que no es
            // opcional.
            userAgent: self::env(
                'HTTP_USER_AGENT',
                'tomizer/2.0 (self-hosted manga volume bundler; uso personal, sin scraping masivo)',
            ),
        );
    }

    public function jobsDbPath(): string
    {
        return rtrim($this->configDir, '/') . '/jobs.db';
    }

    public function jobLogsDir(): string
    {
        return rtrim($this->configDir, '/') . '/job-logs';
    }

    public function cacheDir(): string
    {
        return rtrim($this->configDir, '/') . '/cache';
    }

    private static function env(string $name, string $default): string
    {
        $value = getenv($name);

        return ($value === false || $value === '') ? $default : $value;
    }
}

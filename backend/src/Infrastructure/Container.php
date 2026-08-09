<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure;

use Tomizer\Application\BuildCoverResolver;
use Tomizer\Application\BundleVolumes;
use Tomizer\Application\RefreshCovers;
use Tomizer\Application\ResolveVolumeMap;
use Tomizer\Application\RunJob;
use Tomizer\Domain\Port\ImageProcessor;
use Tomizer\Domain\Port\JobRepository;
use Tomizer\Domain\Port\MangaLibrary;
use Tomizer\Domain\Port\VolumeArchive;
use Tomizer\Domain\Service\ComicInfoBuilder;
use Tomizer\Domain\Service\ManualRangeParser;
use Tomizer\Infrastructure\Cbz\CbzArchive;
use Tomizer\Infrastructure\Http\HttpClient;
use Tomizer\Infrastructure\Image\ImagickProcessor;
use Tomizer\Infrastructure\MangaDex\MangaDexClient;
use Tomizer\Infrastructure\MangaDex\MangaDexCoverSource;
use Tomizer\Infrastructure\MangaDex\MangaDexVolumeMapProvider;
use Tomizer\Infrastructure\Manual\ManualVolumeMapProvider;
use Tomizer\Infrastructure\OpenLibrary\OpenLibraryCoverSource;
use Tomizer\Infrastructure\Persistence\SqliteJobRepository;
use Tomizer\Infrastructure\Suwayomi\SuwayomiLibrary;
use Tomizer\Infrastructure\Wikipedia\MediaWikiClient;
use Tomizer\Infrastructure\Wikipedia\VolumeListParser;
use Tomizer\Infrastructure\Wikipedia\WikipediaVolumeMapProvider;

/**
 * Composición de la aplicación: el único sitio donde se elige qué adaptador
 * concreto implementa cada puerto.
 *
 * Es deliberadamente un contenedor a mano y no un framework de DI. El grafo de
 * dependencias es pequeño y fijo, y tenerlo escrito de forma explícita hace
 * que se lea de un vistazo qué hay enchufado a qué -- que es justo lo que se
 * quiere ver en una arquitectura hexagonal.
 */
final class Container
{
    /** @var array<string, object> */
    private array $instances = [];

    public function __construct(public readonly Settings $settings)
    {
    }

    public function httpClient(): HttpClient
    {
        return $this->share(HttpClient::class, fn () => new HttpClient($this->settings->userAgent));
    }

    public function images(): ImageProcessor
    {
        return $this->share(ImagickProcessor::class, fn () => new ImagickProcessor());
    }

    public function library(): MangaLibrary
    {
        return $this->share(
            SuwayomiLibrary::class,
            fn () => new SuwayomiLibrary($this->httpClient(), $this->settings->suwayomiBaseUrl),
        );
    }

    public function mangadex(): MangaDexClient
    {
        return $this->share(MangaDexClient::class, fn () => new MangaDexClient(
            $this->httpClient(),
            $this->settings->mangadexApi,
            $this->settings->mangadexUploads,
        ));
    }

    public function mediaWiki(): MediaWikiClient
    {
        return $this->share(MediaWikiClient::class, fn () => new MediaWikiClient(
            $this->httpClient(),
            $this->settings->wikipediaApi,
            $this->settings->cacheDir(),
        ));
    }

    public function comicInfo(): ComicInfoBuilder
    {
        return $this->share(ComicInfoBuilder::class, fn () => new ComicInfoBuilder());
    }

    public function archive(): VolumeArchive
    {
        return $this->share(
            CbzArchive::class,
            fn () => new CbzArchive($this->settings->mangaOutDir, $this->comicInfo()),
        );
    }

    public function jobs(): JobRepository
    {
        return $this->share(
            SqliteJobRepository::class,
            fn () => new SqliteJobRepository(SqliteJobRepository::connect($this->settings->jobsDbPath())),
        );
    }

    public function resolveVolumeMap(): ResolveVolumeMap
    {
        // El orden importa solo para la resolución por `supports()`, que es
        // excluyente; aquí se lista por fiabilidad para que se lea igual que
        // en la documentación.
        return $this->share(ResolveVolumeMap::class, fn () => new ResolveVolumeMap([
            new WikipediaVolumeMapProvider($this->mediaWiki(), new VolumeListParser()),
            new MangaDexVolumeMapProvider($this->mangadex()),
            new ManualVolumeMapProvider(new ManualRangeParser()),
        ]));
    }

    public function buildCoverResolver(): BuildCoverResolver
    {
        return $this->share(BuildCoverResolver::class, fn () => new BuildCoverResolver(
            // Aquí sí manda el orden: es la cadena de respaldo de portadas.
            [
                new MangaDexCoverSource($this->mangadex(), $this->httpClient(), $this->images()),
                new OpenLibraryCoverSource($this->httpClient(), $this->images(), $this->settings->openLibraryCovers),
            ],
            $this->library(),
            $this->mangadex(),
            $this->httpClient(),
            $this->images(),
            $this->resolveVolumeMap(),
        ));
    }

    public function bundleVolumes(): BundleVolumes
    {
        return $this->share(BundleVolumes::class, fn () => new BundleVolumes(
            $this->library(),
            $this->archive(),
            $this->comicInfo(),
            $this->buildCoverResolver(),
        ));
    }

    public function refreshCovers(): RefreshCovers
    {
        return $this->share(RefreshCovers::class, fn () => new RefreshCovers(
            $this->library(),
            $this->archive(),
            $this->buildCoverResolver(),
        ));
    }

    public function runJob(): RunJob
    {
        return $this->share(
            RunJob::class,
            fn () => new RunJob($this->jobs(), $this->bundleVolumes(), $this->refreshCovers()),
        );
    }

    /**
     * @template T of object
     * @param class-string<T> $key
     * @param callable():T $factory
     * @return T
     */
    private function share(string $key, callable $factory): object
    {
        /** @var T */
        return $this->instances[$key] ??= $factory();
    }
}

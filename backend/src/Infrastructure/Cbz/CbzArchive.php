<?php

declare(strict_types=1);

namespace Tomizer\Infrastructure\Cbz;

use Tomizer\Domain\Exception\SourceUnavailable;
use Tomizer\Domain\Model\ChapterNumber;
use Tomizer\Domain\Model\Manga;
use Tomizer\Domain\Model\VolumeNumber;
use Tomizer\Domain\Port\VolumeArchive;
use Tomizer\Domain\Service\ComicInfoBuilder;

final class CbzArchive implements VolumeArchive
{
    /**
     * El `!` (0x21) ordena antes que cualquier dígito, que es como Kavita,
     * Komga y Calibre eligen qué imagen del cbz es la portada: la primera por
     * nombre. No hay ningún campo de portada en ComicInfo.xml.
     */
    public const COVER_NAME = '!0000_cover.jpg';

    private const COMIC_INFO_NAME = 'ComicInfo.xml';

    private const EXTENSION_BY_CONTENT_TYPE = [
        'image/jpeg' => '.jpg',
        'image/png' => '.png',
        'image/webp' => '.webp',
        'image/gif' => '.gif',
        'image/avif' => '.avif',
    ];

    public function __construct(
        private readonly string $outputDir,
        private readonly ComicInfoBuilder $comicInfo,
    ) {
    }

    public function directoryFor(Manga $manga): string
    {
        $dir = rtrim($this->outputDir, '/') . '/' . $manga->safeTitle();
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            throw new SourceUnavailable("No se pudo crear el directorio de salida {$dir}");
        }

        return $dir;
    }

    public function pathFor(Manga $manga, string $volume): string
    {
        return $this->directoryFor($manga) . '/' . $manga->safeTitle() . " Vol. {$volume}.cbz";
    }

    public function write(string $destination, ?string $coverJpeg, iterable $pages, string $comicInfoXml): int
    {
        // Se escribe a un temporal y se renombra al final: si algo falla a
        // mitad (red, disco), no queda un cbz truncado que el lector daría por
        // bueno. `rename` en el mismo sistema de ficheros es atómico.
        $tmp = $destination . '.tmp';
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new SourceUnavailable("No se pudo crear {$tmp}");
        }

        $pageIndex = 0;
        try {
            if ($coverJpeg !== null) {
                $zip->addFromString(self::COVER_NAME, $coverJpeg);
            }
            foreach ($pages as [$data, $contentType]) {
                $pageIndex++;
                $zip->addFromString(
                    sprintf('%04d%s', $pageIndex, $this->extensionFor($contentType)),
                    $data,
                );
            }
            $zip->addFromString(self::COMIC_INFO_NAME, $comicInfoXml);
            $zip->close();
        } catch (\Throwable $e) {
            // `close()` puede haberse quedado sin llamar; da igual, el fichero
            // temporal se borra igualmente.
            @$zip->close();
            @unlink($tmp);
            throw $e;
        }

        if (!@rename($tmp, $destination)) {
            @unlink($tmp);
            throw new SourceUnavailable("No se pudo mover {$tmp} a {$destination}");
        }

        return $pageIndex;
    }

    public function replaceCover(string $path, string $coverJpeg): void
    {
        // Zip no permite reemplazar una entrada in situ conservando el orden,
        // así que se reescribe entero a un temporal. Mismo patrón atómico que
        // `write()`: si falla, el cbz original sigue intacto.
        $source = new \ZipArchive();
        if ($source->open($path) !== true) {
            throw new SourceUnavailable("No se pudo abrir {$path}");
        }

        $tmp = $path . '.tmp';
        $target = new \ZipArchive();
        if ($target->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            $source->close();
            throw new SourceUnavailable("No se pudo crear {$tmp}");
        }

        try {
            $target->addFromString(self::COVER_NAME, $coverJpeg);

            $names = [];
            for ($i = 0; $i < $source->numFiles; $i++) {
                $name = $source->getNameIndex($i);
                if ($name !== false && $name !== self::COVER_NAME) {
                    $names[] = $name;
                }
            }
            // La portada nueva cuenta como página, igual que en `write()`.
            $pageCount = 1 + count(array_filter($names, static fn (string $n) => $n !== self::COMIC_INFO_NAME));

            foreach ($names as $name) {
                $data = $source->getFromName($name);
                if ($data === false) {
                    throw new SourceUnavailable("No se pudo leer {$name} de {$path}");
                }
                if ($name === self::COMIC_INFO_NAME) {
                    $data = $this->comicInfo->withPageCount($data, $pageCount);
                }
                $target->addFromString($name, $data);
            }

            $target->close();
            $source->close();
        } catch (\Throwable $e) {
            @$target->close();
            @$source->close();
            @unlink($tmp);
            throw $e;
        }

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new SourceUnavailable("No se pudo mover {$tmp} a {$path}");
        }
    }

    public function existingVolumes(Manga $manga): array
    {
        $found = [];
        foreach ($this->scan($manga) as $name => $volume) {
            if ($volume !== null) {
                $found[$volume] = $this->directoryFor($manga) . '/' . $name;
            }
        }

        // `strval` porque PHP convierte a int las claves numéricas del array,
        // y quien consume esto espera etiquetas de tomo como cadena.
        $sorted = [];
        foreach (VolumeNumber::sortAll(array_map('strval', array_keys($found))) as $volume) {
            $sorted[$volume] = $found[$volume];
        }

        return $sorted;
    }

    public function unrecognisedFiles(Manga $manga): array
    {
        $out = [];
        foreach ($this->scan($manga) as $name => $volume) {
            if ($volume === null) {
                $out[] = $name;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * Ficheros del directorio de la serie, con el tomo al que corresponden o
     * null si no siguen el esquema de nombres.
     *
     * El patrón es estricto a propósito: en el directorio de salida pueden
     * convivir ficheros de otras herramientas o de esquemas anteriores
     * (`Serie - Vol. 1.cbz`, `.epub`), y esos no se tocan nunca.
     *
     * @return array<string, string|null>
     */
    private function scan(Manga $manga): array
    {
        $dir = rtrim($this->outputDir, '/') . '/' . $manga->safeTitle();
        if (!is_dir($dir)) {
            return [];
        }

        $pattern = '#^' . preg_quote($manga->safeTitle(), '#') . ' Vol\. (\d+(?:\.\d+)?)\.cbz$#';
        $out = [];

        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || !is_file($dir . '/' . $name)) {
                continue;
            }
            if (preg_match($pattern, $name, $m) === 1) {
                $out[$name] = (string) ChapterNumber::format($m[1]);
                continue;
            }
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($extension, ['cbz', 'epub'], true)) {
                $out[$name] = null;
            }
        }

        return $out;
    }

    private function extensionFor(string $contentType): string
    {
        $type = strtolower(trim(explode(';', $contentType)[0]));

        return self::EXTENSION_BY_CONTENT_TYPE[$type] ?? '.jpg';
    }
}

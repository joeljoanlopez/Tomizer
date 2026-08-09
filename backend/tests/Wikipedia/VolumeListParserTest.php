<?php

declare(strict_types=1);

namespace Tomizer\Tests\Wikipedia;

use PHPUnit\Framework\TestCase;
use Tomizer\Infrastructure\Wikipedia\VolumeListParser;

/**
 * Los cuatro formatos de índice que conviven en los artículos reales, más los
 * casos raros que motivaron cada rama del parser. Cada test lleva el nombre de
 * la serie con la que se detectó el problema.
 */
final class VolumeListParserTest extends TestCase
{
    private VolumeListParser $parser;

    protected function setUp(): void
    {
        $this->parser = new VolumeListParser();
    }

    /** Chainsaw Man: `{{Numbered list|start=N}}`, el formato más común. */
    public function testNumberedListConStart(): void
    {
        $lists = $this->parser->parseLists($this->article([
            $this->volume(1, '{{Numbered list|start=1|Perro y motosierra|El sitio donde vive Makima}}'),
            $this->volume(2, '{{Numbered list|start=3|Llegada a Tokio}}'),
        ]));

        self::assertCount(1, $lists);
        self::assertSame(['1' => ['1', '2'], '2' => ['3']], $lists[0]->volumes);
    }

    /** Viñetas numeradas explícitamente: "* 5. Título". */
    public function testVinetasConNumeroExplicito(): void
    {
        $lists = $this->parser->parseLists($this->article([
            $this->volume(1, "* 1. \"Primero\"\n* 2. \"Segundo\""),
            $this->volume(2, "* Chapter 3: \"Tercero\""),
        ]));

        self::assertSame(['1' => ['1', '2'], '2' => ['3']], $lists[0]->volumes);
    }

    /** Una entrada que abarca varios capítulos: "* 2–5. Título". */
    public function testVinetaConRangoCuentaTodosLosCapitulos(): void
    {
        $lists = $this->parser->parseLists($this->article([
            $this->volume(1, '* 2–5. "Un arco entero"'),
        ]));

        self::assertSame(['1' => ['2', '3', '4', '5']], $lists[0]->volumes);
    }

    /** Sakamoto Days: el índice solo lista títulos, sin ningún número. */
    public function testSiNingunTomoNumeraSeInfierePorRecuento(): void
    {
        $lists = $this->parser->parseLists($this->article([
            $this->volume(1, "* \"Uno\"\n* \"Dos\"\n* \"Tres\""),
            $this->volume(2, "* \"Cuatro\"\n* \"Cinco\""),
        ]));

        self::assertSame(['1' => ['1', '2', '3'], '2' => ['4', '5']], $lists[0]->volumes);
    }

    /**
     * Berserk: numera desde el tomo 2 porque en la edición japonesa los
     * episodios anteriores no llevan número. No se puede inferir el resto sin
     * chocar con la numeración real, así que esos tomos se reportan aparte.
     */
    public function testSiSoloAlgunosTomosNumeranNoSeInventaNada(): void
    {
        $lists = $this->parser->parseLists($this->article([
            $this->volume(1, "* \"Sin numerar\""),
            $this->volume(2, '{{Numbered list|start=5|Quinto}}'),
        ]));

        self::assertSame(['2' => ['5']], $lists[0]->volumes);
        self::assertSame(['1'], $lists[0]->unnumbered);
    }

    /**
     * Blue Lock: los títulos japoneses llevan caracteres cuyo segundo byte es
     * 0x85 (`入` = E5 85 A5). Partir las líneas con `\R` los cortaba por la
     * mitad, porque fuera de modo UTF-8 PCRE trata 0x85 como salto de línea:
     * el resto quedaba como UTF-8 inválido y el capítulo desaparecía sin
     * ningún error. Con datos ASCII el bug es invisible.
     */
    public function testNoPierdeCapitulosPorCaracteresMultibyte(): void
    {
        $lists = $this->parser->parseLists($this->article([
            $this->volume(1, "*1. {{nihongo|\"Dream\"|夢|Yume}}\n*2. {{nihongo|\"Moving In\"|入寮|Nyūryō}}"),
        ]));

        self::assertSame(['1' => ['1', '2']], $lists[0]->volumes);
        self::assertSame(0, $lists[0]->extras);
    }

    /** Blue Lock nombra el ISBN japonés `OriginalISBN`; Chainsaw Man, `ISBN`. */
    public function testAceptaLosDosNombresDelIsbnOriginal(): void
    {
        $lists = $this->parser->parseLists($this->article([
            '{{Graphic novel list|VolumeNumber=1|OriginalISBN=978-4-06-513400-9'
            . '|ChapterListCol1={{Numbered list|start=1|a}}}}',
        ]));

        self::assertSame('9784065134009', $lists[0]->isbns['1']['original']);
    }

    /** Berserk: viñeta que solo contiene {{Nihongo}} y quedaría vacía al limpiar. */
    public function testVinetaQueSoloEsUnaPlantillaSigueContando(): void
    {
        $lists = $this->parser->parseLists($this->article([
            $this->volume(1, "* {{Nihongo|El caballero negro|黒い剣士}}\n* {{Nihongo|Otro|別}}"),
        ]));

        self::assertSame(['1' => ['1', '2']], $lists[0]->volumes);
    }

    /**
     * Blue Lock: el artículo documenta también un spin-off, cada uno con su
     * numeración desde 1. Fusionarlos daba tomos con capítulos de las dos.
     */
    public function testCadaTablaDelArticuloEsUnaListaIndependiente(): void
    {
        $wikitext = "== Blue Lock ==\n"
            . $this->article([$this->volume(1, '{{Numbered list|start=1|a|b}}')])
            . "\n== Episode Nagi ==\n"
            . $this->article([$this->volume(1, '{{Numbered list|start=1|x}}')]);

        $lists = $this->parser->parseLists($wikitext);

        self::assertCount(2, $lists);
        self::assertSame('Blue Lock', $lists[0]->title);
        self::assertSame('Episode Nagi', $lists[1]->title);
    }

    /**
     * The Apothecary Diaries: el artículo trae novela y manga. La novela repite
     * números entre volúmenes; el manga no. Es lo que las distingue.
     */
    public function testDetectaNumeracionIncoherenteDeNovelaLigera(): void
    {
        $lists = $this->parser->parseLists($this->article([
            $this->volume(1, '{{Numbered list|start=1|a|b}}'),
            $this->volume(2, '{{Numbered list|start=1|c|d}}'),
        ]));

        self::assertFalse($lists[0]->isCoherent());
    }

    public function testExtraeLosIsbnDeCadaTomo(): void
    {
        $wikitext = $this->article([
            '{{Graphic novel list'
            . '|VolumeNumber=1'
            . '|ISBN=978-4-08-881780-4'
            . '|LicensedISBN=978-1-9747-0993-9'
            . '|ChapterListCol1={{Numbered list|start=1|a}}'
            . '}}',
        ]);

        $lists = $this->parser->parseLists($wikitext);

        self::assertSame(
            ['original' => '9784088817804', 'licensed' => '9781974709939'],
            $lists[0]->isbns['1'],
        );
    }

    public function testIgnoraUnIsbnConLongitudInvalida(): void
    {
        $lists = $this->parser->parseLists($this->article([
            '{{Graphic novel list|VolumeNumber=1|ISBN=123|ChapterListCol1={{Numbered list|start=1|a}}}}',
        ]));

        self::assertSame([], $lists[0]->isbns);
    }

    public function testCuentaComoExtrasLasEntradasSinNumero(): void
    {
        // Segunda columna sin `start=`: son entradas del tomo que no se pueden
        // mapear (omakes, capítulos "Bonus"). No entran en el mapeo, pero se
        // cuentan para poder avisar de cuántas hay.
        $lists = $this->parser->parseLists($this->article([
            '{{Graphic novel list'
            . '|VolumeNumber=1'
            . '|ChapterListCol1={{Numbered list|start=1|a|b}}'
            . '|ChapterListCol2={{Numbered list|Bonus}}'
            . '}}',
        ]));

        self::assertSame(['1' => ['1', '2']], $lists[0]->volumes);
        self::assertSame(1, $lists[0]->extras);
    }

    public function testEncuentraLosSubarticulosPorPrefijo(): void
    {
        $wikitext = "[[List of One Piece chapters (1–186)]]\n"
            . "[[List of One Piece chapters (187–388)]]\n"
            . '[[One Piece]]';

        $subs = $this->parser->subarticleTitles('List of One Piece chapters', $wikitext);

        self::assertSame(
            ['List of One Piece chapters (1–186)', 'List of One Piece chapters (187–388)'],
            $subs,
        );
    }

    public function testUnaTablaSinTomosNoProduceLista(): void
    {
        self::assertSame([], $this->parser->parseLists('{{Graphic novel list/header}}sin tomos'));
        self::assertSame([], $this->parser->parseLists('texto sin ninguna tabla'));
    }

    /**
     * @param list<string> $volumes
     */
    private function article(array $volumes): string
    {
        return "{{Graphic novel list/header}}\n" . implode("\n", $volumes);
    }

    private function volume(int $number, string $chapterList): string
    {
        return "{{Graphic novel list|VolumeNumber={$number}|ChapterListCol1={$chapterList}}}";
    }
}

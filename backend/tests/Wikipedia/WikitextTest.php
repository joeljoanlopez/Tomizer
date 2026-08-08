<?php

declare(strict_types=1);

namespace Tomizer\Tests\Wikipedia;

use PHPUnit\Framework\TestCase;
use Tomizer\Infrastructure\Wikipedia\Wikitext;

/**
 * El parser de wikitext sustituye a `mwparserfromhell`, que no tiene
 * equivalente en PHP. Estos casos son los que rompían una implementación
 * ingenua a base de regex.
 */
final class WikitextTest extends TestCase
{
    public function testSeparaParametrosConNombreYPosicionales(): void
    {
        $templates = Wikitext::templates('{{Numbered list|start=5|Primero|Segundo}}');

        self::assertCount(1, $templates);
        self::assertSame('numbered list', $templates[0]->name);
        self::assertSame('5', $templates[0]->get('start'));
        self::assertCount(2, $templates[0]->positional());
    }

    public function testNoParteLaPlantillaPorLosPipesDeUnEnlace(): void
    {
        // `[[Foo|bar]]` tiene un `|` que NO separa parámetros.
        $templates = Wikitext::templates('{{Graphic novel list|VolumeNumber=3|ChapterListCol1=[[Foo|bar]]}}');

        self::assertSame('3', $templates[0]->get('volumenumber'));
        self::assertSame('[[Foo|bar]]', $templates[0]->get('chapterlistcol1'));
    }

    public function testDevuelveTambienLasPlantillasAnidadas(): void
    {
        $wikitext = '{{Graphic novel list|VolumeNumber=1|ChapterListCol1={{Numbered list|start=1|a|b}}}}';
        $names = array_map(static fn ($t) => $t->name, Wikitext::templates($wikitext));

        self::assertContains('graphic novel list', $names);
        self::assertContains('numbered list', $names);
    }

    public function testElValorDeUnParametroConservaLaPlantillaAnidadaEntera(): void
    {
        $templates = Wikitext::templatesNamed(
            '{{Graphic novel list|VolumeNumber=1|ChapterListCol1={{Numbered list|start=7|a|b}}}}',
            ['graphic novel list'],
        );

        self::assertSame('{{Numbered list|start=7|a|b}}', $templates[0]->get('chapterlistcol1'));
    }

    public function testUnComentarioConPipeNoSeparaParametros(): void
    {
        $templates = Wikitext::templates('{{X|a=1<!-- nota|con|pipes -->|b=2}}');

        self::assertSame('1', $templates[0]->get('a'));
        self::assertSame('2', $templates[0]->get('b'));
    }

    public function testStripCodeQuitaRefsComentariosYPlantillas(): void
    {
        self::assertSame('3', Wikitext::stripCode('3<ref name="vol3"/>'));
        self::assertSame('162', Wikitext::stripCode('162 <!-- comentario -->'));
        self::assertSame('', Wikitext::stripCode('{{Nihongo|Título|タイトル}}'));
        self::assertSame('texto', Wikitext::stripCode("'''[[Página|texto]]'''"));
        self::assertSame('nota', Wikitext::stripCode('<ref>ignorar {{cite web|url=x}}</ref>nota'));
    }

    public function testFirstNumberIgnoraElMarcadoQueRodeaAlNumero(): void
    {
        self::assertSame('12', Wikitext::firstNumber('12<ref name="a"/>'));
        self::assertSame('7', Wikitext::firstNumber('  7 '));
        self::assertNull(Wikitext::firstNumber('sin números'));
    }

    public function testOrdenaLasColumnasNumericamenteYNoAlfabeticamente(): void
    {
        // "Col10" va después de "Col2", no antes: es el orden en que se leen
        // los capítulos del tomo.
        $templates = Wikitext::templates(
            '{{X|ChapterListCol10=diez|ChapterListCol2=dos|ChapterListCol1=uno}}',
        );
        $values = array_map(
            static fn ($p) => $p->value,
            $templates[0]->namedStartingWith('chapterlist'),
        );

        self::assertSame(['uno', 'dos', 'diez'], $values);
    }

    public function testEncuentraLosEnlacesASubarticulos(): void
    {
        $links = Wikitext::links('[[List of One Piece chapters (1–186)]] y [[Otra cosa|alias]]');

        self::assertSame(['List of One Piece chapters (1–186)', 'Otra cosa'], $links);
    }

    public function testLocalizaLasSeccionesConSuPosicion(): void
    {
        $headings = Wikitext::headings("texto\n== Volumes ==\nmás\n=== Sub ===\n");

        self::assertSame('Volumes', $headings[0][0]);
        self::assertSame('Sub', $headings[1][0]);
        self::assertGreaterThan($headings[0][1], $headings[1][1]);
    }
}

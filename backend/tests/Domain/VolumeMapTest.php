<?php

declare(strict_types=1);

namespace Tomizer\Tests\Domain;

use PHPUnit\Framework\TestCase;
use Tomizer\Domain\Model\VolumeMap;

final class VolumeMapTest extends TestCase
{
    public function testNormalizaLasClavesYLosNumeros(): void
    {
        $map = new VolumeMap(['01' => ['007', '15.50', '7.0']]);

        // "01" -> "1"; "007" y "7.0" son el mismo capítulo y colapsan.
        self::assertSame(['1' => ['7', '15.5']], $map->toArray());
    }

    public function testOrdenaLosTomosNumericamente(): void
    {
        $map = new VolumeMap(['10' => ['1'], '2' => ['2'], 'Extra' => ['3']]);

        // Los no numéricos van al final, no intercalados alfabéticamente.
        self::assertSame(['2', '10', 'Extra'], $map->volumeLabels());
    }

    public function testAsignaPorRangoLosExtrasQueLaFuenteNoLista(): void
    {
        $map = new VolumeMap(['1' => ['1', '2', '3'], '2' => ['4', '5']]);

        // 2.5 cae dentro del tomo 1; 4.5 dentro del tomo 2.
        $bucketed = $map->bucketByRange(['1', '2', '2.5', '3', '4', '4.5', '5']);

        self::assertSame(['1', '2', '2.5', '3'], $bucketed->chaptersOf('1'));
        self::assertSame(['4', '4.5', '5'], $bucketed->chaptersOf('2'));
    }

    public function testUnExtraEnElHuecoEntreTomosSeLoQuedaElAnterior(): void
    {
        // El tomo 1 acaba en 3 y el 2 empieza en 5: el 3.5 se publicó entre
        // ambos y pertenece al recopilatorio anterior.
        $map = new VolumeMap(['1' => ['1', '3'], '2' => ['5', '6']]);

        self::assertSame(['1', '3', '3.5'], $map->bucketByRange(['3.5'])->chaptersOf('1'));
    }

    public function testNoFuerzaLosCapitulosFueraDelRangoDeLaObra(): void
    {
        // Un capítulo anterior al primer tomo o posterior al último suele ser
        // un one-shot o material sin recopilar: se deja fuera a propósito.
        $map = new VolumeMap(['1' => ['5', '6'], '2' => ['7', '8']]);
        $bucketed = $map->bucketByRange(['1', '99']);

        self::assertSame(['5', '6'], $bucketed->chaptersOf('1'));
        self::assertSame(['7', '8'], $bucketed->chaptersOf('2'));
        self::assertSame(['1', '99'], $bucketed->chaptersNotCovered(['1', '99']));
    }

    public function testDetectaLaNumeracionRepetidaEntreTomos(): void
    {
        self::assertTrue((new VolumeMap(['1' => ['1', '2'], '2' => ['3']]))->hasCoherentNumbering());
        self::assertFalse((new VolumeMap(['1' => ['1', '2'], '2' => ['1']]))->hasCoherentNumbering());
    }

    public function testDescartaLosTomosSinCapitulos(): void
    {
        $map = (new VolumeMap(['1' => ['1'], '2' => []]))->withoutEmptyVolumes();

        self::assertSame(['1'], $map->volumeLabels());
    }

    public function testCapitulosNoCubiertos(): void
    {
        $map = new VolumeMap(['1' => ['1', '2']]);

        self::assertSame(['3', '4'], $map->chaptersNotCovered(['1', '2', '3', '4']));
    }
}

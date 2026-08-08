<?php

declare(strict_types=1);

namespace Tomizer\Tests\Domain;

use PHPUnit\Framework\TestCase;
use Tomizer\Domain\Exception\InvalidVolumeMap;
use Tomizer\Domain\Service\ManualRangeParser;

final class ManualRangeParserTest extends TestCase
{
    private ManualRangeParser $parser;

    protected function setUp(): void
    {
        $this->parser = new ManualRangeParser();
    }

    public function testParseaRangosListasYDecimales(): void
    {
        $map = $this->parser->parse('1:1-7;2:8-10,15.5;3:16');

        self::assertSame([
            '1' => ['1', '2', '3', '4', '5', '6', '7'],
            '2' => ['8', '9', '10', '15.5'],
            '3' => ['16'],
        ], $map->toArray());
    }

    public function testToleraEspaciosYSeparadoresVacios(): void
    {
        self::assertSame(['1' => ['1', '2']], $this->parser->parse('  1 : 1-2 ; ; ')->toArray());
    }

    public function testRechazaUnRangoSinVolumen(): void
    {
        $this->expectException(InvalidVolumeMap::class);
        $this->parser->parse('1-7');
    }

    public function testRechazaUnNumeroNoNumerico(): void
    {
        $this->expectException(InvalidVolumeMap::class);
        $this->parser->parse('1:uno');
    }

    public function testRechazaUnRangoConExtremoInvalido(): void
    {
        $this->expectException(InvalidVolumeMap::class);
        $this->parser->parse('1:1-x');
    }
}

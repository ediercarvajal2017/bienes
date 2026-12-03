<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ReporteService;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\TestCase;

/**
 * El comprobante FO-ADMI-009 sale igual al formato oficial de la Alcaldía y listo para
 * imprimir en carta horizontal a doble cara: en la cara 1 toda la tabla, en la cara 2 la
 * resolución y el texto legal. Comprobado además imprimiéndolo a PDF con Excel (2 páginas
 * por hoja, la segunda desde la fila 33).
 */
final class ComprobanteImpresionTest extends TestCase
{
    public function testCartaHorizontalAjustadaAUnaPaginaDeAnchoConSaltoAntesDelTextoLegal(): void
    {
        foreach (self::hojas(12) as $hoja) {
            $pagina = $hoja->getPageSetup();
            self::assertSame(PageSetup::PAPERSIZE_LETTER, $pagina->getPaperSize(), 'tamaño carta');
            self::assertSame(PageSetup::ORIENTATION_LANDSCAPE, $pagina->getOrientation());
            self::assertTrue($pagina->getFitToPage(), 'Excel calcula la escala con la impresora de quien imprime');
            self::assertSame(1, $pagina->getFitToWidth(), '1 página de ancho');
            self::assertSame(0, $pagina->getFitToHeight(), 'alto automático: así se respeta el salto de página');
            self::assertTrue($pagina->getHorizontalCentered());
            self::assertSame(['A32' => Worksheet::BREAK_ROW], $hoja->getBreaks(), 'la cara 2 empieza con la resolución (fila 33)');

            $margenes = $hoja->getPageMargins();
            self::assertSame([0.46, 0.55, 0.51, 0.71], [$margenes->getTop(), $margenes->getBottom(), $margenes->getLeft(), $margenes->getRight()], 'márgenes del formato oficial');
        }
    }

    public function testLaTablaTieneLasMedidasYLasCeldasDelFormatoOficial(): void
    {
        [$hoja] = self::hojas(3);

        self::assertEqualsWithDelta(16.71, $hoja->getColumnDimension('A')->getWidth(), 0.001, '«COMPROBANTE» cabe en la columna A');
        self::assertSame(19.5, $hoja->getRowDimension(27)->getRowHeight(), 'filas de firmas más altas');
        foreach (['A23:B23', 'C23:K23', 'A24:K24', 'A25:K25', 'A26:K26', 'A27:C27', 'A28:C29', 'D28:E30', 'B30:C30', 'H30:I30', 'A31:K31', 'A33:K33'] as $rango) {
            self::assertArrayHasKey($rango, $hoja->getMergeCells(), "{$rango} combinada como en el oficial");
        }
        self::assertSame('Observaciones:', $hoja->getCell('A23')->getValue());
        self::assertSame('RESP. QUE ENTREGA', $hoja->getCell('A27')->getValue());
        self::assertSame('43000111', $hoja->getCell('B30')->getValue(), 'la cédula del rector va en su firma');
        self::assertStringStartsWith('Resolución número', (string) $hoja->getCell('A33')->getValue());
        self::assertSame('medium', $hoja->getStyle('K31')->getBorders()->getRight()->getBorderStyle(), 'borde medio en toda la tabla');
    }

    public function testLasImagenesVanEnSuLugarYElTextoLegalSinDeformarse(): void
    {
        [$hoja] = self::hojas(3);
        $imagenes = [];
        foreach ($hoja->getDrawingCollection() as $dibujo) {
            $imagenes[$dibujo->getCoordinates()] = [$dibujo->getWidth(), $dibujo->getHeight()];
        }

        self::assertSame([154, 58], $imagenes['J2'] ?? null, 'el logo como en el formato oficial');
        self::assertArrayHasKey('A35', $imagenes, 'el texto legal en la cara 2');
        [$ancho, $alto] = $imagenes['A35'];
        self::assertEqualsWithDelta(756 / 577, $ancho / $alto, 0.01, 'el texto legal conserva su proporción');
        self::assertLessThanOrEqual(705, $alto, 'cabe en la cara 2 debajo de la resolución, aun a escala 100 %');
        self::assertGreaterThan(650, $alto, 'y ocupa casi toda la cara');
    }

    public function testLasObservacionesSeRepartenEnSusRenglonesSinPerderNada(): void
    {
        self::assertSame(['Bienes en mal estado'], ReporteService::renglonesDeObservaciones('  Bienes en   mal estado '));
        self::assertSame([''], ReporteService::renglonesDeObservaciones(''));

        $largo = trim(str_repeat('palabra ', 80));
        $renglones = ReporteService::renglonesDeObservaciones($largo);
        self::assertCount(4, $renglones, 'C23 y los tres renglones de abajo');
        self::assertLessThanOrEqual(100, mb_strlen($renglones[0]));
        self::assertLessThanOrEqual(125, mb_strlen($renglones[1]));
        self::assertSame($largo, implode(' ', $renglones), 'no se pierde ninguna palabra');
    }

    /** @return list<Worksheet> las hojas del comprobante de un lote de traslado con $bienes bienes */
    private static function hojas(int $bienes): array
    {
        $lote = ['id' => 9, 'tipo' => 'traslado', 'fecha' => '2026-12-02', 'institucion_nombre' => 'I.E. de prueba', 'observaciones' => 'Bienes en mal estado',
            'destino_texto' => null, 'recibe_nombre' => 'María Pérez', 'recibe_dependencia' => 'I.E. San José', 'recibe_documento' => '43123456'];
        $lista = array_map(static fn (int $i): array => ['codigo_identificacion' => "PW-{$i}", 'lote' => null, 'descripcion' => "SILLA {$i}", 'marca' => null,
            'valor' => 1000, 'categoria_id' => 1, 'categoria_nombre' => 'Muebles', 'fecha_reintegro' => '2026-12-02', 'destino_texto' => 'X',
            'observaciones' => null, 'espacio_origen_nombre' => null], range(1, $bienes));

        return ReporteService::comprobanteReintegroLote($lote, $lista, ['nombres' => 'Ana', 'apellidos' => 'Gómez', 'documento' => '43000111'])->getAllSheets();
    }
}

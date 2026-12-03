<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ErrorGuiado;
use App\Models\Bien;
use App\Services\RenglonDePlaca;
use App\Services\ReporteService;
use App\Services\TrasladoService;
use PHPUnit\Framework\TestCase;

/**
 * Traslado a otra entidad: el estado «Trasladado», quién recibe y el comprobante FO-ADMI-009
 * marcado en TRASLADO (el de reintegro no cambia).
 */
final class TrasladosTest extends TestCase
{
    public function testTrasladadoEsUnaSalidaQueSoloVuelveAActivo(): void
    {
        self::assertContains('trasladado', Bien::TRANSICIONES['activo']);
        self::assertContains('trasladado', Bien::TRANSICIONES['en_reparacion']);
        self::assertSame(['activo'], Bien::TRANSICIONES['trasladado'], 'un trasladado solo vuelve con Reactivar');
        self::assertContains('trasladado', Bien::ESTADOS_SALIDA);
        self::assertContains('trasladado', Bien::ESTADOS_FUERA_DE_CIRCULACION);
        self::assertSame('Trasladado', Bien::etiquetaEstado('trasladado'));
    }

    public function testLaReglaDelTrasladoEsLaDelReintegroConSusPalabras(): void
    {
        $bien = ['estado' => 'activo', 'categoria_id' => 3, 'categoria_nombre' => 'Muebles'];

        self::assertNull(Bien::guiaNoReintegrable($bien, true, 'traslado'));
        $sinAsignacion = Bien::guiaNoReintegrable($bien, false, 'traslado');
        self::assertNotNull($sinAsignacion);
        self::assertStringContainsString('trasládalo', $sinAsignacion['queHacer']);
        self::assertStringContainsString('no admiten traslado', (string) Bien::guiaNoReintegrable(['categoria_nombre' => 'Sin cartera'] + $bien, true, 'traslado')['motivo']);
        self::assertNotNull(Bien::guiaNoReintegrable(['estado' => 'trasladado'] + $bien, true), 'un trasladado no se reintegra ni se traslada otra vez');
    }

    public function testQuienRecibeEsObligatorioYTieneTope(): void
    {
        $receptor = TrasladoService::receptorValido(['nombre' => '  María   Pérez ', 'dependencia' => 'I.E. San José', 'documento' => '43123456']);
        self::assertSame(['nombre' => 'María Pérez', 'dependencia' => 'I.E. San José', 'documento' => '43123456'], $receptor);
        self::assertSame('I.E. San José — María Pérez', TrasladoService::destinoTexto($receptor));

        foreach (['nombre' => 'recibe_nombre', 'dependencia' => 'recibe_dependencia', 'documento' => 'recibe_documento'] as $clave => $campo) {
            try {
                TrasladoService::receptorValido([$clave => ''] + $receptor);
                self::fail("Sin {$clave} debía rechazarse");
            } catch (ErrorGuiado $e) {
                self::assertArrayHasKey($campo, $e->campos, 'el aviso marca el campo que falta');
            }
        }

        $this->expectException(ErrorGuiado::class);
        TrasladoService::receptorValido(['documento' => str_repeat('9', TrasladoService::LARGO_DOCUMENTO + 1)] + $receptor);
    }

    public function testSoloSeUnificanLotesDelMismoReceptor(): void
    {
        $maria = ['nombre' => 'María Pérez Gómez', 'dependencia' => 'I.E. San José', 'documento' => '43123456'];

        self::assertTrue(\App\Services\LoteReintegroService::mismoReceptor($maria,
            ['nombre' => '  maría   pérez gómez ', 'dependencia' => 'I.E. SAN JOSÉ', 'documento' => '43123456']), 'mayúsculas y espacios de más no cuentan');
        self::assertFalse(\App\Services\LoteReintegroService::mismoReceptor($maria, ['documento' => '43123457'] + $maria), 'otro documento');
        self::assertFalse(\App\Services\LoteReintegroService::mismoReceptor($maria, ['dependencia' => 'Secretaría de Educación'] + $maria), 'otra dependencia');
        self::assertFalse(\App\Services\LoteReintegroService::mismoReceptor($maria, ['nombre' => 'Juan Gómez'] + $maria), 'otra persona');
    }

    public function testElRenglonDeLaPlacaTomaElEstadoDeLaUltimaSalida(): void
    {
        self::assertSame('trasladado', RenglonDePlaca::estadoQueCorresponde('activo', 0, 10, false, 'trasladado'), 'se trasladaron todas');
        self::assertSame('activo', RenglonDePlaca::estadoQueCorresponde('trasladado', 1, 9, false), 'se reactivó una: vuelve a Activo');
        self::assertSame('trasladado', RenglonDePlaca::estadoQueCorresponde('trasladado', 1, 9, true), 'lo trasladó el usuario aparte');

        // Un lote de reintegro que pasa a traslado: el renglón que ya había salido con sus unidades lo sigue.
        self::assertSame('trasladado', RenglonDePlaca::estadoQueCorresponde('reintegrado', 0, 10, false, 'trasladado'));
        self::assertSame('reintegrado', RenglonDePlaca::estadoQueCorresponde('trasladado', 0, 10, false, 'reintegrado'));
        self::assertSame('reintegrado', RenglonDePlaca::estadoQueCorresponde('reintegrado', 0, 10, true, 'trasladado'), 'reintegrado aparte: no cambia solo');
        self::assertSame('reintegrado', RenglonDePlaca::estadoQueCorresponde('reintegrado', 0, 0, false, 'trasladado'), 'sin salidas de sus unidades: no cambia');
    }

    public function testComprobanteDeTrasladoMarcaTrasladoYQuienRecibe(): void
    {
        $hoja = ReporteService::comprobanteReintegroLote($this->lote('traslado'), [$this->bien()], $this->rector())->getSheet(0);

        self::assertSame('X', $hoja->getCell('E6')->getValue(), 'X en TRASLADO');
        self::assertContains($hoja->getCell('G6')->getValue(), [null, ''], 'REINTEGRO sin marcar');
        self::assertSame('María Pérez', $hoja->getCell('A12')->getValue());
        self::assertSame('I.E. San José', $hoja->getCell('D12')->getValue());
        self::assertSame('43123456', $hoja->getCell('H12')->getValue());
        self::assertSame('43123456', $hoja->getCell('H30')->getValue(), 'la cédula de quien recibe va en su firma');
        self::assertSame('PW-1', $hoja->getCell('A15')->getValue());
    }

    public function testComprobanteDeReintegroNoCambia(): void
    {
        $hoja = ReporteService::comprobanteReintegroLote($this->lote('reintegro'), [$this->bien()], $this->rector())->getSheet(0);

        self::assertSame('X', $hoja->getCell('G6')->getValue(), 'X en REINTEGRO');
        self::assertContains($hoja->getCell('E6')->getValue(), [null, '']);
        self::assertSame('BODEGA DE REINTEGRO', $hoja->getCell('A12')->getValue());
        self::assertContains($hoja->getCell('H30')->getValue(), [null, '']);
    }

    /** @return array<string, mixed> */
    private function lote(string $tipo): array
    {
        return ['id' => 7, 'tipo' => $tipo, 'fecha' => '2026-11-30', 'institucion_nombre' => 'I.E. de prueba', 'observaciones' => null,
            'destino_texto' => null, 'recibe_nombre' => $tipo === 'traslado' ? 'María Pérez' : null,
            'recibe_dependencia' => $tipo === 'traslado' ? 'I.E. San José' : null, 'recibe_documento' => $tipo === 'traslado' ? '43123456' : null];
    }

    /** @return array<string, mixed> */
    private function bien(): array
    {
        return ['codigo_identificacion' => 'PW-1', 'lote' => null, 'descripcion' => 'COMPUTADOR PORTÁTIL', 'marca' => 'Lenovo', 'valor' => 1500000,
            'categoria_id' => 2, 'categoria_nombre' => 'Tecnología', 'fecha_reintegro' => '2026-11-30', 'destino_texto' => 'I.E. San José — María Pérez',
            'observaciones' => null, 'espacio_origen_nombre' => 'SIS - Sala de sistemas'];
    }

    /** @return array<string, mixed> */
    private function rector(): array
    {
        return ['nombres' => 'Ana', 'apellidos' => 'Gómez', 'documento' => '1000000'];
    }
}

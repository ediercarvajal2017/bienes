<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Bien;
use PHPUnit\Framework\TestCase;

/**
 * Un bien «Sin cartera» no está en la cartera de la Alcaldía: sale solo por baja. Uno que ya
 * salió (reintegrado o trasladado) no pasa a «Sin cartera» sin reactivarse antes.
 */
final class SinCarteraSaleSoloPorBajaTest extends TestCase
{
    private const SIN_CARTERA = 'Sin cartera';

    public function testUnBienQueYaSalioNoPasaASinCartera(): void
    {
        foreach (['reintegrado' => 'Reintegrado', 'trasladado' => 'Trasladado'] as $estado => $etiqueta) {
            $guia = Bien::guiaNoPasaASinCartera(['estado' => $estado, 'categoria_nombre' => 'Muebles'], self::SIN_CARTERA);
            self::assertNotNull($guia, "un bien {$estado} no pasa a Sin cartera");
            self::assertStringContainsString("«{$etiqueta}»", $guia['motivo']);
            self::assertStringContainsString('sale solo por baja', $guia['motivo']);
            self::assertStringContainsString('Reactivar', $guia['queHacer']);
        }
    }

    public function testReactivandoloEnElMismoGuardadoSiPuede(): void
    {
        self::assertNull(Bien::guiaNoPasaASinCartera(['estado' => 'reintegrado', 'categoria_nombre' => 'Muebles'], self::SIN_CARTERA, true));
    }

    public function testLosDemasCasosNoSeBloquean(): void
    {
        $reintegrado = ['estado' => 'reintegrado', 'categoria_nombre' => 'Muebles'];

        self::assertNull(Bien::guiaNoPasaASinCartera(['estado' => 'activo'] + $reintegrado, self::SIN_CARTERA), 'un bien activo sí pasa');
        self::assertNull(Bien::guiaNoPasaASinCartera(['estado' => 'en_reparacion'] + $reintegrado, self::SIN_CARTERA), 'uno en reparación también');
        self::assertNull(Bien::guiaNoPasaASinCartera($reintegrado, 'Tecnología'), 'otra categoría no es «Sin cartera»');
        self::assertNull(Bien::guiaNoPasaASinCartera($reintegrado, null), 'sin categoría');
        self::assertNull(Bien::guiaNoPasaASinCartera(['categoria_nombre' => self::SIN_CARTERA] + $reintegrado, self::SIN_CARTERA),
            'si ya estaba en «Sin cartera», guardar otros datos no se bloquea');
    }

    public function testLaMigracionDeCorreccionEsIdempotenteYNoTocaLotesEntregados(): void
    {
        $sql = (string) file_get_contents(__DIR__ . '/../../database/migrations/042_sin_cartera_sale_por_baja.sql');

        self::assertStringContainsString("WHERE b.estado IN ('reintegrado', 'trasladado')", $sql, 'solo los que figuran como salidos');
        self::assertStringContainsString("c.nombre = 'Sin cartera'", $sql);
        self::assertSame(2, preg_match_all("/WHERE l\\.estado = 'pendiente'\\s+AND NOT EXISTS/", $sql),
            'solo se audita y elimina el lote PENDIENTE que quedó vacío');
        self::assertMatchesRegularExpression("/JOIN lotes_reintegro l ON l.id = m.lote_reintegro_id AND l.estado = 'pendiente'\\s+SET m.lote_reintegro_id = NULL/", $sql,
            'sale solo de los lotes sin entregar');
        self::assertStringNotContainsString('DELETE FROM movimientos', $sql, 'el reintegro sigue en el historial');
    }
}

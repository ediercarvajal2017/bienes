<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Helpers\BorradosAutorizados;
use PHPUnit\Framework\TestCase;

/**
 * La prueba de humo del despliegue acepta que una tabla baje de filas solo si una migración
 * aplicada en ESE despliegue lo declara («-- humo-puede-borrar: tabla»), más las tablas que
 * se borran en cascada con ella. Cualquier otra baja sigue deteniendo el despliegue.
 */
final class BorradosAutorizadosTest extends TestCase
{
    private const CASCADAS = ['lotes_reintegro' => ['lotes_reintegro_unificaciones'], 'bienes' => ['asignaciones']];

    public function testLeeLaDeclaracionDelEncabezado(): void
    {
        $sql = "-- Corrección de datos\r\n--\r\n-- humo-puede-borrar: lotes_reintegro, notas\r\n--   HUMO-PUEDE-BORRAR:  cargos\r\nDELETE l FROM lotes_reintegro l;\r\n";

        self::assertSame(['lotes_reintegro', 'notas', 'cargos'], BorradosAutorizados::declaradas($sql));
        self::assertSame([], BorradosAutorizados::declaradas("-- borra lotes_reintegro\nDELETE FROM lotes_reintegro;"), 'mencionarla no la autoriza');
        self::assertSame([], BorradosAutorizados::declaradas("-- humo-puede-borrar: bienes; DROP TABLE x\n"), 'una línea mal escrita no autoriza nada');
        self::assertSame([], BorradosAutorizados::declaradas("-- humo-puede-borrar: todas las tablas que haga falta.\n"));
    }

    public function testSoloAutorizaLasMigracionesDeEsteDespliegueYSusCascadas(): void
    {
        $archivos = [
            '042_correccion.sql' => "-- humo-puede-borrar: lotes_reintegro\nDELETE l FROM lotes_reintegro l;",
            '043_columnas.sql' => 'ALTER TABLE bienes ADD COLUMN x INT;',
        ];
        $leer = static fn (string $m): ?string => $archivos[$m] ?? null;

        $permitidas = BorradosAutorizados::permitidas(['042_correccion.sql', '043_columnas.sql'], $leer, self::CASCADAS);
        self::assertSame(['lotes_reintegro', 'lotes_reintegro_unificaciones'], array_keys($permitidas));
        self::assertSame('autorizado por 042_correccion.sql', $permitidas['lotes_reintegro']);
        self::assertSame('borrado en cascada con lotes_reintegro (042_correccion.sql)', $permitidas['lotes_reintegro_unificaciones']);

        self::assertSame([], BorradosAutorizados::permitidas(['043_columnas.sql'], $leer, self::CASCADAS), 'la 042 ya estaba aplicada: no autoriza nada');
        self::assertSame([], BorradosAutorizados::permitidas(['099_no_existe.sql'], $leer, self::CASCADAS));
    }

    public function testLasCascadasEnCadenaSeSiguenSinCiclosInfinitos(): void
    {
        $leer = static fn (): string => '-- humo-puede-borrar: a';
        $cascadas = ['a' => ['b'], 'b' => ['c', 'a'], 'c' => ['b']];

        self::assertSame(['a', 'b', 'c'], array_keys(BorradosAutorizados::permitidas(['050.sql'], $leer, $cascadas)));
    }

    public function testTodaMigracionQueBorraFilasLoDeclara(): void
    {
        self::assertSame(['lotes_reintegro', 'notas'], BorradosAutorizados::borradasEn("DELETE l FROM lotes_reintegro l\n JOIN x;\nDELETE FROM `notas` WHERE 0;"));

        foreach (glob(__DIR__ . '/../../database/migrations/*.sql') ?: [] as $ruta) {
            $sql = (string) file_get_contents($ruta);
            $faltan = array_diff(BorradosAutorizados::borradasEn($sql), BorradosAutorizados::declaradas($sql));
            self::assertSame([], array_values($faltan), basename($ruta) . ' borra filas sin declararlo («-- humo-puede-borrar: tabla»)');
        }
    }
}

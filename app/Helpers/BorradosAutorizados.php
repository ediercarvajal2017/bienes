<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * Borrados autorizados para la prueba de humo del despliegue (database/herramientas/humo.php).
 *
 * La prueba de humo falla si una tabla queda con menos filas que antes de migrar, para
 * detectar pérdidas de datos. Una migración de corrección que borra filas a propósito
 * (autorizada por el usuario) lo declara en su encabezado, una línea por migración:
 *
 *   -- humo-puede-borrar: lotes_reintegro
 *
 * Esas tablas pueden bajar, pero solo si esa migración se aplicó en ESTE despliegue (una
 * declaración vieja no autoriza nada después). También pueden bajar las tablas que se borran
 * en cascada con ellas (ON DELETE CASCADE): borrar un lote borra su registro de unificación.
 * Cualquier otra tabla con menos filas sigue deteniendo el despliegue.
 */
final class BorradosAutorizados
{
    private const PATRON_DECLARACION = '/^[ \t]*--[ \t]*humo-puede-borrar:[ \t]*(.+?)[ \t]*\r?$/mi';

    /**
     * Tablas que una migración declara que puede borrar.
     *
     * @return list<string>
     */
    public static function declaradas(string $sql): array
    {
        if (preg_match_all(self::PATRON_DECLARACION, $sql, $coincidencias) === 0) {
            return [];
        }

        // Solo nombres de tabla separados por comas o espacios: una línea con cualquier otra
        // cosa (un «;», una frase) no autoriza nada.
        $tablas = [];
        foreach ($coincidencias[1] as $linea) {
            if (preg_match('/^\w+(?:[\s,]+\w+)*$/', $linea) === 1) {
                $tablas = [...$tablas, ...(preg_split('/[\s,]+/', $linea, -1, PREG_SPLIT_NO_EMPTY) ?: [])];
            }
        }

        return array_values(array_unique($tablas));
    }

    /**
     * Tablas que una migración borra con DELETE (para comprobar que las declaró).
     *
     * @return list<string>
     */
    public static function borradasEn(string $sql): array
    {
        preg_match_all('/^[ \t]*DELETE[ \t]+(?:\w+[ \t]+)?FROM[ \t]+`?(\w+)`?/mi', $sql, $coincidencias);

        return array_values(array_unique($coincidencias[1]));
    }

    /**
     * Qué tablas pueden tener menos filas en este despliegue, y por qué.
     *
     * @param list<string> $migracionesNuevas archivos de migración aplicados en ESTE despliegue
     * @param callable(string): ?string $leer contenido de una migración por su nombre (null si no está)
     * @param array<string, list<string>> $cascadas tabla => tablas que se borran en cascada con ella
     * @return array<string, string> tabla => motivo, para el informe
     */
    public static function permitidas(array $migracionesNuevas, callable $leer, array $cascadas): array
    {
        $permitidas = [];
        foreach ($migracionesNuevas as $migracion) {
            foreach (self::declaradas((string) $leer($migracion)) as $tabla) {
                $permitidas[$tabla] ??= "autorizado por {$migracion}";
                $porRevisar = [$tabla];
                while ($porRevisar !== []) {
                    $padre = array_shift($porRevisar);
                    foreach ($cascadas[$padre] ?? [] as $hija) {
                        if (!isset($permitidas[$hija])) {
                            $permitidas[$hija] = "borrado en cascada con {$padre} ({$migracion})";
                            $porRevisar[] = $hija;
                        }
                    }
                }
            }
        }

        return $permitidas;
    }
}

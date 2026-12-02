<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Helpers\Paginador;

final class LoteReintegro
{
    /**
     * Estados del lote (migración 039):
     *  - pendiente:   todavía no se ha entregado a la Alcaldía (estado inicial).
     *  - reintegrado: el usuario confirmó la entrega; queda bloqueado.
     *  - unificado:   sus bienes pasaron a lotes nuevos (uno por categoría).
     */
    public const ESTADOS = [
        'pendiente' => 'Pendiente',
        'reintegrado' => 'Reintegrado',
        'unificado' => 'Unificado',
    ];

    /**
     * Tipo de lote (migración 041): el comprobante FO-ADMI-009 se marca en REINTEGRO (lo
     * recibe la bodega de reintegro) o en TRASLADO (lo recibe quien se escribió en el
     * traslado: recibe_nombre, recibe_dependencia, recibe_documento). El estado
     * 'reintegrado' de un lote de traslado se muestra como «Entregado».
     */
    public const TIPOS = ['reintegro', 'traslado'];

    /** Valor del filtro de categoría para los bienes que no tienen ninguna. */
    public const FILTRO_SIN_CATEGORIA = 'sin-categoria';
    public const NOMBRE_SIN_CATEGORIA = 'Sin categoría';

    /**
     * @param array{institucion_id: int, fecha: string, destino_texto: ?string, observaciones: ?string, registrado_por: ?int,
     *     tipo?: string, recibe_nombre?: ?string, recibe_dependencia?: ?string, recibe_documento?: ?string} $datos
     */
    public static function create(array $datos): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO lotes_reintegro (institucion_id, tipo, fecha, destino_texto, observaciones, recibe_nombre, recibe_dependencia, recibe_documento, registrado_por)
             VALUES (:institucion_id, :tipo, :fecha, :destino_texto, :observaciones, :recibe_nombre, :recibe_dependencia, :recibe_documento, :registrado_por)'
        );
        $stmt->execute($datos + ['tipo' => 'reintegro', 'recibe_nombre' => null, 'recibe_dependencia' => null, 'recibe_documento' => null]);

        return (int) Database::connection()->lastInsertId();
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT l.*, i.nombre AS institucion_nombre,
                    u.nombres AS registrado_por_nombres, u.apellidos AS registrado_por_apellidos,
                    CONCAT(ur.nombres, " ", ur.apellidos) AS reintegrado_por_nombre,
                    CONCAT(uu.nombres, " ", uu.apellidos) AS unificado_por_nombre
             FROM lotes_reintegro l
             JOIN instituciones i ON i.id = l.institucion_id
             JOIN usuarios u ON u.id = l.registrado_por
             LEFT JOIN usuarios ur ON ur.id = l.reintegrado_por
             LEFT JOIN usuarios uu ON uu.id = l.unificado_por
             WHERE l.id = ?'
        );
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /** Columnas por las que se puede ordenar el listado (clic en el título): ver \App\Helpers\OrdenListado. */
    public const ORDENES = [
        'lote' => ['l.id'],
        'fecha' => ['l.fecha'],
        'bienes' => ['total_bienes'],
        'estado' => ['l.estado'],
    ];

    /**
     * @param array{tipo?: string, estado?: ?string, categoria?: ?string, desde?: ?string, hasta?: ?string} $filtros
     *        tipo: 'reintegro' (por defecto) o 'traslado'; estado null = todos;
     *        categoria = nombre exacto o FILTRO_SIN_CATEGORIA; desde/hasta (Y-m-d) sobre la fecha del lote.
     */
    public static function listar(?int $institucionId = null, int $pagina = 1, int $porPagina = 50, array $filtros = [], ?string $orden = null, string $dir = 'asc'): array
    {
        [$whereSql, $params] = self::condiciones($institucionId, $filtros);

        // Lo que más importa en cada vista: los pendientes del más viejo al más nuevo (lo
        // primero que hay que entregar); los reintegrados por fecha de entrega reciente.
        $porDefecto = match ($filtros['estado'] ?? null) {
            'pendiente' => 'l.fecha ASC, l.id ASC',
            'reintegrado' => 'l.reintegrado_fecha DESC, l.id DESC',
            default => 'l.fecha DESC, l.id DESC',
        };

        $sql = 'SELECT l.*, i.nombre AS institucion_nombre,
                       u.nombres AS registrado_por_nombres, u.apellidos AS registrado_por_apellidos,
                       -- El renglón de la cartera de una placa (bien sin lote con el código de sus
                       -- unidades) no suma si sus unidades están en el mismo lote: 8 sillas son 8,
                       -- no 9 (igual que ReporteService::renglonesPorPlaca).
                       SUM(CASE WHEN m.id IS NULL THEN 0
                                WHEN b.lote IS NULL AND EXISTS (
                                    SELECT 1 FROM movimientos mu JOIN bienes u ON u.id = mu.bien_id
                                    WHERE mu.lote_reintegro_id = l.id AND u.institucion_id = b.institucion_id
                                      AND u.lote = b.codigo_identificacion) THEN 0
                                ELSE 1 END) AS total_bienes,
                       GROUP_CONCAT(DISTINCT CASE WHEN m.id IS NULL THEN NULL ELSE COALESCE(c.nombre, ?) END
                                    ORDER BY c.nombre SEPARATOR "|") AS categorias,
                       MIN(m.fecha) AS reintegro_desde, MAX(m.fecha) AS reintegro_hasta,
                       (SELECT GROUP_CONCAT(lu.lote_destino_id ORDER BY lu.lote_destino_id)
                          FROM lotes_reintegro_unificaciones lu WHERE lu.lote_origen_id = l.id) AS lotes_destino,
                       (SELECT GROUP_CONCAT(lu.lote_origen_id ORDER BY lu.lote_origen_id)
                          FROM lotes_reintegro_unificaciones lu WHERE lu.lote_destino_id = l.id) AS lotes_origen
                FROM lotes_reintegro l
                JOIN instituciones i ON i.id = l.institucion_id
                JOIN usuarios u ON u.id = l.registrado_por
                LEFT JOIN movimientos m ON m.lote_reintegro_id = l.id
                LEFT JOIN bienes b ON b.id = m.bien_id
                LEFT JOIN categorias_bienes c ON c.id = b.categoria_id'
               . $whereSql
               . ' GROUP BY l.id' . \App\Helpers\OrdenListado::sql(self::ORDENES, $orden, $dir, $porDefecto, 'l.id') . Paginador::limitSql($pagina, $porPagina);

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute([self::NOMBRE_SIN_CATEGORIA, ...$params]);

        return $stmt->fetchAll();
    }

    /** @param array{tipo?: string, estado?: ?string, categoria?: ?string, desde?: ?string, hasta?: ?string} $filtros */
    public static function contarListado(?int $institucionId = null, array $filtros = []): int
    {
        [$whereSql, $params] = self::condiciones($institucionId, $filtros);

        $stmt = Database::connection()->prepare('SELECT COUNT(*) FROM lotes_reintegro l' . $whereSql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Cuántos lotes hay en cada estado (para las pestañas), con los mismos filtros de
     * categoría y fechas que la lista.
     *
     * @param array{tipo?: string, categoria?: ?string, desde?: ?string, hasta?: ?string} $filtros
     * @return array<string, int>
     */
    public static function contarPorEstado(?int $institucionId = null, array $filtros = []): array
    {
        [$whereSql, $params] = self::condiciones($institucionId, ['estado' => null] + $filtros);

        $stmt = Database::connection()->prepare('SELECT l.estado, COUNT(*) FROM lotes_reintegro l' . $whereSql . ' GROUP BY l.estado');
        $stmt->execute($params);

        $conteos = array_fill_keys(array_keys(self::ESTADOS), 0);
        foreach ($stmt->fetchAll(\PDO::FETCH_KEY_PAIR) as $estado => $cantidad) {
            $conteos[$estado] = (int) $cantidad;
        }

        return $conteos;
    }

    /** Lotes que todavía no se han entregado (contador del menú), de reintegro o de traslado. */
    public static function contarPendientes(?int $institucionId = null, string $tipo = 'reintegro'): int
    {
        return self::contarListado($institucionId, ['tipo' => $tipo, 'estado' => 'pendiente']);
    }

    /**
     * Categorías que aparecen en los lotes (opciones del filtro): nombres, más
     * NOMBRE_SIN_CATEGORIA si hay bienes sin categoría.
     *
     * @return list<string>
     */
    public static function categoriasUsadas(?int $institucionId = null, string $tipo = 'reintegro'): array
    {
        $sql = 'SELECT DISTINCT COALESCE(c.nombre, ?) AS nombre
                FROM lotes_reintegro l
                JOIN movimientos m ON m.lote_reintegro_id = l.id
                JOIN bienes b ON b.id = m.bien_id
                LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
                WHERE l.tipo = ?';
        $params = [self::NOMBRE_SIN_CATEGORIA, in_array($tipo, self::TIPOS, true) ? $tipo : 'reintegro'];
        if ($institucionId !== null) {
            $sql .= ' AND l.institucion_id = ?';
            $params[] = $institucionId;
        }

        $stmt = Database::connection()->prepare($sql . ' ORDER BY nombre');
        $stmt->execute($params);

        return array_values(array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    /**
     * @param array{tipo?: string, estado?: ?string, categoria?: ?string, desde?: ?string, hasta?: ?string} $filtros
     * @return array{0: string, 1: list<mixed>}
     */
    private static function condiciones(?int $institucionId, array $filtros): array
    {
        // Las pantallas de reintegro y de traslado no se mezclan: sin tipo, los de reintegro.
        $condiciones = ['l.tipo = ?'];
        $params = [in_array($filtros['tipo'] ?? null, self::TIPOS, true) ? $filtros['tipo'] : 'reintegro'];

        if ($institucionId !== null) {
            $condiciones[] = 'l.institucion_id = ?';
            $params[] = $institucionId;
        }
        if (!empty($filtros['estado']) && isset(self::ESTADOS[$filtros['estado']])) {
            $condiciones[] = 'l.estado = ?';
            $params[] = $filtros['estado'];
        }
        if (!empty($filtros['desde'])) {
            $condiciones[] = 'l.fecha >= ?';
            $params[] = $filtros['desde'];
        }
        if (!empty($filtros['hasta'])) {
            $condiciones[] = 'l.fecha <= ?';
            $params[] = $filtros['hasta'];
        }
        if (!empty($filtros['categoria'])) {
            // Un lote "tiene" la categoría si al menos uno de sus bienes es de ella (los
            // lotes viejos pueden mezclar varias).
            if ($filtros['categoria'] === self::FILTRO_SIN_CATEGORIA) {
                $condiciones[] = 'EXISTS (SELECT 1 FROM movimientos mf JOIN bienes bf ON bf.id = mf.bien_id
                                          WHERE mf.lote_reintegro_id = l.id AND bf.categoria_id IS NULL)';
            } else {
                $condiciones[] = 'EXISTS (SELECT 1 FROM movimientos mf JOIN bienes bf ON bf.id = mf.bien_id
                                          JOIN categorias_bienes cf ON cf.id = bf.categoria_id
                                          WHERE mf.lote_reintegro_id = l.id AND cf.nombre = ?)';
                $params[] = $filtros['categoria'];
            }
        }

        return [' WHERE ' . implode(' AND ', $condiciones), $params];
    }

    /**
     * Lee y BLOQUEA (FOR UPDATE) los lotes indicados, para cambiarles el estado sin que
     * otra petición los toque a la vez. Debe llamarse dentro de una transacción.
     *
     * @param list<int> $ids
     */
    public static function bloquear(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare(
            "SELECT * FROM lotes_reintegro WHERE id IN ({$marcadores}) ORDER BY id FOR UPDATE"
        );
        $stmt->execute($ids);

        return $stmt->fetchAll();
    }

    /**
     * Los lotes indicados, sin bloquearlos (para la vista previa de una unificación).
     *
     * @param list<int> $ids
     */
    public static function buscarVarios(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare("SELECT * FROM lotes_reintegro WHERE id IN ({$marcadores}) ORDER BY id");
        $stmt->execute($ids);

        return $stmt->fetchAll();
    }

    /**
     * Movimientos de reintegro (o de traslado a otra entidad, con $tipoMovimiento =
     * 'traslado_externo') de los lotes indicados, con la categoría de su bien (para
     * repartirlos por categoría al unificar).
     *
     * @param list<int> $ids
     */
    public static function movimientosDeLotes(array $ids, string $tipoMovimiento = 'reintegro'): array
    {
        if ($ids === []) {
            return [];
        }

        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare(
            "SELECT m.id, m.lote_reintegro_id, b.categoria_id, c.nombre AS categoria_nombre
             FROM movimientos m
             JOIN bienes b ON b.id = m.bien_id
             LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
             WHERE m.tipo = ? AND m.lote_reintegro_id IN ({$marcadores})
             ORDER BY m.id"
        );
        $stmt->execute([$tipoMovimiento === 'traslado_externo' ? 'traslado_externo' : 'reintegro', ...$ids]);

        return $stmt->fetchAll();
    }

    /**
     * Pasa a 'unificado' solo los lotes que siguen 'pendiente' y devuelve cuántos cambió.
     *
     * @param list<int> $ids
     */
    public static function marcarUnificados(array $ids, int $usuarioId): int
    {
        if ($ids === []) {
            return 0;
        }

        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare(
            "UPDATE lotes_reintegro SET estado = 'unificado', unificado_por = ?, unificado_en = NOW()
             WHERE id IN ({$marcadores}) AND estado = 'pendiente'"
        );
        $stmt->execute([$usuarioId, ...$ids]);

        return $stmt->rowCount();
    }

    /** Lotes de los que salió este lote (si nació de una unificación). */
    public static function origenesDe(int $loteId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT l.id, l.fecha, l.tipo FROM lotes_reintegro_unificaciones u
             JOIN lotes_reintegro l ON l.id = u.lote_origen_id
             WHERE u.lote_destino_id = ? ORDER BY l.id'
        );
        $stmt->execute([$loteId]);

        return $stmt->fetchAll();
    }

    /** Lotes nuevos a los que pasaron los bienes de este lote (si se unificó), con su categoría. */
    public static function destinosDe(int $loteId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT l.id, l.fecha, l.estado, l.tipo,
                    (SELECT GROUP_CONCAT(DISTINCT COALESCE(c.nombre, ?) ORDER BY c.nombre SEPARATOR ", ")
                       FROM movimientos m JOIN bienes b ON b.id = m.bien_id
                       LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
                      WHERE m.lote_reintegro_id = l.id) AS categorias
             FROM lotes_reintegro_unificaciones u
             JOIN lotes_reintegro l ON l.id = u.lote_destino_id
             WHERE u.lote_origen_id = ? ORDER BY l.id'
        );
        $stmt->execute([self::NOMBRE_SIN_CATEGORIA, $loteId]);

        return $stmt->fetchAll();
    }

    /**
     * Pasa a 'reintegrado' solo los lotes que siguen 'pendiente' y devuelve cuántos
     * cambió; el llamador lo compara con lo pedido.
     *
     * @param list<int> $ids
     */
    public static function marcarReintegrados(array $ids, string $fecha, ?string $nota, int $usuarioId): int
    {
        if ($ids === []) {
            return 0;
        }

        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare(
            "UPDATE lotes_reintegro
             SET estado = 'reintegrado', reintegrado_fecha = ?, reintegrado_nota = ?,
                 reintegrado_por = ?, reintegrado_registrado_en = NOW()
             WHERE id IN ({$marcadores}) AND estado = 'pendiente'"
        );
        $stmt->execute([$fecha, $nota, $usuarioId, ...$ids]);

        return $stmt->rowCount();
    }

    /** Devuelve un lote 'reintegrado' a 'pendiente' (corrección); 1 si lo cambió. */
    public static function reabrir(int $id): int
    {
        $stmt = Database::connection()->prepare(
            "UPDATE lotes_reintegro
             SET estado = 'pendiente', reintegrado_fecha = NULL, reintegrado_nota = NULL,
                 reintegrado_por = NULL, reintegrado_registrado_en = NULL
             WHERE id = ? AND estado = 'reintegrado'"
        );
        $stmt->execute([$id]);

        return $stmt->rowCount();
    }

    /**
     * Asigna al lote solo los movimientos que todavía NO tienen lote, y devuelve cuántos
     * asignó. Antes reasignaba cualquiera: dos solicitudes simultáneas podían mover los
     * mismos reintegros de un lote a otro. El llamador compara el resultado con lo pedido.
     * $tipoMovimiento: 'reintegro' o 'traslado_externo' (lote de traslado).
     */
    public static function asignarMovimientos(int $loteId, array $movimientoIds, string $tipoMovimiento = 'reintegro'): int
    {
        if (empty($movimientoIds)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($movimientoIds), '?'));
        $stmt = Database::connection()->prepare(
            "UPDATE movimientos SET lote_reintegro_id = ?
             WHERE id IN ({$placeholders}) AND tipo = ? AND lote_reintegro_id IS NULL"
        );
        $stmt->execute([$loteId, ...$movimientoIds, $tipoMovimiento === 'traslado_externo' ? 'traslado_externo' : 'reintegro']);

        return $stmt->rowCount();
    }

    /**
     * Pasa movimientos de los lotes de origen al lote nuevo (al unificar). Solo mueve los
     * que siguen en alguno de esos lotes; el llamador compara el resultado con lo pedido.
     *
     * $tipoMovimiento: 'reintegro' o 'traslado_externo' (lotes de traslado).
     *
     * @param list<int> $movimientoIds
     * @param list<int> $lotesOrigen
     */
    public static function moverMovimientos(int $loteDestinoId, array $movimientoIds, array $lotesOrigen, string $tipoMovimiento = 'reintegro'): int
    {
        if ($movimientoIds === [] || $lotesOrigen === []) {
            return 0;
        }

        $marcadoresMovimientos = implode(',', array_fill(0, count($movimientoIds), '?'));
        $marcadoresLotes = implode(',', array_fill(0, count($lotesOrigen), '?'));
        $stmt = Database::connection()->prepare(
            "UPDATE movimientos SET lote_reintegro_id = ?
             WHERE id IN ({$marcadoresMovimientos}) AND tipo = ? AND lote_reintegro_id IN ({$marcadoresLotes})"
        );
        $stmt->execute([$loteDestinoId, ...$movimientoIds, $tipoMovimiento === 'traslado_externo' ? 'traslado_externo' : 'reintegro', ...$lotesOrigen]);

        return $stmt->rowCount();
    }

    /**
     * Anota de qué lotes salió un lote nuevo (al unificar).
     *
     * @param list<int> $lotesOrigen
     */
    public static function registrarOrigenes(int $loteDestinoId, array $lotesOrigen): void
    {
        $stmt = Database::connection()->prepare(
            'INSERT IGNORE INTO lotes_reintegro_unificaciones (lote_origen_id, lote_destino_id) VALUES (?, ?)'
        );
        foreach ($lotesOrigen as $origenId) {
            $stmt->execute([$origenId, $loteDestinoId]);
        }
    }

    /**
     * Bienes del lote que la Alcaldía ya debía descargar de la cartera (App\Services\VerificacionCartera):
     * los que siguen fuera (reintegrados o trasladados) y cuya última salida es la de este lote
     * (uno reactivado, o que salió otra vez en otro lote, ya no le toca a este). Sin el renglón de la cartera de
     * una placa con unidades: cuentan sus unidades, no el renglón.
     *
     * @return list<array{id: int, codigo_identificacion: string, lote: ?string, descripcion: string, fecha_reintegro: string}>
     */
    public static function bienesParaVerificarCartera(int $loteId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT b.id, b.codigo_identificacion, b.lote, b.descripcion, m.fecha AS fecha_reintegro
             FROM movimientos m
             JOIN bienes b ON b.id = m.bien_id
             WHERE m.lote_reintegro_id = ? AND m.tipo IN ("reintegro", "traslado_externo") AND b.estado IN ("reintegrado", "trasladado")
               AND m.id = (SELECT MAX(m2.id) FROM movimientos m2 WHERE m2.bien_id = b.id AND m2.tipo IN ("reintegro", "traslado_externo"))
               AND NOT (b.lote IS NULL AND EXISTS (SELECT 1 FROM bienes u WHERE u.institucion_id = b.institucion_id AND u.lote = b.codigo_identificacion))
             ORDER BY b.codigo_identificacion, b.id'
        );
        $stmt->execute([$loteId]);

        return array_values(array_map(static fn (array $f): array => [
            'id' => (int) $f['id'],
            'codigo_identificacion' => (string) $f['codigo_identificacion'],
            'lote' => $f['lote'] !== null && $f['lote'] !== '' ? (string) $f['lote'] : null,
            'descripcion' => (string) $f['descripcion'],
            'fecha_reintegro' => (string) $f['fecha_reintegro'],
        ], $stmt->fetchAll()));
    }

    /**
     * Al reactivar un bien: sus reintegros que están en lotes todavía sin entregar a la
     * Alcaldía (pendientes) salen de esos lotes, y el lote que queda sin bienes se elimina.
     * Un lote entregado no cambia: su comprobante es lo que se entregó ese día. Va dentro de
     * la transacción del llamador (bloquea los lotes que toca).
     *
     * @return array{retirado_de: list<int>, eliminados: list<int>} ids de los lotes
     */
    public static function retirarBienReactivado(int $bienId): array
    {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            "SELECT m.id, m.lote_reintegro_id FROM movimientos m
             JOIN lotes_reintegro l ON l.id = m.lote_reintegro_id
             WHERE m.bien_id = ? AND m.tipo IN ('reintegro', 'traslado_externo') AND l.estado = 'pendiente'
             ORDER BY m.id"
        );
        $stmt->execute([$bienId]);
        $movimientos = $stmt->fetchAll();
        if ($movimientos === []) {
            return ['retirado_de' => [], 'eliminados' => []];
        }

        $loteIds = array_values(array_unique(array_map(static fn (array $m): int => (int) $m['lote_reintegro_id'], $movimientos)));
        $lotes = [];
        foreach (self::bloquear($loteIds) as $lote) {
            $lotes[(int) $lote['id']] = $lote;
        }

        $retirado = [];
        $quitar = $pdo->prepare("UPDATE movimientos SET lote_reintegro_id = NULL WHERE id = ? AND tipo IN ('reintegro', 'traslado_externo')");
        foreach ($movimientos as $m) {
            $loteId = (int) $m['lote_reintegro_id'];
            if (($lotes[$loteId]['estado'] ?? null) !== 'pendiente') {
                continue; // se entregó o unificó mientras tanto: no se toca
            }
            $quitar->execute([(int) $m['id']]);
            $retirado[$loteId] = true;
        }

        $eliminados = [];
        $contar = $pdo->prepare('SELECT COUNT(*) FROM movimientos WHERE lote_reintegro_id = ?');
        $borrar = $pdo->prepare("DELETE FROM lotes_reintegro WHERE id = ? AND estado = 'pendiente'");
        foreach (array_keys($retirado) as $loteId) {
            $contar->execute([$loteId]);
            if ((int) $contar->fetchColumn() > 0) {
                continue;
            }
            $lote = $lotes[$loteId];
            $origenes = array_map(static fn (array $o): int => (int) $o['id'], self::origenesDe($loteId));
            $borrar->execute([$loteId]);
            $eliminados[] = $loteId;
            Auditoria::registrar(\App\Core\Auth::id(), (int) $lote['institucion_id'], 'eliminar_lote_vacio', 'lote_reintegro', $loteId,
                ['fecha' => $lote['fecha'], 'destino' => $lote['destino_texto'], 'observaciones' => $lote['observaciones'], 'estado' => $lote['estado'],
                    'nacio_de_lotes' => $origenes],
                ['motivo' => "Quedó sin bienes al reactivar el bien #{$bienId}"]);
        }

        return ['retirado_de' => array_keys($retirado), 'eliminados' => $eliminados];
    }

    /**
     * Las salidas de un lote con lo que hace falta para pasarlo a traslado: el bien, su estado
     * y si ese movimiento es todavía su última salida (si se reactivó o volvió a salir, no).
     *
     * @return list<array{movimiento_id: int, bien_id: int, destino_texto: ?string, institucion_id: int, codigo_identificacion: string,
     *     lote: ?string, estado: string, categoria_nombre: ?string, es_ultima_salida: int}>
     */
    public static function salidasDelLote(int $loteId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT m.id AS movimiento_id, m.bien_id, m.destino_texto, b.institucion_id, b.codigo_identificacion, b.lote, b.estado,
                    c.nombre AS categoria_nombre,
                    m.id = (SELECT MAX(m2.id) FROM movimientos m2 WHERE m2.bien_id = m.bien_id AND m2.tipo IN ("reintegro", "traslado_externo")) AS es_ultima_salida
             FROM movimientos m
             JOIN bienes b ON b.id = m.bien_id
             LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
             WHERE m.lote_reintegro_id = ? AND m.tipo = "reintegro"
             ORDER BY b.codigo_identificacion, m.id
             FOR UPDATE'
        );
        $stmt->execute([$loteId]);

        return array_values(array_map(static fn (array $f): array => [
            'movimiento_id' => (int) $f['movimiento_id'],
            'bien_id' => (int) $f['bien_id'],
            'destino_texto' => $f['destino_texto'] !== null ? (string) $f['destino_texto'] : null,
            'institucion_id' => (int) $f['institucion_id'],
            'codigo_identificacion' => (string) $f['codigo_identificacion'],
            'lote' => $f['lote'] !== null && $f['lote'] !== '' ? (string) $f['lote'] : null,
            'estado' => (string) $f['estado'],
            'categoria_nombre' => $f['categoria_nombre'] !== null ? (string) $f['categoria_nombre'] : null,
            'es_ultima_salida' => (int) $f['es_ultima_salida'],
        ], $stmt->fetchAll()));
    }

    /**
     * Un lote de reintegro PENDIENTE pasa a lote de traslado, con quien recibe. Devuelve 1 si
     * lo cambió (el llamador lo compara: otro usuario pudo cambiarlo al mismo tiempo).
     *
     * @param array{nombre: string, dependencia: string, documento: string} $receptor
     */
    public static function cambiarATraslado(int $id, array $receptor): int
    {
        $stmt = Database::connection()->prepare(
            "UPDATE lotes_reintegro SET tipo = 'traslado', recibe_nombre = ?, recibe_dependencia = ?, recibe_documento = ?
             WHERE id = ? AND tipo = 'reintegro' AND estado = 'pendiente'"
        );
        $stmt->execute([$receptor['nombre'], $receptor['dependencia'], $receptor['documento'], $id]);

        return $stmt->rowCount();
    }

    public static function bienesDe(int $loteId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT m.fecha AS fecha_reintegro, m.destino_texto, m.observaciones,
                    b.codigo_identificacion, b.lote, b.descripcion, b.marca, b.valor, b.categoria_id, c.nombre AS categoria_nombre,
                    b.foto_path, CONCAT(eo.codigo, " - ", eo.nombre) AS espacio_origen_nombre
             FROM movimientos m
             JOIN bienes b ON b.id = m.bien_id
             LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
             LEFT JOIN espacios eo ON eo.id = m.espacio_origen_id
             WHERE m.lote_reintegro_id = ?
             ORDER BY c.nombre, b.codigo_identificacion'
        );
        $stmt->execute([$loteId]);

        return $stmt->fetchAll();
    }
}

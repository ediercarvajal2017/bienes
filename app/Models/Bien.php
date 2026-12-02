<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

final class Bien
{
    /**
     * Tope del valor de un bien (10 dígitos): suficiente para cualquier bien real; lo usan el
     * formulario (BienController) y la carga masiva (CargaMasivaService).
     */
    public const VALOR_MAXIMO = 10_000_000_000;

    /**
     * $excluirLotes: no incluye bienes que pertenecen a un lote (bienes.lote no nulo,
     * ver crearLoteIdentico()) — usado por /bienes para no saturar la cartera con
     * decenas de filas casi idénticas (ej. 250 sillas); esas se muestran agrupadas por
     * separado (listarLotes()) y solo aparecen aquí individualmente si el usuario busca
     * algo. El resto de llamadores (reportes, exportaciones, selects) no la pasan y
     * siguen viendo el listado completo como siempre.
     *
     * La misma bandera también excluye los bienes reintegrados y dados de baja de esa
     * vista sin filtrar; siguen apareciendo aquí si el usuario busca algo o filtra por
     * Estado (el filtro dice cuántos hay en cada estado: contarPorEstado()).
     */
    /** Columnas por las que se puede ordenar el listado (?orden=…): ver sqlOrden(). */
    public const ORDENES = ['codigo', 'descripcion', 'categoria', 'valor', 'estado'];

    /**
     * ORDER BY del listado. Solo admite las columnas de ORDENES (cualquier otro valor deja el
     * orden de siempre: los más recientes primero) y desempata por id, para que una página no
     * repita ni salte bienes.
     *  - código: orden natural (primero por largo), así 9 queda antes que 10;
     *  - categoría: los bienes sin categoría van siempre al final;
     *  - estado: activo, en reparación, reintegrado, dado de baja.
     */
    public static function sqlOrden(?string $orden, string $dir = 'asc'): string
    {
        if ($orden === null || !in_array($orden, self::ORDENES, true)) {
            return ' ORDER BY b.created_at DESC, b.id DESC';
        }
        $sentido = $dir === 'desc' ? ' DESC' : ' ASC';

        return ' ORDER BY ' . match ($orden) {
            'codigo' => "CHAR_LENGTH(b.codigo_identificacion){$sentido}, b.codigo_identificacion{$sentido}",
            'descripcion' => "b.descripcion{$sentido}",
            'categoria' => "c.nombre IS NULL, c.nombre{$sentido}",
            'valor' => "b.valor{$sentido}",
            'estado' => "FIELD(b.estado, 'activo', 'en_reparacion', 'reintegrado', 'trasladado', 'dado_de_baja'){$sentido}",
        } . ", b.id{$sentido}";
    }

    /**
     * $orden / $dir: ver sqlOrden(). $ocultarRetirados: sin los reintegrados ni los dados de
     * baja aunque no se excluyan los lotes (el listado ordenado muestra cada unidad, pero no
     * debe traer más bienes que el listado sin ordenar).
     */
    public static function listar(?int $institucionId = null, ?string $busqueda = null, int $pagina = 1, int $porPagina = 50, bool $excluirLotes = false, ?int $categoriaId = null, ?string $estado = null, ?int $espacioId = null, ?int $responsableId = null, ?string $tipo = null, ?string $orden = null, string $dir = 'asc', bool $ocultarRetirados = false): array
    {
        [$whereSql, $params] = self::condicionesListado($institucionId, $busqueda, $excluirLotes, $categoriaId, $estado, $espacioId, $responsableId, $tipo, $ocultarRetirados);

        $sql = 'SELECT b.*, c.nombre AS categoria_nombre, CONCAT(e.codigo, " - ", e.nombre) AS espacio_nombre,
                       ' . self::sqlResponsable() . ' AS responsables_nombres, ' . self::sqlTipoResponsabilidad() . ' AS tipo_responsabilidad
                FROM bienes b
                LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
                LEFT JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id'
               . $whereSql
               . self::sqlOrden($orden, $dir)
               . self::limitSql($pagina, $porPagina);

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public static function contarListado(?int $institucionId = null, ?string $busqueda = null, bool $excluirLotes = false, ?int $categoriaId = null, ?string $estado = null, ?int $espacioId = null, ?int $responsableId = null, ?string $tipo = null, bool $ocultarRetirados = false): int
    {
        [$whereSql, $params] = self::condicionesListado($institucionId, $busqueda, $excluirLotes, $categoriaId, $estado, $espacioId, $responsableId, $tipo, $ocultarRetirados);

        $sql = 'SELECT COUNT(*)
                FROM bienes b
                LEFT JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id'
               . $whereSql;

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Cuántos bienes hay en cada estado con los demás filtros del listado (sin el de Estado y
     * sin ocultar lotes): es lo que se ve al elegir ese estado en el filtro de /bienes.
     *
     * @return array<string, int> estado => cantidad (solo los estados con bienes)
     */
    public static function contarPorEstado(?int $institucionId = null, ?string $busqueda = null, ?int $categoriaId = null, ?int $espacioId = null, ?int $responsableId = null, ?string $tipo = null): array
    {
        [$whereSql, $params] = self::condicionesListado($institucionId, $busqueda, false, $categoriaId, null, $espacioId, $responsableId, $tipo);

        $sql = 'SELECT b.estado, COUNT(*)
                FROM bienes b
                LEFT JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id'
               . $whereSql
               . ' GROUP BY b.estado';

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        $conteo = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$estado, $cantidad]) {
            $conteo[(string) $estado] = (int) $cantidad;
        }

        return $conteo;
    }

    /**
     * Busca por código, descripción, responsable/ubicación, estado (admite "en reparacion"
     * con o sin guion bajo), valor y lote — las mismas columnas visibles en /bienes. El
     * responsable es la persona (responsabilidad individual) o los responsables del
     * espacio (grupal).
     */
    private static function condicionesListado(?int $institucionId, ?string $busqueda, bool $excluirLotes = false, ?int $categoriaId = null, ?string $estado = null, ?int $espacioId = null, ?int $responsableId = null, ?string $tipo = null, bool $ocultarRetirados = false): array
    {
        [$condiciones, $params] = self::condicionesResponsabilidad($responsableId, $tipo);

        if ($institucionId !== null) {
            $condiciones[] = 'b.institucion_id = ?';
            $params[] = $institucionId;
        }

        if ($excluirLotes) {
            $condiciones[] = 'b.lote IS NULL';
        }

        if (($excluirLotes || $ocultarRetirados) && $estado === null) {
            $condiciones[] = 'b.estado NOT IN ("reintegrado", "trasladado", "dado_de_baja")';
        }

        if ($categoriaId !== null) {
            $condiciones[] = 'b.categoria_id = ?';
            $params[] = $categoriaId;
        }

        if ($estado !== null) {
            $condiciones[] = 'b.estado = ?';
            $params[] = $estado;
        }

        if ($espacioId !== null) {
            $condiciones[] = 'e.id = ?';
            $params[] = $espacioId;
        }

        if ($busqueda !== null && $busqueda !== '') {
            $termino = '%' . $busqueda . '%';
            $condiciones[] = '(b.codigo_identificacion LIKE ? OR b.descripcion LIKE ? OR e.nombre LIKE ?
                OR ' . self::sqlBuscaResponsable() . '
                OR REPLACE(b.estado, "_", " ") LIKE ? OR CAST(b.valor AS CHAR) LIKE ? OR b.lote LIKE ?)';
            array_push($params, $termino, $termino, $termino, $termino, $termino, $termino, $termino, $termino);
        }

        $sql = $condiciones ? ' WHERE ' . implode(' AND ', $condiciones) : '';

        return [$sql, $params];
    }

    /**
     * Igual que listar(), pero solo los bienes por los que responde $usuarioId (usado para
     * el rol docente: solo ve "sus" bienes, no todo el inventario de la institución): los
     * grupales de los espacios donde es responsable y los individuales a su cargo (ver
     * sqlRespondePor). Un bien sin asignación activa, o individual de otra persona aunque
     * esté guardado en su espacio, queda fuera.
     */
    public static function listarPropios(int $usuarioId, ?int $institucionId = null, ?string $busqueda = null, int $pagina = 1, int $porPagina = 50, ?int $categoriaId = null, ?string $estado = null, ?int $espacioId = null, ?string $orden = null, string $dir = 'asc'): array
    {
        [$whereSql, $params] = self::condicionesPropios($usuarioId, $institucionId, $busqueda, $categoriaId, $estado, $espacioId);

        $sql = 'SELECT b.*, c.nombre AS categoria_nombre, CONCAT(e.codigo, " - ", e.nombre) AS espacio_nombre,
                       ' . self::sqlResponsable() . ' AS responsables_nombres, ' . self::sqlTipoResponsabilidad() . ' AS tipo_responsabilidad
                FROM bienes b
                LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
                JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id'
               . $whereSql
               . self::sqlOrden($orden, $dir)
               . self::limitSql($pagina, $porPagina);

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public static function contarPropios(int $usuarioId, ?int $institucionId = null, ?string $busqueda = null, ?int $categoriaId = null, ?string $estado = null, ?int $espacioId = null): int
    {
        [$whereSql, $params] = self::condicionesPropios($usuarioId, $institucionId, $busqueda, $categoriaId, $estado, $espacioId);

        $sql = 'SELECT COUNT(*)
                FROM bienes b
                JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id'
               . $whereSql;

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    private static function condicionesPropios(int $usuarioId, ?int $institucionId, ?string $busqueda, ?int $categoriaId = null, ?string $estado = null, ?int $espacioId = null): array
    {
        $condiciones = [self::sqlRespondePor()];
        $params = [$usuarioId, $usuarioId];

        if ($institucionId !== null) {
            $condiciones[] = 'b.institucion_id = ?';
            $params[] = $institucionId;
        }

        if ($categoriaId !== null) {
            $condiciones[] = 'b.categoria_id = ?';
            $params[] = $categoriaId;
        }

        if ($estado !== null) {
            $condiciones[] = 'b.estado = ?';
            $params[] = $estado;
        }

        if ($espacioId !== null) {
            $condiciones[] = 'e.id = ?';
            $params[] = $espacioId;
        }

        if ($busqueda !== null && $busqueda !== '') {
            $termino = '%' . $busqueda . '%';
            $condiciones[] = '(b.codigo_identificacion LIKE ? OR b.descripcion LIKE ? OR e.nombre LIKE ?
                OR REPLACE(b.estado, "_", " ") LIKE ? OR CAST(b.valor AS CHAR) LIKE ?)';
            array_push($params, $termino, $termino, $termino, $termino, $termino);
        }

        // Siempre hay al menos una condición: la de sqlRespondePor().
        $sql = ' WHERE ' . implode(' AND ', $condiciones);

        return [$sql, $params];
    }

    /**
     * Quién responde por el bien, según su asignación activa (alias "a"; espacio "e"):
     * la persona si la responsabilidad es individual, o los responsables del espacio si
     * es grupal. Mismo criterio que Asignacion::activaDe().
     */
    public static function sqlResponsable(): string
    {
        return "(CASE WHEN a.usuario_responsable_id IS NOT NULL
                      THEN (SELECT CONCAT(ur.nombres, ' ', ur.apellidos) FROM usuarios ur WHERE ur.id = a.usuario_responsable_id)
                      ELSE " . self::sqlResponsablesEspacio('e.id') . ' END)';
    }

    /** 'individual', 'grupal' o NULL (sin asignar), según la asignación activa (alias "a"). */
    public static function sqlTipoResponsabilidad(): string
    {
        return "(CASE WHEN a.id IS NULL THEN NULL WHEN a.usuario_responsable_id IS NOT NULL THEN 'individual' ELSE 'grupal' END)";
    }

    /**
     * Condición "responde $usuarioId por el bien" (DOS parámetros: el mismo id dos veces):
     * lo tiene a cargo (individual), o está en un espacio donde es responsable y no está a
     * cargo de otra persona (grupal).
     */
    public static function sqlRespondePor(): string
    {
        return '(a.usuario_responsable_id = ? OR (a.usuario_responsable_id IS NULL AND EXISTS (
                    SELECT 1 FROM espacio_responsables err WHERE err.espacio_id = a.espacio_id AND err.usuario_id = ?)))';
    }

    /**
     * Filtros "Responsable" (quien responde por el bien: individual a su cargo o grupal en
     * un espacio suyo) y "Tipo" (grupal, individual o sin asignar), sobre la asignación
     * activa (alias "a", unida con LEFT JOIN).
     *
     * @return array{0: list<string>, 1: list<mixed>} condiciones y parámetros
     */
    private static function condicionesResponsabilidad(?int $responsableId, ?string $tipo): array
    {
        $condiciones = [];
        $params = [];
        if ($responsableId !== null) {
            $condiciones[] = self::sqlRespondePor();
            array_push($params, $responsableId, $responsableId);
        }
        $porTipo = [
            'grupal' => '(a.id IS NOT NULL AND a.usuario_responsable_id IS NULL)',
            'individual' => 'a.usuario_responsable_id IS NOT NULL',
            'sin_asignar' => 'a.id IS NULL',
        ];
        if ($tipo !== null && isset($porTipo[$tipo])) {
            $condiciones[] = $porTipo[$tipo];
        }

        return [$condiciones, $params];
    }

    /** Búsqueda por el nombre de quien responde (DOS parámetros: el mismo término dos veces). */
    private static function sqlBuscaResponsable(): string
    {
        return '(EXISTS (SELECT 1 FROM usuarios ub WHERE ub.id = a.usuario_responsable_id AND CONCAT(ub.nombres, " ", ub.apellidos) LIKE ?)
                OR (a.usuario_responsable_id IS NULL AND EXISTS (SELECT 1 FROM espacio_responsables er JOIN usuarios u ON u.id = er.usuario_id
                           WHERE er.espacio_id = e.id AND CONCAT(u.nombres, " ", u.apellidos) LIKE ?)))';
    }

    /**
     * Subconsulta correlacionada con los nombres de los responsables de un espacio (puede
     * haber varios). $columnaEspacioId es la columna del espacio en la consulta externa.
     */
    private static function sqlResponsablesEspacio(string $columnaEspacioId): string
    {
        return "(SELECT GROUP_CONCAT(CONCAT(u.nombres, ' ', u.apellidos) SEPARATOR ', ')
                 FROM espacio_responsables er JOIN usuarios u ON u.id = er.usuario_id
                 WHERE er.espacio_id = {$columnaEspacioId})";
    }

    /**
     * LIMIT/OFFSET se interpolan directamente (no como parámetros ligados): con
     * PDO::ATTR_EMULATE_PREPARES=false, MySQL rechaza LIMIT/OFFSET ligados como
     * string. Son enteros validados aquí mismo, nunca texto del usuario, así que
     * interpolarlos es seguro. $porPagina = 0 es un sentinel especial: "sin límite"
     * (usado por ReporteService, que necesita exportar todas las filas, no una página).
     */
    private static function limitSql(int $pagina, int $porPagina): string
    {
        if ($porPagina <= 0) {
            return '';
        }

        $porPagina = max(1, min(200, $porPagina));
        $offset = (max(1, $pagina) - 1) * $porPagina;

        return " LIMIT {$porPagina} OFFSET {$offset}";
    }

    /**
     * Trae bienes puntuales por id, siempre acotado a una institución (defensa en
     * profundidad: aunque alguien manipule los ids enviados, nunca trae bienes de
     * otra institución). Usado para generar QR masivo de una selección puntual.
     */
    public static function listarPorIds(int $institucionId, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare(
            "SELECT id, codigo_identificacion, qr_token
             FROM bienes
             WHERE institucion_id = ? AND id IN ({$placeholders})
             ORDER BY codigo_identificacion"
        );
        $stmt->execute([$institucionId, ...$ids]);

        return $stmt->fetchAll();
    }

    /** Fases de la Bodega de impresión de QR (condición SQL sobre la tabla `b`). */
    private const FASES_QR = [
        // Pedido y sin imprimir desde que se pidió (un bien que se vuelve a pedir, por
        // ejemplo porque el sticker se dañó, regresa aquí aunque tenga una impresión vieja).
        'por_imprimir' => '(b.qr_impreso_en IS NULL OR b.qr_impreso_en < b.qr_solicitado_en)',
        // Ya impreso para esta solicitud: falta pegar el sticker y confirmarlo.
        'por_pegar' => 'b.qr_impreso_en >= b.qr_solicitado_en',
    ];

    /** Fase del bien en la Bodega de QR (misma regla que FASES_QR), o null si no está en ella. */
    public static function faseQr(array $bien): ?string
    {
        $solicitado = (string) ($bien['qr_solicitado_en'] ?? '');
        if ($solicitado === '') {
            return null;
        }
        $impreso = (string) ($bien['qr_impreso_en'] ?? '');

        // Fechas 'AAAA-MM-DD HH:MM:SS': compararlas como texto respeta el orden en el tiempo.
        return $impreso === '' || $impreso < $solicitado ? 'por_imprimir' : 'por_pegar';
    }

    /**
     * Bodega de impresión de QR: bienes que alguien marcó con la casilla "Imprimir QR" en
     * el formulario y todavía no se confirmó que el sticker quedó pegado (confirmar limpia
     * qr_solicitado_en). Con $fase se separan los que faltan por imprimir de los ya
     * impresos que faltan por pegar (ver FASES_QR).
     */
    public static function solicitadosQr(int $institucionId, ?string $fase = null): array
    {
        $condicion = $fase !== null ? ' AND ' . self::FASES_QR[$fase] : '';
        $stmt = Database::connection()->prepare(
            "SELECT b.id, b.codigo_identificacion, b.descripcion, b.qr_token, b.qr_impreso_en, b.qr_solicitado_en,
                    CONCAT(u.nombres, ' ', u.apellidos) AS solicitado_por_nombre
             FROM bienes b
             LEFT JOIN usuarios u ON u.id = b.qr_solicitado_por
             WHERE b.institucion_id = ? AND b.qr_solicitado_en IS NOT NULL{$condicion}
             ORDER BY b.codigo_identificacion"
        );
        $stmt->execute([$institucionId]);

        return $stmt->fetchAll();
    }

    public static function contarSolicitadosQr(int $institucionId, ?string $fase = null): int
    {
        $condicion = $fase !== null ? ' AND ' . self::FASES_QR[$fase] : '';
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM bienes b WHERE b.institucion_id = ? AND b.qr_solicitado_en IS NOT NULL{$condicion}"
        );
        $stmt->execute([$institucionId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Confirma desde la bodega que los stickers ya quedaron pegados: solo sobre bienes de
     * la institución que estén "impresos, por pegar". Marca la confirmación y retira la
     * solicitud, con lo que salen de la bodega. Devuelve los bienes confirmados.
     *
     * @param int[] $ids
     * @return array<int, array{id: int|string, codigo_identificacion: string}>
     */
    public static function confirmarPegados(array $ids, int $institucionId, int $usuarioId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }

        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare(
            "SELECT b.id, b.codigo_identificacion FROM bienes b
             WHERE b.institucion_id = ? AND b.id IN ({$marcadores})
               AND b.qr_solicitado_en IS NOT NULL AND " . self::FASES_QR['por_pegar']
        );
        $stmt->execute([$institucionId, ...$ids]);
        $bienes = $stmt->fetchAll();
        if ($bienes === []) {
            return [];
        }

        $confirmados = array_map('intval', array_column($bienes, 'id'));
        $marcadores = implode(',', array_fill(0, count($confirmados), '?'));
        Database::connection()->prepare(
            "UPDATE bienes SET qr_confirmado_en = NOW(), qr_confirmado_por = ?, qr_solicitado_en = NULL, qr_solicitado_por = NULL
             WHERE id IN ({$marcadores})"
        )->execute([$usuarioId, ...$confirmados]);

        return $bienes;
    }

    /**
     * Cifras del panel principal. "En circulación" = activo o en reparación (lo que la
     * institución tiene hoy); los reintegrados y dados de baja se cuentan aparte.
     *
     * @return array{total: int, en_circulacion: int, valor: float, asignados: int, qr_confirmados: int, por_estado: array<string, int>}
     */
    public static function resumenPanel(?int $institucionId): array
    {
        $filtro = $institucionId !== null ? ' WHERE b.institucion_id = ?' : '';
        $params = $institucionId !== null ? [$institucionId] : [];

        $stmt = Database::connection()->prepare(
            "SELECT b.estado,
                    COUNT(*) AS cantidad,
                    COALESCE(SUM(b.valor), 0) AS valor,
                    SUM(a.id IS NOT NULL) AS asignados,
                    SUM(b.qr_confirmado_en IS NOT NULL) AS qr_confirmados
             FROM bienes b
             LEFT JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
             {$filtro}
             GROUP BY b.estado"
        );
        $stmt->execute($params);

        $resumen = ['total' => 0, 'en_circulacion' => 0, 'valor' => 0.0, 'asignados' => 0, 'qr_confirmados' => 0,
            'por_estado' => array_fill_keys(array_keys(self::TRANSICIONES), 0)];

        foreach ($stmt->fetchAll() as $fila) {
            $cantidad = (int) $fila['cantidad'];
            $resumen['total'] += $cantidad;
            $resumen['por_estado'][$fila['estado']] = $cantidad;

            if (in_array($fila['estado'], ['activo', 'en_reparacion'], true)) {
                $resumen['en_circulacion'] += $cantidad;
                $resumen['valor'] += (float) $fila['valor'];
                $resumen['asignados'] += (int) $fila['asignados'];
                $resumen['qr_confirmados'] += (int) $fila['qr_confirmados'];
            }
        }

        return $resumen;
    }

    /**
     * Bienes en circulación por categoría (las $limite con más bienes; el resto se suma
     * en "Otras categorías").
     *
     * @return list<array{nombre: string, cantidad: int}>
     */
    public static function porCategoriaPanel(?int $institucionId, int $limite = 6): array
    {
        $filtro = $institucionId !== null ? ' AND b.institucion_id = ?' : '';
        $params = $institucionId !== null ? [$institucionId] : [];

        $stmt = Database::connection()->prepare(
            "SELECT COALESCE(c.nombre, 'Sin categoría') AS nombre, COUNT(*) AS cantidad
             FROM bienes b
             LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
             WHERE b.estado IN ('activo', 'en_reparacion'){$filtro}
             GROUP BY nombre
             ORDER BY cantidad DESC, nombre"
        );
        $stmt->execute($params);
        $filas = array_values(array_map(
            static fn (array $f): array => ['nombre' => (string) $f['nombre'], 'cantidad' => (int) $f['cantidad']],
            $stmt->fetchAll()
        ));

        if (count($filas) <= $limite) {
            return $filas;
        }

        $resto = array_sum(array_column(array_slice($filas, $limite), 'cantidad'));

        return [...array_slice($filas, 0, $limite), ['nombre' => 'Otras categorías', 'cantidad' => $resto]];
    }

    /** Para el indicador del panel principal: bienes activos que hoy no están asignados a ningún espacio. */
    public static function contarSinAsignar(?int $institucionId = null): int
    {
        $condiciones = ['b.estado = "activo"', 'a.id IS NULL'];
        $params = [];

        if ($institucionId !== null) {
            $condiciones[] = 'b.institucion_id = ?';
            $params[] = $institucionId;
        }

        $sql = 'SELECT COUNT(*)
                FROM bienes b
                LEFT JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                WHERE ' . implode(' AND ', $condiciones);

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Siguiente código de 10 dígitos para un bien nuevo en la categoría "Sin cartera" de
     * esta institución: busca, solo entre los bienes de esa institución+categoría, el
     * código más alto que sea puramente numérico de 10 dígitos, y sugiere el consecutivo
     * — comparando como número, no como texto (para que "9" no "gane" sobre "10").
     * Si todavía no hay ninguno, sugiere "0000000001".
     */
    public static function siguienteCodigoSinCartera(int $institucionId, int $categoriaId): string
    {
        $stmt = Database::connection()->prepare(
            "SELECT codigo_identificacion FROM bienes
             WHERE institucion_id = ? AND categoria_id = ? AND codigo_identificacion REGEXP '^[0-9]{10}$'
             ORDER BY CAST(codigo_identificacion AS UNSIGNED) DESC
             LIMIT 1"
        );
        $stmt->execute([$institucionId, $categoriaId]);
        $ultimo = $stmt->fetchColumn();

        $siguiente = $ultimo !== false ? ((int) $ultimo + 1) : 1;

        return str_pad((string) $siguiente, 10, '0', STR_PAD_LEFT);
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT b.*, c.nombre AS categoria_nombre
             FROM bienes b
             LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
             WHERE b.id = ?'
        );
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    public static function findPorToken(string $token): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT b.*, c.nombre AS categoria_nombre, i.nombre AS institucion_nombre,
                    CONCAT(u.nombres, " ", u.apellidos) AS qr_confirmado_por_nombre
             FROM bienes b
             LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
             JOIN instituciones i ON i.id = b.institucion_id
             LEFT JOIN usuarios u ON u.id = b.qr_confirmado_por
             WHERE b.qr_token = ?'
        );
        $stmt->execute([$token]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Marca la fecha de "impreso" para un lote de bienes recién incluidos en una hoja/
     * etiqueta de /bienes/qr-masivo. Solo escribe sobre los que todavía no tenían fecha
     * (no pisa la primera impresión real si alguien vuelve a generar el mismo lote) o cuya
     * impresión es anterior a una nueva solicitud (así pasan a "impresos, por pegar").
     */
    public static function marcarQrImpreso(array $ids): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (empty($ids)) {
            return;
        }

        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        Database::connection()->prepare(
            "UPDATE bienes SET qr_impreso_en = NOW() WHERE id IN ({$marcadores})
               AND (qr_impreso_en IS NULL OR (qr_solicitado_en IS NOT NULL AND qr_impreso_en < qr_solicitado_en))"
        )->execute($ids);
    }

    /**
     * Confirma que la etiqueta física fue escaneada y coincide con este bien (botón
     * "Confirmar etiquetado" en /qr/{token}). El llamador (QrController::confirmarEtiqueta)
     * ya garantizó que qr_impreso_en no es null antes de llegar aquí — no se puede
     * confirmar una etiqueta que el sistema no registra como impresa.
     *
     * También cancela la solicitud de impresión (si la había): confirmar el etiquetado es
     * la señal de que ya se resolvió del todo, así que el bien sale solo de la "Bodega de
     * impresión de QR" sin que nadie tenga que ir a limpiarla a mano.
     */
    public static function confirmarEtiqueta(int $id, int $usuarioId): void
    {
        Database::connection()->prepare(
            'UPDATE bienes SET qr_confirmado_en = NOW(), qr_confirmado_por = ?, qr_solicitado_en = NULL, qr_solicitado_por = NULL WHERE id = ?'
        )->execute([$usuarioId, $id]);
    }

    /**
     * Marca el bien como "pedido para imprimir" (casilla "Imprimir QR" en el formulario de
     * crear/editar) — lo agrega a la Bodega de impresión de QR. Se sobreescribe sin
     * problema si ya estaba solicitado (ej. otro usuario lo vuelve a marcar): siempre
     * queda la fecha y el solicitante más recientes.
     */
    public static function solicitarQr(int $id, int $usuarioId): void
    {
        Database::connection()->prepare(
            'UPDATE bienes SET qr_solicitado_en = NOW(), qr_solicitado_por = ? WHERE id = ?'
        )->execute([$usuarioId, $id]);
    }

    /**
     * Quita el bien de la Bodega de impresión de QR (casilla "Imprimir QR" desmarcada al
     * guardar el formulario) — no borra qr_impreso_en/qr_confirmado_en, solo retira la
     * solicitud activa.
     */
    public static function cancelarSolicitudQr(int $id): void
    {
        Database::connection()->prepare(
            'UPDATE bienes SET qr_solicitado_en = NULL, qr_solicitado_por = NULL WHERE id = ?'
        )->execute([$id]);
    }

    /**
     * Ciclo de vida del bien: a qué estados puede pasar desde cada estado.
     *
     *   activo ⇄ en_reparacion ──reintegro──→ reintegrado ──reactivar (rector)──→ activo
     *     │          ├──traslado a otra entidad─→ trasladado ──reactivar (rector)──→ activo
     *     └──────────┴────────baja aprobada────→ dado_de_baja (estado final)
     *
     * Toda transición pasa por cambiarEstado(), que la valida contra esta tabla.
     */
    public const TRANSICIONES = [
        'activo' => ['en_reparacion', 'reintegrado', 'trasladado', 'dado_de_baja'],
        'en_reparacion' => ['activo', 'reintegrado', 'trasladado', 'dado_de_baja'],
        'reintegrado' => ['activo'],
        'trasladado' => ['activo'],
        'dado_de_baja' => [],
    ];

    /** Estados desde los que un bien se puede reintegrar (o trasladar a otra entidad). */
    public const ESTADOS_REINTEGRABLES = ['activo', 'en_reparacion'];

    /** El bien salió del colegio por un reintegro o un traslado: el rector lo puede reactivar. */
    public const ESTADOS_SALIDA = ['reintegrado', 'trasladado'];

    /** Ya no está en la institución: no se asigna, no se verifica, no se mueve. */
    public const ESTADOS_FUERA_DE_CIRCULACION = ['reintegrado', 'trasladado', 'dado_de_baja'];

    /**
     * Corrige la salida de bienes reintegrados que en realidad se trasladaron a otra entidad
     * (su lote de reintegro pasó a traslado: LoteReintegroService::pasarATraslado). No es una
     * transición del ciclo de vida, por eso no está en TRANSICIONES. Solo toca los que siguen
     * «Reintegrado»; devuelve cuántos cambió.
     *
     * @param list<int> $ids
     */
    public static function reintegradosATrasladados(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $marcadores = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = Database::connection()->prepare("UPDATE bienes SET estado = 'trasladado' WHERE id IN ({$marcadores}) AND estado = 'reintegrado'");
        $stmt->execute($ids);

        return $stmt->rowCount();
    }

    /**
     * Cambia el estado del bien solo si la transición está permitida (TRANSICIONES). La
     * condición va en el propio UPDATE, así que dos peticiones simultáneas no pueden
     * aplicar dos transiciones incompatibles. Lanza DomainException si no se permite.
     */
    public static function cambiarEstado(int $id, string $nuevo): void
    {
        $origenes = array_keys(array_filter(
            self::TRANSICIONES,
            static fn (array $destinos): bool => in_array($nuevo, $destinos, true)
        ));
        if ($origenes === []) {
            throw new \App\Core\ErrorGuiado("MIA intentó pasar el bien a un estado que no existe ({$nuevo}).",
                'Recarga la ficha del bien e inténtalo de nuevo; si se repite, avisa a soporte.');
        }

        $marcadores = implode(', ', array_fill(0, count($origenes), '?'));
        $stmt = Database::connection()->prepare("UPDATE bienes SET estado = ? WHERE id = ? AND estado IN ({$marcadores})");
        $stmt->execute([$nuevo, $id, ...$origenes]);

        if ($stmt->rowCount() === 0) {
            $actual = self::find($id)['estado'] ?? 'inexistente';
            throw new \App\Core\ErrorGuiado(
                'El bien está "' . self::etiquetaEstado($actual) . '" y no puede pasar a "' . self::etiquetaEstado($nuevo) . '".',
                'Recarga su ficha para ver el estado actual y elige una acción de las que aparecen.'
            );
        }
    }

    public static function etiquetaEstado(string $estado): string
    {
        return match ($estado) {
            'activo' => 'Activo',
            'reintegrado' => 'Reintegrado',
            'trasladado' => 'Trasladado',
            'en_reparacion' => 'En reparación',
            'dado_de_baja' => 'Dado de baja',
            default => $estado,
        };
    }

    /**
     * Regla ÚNICA de reintegro (individual, masivo y escáner): null si el bien se puede
     * reintegrar, o el motivo si no. Antes el reintegro individual y el masivo aplicaban
     * reglas distintas (estados aceptados y categoría "Sin cartera").
     */
    public static function motivoNoReintegrable(array $bien, bool $tieneAsignacionActiva): ?string
    {
        return self::guiaNoReintegrable($bien, $tieneAsignacionActiva)['motivo'] ?? null;
    }

    /**
     * La misma regla de motivoNoReintegrable(), con lo que el usuario debe hacer para poder
     * reintegrarlo (o qué hacer en su lugar) y la pantalla donde se hace. null si se puede.
     * El traslado a otra entidad sigue la misma regla: con $salida = 'traslado' los textos
     * dicen "trasladar" y llevan a «Trasladar por cantidad».
     *
     * @return array{motivo: string, queHacer: string, accion: array{texto: string, url: string}|null}|null
     */
    public static function guiaNoReintegrable(array $bien, bool $tieneAsignacionActiva, string $salida = 'reintegro'): ?array
    {
        $abrirBien = isset($bien['id']) ? \App\Core\Aviso::accion('Abrir el bien', '/bienes/' . (int) $bien['id'] . '/editar') : null;
        $traslado = $salida === 'traslado';
        $loVerbo = $traslado ? 'trasládalo' : 'reintégralo';
        $verboLo = $traslado ? 'trasladarlo' : 'reintegrarlo';

        if (!in_array($bien['estado'], self::ESTADOS_REINTEGRABLES, true)) {
            return ['motivo' => 'el bien está "' . self::etiquetaEstado($bien['estado']) . '"',
                'queHacer' => in_array($bien['estado'], self::ESTADOS_SALIDA, true)
                    ? 'Ya salió de la institución. Si volvió, el rector puede reactivarlo desde su ficha.'
                    : 'Un bien dado de baja ya no se mueve; su historial queda en la ficha.',
                'accion' => $abrirBien];
        }
        // Las unidades de un código con varias unidades (alta masiva: bienes.lote) suelen
        // estar en la institución sin espacio ni responsable; se pueden reintegrar igual.
        // A un bien suelto se le sigue exigiendo la asignación.
        if (!$tieneAsignacionActiva && empty($bien['lote'])) {
            return ['motivo' => 'el bien no tiene una asignación activa',
                'queHacer' => "Asígnalo primero a un espacio o a una persona desde su ficha y luego {$loVerbo}.",
                'accion' => $abrirBien];
        }
        if ($bien['categoria_id'] === null) {
            return ['motivo' => 'el bien no tiene categoría asignada',
                'queHacer' => "Elige su categoría en la ficha del bien, guarda y vuelve a {$verboLo}.",
                'accion' => $abrirBien];
        }
        if (($bien['categoria_nombre'] ?? null) === Categoria::NOMBRE_CATEGORIA_PROTEGIDA) {
            return ['motivo' => 'los bienes de la categoría "' . Categoria::NOMBRE_CATEGORIA_PROTEGIDA . '" no admiten ' . ($traslado ? 'traslado' : 'reintegro') . ', solo baja',
                'queHacer' => 'Si ya no sirve, repórtalo para baja desde su ficha («Reportar baja»).',
                'accion' => $abrirBien];
        }
        // El renglón de la cartera de una placa con unidades (resumenDeCodigo: "8 SILLAS…" con
        // sus unidades 13019802-001…-008) no es una silla más: las unidades se reintegran por
        // cantidad y MIA lo actualiza solo. Reintegrarlo aparte sumaba un ítem (8 salían 9).
        if (empty($bien['lote']) && isset($bien['institucion_id'], $bien['codigo_identificacion'])
            && self::existeLote((int) $bien['institucion_id'], (string) $bien['codigo_identificacion'])) {
            $porCantidad = $traslado ? 'Trasladar por cantidad' : 'Reintegrar por cantidad';

            return ['motivo' => 'es el renglón de la cartera de la placa ' . $bien['codigo_identificacion']
                . ' (sus unidades se ' . ($traslado ? 'trasladan' : 'reintegran') . " en {$porCantidad} y este renglón se actualiza solo)",
                'queHacer' => ($traslado ? 'Traslada' : 'Reintegra') . " sus unidades en «{$porCantidad}»; este renglón se actualiza solo.",
                'accion' => \App\Core\Aviso::accion($porCantidad, ($traslado ? '/traslados/unidades?' : '/reintegros/unidades?') . http_build_query(['q' => (string) $bien['codigo_identificacion']]))];
        }

        return null;
    }

    /**
     * Un bien «Sin cartera» (donación, compra propia) no está en la cartera de la Alcaldía:
     * sale de MIA solo por baja, nunca por reintegro ni traslado (guiaNoReintegrable). Por
     * eso un bien que ya salió (reintegrado o trasladado) no puede pasar a «Sin cartera»:
     * seguiría en su lote y en el comprobante como si fuera de la cartera. Primero se
     * reactiva, y «Reactivar» lo saca solo de su lote sin entregar. En la misma ficha se puede
     * reactivar y cambiar la categoría a la vez ($seReactiva). La ficha y la carga masiva
     * aplican esta misma regla.
     *
     * @param array<string, mixed> $bien estado y categoria_nombre ACTUALES del bien
     * @return array{motivo: string, queHacer: string}|null null si puede pasar
     */
    public static function guiaNoPasaASinCartera(array $bien, ?string $categoriaNueva, bool $seReactiva = false): ?array
    {
        if ($seReactiva || $categoriaNueva !== Categoria::NOMBRE_CATEGORIA_PROTEGIDA
            || ($bien['categoria_nombre'] ?? null) === Categoria::NOMBRE_CATEGORIA_PROTEGIDA
            || !in_array($bien['estado'] ?? null, self::ESTADOS_SALIDA, true)) {
            return null;
        }

        return ['motivo' => 'el bien está «' . self::etiquetaEstado((string) $bien['estado']) . '», y un bien «'
                . Categoria::NOMBRE_CATEGORIA_PROTEGIDA . '» no se reintegra ni se traslada: sale solo por baja',
            'queHacer' => 'Primero el rector lo reactiva desde su ficha (acción «Reactivar»: sale solo de su lote sin entregar; '
                . 'puede cambiar la categoría en ese mismo guardado). Luego repórtalo para baja («Reportar baja»).'];
    }

    /**
     * ¿Responde $usuarioId por el bien? (individual a su cargo, o grupal en un espacio donde
     * es responsable; ver sqlRespondePor). Usado para que un docente solo pueda verificar
     * (jornada de verificación física) los bienes a su cargo, igual que el filtro de "solo
     * mis bienes" en /bienes.
     */
    public static function esResponsableDe(int $bienId, int $usuarioId): bool
    {
        $stmt = Database::connection()->prepare(
            'SELECT 1
             FROM asignaciones a
             WHERE a.bien_id = ? AND a.activa = 1 AND ' . self::sqlRespondePor() . '
             LIMIT 1'
        );
        $stmt->execute([$bienId, $usuarioId, $usuarioId]);

        return (bool) $stmt->fetchColumn();
    }

    /**
     * Regla de escritura de la descripción según la categoría: en "Sin cartera", todo en
     * minúscula; en cualquier otra categoría (Muebles, Tecnología, Otra IE...), todo en
     * mayúscula. Un bien sin categoría no se toca. La aplican create(), crearVarios() y
     * update(), así que rige al crear, al editar, al cambiar de categoría, en el alta
     * masiva y en la carga masiva.
     */
    public static function descripcionSegunCategoria(string $descripcion, int|string|null $categoriaId): string
    {
        $categoria = is_numeric($categoriaId) && (int) $categoriaId > 0 ? Categoria::find((int) $categoriaId) : null;
        if ($categoria === null) {
            return $descripcion;
        }

        return Categoria::esProtegida($categoria)
            ? mb_strtolower($descripcion, 'UTF-8')
            : mb_strtoupper($descripcion, 'UTF-8');
    }

    public static function create(array $datos): int
    {
        $datos['descripcion'] = self::descripcionSegunCategoria((string) $datos['descripcion'], $datos['categoria_id'] ?? null);
        $datos['qr_token'] = self::generarUuid();
        $datos['lote'] ??= null;

        $stmt = Database::connection()->prepare(
            'INSERT INTO bienes (institucion_id, codigo_identificacion, descripcion, lote, marca, categoria_id, fecha_ingreso, valor, tiene_factura, estado, qr_token, created_by)
             VALUES (:institucion_id, :codigo_identificacion, :descripcion, :lote, :marca, :categoria_id, :fecha_ingreso, :valor, :tiene_factura, :estado, :qr_token, :created_by)'
        );
        $stmt->execute($datos);

        return (int) Database::connection()->lastInsertId();
    }

    /**
     * Crea varios bienes con un único INSERT multi-fila, en vez de uno por unidad (usado
     * por BienController::crearBienesEnLote() para el alta masiva de bienes idénticos,
     * hasta 500 por lote). $codigos ya viene validado por el llamador (existeAlgunCodigo()
     * antes de esto) -- aquí no se vuelve a comprobar.
     *
     * @param string[] $codigos
     */
    public static function crearVarios(int $institucionId, string $lote, array $codigos, string $descripcion, ?string $marca, ?int $categoriaId, string $fechaIngreso, float $valor, ?int $creadoPor): void
    {
        if ($codigos === []) {
            return;
        }
        $descripcion = self::descripcionSegunCategoria($descripcion, $categoriaId);

        $filas = [];
        $params = [];
        foreach ($codigos as $codigo) {
            $filas[] = '(?, ?, ?, ?, ?, ?, ?, ?, 0, "activo", ?, ?)';
            array_push($params, $institucionId, $codigo, $descripcion, $lote, $marca, $categoriaId, $fechaIngreso, $valor, self::generarUuid(), $creadoPor);
        }

        $sql = 'INSERT INTO bienes (institucion_id, codigo_identificacion, descripcion, lote, marca, categoria_id, fecha_ingreso, valor, tiene_factura, estado, qr_token, created_by)
                VALUES ' . implode(', ', $filas);

        Database::connection()->prepare($sql)->execute($params);
    }

    /**
     * Igual que existeCodigo(), pero comprueba una lista completa de códigos en una sola
     * consulta -- devuelve el primero que ya exista, o null si ninguno choca.
     *
     * @param string[] $codigos
     */
    public static function existeAlgunCodigo(int $institucionId, array $codigos): ?string
    {
        if ($codigos === []) {
            return null;
        }

        $marcadores = implode(',', array_fill(0, count($codigos), '?'));
        $stmt = Database::connection()->prepare(
            "SELECT codigo_identificacion FROM bienes WHERE institucion_id = ? AND codigo_identificacion IN ({$marcadores}) LIMIT 1"
        );
        $stmt->execute([$institucionId, ...$codigos]);

        $resultado = $stmt->fetchColumn();

        return is_string($resultado) ? $resultado : null;
    }

    public static function update(int $id, array $datos): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE bienes SET codigo_identificacion = :codigo_identificacion, descripcion = :descripcion, marca = :marca,
             categoria_id = :categoria_id, fecha_ingreso = :fecha_ingreso, valor = :valor, tiene_factura = :tiene_factura,
             estado = :estado
             WHERE id = :id'
        );
        $stmt->execute([
            'codigo_identificacion' => $datos['codigo_identificacion'],
            'descripcion' => self::descripcionSegunCategoria((string) $datos['descripcion'], $datos['categoria_id']),
            'marca' => $datos['marca'],
            'categoria_id' => $datos['categoria_id'],
            'fecha_ingreso' => $datos['fecha_ingreso'],
            'valor' => $datos['valor'],
            'tiene_factura' => $datos['tiene_factura'],
            'estado' => $datos['estado'],
            'id' => $id,
        ]);
    }

    /**
     * Reactiva un bien reintegrado — usado solo por la acción restringida
     * MovimientoController::reactivar() (rector/superusuario, con motivo obligatorio),
     * nunca por el formulario normal de edición: estadoPermitidoDesdeFormulario() bloquea
     * a propósito cualquier cambio de estado ahí para un bien reintegrado.
     */

    /**
     * Cambia el dueño (institucion_id) de un bien — usado solo por el traslado entre
     * sedes de una misma familia (MovimientoController::trasladarSede()), nunca por el
     * formulario normal de edición.
     */
    public static function cambiarInstitucion(int $id, int $institucionId): void
    {
        Database::connection()
            ->prepare('UPDATE bienes SET institucion_id = ? WHERE id = ?')
            ->execute([$institucionId, $id]);
    }

    /**
     * Al cambiar la foto se borra la huella de la búsqueda por foto (foto_vector): así el
     * bien vuelve a quedar "pendiente de indexar" (BienFotoVector::pendientesDeIndexar) y
     * se calcula la huella de la foto NUEVA. Sin esto, la búsqueda seguía encontrando el
     * bien por su foto anterior.
     */
    public static function updateFoto(int $id, string $path): void
    {
        Database::connection()->prepare('UPDATE bienes SET foto_path = ?, foto_vector = NULL WHERE id = ?')->execute([$path, $id]);
    }

    public static function updateFactura(int $id, string $path): void
    {
        Database::connection()->prepare('UPDATE bienes SET factura_pdf_path = ? WHERE id = ?')->execute([$path, $id]);
    }

    public static function buscarPorCodigoInstitucion(int $institucionId, string $codigo): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM bienes WHERE institucion_id = ? AND codigo_identificacion = ?'
        );
        $stmt->execute([$institucionId, $codigo]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Igual que buscarPorCodigoInstitucion(), pero para varios códigos a la vez (usado por
     * CargaMasivaService::analizar() para no hacer una consulta por fila del Excel).
     *
     * @param string[] $codigos
     * @return array<string, array<string, mixed>> indexado por codigo_identificacion
     */
    public static function buscarPorCodigosInstitucion(int $institucionId, array $codigos): array
    {
        if ($codigos === []) {
            return [];
        }

        $codigos = array_values(array_unique($codigos));
        $marcadores = implode(',', array_fill(0, count($codigos), '?'));

        $stmt = Database::connection()->prepare(
            "SELECT * FROM bienes WHERE institucion_id = ? AND codigo_identificacion IN ({$marcadores})"
        );
        $stmt->execute([$institucionId, ...$codigos]);

        $resultado = [];
        foreach ($stmt->fetchAll() as $fila) {
            $resultado[$fila['codigo_identificacion']] = $fila;
        }

        return $resultado;
    }

    public static function pendientesDeReintegro(
        ?int $institucionId = null,
        ?string $busqueda = null,
        int $pagina = 1,
        int $porPagina = 50
    ): array {
        [$whereSql, $params] = self::condicionesPendientesDeReintegro($institucionId, $busqueda);

        $sql = 'SELECT b.*, a.fecha_asignacion, CONCAT(e.codigo, " - ", e.nombre) AS espacio_nombre, i.nombre AS institucion_nombre,
                       c.nombre AS categoria_nombre, ' . self::sqlResponsable() . ' AS responsables_nombres, ' . self::sqlTipoResponsabilidad() . ' AS tipo_responsabilidad
                FROM bienes b
                JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id
                LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
                JOIN instituciones i ON i.id = b.institucion_id'
               . $whereSql
               . ' ORDER BY a.fecha_asignacion ASC, a.id ASC'
               . self::limitSql($pagina, $porPagina);

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Busca por código, descripción, responsable y ubicación — las columnas visibles
     * en la tabla de "pendientes de reintegro".
     */
    private static function condicionesPendientesDeReintegro(?int $institucionId, ?string $busqueda): array
    {
        $condiciones = ['b.estado = "activo"'];
        $params = [];

        if ($institucionId !== null) {
            $condiciones[] = 'b.institucion_id = ?';
            $params[] = $institucionId;
        }

        if ($busqueda !== null && $busqueda !== '') {
            $termino = '%' . $busqueda . '%';
            $condiciones[] = '(b.codigo_identificacion LIKE ? OR b.descripcion LIKE ? OR e.nombre LIKE ?
                OR ' . self::sqlBuscaResponsable() . '
                OR CAST(b.valor AS CHAR) LIKE ?)';
            array_push($params, $termino, $termino, $termino, $termino, $termino, $termino);
        }

        return [' WHERE ' . implode(' AND ', $condiciones), $params];
    }

    /** Columnas por las que se puede ordenar el listado (clic en el título): ver \App\Helpers\OrdenListado. */
    public const ORDENES_OPERABLES = [
        'codigo' => ['CHAR_LENGTH(b.codigo_identificacion)', 'b.codigo_identificacion'],
        'descripcion' => ['b.descripcion'],
        'estado' => ['asignado'],
        'valor' => ['b.valor'],
    ];

    /**
     * Bienes operables desde /asignaciones: un bien que no esté dado de baja ni
     * reintegrado puede Asignarse o Reasignarse a un espacio, tenga ya uno o no. Ninguno
     * de los dos ya está físicamente en la institución (ver
     * MovimientoController::verificarAsignable()), así que tampoco tiene sentido que
     * aparezcan aquí como candidatos. (Los candidatos a Reintegrar se listan aparte, ver
     * reintegrables(), en la pantalla dedicada /reintegros.)
     */
    public static function operables(?int $institucionId = null, ?string $busqueda = null, int $pagina = 1, int $porPagina = 50, ?int $espacioId = null, ?int $responsableId = null, ?string $tipo = null, ?string $orden = null, string $dir = 'asc'): array
    {
        [$sql, $params] = self::sqlOperables($institucionId, $busqueda, $espacioId, $responsableId, $tipo);

        $sql .= \App\Helpers\OrdenListado::sql(self::ORDENES_OPERABLES, $orden, $dir, 'asignado ASC, b.codigo_identificacion ASC, b.id ASC', 'b.id') . self::limitSql($pagina, $porPagina);

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public static function contarOperables(?int $institucionId = null, ?string $busqueda = null, ?int $espacioId = null, ?int $responsableId = null, ?string $tipo = null): int
    {
        [$whereSql, $params] = self::condicionesOperables($institucionId, $busqueda, $espacioId, $responsableId, $tipo);

        $sql = 'SELECT COUNT(*)
                FROM bienes b
                LEFT JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id'
               . $whereSql;

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    private static function sqlOperables(?int $institucionId, ?string $busqueda, ?int $espacioId = null, ?int $responsableId = null, ?string $tipo = null): array
    {
        [$whereSql, $params] = self::condicionesOperables($institucionId, $busqueda, $espacioId, $responsableId, $tipo);

        $sql = 'SELECT b.id, b.codigo_identificacion, b.descripcion, b.valor,
                       CONCAT(e.codigo, " - ", e.nombre) AS espacio_nombre, ' . self::sqlResponsable() . ' AS responsables_nombres, ' . self::sqlTipoResponsabilidad() . ' AS tipo_responsabilidad,
                       CASE WHEN a.id IS NOT NULL THEN 1 ELSE 0 END AS asignado
                FROM bienes b
                LEFT JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id'
               . $whereSql;

        return [$sql, $params];
    }

    /**
     * Busca por código, descripción, espacio, responsables del espacio y valor — las
     * columnas visibles en /asignaciones. Excluye los bienes dados de baja y los
     * reintegrados (ver operables() arriba).
     */
    private static function condicionesOperables(?int $institucionId, ?string $busqueda, ?int $espacioId = null, ?int $responsableId = null, ?string $tipo = null): array
    {
        [$condiciones, $params] = self::condicionesResponsabilidad($responsableId, $tipo);
        $condiciones[] = 'b.estado NOT IN ("dado_de_baja", "reintegrado", "trasladado")';

        if ($espacioId !== null) {
            $condiciones[] = 'a.espacio_id = ?';
            $params[] = $espacioId;
        }

        if ($institucionId !== null) {
            $condiciones[] = 'b.institucion_id = ?';
            $params[] = $institucionId;
        }

        if ($busqueda !== null && $busqueda !== '') {
            $termino = '%' . $busqueda . '%';
            $condiciones[] = '(b.codigo_identificacion LIKE ? OR b.descripcion LIKE ? OR e.nombre LIKE ?
                OR ' . self::sqlBuscaResponsable() . '
                OR CAST(b.valor AS CHAR) LIKE ?)';
            array_push($params, $termino, $termino, $termino, $termino, $termino, $termino);
        }

        return [' WHERE ' . implode(' AND ', $condiciones), $params];
    }

    /** Columnas por las que se puede ordenar el listado (clic en el título): ver \App\Helpers\OrdenListado. */
    public const ORDENES_REINTEGRABLES = [
        'codigo' => ['CHAR_LENGTH(b.codigo_identificacion)', 'b.codigo_identificacion'],
        'descripcion' => ['b.descripcion'],
        'valor' => ['b.valor'],
    ];

    /**
     * Bienes reintegrables desde /reintegros: 'activo' y con una asignación vigente
     * (a diferencia de operables(), aquí sí se filtra desde la BD — la pantalla de
     * reintegro solo debe listar lo que realmente se puede reintegrar).
     */
    public static function reintegrables(?int $institucionId = null, ?string $busqueda = null, int $pagina = 1, int $porPagina = 50, ?array $soloIds = null, ?int $categoriaId = null, ?string $orden = null, string $dir = 'asc'): array
    {
        if ($soloIds !== null && empty($soloIds)) {
            return [];
        }

        [$whereSql, $params] = self::condicionesReintegrables($institucionId, $busqueda, $soloIds, $categoriaId);

        $sql = 'SELECT b.id, b.codigo_identificacion, b.descripcion, b.valor, b.foto_path,
                       c.nombre AS categoria_nombre,
                       CONCAT(e.codigo, " - ", e.nombre) AS espacio_nombre, ' . self::sqlResponsable() . ' AS responsables_nombres, ' . self::sqlTipoResponsabilidad() . ' AS tipo_responsabilidad
                FROM bienes b
                JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id
                LEFT JOIN categorias_bienes c ON c.id = b.categoria_id'
               . $whereSql
               . \App\Helpers\OrdenListado::sql(self::ORDENES_REINTEGRABLES, $orden, $dir, 'b.codigo_identificacion ASC, b.id ASC', 'b.id') . self::limitSql($pagina, $porPagina);

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Busca un bien por su qr_token (escaneado desde /reintegros) verificando que sea
     * reintegrable: misma institución y con una asignación activa. Devuelve null tanto
     * si el token no existe como si el bien no cumple esas condiciones — el llamador no
     * necesita distinguir el motivo, solo informar que ese bien no se puede reintegrar.
     */
    public static function buscarReintegrablePorToken(string $token, int $institucionId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT b.id, b.codigo_identificacion, b.descripcion,
                    CONCAT(e.codigo, " - ", e.nombre) AS espacio_nombre, ' . self::sqlResponsable() . ' AS responsables_nombres, ' . self::sqlTipoResponsabilidad() . ' AS tipo_responsabilidad
             FROM bienes b
             JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
             LEFT JOIN espacios e ON e.id = a.espacio_id
             WHERE b.qr_token = ? AND b.institucion_id = ?' . self::sqlReglaReintegrable()
        );
        $stmt->execute([$token, $institucionId, Categoria::NOMBRE_CATEGORIA_PROTEGIDA]);

        return $stmt->fetch() ?: null;
    }

    public static function contarReintegrables(?int $institucionId = null, ?string $busqueda = null, ?array $soloIds = null, ?int $categoriaId = null): int
    {
        if ($soloIds !== null && empty($soloIds)) {
            return 0;
        }

        [$whereSql, $params] = self::condicionesReintegrables($institucionId, $busqueda, $soloIds, $categoriaId);

        $sql = 'SELECT COUNT(*)
                FROM bienes b
                JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
                LEFT JOIN espacios e ON e.id = a.espacio_id'
               . $whereSql;

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * $soloIds filtra por un conjunto puntual de bienes (usado por "Ver solo
     * seleccionados" en /reintegros, donde la selección vive en sessionStorage del
     * navegador y abarca varias páginas — el servidor no la conoce hasta que se le pasa).
     */
    private static function condicionesReintegrables(?int $institucionId, ?string $busqueda, ?array $soloIds = null, ?int $categoriaId = null): array
    {
        $condiciones = ['1 = 1' . self::sqlReglaReintegrable()];
        $params = [Categoria::NOMBRE_CATEGORIA_PROTEGIDA];

        if ($institucionId !== null) {
            $condiciones[] = 'b.institucion_id = ?';
            $params[] = $institucionId;
        }

        if ($categoriaId !== null) {
            $condiciones[] = 'b.categoria_id = ?';
            $params[] = $categoriaId;
        }

        if ($soloIds !== null && !empty($soloIds)) {
            $marcadores = implode(',', array_fill(0, count($soloIds), '?'));
            $condiciones[] = "b.id IN ({$marcadores})";
            array_push($params, ...$soloIds);
        }

        if ($busqueda !== null && $busqueda !== '') {
            $termino = '%' . $busqueda . '%';
            $condiciones[] = '(b.codigo_identificacion LIKE ? OR b.descripcion LIKE ? OR e.nombre LIKE ?
                OR ' . self::sqlBuscaResponsable() . '
                OR CAST(b.valor AS CHAR) LIKE ?)';
            array_push($params, $termino, $termino, $termino, $termino, $termino, $termino);
        }

        return [' WHERE ' . implode(' AND ', $condiciones), $params];
    }

    public static function existeCodigo(int $institucionId, string $codigo, ?int $exceptId = null): bool
    {
        $sql = 'SELECT id FROM bienes WHERE institucion_id = ? AND codigo_identificacion = ?';
        $params = [$institucionId, $codigo];

        if ($exceptId !== null) {
            $sql .= ' AND id != ?';
            $params[] = $exceptId;
        }

        $stmt = Database::connection()->prepare($sql);
        $stmt->execute($params);

        return (bool) $stmt->fetchColumn();
    }

    public static function existeLote(int $institucionId, string $lote): bool
    {
        $stmt = Database::connection()->prepare('SELECT 1 FROM bienes WHERE institucion_id = ? AND lote = ? LIMIT 1');
        $stmt->execute([$institucionId, $lote]);

        return (bool) $stmt->fetchColumn();
    }

    /**
     * Un resumen por lote (conteo total y por estado, valor total) para la sección
     * "Lotes" de /bienes — evita mostrar de a una las decenas/cientos de filas casi
     * idénticas que genera crearLoteIdentico(). MIN(descripcion)/MIN(categoria) porque
     * todos los bienes de un mismo lote comparten esos datos (son el mismo artículo).
     */
    public static function listarLotes(int $institucionId, ?string $busqueda = null, ?int $categoriaId = null): array
    {
        $condiciones = ['b.institucion_id = ?', 'b.lote IS NOT NULL'];
        $params = [$institucionId];

        if ($categoriaId !== null) {
            $condiciones[] = 'b.categoria_id = ?';
            $params[] = $categoriaId;
        }

        if ($busqueda !== null && $busqueda !== '') {
            $termino = '%' . $busqueda . '%';
            $condiciones[] = '(b.lote LIKE ? OR b.descripcion LIKE ?)';
            array_push($params, $termino, $termino);
        }

        $stmt = Database::connection()->prepare(
            'SELECT b.lote, MIN(b.descripcion) AS descripcion, MIN(c.nombre) AS categoria_nombre,
                    COUNT(*) AS total,
                    SUM(CASE WHEN b.estado = "activo" THEN 1 ELSE 0 END) AS activos,
                    SUM(CASE WHEN b.estado = "reintegrado" THEN 1 ELSE 0 END) AS reintegrados,
                    SUM(CASE WHEN b.estado = "trasladado" THEN 1 ELSE 0 END) AS trasladados,
                    SUM(CASE WHEN b.estado = "en_reparacion" THEN 1 ELSE 0 END) AS en_reparacion,
                    SUM(CASE WHEN b.estado = "dado_de_baja" THEN 1 ELSE 0 END) AS dados_de_baja,
                    SUM(b.valor) AS valor_total,
                    -- Lo que queda del código en la cartera (ver sqlUnidadEnCartera).
                    SUM(CASE WHEN ' . self::sqlUnidadEnCartera() . ' THEN 1 ELSE 0 END) AS en_cartera,
                    SUM(CASE WHEN ' . self::sqlUnidadEnCartera() . ' THEN b.valor ELSE 0 END) AS valor_en_cartera
             FROM bienes b
             LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
             WHERE ' . implode(' AND ', $condiciones) . '
             GROUP BY b.lote
             ORDER BY b.lote'
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * El bien "resumen" de un código con varias unidades: el renglón de la cartera de la
     * Alcaldía registrado como un bien suelto con el MISMO código que el lote (p. ej. el bien
     * 200033042 "178 SILLAS UNIVERSITARIAS"), además de sus unidades 200033042-001…-178.
     * null si el código no tiene uno. Con $bloquear, lo lee con FOR UPDATE (en transacción).
     */
    public static function resumenDeCodigo(int $institucionId, string $lote, bool $bloquear = false): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, institucion_id, codigo_identificacion, descripcion, valor, estado
             FROM bienes
             WHERE institucion_id = ? AND codigo_identificacion = ? AND lote IS NULL
             ORDER BY id LIMIT 1' . ($bloquear ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$institucionId, $lote]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Ajusta la descripción, el valor y el estado de un bien resumen (ver resumenDeCodigo):
     * pasa a 'reintegrado' cuando ya no queda ninguna unidad de su placa en cartera.
     */
    public static function actualizarResumenDeCodigo(int $id, string $descripcion, float $valor, string $estado): void
    {
        $stmt = Database::connection()->prepare('UPDATE bienes SET descripcion = ?, valor = ?, estado = ? WHERE id = ?');
        $stmt->execute([$descripcion, $valor, $estado, $id]);
    }

    /**
     * La cartera por PLACA: una fila por código con varias unidades (bienes.lote) o por bien
     * suelto, con cuántas unidades quedan en cartera (activas o en reparación), cuántas se
     * reintegraron o se dieron de baja, y su valor. null = todas las instituciones.
     */
    public static function carteraPorPlaca(?int $institucionId): array
    {
        // Las unidades de una placa cuentan con la regla de la cartera (sin "Sin cartera"); un
        // bien suelto, por su estado, como siempre.
        $enCartera = '(CASE WHEN b.lote IS NOT NULL THEN ' . self::sqlUnidadEnCartera() . ' ELSE b.estado IN ("activo", "en_reparacion") END)';
        $sql = 'SELECT MIN(i.nombre) AS institucion_nombre, COALESCE(b.lote, b.codigo_identificacion) AS placa,
                       MIN(b.descripcion) AS descripcion, MIN(b.marca) AS marca, MIN(c.nombre) AS categoria_nombre,
                       SUM(CASE WHEN ' . $enCartera . ' THEN 1 ELSE 0 END) AS en_cartera,
                       SUM(CASE WHEN b.estado = "reintegrado" THEN 1 ELSE 0 END) AS reintegradas,
                       SUM(CASE WHEN b.estado = "trasladado" THEN 1 ELSE 0 END) AS trasladadas,
                       SUM(CASE WHEN b.estado = "dado_de_baja" THEN 1 ELSE 0 END) AS dadas_de_baja,
                       MIN(b.valor) AS valor_unitario,
                       SUM(CASE WHEN ' . $enCartera . ' THEN b.valor ELSE 0 END) AS valor_en_cartera
                FROM bienes b
                JOIN instituciones i ON i.id = b.institucion_id
                LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
                -- El bien "resumen" de un código con unidades (ver resumenDeCodigo) es el mismo
                -- código: se cuentan sus unidades, no se suma también el resumen.
                WHERE NOT ' . self::sqlEsRenglonDePlaca();
        $params = [];
        if ($institucionId !== null) {
            $sql .= ' AND b.institucion_id = ?';
            $params[] = $institucionId;
        }

        $stmt = Database::connection()->prepare($sql . ' GROUP BY b.institucion_id, placa ORDER BY institucion_nombre, placa');
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Para verificar un lote de reintegro en la cartera de la Alcaldía (App\Services\VerificacionCartera):
     * por cada placa con unidades, cuántas deben seguir en la cartera recibida el $fechaCartera
     * y cuántas de otros lotes ya debían haberse descargado. Las unidades del lote $loteId no
     * cuentan aquí (son las que se verifican).
     *  - en_cartera: activas o en reparación, fuera de "Sin cartera".
     *  - aun_sin_descargar: reintegradas o trasladadas que la Alcaldía todavía no tenía para descargar (sin
     *    lote, en un lote pendiente o entregado después de la fecha de la cartera).
     *  - en_otros_lotes / otros_lotes: reintegradas en otros lotes ya entregados en esa fecha.
     *
     * @param list<string> $placas
     * @return array<string, array{en_cartera: int, aun_sin_descargar: int, en_otros_lotes: int, otros_lotes: list<int>}>
     */
    public static function unidadesDePlacasParaCartera(int $institucionId, array $placas, int $loteId, string $fechaCartera): array
    {
        if ($placas === []) {
            return [];
        }
        $salio = 'b.estado IN ("reintegrado", "trasladado")';
        $entregadoAntes = $salio . ' AND m.lote_reintegro_id <> ? AND l.estado = "reintegrado" AND l.reintegrado_fecha <= ?';
        $stmt = Database::connection()->prepare(
            'SELECT b.lote AS placa,
                    SUM(CASE WHEN ' . self::sqlUnidadEnCartera() . ' THEN 1 ELSE 0 END) AS en_cartera,
                    SUM(CASE WHEN ' . $salio . ' AND (m.lote_reintegro_id IS NULL OR m.lote_reintegro_id <> ?)
                              AND (l.id IS NULL OR l.estado <> "reintegrado" OR l.reintegrado_fecha > ?) THEN 1 ELSE 0 END) AS aun_sin_descargar,
                    SUM(CASE WHEN ' . $entregadoAntes . ' THEN 1 ELSE 0 END) AS en_otros_lotes,
                    GROUP_CONCAT(DISTINCT CASE WHEN ' . $entregadoAntes . ' THEN l.id END ORDER BY l.id) AS otros_lotes
             FROM bienes b
             LEFT JOIN movimientos m ON m.id = (SELECT MAX(m2.id) FROM movimientos m2 WHERE m2.bien_id = b.id AND m2.tipo IN ("reintegro", "traslado_externo"))
             LEFT JOIN lotes_reintegro l ON l.id = m.lote_reintegro_id
             WHERE b.institucion_id = ? AND b.lote IN (' . implode(',', array_fill(0, count($placas), '?')) . ')
             GROUP BY b.lote'
        );
        $stmt->execute([$loteId, $fechaCartera, $loteId, $fechaCartera, $loteId, $fechaCartera, $institucionId, ...$placas]);

        $resultado = [];
        foreach ($stmt->fetchAll() as $fila) {
            $resultado[(string) $fila['placa']] = [
                'en_cartera' => (int) $fila['en_cartera'],
                'aun_sin_descargar' => (int) $fila['aun_sin_descargar'],
                'en_otros_lotes' => (int) $fila['en_otros_lotes'],
                'otros_lotes' => $fila['otros_lotes'] !== null && $fila['otros_lotes'] !== ''
                    ? array_map('intval', explode(',', (string) $fila['otros_lotes'])) : [],
            ];
        }

        return $resultado;
    }

    /**
     * Resumen de un código con varias unidades (bienes.lote): cuántas hay en total, cuántas
     * quedan en cartera (activas o en reparación), reintegradas y dadas de baja. null si
     * el código no existe en la institución.
     */
    public static function resumenDeLote(int $institucionId, string $lote): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT b.lote, MIN(b.descripcion) AS descripcion, MIN(b.marca) AS marca,
                    MIN(b.categoria_id) AS categoria_id, MIN(c.nombre) AS categoria_nombre,
                    COUNT(*) AS total,
                    SUM(CASE WHEN ' . self::sqlUnidadEnCartera() . ' THEN 1 ELSE 0 END) AS en_cartera,
                    SUM(CASE WHEN b.estado = "reintegrado" THEN 1 ELSE 0 END) AS reintegradas,
                    SUM(CASE WHEN b.estado = "trasladado" THEN 1 ELSE 0 END) AS trasladadas,
                    SUM(CASE WHEN b.estado = "dado_de_baja" THEN 1 ELSE 0 END) AS dadas_de_baja,
                    SUM(CASE WHEN ' . self::sqlUnidadEnCartera() . ' THEN b.valor ELSE 0 END) AS valor_en_cartera
             FROM bienes b
             LEFT JOIN categorias_bienes c ON c.id = b.categoria_id
             WHERE b.institucion_id = ? AND b.lote = ?
             GROUP BY b.lote'
        );
        $stmt->execute([$institucionId, $lote]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Unidades de un código que siguen en cartera (activas o en reparación), contadas por
     * ubicación: cada espacio/persona de su asignación activa, y las que no tienen
     * asignación ("sin asignar", espacio y persona en null, sin_asignar = 1).
     */
    public static function disponiblesDeLotePorUbicacion(int $institucionId, string $lote): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT a.espacio_id, a.usuario_responsable_id,
                    MAX(CASE WHEN a.id IS NULL THEN 1 ELSE 0 END) AS sin_asignar,
                    MIN(CONCAT(e.codigo, " - ", e.nombre)) AS espacio_nombre,
                    MIN(' . self::sqlResponsable() . ') AS responsables_nombres,
                    COUNT(*) AS disponibles
             FROM bienes b
             LEFT JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
             LEFT JOIN espacios e ON e.id = a.espacio_id
             WHERE b.institucion_id = ? AND b.lote = ? AND ' . self::sqlUnidadEnCartera() . '
             GROUP BY a.espacio_id, a.usuario_responsable_id
             ORDER BY sin_asignar, espacio_nombre, responsables_nombres'
        );
        $stmt->execute([$institucionId, $lote]);

        return $stmt->fetchAll();
    }

    /**
     * Ids de $cantidad unidades del código en cartera y en esa ubicación, empezando por los
     * últimos consecutivos, BLOQUEADAS (FOR UPDATE) para reintegrarlas. Debe llamarse dentro
     * de una transacción. Puede devolver menos de las pedidas si ya no quedan.
     *
     * @return list<int>
     */
    public static function unidadesDeLoteParaReintegrar(int $institucionId, string $lote, ?int $espacioId, ?int $usuarioId, bool $sinAsignar, int $cantidad): array
    {
        $ubicacion = $sinAsignar
            ? 'a.id IS NULL'
            : 'a.id IS NOT NULL AND a.espacio_id <=> ? AND a.usuario_responsable_id <=> ?';
        $params = $sinAsignar ? [$institucionId, $lote] : [$institucionId, $lote, $espacioId, $usuarioId];

        $stmt = Database::connection()->prepare(
            'SELECT b.id
             FROM bienes b
             LEFT JOIN asignaciones a ON a.bien_id = b.id AND a.activa = 1
             WHERE b.institucion_id = ? AND b.lote = ? AND ' . self::sqlUnidadEnCartera() . ' AND ' . $ubicacion . '
             ORDER BY b.codigo_identificacion DESC, b.id DESC
             LIMIT ' . max(0, $cantidad) . '
             FOR UPDATE'
        );
        $stmt->execute($params);

        return array_values(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
    }

    private static function generarUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Condición SQL de motivoNoReintegrable() (sin la asignación activa, que los listados
     * ya exigen con su JOIN). Espera un parámetro: el nombre de la categoría protegida.
     */
    private static function sqlReglaReintegrable(): string
    {
        return " AND b.estado IN ('activo', 'en_reparacion') AND b.categoria_id IS NOT NULL"
            . ' AND b.categoria_id NOT IN (SELECT id FROM categorias_bienes WHERE nombre = ?)'
            . ' AND NOT ' . self::sqlEsRenglonDePlaca();
    }

    /**
     * Condición SQL: la unidad (alias b) sigue en la cartera de la Alcaldía: activa o en
     * reparación y fuera de la categoría "Sin cartera" (la que no se reintegra, solo admite
     * baja). Es lo que cuenta el renglón de la placa (App\Services\RenglonDePlaca) y lo único
     * que el reintegro por cantidad puede tomar.
     */
    private static function sqlUnidadEnCartera(): string
    {
        $sinCartera = Database::connection()->quote(Categoria::NOMBRE_CATEGORIA_PROTEGIDA);

        return '(b.estado IN ("activo", "en_reparacion")'
            . " AND (b.categoria_id IS NULL OR b.categoria_id NOT IN (SELECT id FROM categorias_bienes WHERE nombre = {$sinCartera})))";
    }

    /**
     * Condición SQL: el bien (alias b) es el renglón de la cartera de una placa con unidades
     * (sin lote y con el mismo código que el lote de sus unidades; ver resumenDeCodigo).
     */
    private static function sqlEsRenglonDePlaca(): string
    {
        return '(b.lote IS NULL AND EXISTS (SELECT 1 FROM bienes u WHERE u.institucion_id = b.institucion_id AND u.lote = b.codigo_identificacion))';
    }
}

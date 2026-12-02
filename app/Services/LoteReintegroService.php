<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\ErrorGuiado;
use App\Helpers\FechaMovimiento;
use App\Models\Auditoria;
use App\Models\LoteReintegro;
use App\Models\Movimiento;

/**
 * Reglas de los lotes de reintegro: generarlos (un lote por categoría), marcarlos como
 * reintegrados (entregados a la Alcaldía) y reabrirlos. Cada operación es todo o nada:
 * si algo no cumple, no cambia nada.
 *
 * Las reglas lanzan \DomainException con un mensaje para el usuario; cualquier otra
 * excepción es un error real y se reporta aparte.
 */
final class LoteReintegroService
{
    private const LARGO_MAXIMO_NOTA = 500;
    private const LARGO_MAXIMO_DESCRIPCION = 200;

    /**
     * Agrupa en lotes los reintegros sueltos seleccionados: UN LOTE POR CATEGORÍA (Muebles,
     * Tecnología…) y por institución, cada uno con su comprobante. Solo cuenta los
     * reintegros que siguen sin lote y a los que el usuario tiene acceso.
     *
     * @param ?int $institucionId null = todas (superusuario)
     * @param array<mixed> $movimientoIds
     * @return list<array{id: int, categoria: string, bienes: int}> lotes creados
     */
    public static function generarPorCategoria(?int $institucionId, array $movimientoIds, ?string $descripcion, ?string $observaciones): array
    {
        $movimientoIds = self::idsUnicos($movimientoIds);
        if ($movimientoIds === []) {
            throw new ErrorGuiado('No marcaste ningún reintegro.', 'Marca la casilla de cada reintegro que va en el lote y pulsa «Generar lote».');
        }
        $descripcion = self::textoOpcional($descripcion, 'La descripción', self::LARGO_MAXIMO_DESCRIPCION);
        $observaciones = self::textoOpcional($observaciones, 'Las observaciones');

        $seleccionados = array_flip($movimientoIds);
        $porInstitucion = [];
        foreach (Movimiento::pendientesDeLoteTodos($institucionId) as $movimiento) {
            if (isset($seleccionados[(int) $movimiento['id']])) {
                $porInstitucion[(int) $movimiento['institucion_id']][] = $movimiento;
            }
        }
        if ($porInstitucion === []) {
            throw new ErrorGuiado('Ninguno de los reintegros marcados se pudo agrupar: ya están en un lote o son de otra institución.',
                'Recarga la página: la lista mostrará solo los reintegros que siguen sin lote.');
        }

        return Database::transaccion(static function () use ($porInstitucion, $descripcion, $observaciones): array {
            $creados = [];
            foreach ($porInstitucion as $institucion => $movimientos) {
                $grupos = self::agruparPorCategoria($movimientos);
                $creados = [...$creados, ...self::crearPorCategoria($institucion, $grupos, FechaMovimiento::hoy(), $descripcion, $observaciones)];
            }

            return $creados;
        });
    }

    /**
     * Reparte movimientos de reintegro por la categoría de su bien. Los bienes sin
     * categoría forman su propio grupo, al final. Si los movimientos vienen de lotes
     * (al unificar), cada grupo recuerda de qué lotes salió.
     *
     * @param array<int, array<string, mixed>> $movimientos con id, categoria_id, categoria_nombre
     *        y, si ya estaban en un lote, lote_reintegro_id
     * @return list<array{categoria_id: ?int, categoria: string, movimientos: list<int>, origenes: list<int>}>
     */
    public static function agruparPorCategoria(array $movimientos): array
    {
        $grupos = [];
        foreach ($movimientos as $movimiento) {
            $categoriaId = $movimiento['categoria_id'] !== null ? (int) $movimiento['categoria_id'] : null;
            $clave = $categoriaId ?? 0;
            $grupos[$clave] ??= [
                'categoria_id' => $categoriaId,
                'categoria' => $categoriaId !== null ? (string) ($movimiento['categoria_nombre'] ?? '') : LoteReintegro::NOMBRE_SIN_CATEGORIA,
                'movimientos' => [],
                'origenes' => [],
            ];
            $grupos[$clave]['movimientos'][] = (int) $movimiento['id'];
            $origen = (int) ($movimiento['lote_reintegro_id'] ?? 0);
            if ($origen > 0 && !in_array($origen, $grupos[$clave]['origenes'], true)) {
                $grupos[$clave]['origenes'][] = $origen;
            }
        }

        foreach ($grupos as &$grupo) {
            sort($grupo['movimientos']);
            sort($grupo['origenes']);
        }
        unset($grupo);

        // Por nombre de categoría; "Sin categoría" siempre al final.
        usort($grupos, static fn (array $a, array $b): int => [$a['categoria_id'] === null, mb_strtolower($a['categoria'])]
            <=> [$b['categoria_id'] === null, mb_strtolower($b['categoria'])]);

        return $grupos;
    }

    /**
     * "#14 Muebles (3 bienes) y #15 Tecnología (1 bien)", para los mensajes.
     *
     * @param list<array{id: int, categoria: string, bienes: int}> $lotes
     */
    public static function resumenLotes(array $lotes): string
    {
        $partes = array_map(
            static fn (array $l): string => "#{$l['id']} {$l['categoria']} (" . $l['bienes'] . ($l['bienes'] === 1 ? ' bien)' : ' bienes)'),
            $lotes
        );
        $ultimo = array_pop($partes);

        return $partes === [] ? (string) $ultimo : implode(', ', $partes) . ' y ' . $ultimo;
    }

    /**
     * Crea un lote por cada grupo (ver agruparPorCategoria) y le pasa sus movimientos:
     * los sueltos se asignan; los que vienen de otros lotes se mueven y se anota el
     * origen. Si otra petición tocó alguno entre la lectura y ahora, se deshace todo.
     *
     * Con $receptor, los lotes nuevos son de TRASLADO a otra entidad (al unificar lotes de
     * traslado del mismo receptor) y llevan quién recibe; sin él, de reintegro.
     *
     * @param list<array{categoria_id: ?int, categoria: string, movimientos: list<int>, origenes: list<int>}> $grupos
     * @param array{nombre: string, dependencia: string, documento: string}|null $receptor
     * @return list<array{id: int, categoria: string, bienes: int}>
     */
    private static function crearPorCategoria(int $institucionId, array $grupos, string $fecha, ?string $descripcion, ?string $observaciones, ?array $receptor = null): array
    {
        return Database::transaccion(static function () use ($institucionId, $grupos, $fecha, $descripcion, $observaciones, $receptor): array {
            $tipoMovimiento = $receptor !== null ? 'traslado_externo' : 'reintegro';
            $creados = [];
            foreach ($grupos as $grupo) {
                $loteId = LoteReintegro::create([
                    'institucion_id' => $institucionId,
                    'fecha' => $fecha,
                    'destino_texto' => $descripcion,
                    'observaciones' => $observaciones,
                    'registrado_por' => Auth::id(),
                ] + ($receptor !== null ? ['tipo' => 'traslado', 'recibe_nombre' => $receptor['nombre'],
                    'recibe_dependencia' => $receptor['dependencia'], 'recibe_documento' => $receptor['documento']] : []));

                $asignados = $grupo['origenes'] === []
                    ? LoteReintegro::asignarMovimientos($loteId, $grupo['movimientos'], $tipoMovimiento)
                    : LoteReintegro::moverMovimientos($loteId, $grupo['movimientos'], $grupo['origenes'], $tipoMovimiento);
                if ($asignados !== count($grupo['movimientos'])) {
                    throw new ErrorGuiado('Otro usuario agrupó alguno de estos reintegros al mismo tiempo. No se aplicó ningún cambio.',
                        'Recarga la página y vuelve a generar el lote con los que quedan.');
                }
                if ($grupo['origenes'] !== []) {
                    LoteReintegro::registrarOrigenes($loteId, $grupo['origenes']);
                }

                Auditoria::registrar(Auth::id(), $institucionId, 'crear', 'lote_reintegro', $loteId, null, ($receptor !== null ? ['tipo' => 'traslado', 'recibe' => $receptor] : []) + [
                    'categoria' => $grupo['categoria'],
                    'movimientos' => $grupo['movimientos'],
                    'descripcion' => $descripcion,
                    'observaciones' => $observaciones,
                ] + ($grupo['origenes'] !== [] ? ['lotes_origen' => $grupo['origenes']] : []));

                $creados[] = ['id' => $loteId, 'categoria' => $grupo['categoria'], 'bienes' => count($grupo['movimientos'])];
            }

            return $creados;
        });
    }

    /**
     * Crea el lote de un traslado a otra entidad con todos sus movimientos (un solo lote:
     * tiene un solo receptor; el comprobante reparte las hojas por categoría). Va dentro de
     * la transacción del traslado. Devuelve el id del lote.
     *
     * @param list<int> $movimientoIds movimientos 'traslado_externo' recién creados
     * @param array{nombre: string, dependencia: string, documento: string} $receptor
     */
    public static function crearLoteDeTraslado(int $institucionId, array $movimientoIds, array $receptor, string $fecha, ?string $descripcion, ?string $observaciones): int
    {
        return Database::transaccion(static function () use ($institucionId, $movimientoIds, $receptor, $fecha, $descripcion, $observaciones): int {
            $loteId = LoteReintegro::create([
                'institucion_id' => $institucionId,
                'tipo' => 'traslado',
                'fecha' => $fecha,
                'destino_texto' => $descripcion,
                'observaciones' => $observaciones,
                'recibe_nombre' => $receptor['nombre'],
                'recibe_dependencia' => $receptor['dependencia'],
                'recibe_documento' => $receptor['documento'],
                'registrado_por' => Auth::id(),
            ]);
            if (LoteReintegro::asignarMovimientos($loteId, $movimientoIds, 'traslado_externo') !== count($movimientoIds)) {
                throw new ErrorGuiado('Otro usuario cambió alguno de estos bienes al mismo tiempo. No se aplicó ningún cambio.',
                    'Recarga la página y vuelve a registrar el traslado.');
            }
            Auditoria::registrar(Auth::id(), $institucionId, 'crear', 'lote_reintegro', $loteId, null, [
                'tipo' => 'traslado',
                'movimientos' => $movimientoIds,
                'recibe' => $receptor,
                'descripcion' => $descripcion,
                'observaciones' => $observaciones,
            ]);

            return $loteId;
        });
    }

    /**
     * Marca como 'reintegrado' uno o varios lotes pendientes (la entrega a la Alcaldía
     * ya se hizo). Después quedan bloqueados: no se unifican ni reciben reintegros nuevos.
     *
     * En un lote de traslado ($tipo = 'traslado') es la entrega a quien recibe.
     *
     * @param list<int> $loteIds
     * @return int cuántos lotes se marcaron
     */
    public static function marcarReintegrados(array $loteIds, string $fecha, ?string $nota, string $tipo = 'reintegro'): int
    {
        $loteIds = self::idsUnicos($loteIds);
        if ($loteIds === []) {
            throw new ErrorGuiado('No marcaste ningún lote.', 'Marca la casilla de cada lote que entregaste y vuelve a pulsar el botón.');
        }
        if ($error = FechaMovimiento::error($fecha)) {
            throw new ErrorGuiado('Fecha de entrega: ' . $error, 'Elige la fecha en que entregaste los bienes (entre el 01/01/2000 y hoy).');
        }
        $nota = self::textoOpcional($nota, 'La nota');

        return Database::transaccion(static function () use ($loteIds, $fecha, $nota, $tipo): int {
            $lotes = self::bloquearAccesibles($loteIds);
            foreach ($lotes as $lote) {
                if (($lote['tipo'] ?? 'reintegro') !== $tipo) {
                    throw new ErrorGuiado("El lote #{$lote['id']} es de " . ($tipo === 'traslado' ? 'reintegro' : 'traslado') . '. No se aplicó ningún cambio.',
                        'Márcalo desde su propia lista (' . ($tipo === 'traslado' ? 'Lotes de reintegro' : 'Lotes de traslado') . ').');
                }
                if ($lote['estado'] !== 'pendiente') {
                    throw new ErrorGuiado(self::noPendiente($lote), 'Recarga la página: verás el estado actual de cada lote.');
                }
            }

            if (LoteReintegro::marcarReintegrados($loteIds, $fecha, $nota, (int) Auth::id()) !== count($loteIds)) {
                throw new ErrorGuiado('Otro usuario cambió alguno de los lotes al mismo tiempo. No se aplicó ningún cambio.',
                    'Recarga la página para ver su estado actual y vuelve a intentarlo.');
            }

            foreach ($lotes as $lote) {
                Auditoria::registrar(Auth::id(), (int) $lote['institucion_id'], 'marcar_reintegrado', 'lote_reintegro', (int) $lote['id'],
                    ['estado' => 'pendiente'],
                    ['estado' => 'reintegrado', 'reintegrado_fecha' => $fecha, 'reintegrado_nota' => $nota]);
            }

            return count($loteIds);
        });
    }

    /**
     * Un lote de reintegro PENDIENTE pasa a lote de traslado: se registró como reintegro, pero
     * sus bienes van a otra entidad (otro colegio, o una dependencia o un funcionario de la
     * Alcaldía). Todo o nada, en una transacción con el lote bloqueado:
     *  - el lote queda de traslado, con quien recibe (las mismas reglas de TrasladoService);
     *  - sus movimientos pasan de reintegro a traslado a otra entidad, con el destino nuevo;
     *  - sus bienes pasan de «Reintegrado» a «Trasladado» y el renglón de cada placa se pone
     *    al día (RenglonDePlaca);
     *  - la auditoría guarda cómo estaba cada cosa antes, para poder revisarlo o deshacerlo.
     * El lote conserva su número, su fecha y sus observaciones. Un lote ya entregado no se
     * cambia (su comprobante es lo que se entregó): primero se reabre.
     *
     * @param array<string, mixed> $receptor nombre, dependencia y documento de quien recibe
     * @return array{bienes: int, destino: string}
     */
    public static function pasarATraslado(int $loteId, array $receptor): array
    {
        $receptor = TrasladoService::receptorValido($receptor);
        $destino = TrasladoService::destinoTexto($receptor);

        return Database::transaccion(static function () use ($loteId, $receptor, $destino): array {
            [$lote] = self::bloquearAccesibles([$loteId]);
            if (($lote['tipo'] ?? 'reintegro') !== 'reintegro') {
                throw new ErrorGuiado("El lote #{$loteId} ya es un lote de traslado.", 'Ábrelo desde «Lotes de traslado».');
            }
            if ($lote['estado'] === 'reintegrado') {
                throw new ErrorGuiado("El lote #{$loteId} ya se entregó a la Alcaldía como reintegro, así que no se cambia.",
                    'Si en realidad fue un traslado, primero reábrelo («¿Se marcó por error? Reabrir el lote») y luego pásalo a traslado.');
            }
            if ($lote['estado'] !== 'pendiente') {
                throw new ErrorGuiado(self::noPendiente($lote), 'Recarga la página: verás el estado actual del lote.');
            }

            $salidas = LoteReintegro::salidasDelLote($loteId);
            if ($salidas === []) {
                throw new ErrorGuiado("El lote #{$loteId} no tiene bienes, así que no hay nada que trasladar.", 'Recarga la página para ver el lote.');
            }
            // Cada bien debe seguir «Reintegrado» por este lote. Si alguno se reactivó, volvió a
            // salir o es «Sin cartera» (que solo sale por baja), no se cambia nada.
            $noAptos = array_values(array_filter($salidas, static fn (array $s): bool => $s['estado'] !== 'reintegrado'
                || $s['es_ultima_salida'] !== 1 || $s['categoria_nombre'] === \App\Models\Categoria::NOMBRE_CATEGORIA_PROTEGIDA));
            if ($noAptos !== []) {
                $codigos = implode(', ', array_slice(array_column($noAptos, 'codigo_identificacion'), 0, 10)) . (count($noAptos) > 10 ? '…' : '');
                throw new ErrorGuiado("No se pasó el lote #{$loteId} a traslado: " . (count($noAptos) === 1
                        ? '1 de sus bienes ya no está «Reintegrado» por este lote o es «Sin cartera»'
                        : count($noAptos) . ' de sus bienes ya no están «Reintegrados» por este lote o son «Sin cartera»') . " ({$codigos}).",
                    'Revisa ' . (count($noAptos) === 1 ? 'ese bien' : 'esos bienes') . ' en su ficha (por ejemplo, si se reactivó) y vuelve a intentarlo. No se cambió nada.');
            }

            $bienIds = array_column($salidas, 'bien_id');
            if (LoteReintegro::cambiarATraslado($loteId, $receptor) !== 1
                || Movimiento::reintegrosDelLoteATraslado($loteId, $destino) !== count($salidas)
                || \App\Models\Bien::reintegradosATrasladados($bienIds) !== count(array_unique($bienIds))) {
                throw new ErrorGuiado('Otro usuario cambió el lote o alguno de sus bienes al mismo tiempo. No se aplicó ningún cambio.',
                    'Recarga la página y vuelve a intentarlo.');
            }

            $institucionId = (int) $lote['institucion_id'];
            Auditoria::registrar(Auth::id(), $institucionId, 'pasar_a_traslado', 'lote_reintegro', $loteId,
                ['tipo' => 'reintegro', 'estado' => $lote['estado'], 'bienes' => count($salidas)],
                ['tipo' => 'traslado', 'recibe_nombre' => $receptor['nombre'], 'recibe_dependencia' => $receptor['dependencia'],
                    'recibe_documento' => $receptor['documento']]);
            foreach ($salidas as $salida) {
                Auditoria::registrar(Auth::id(), $institucionId, 'pasar_a_traslado', 'bien', $salida['bien_id'],
                    ['estado' => 'reintegrado', 'movimiento_id' => $salida['movimiento_id'], 'tipo_movimiento' => 'reintegro', 'destino' => $salida['destino_texto']],
                    ['estado' => 'trasladado', 'tipo_movimiento' => 'traslado_externo', 'destino' => $destino, 'lote_reintegro_id' => $loteId]);
            }
            RenglonDePlaca::sincronizarDe($salidas, "El lote #{$loteId} pasó a traslado");

            return ['bienes' => count($salidas), 'destino' => $destino];
        });
    }

    /**
     * Devuelve un lote 'reintegrado' a 'pendiente' (se marcó por error). El rol (rector o
     * superusuario) lo valida el controlador; aquí, el motivo y el estado.
     */
    public static function reabrir(int $loteId, string $motivo): void
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw new ErrorGuiado('Falta el motivo para reabrir el lote.', 'Escribe por qué se reabre (por ejemplo «La Alcaldía devolvió el formato para corregirlo») y vuelve a pulsar «Reabrir».');
        }
        $motivo = self::textoOpcional($motivo, 'El motivo');

        Database::transaccion(static function () use ($loteId, $motivo): void {
            [$lote] = self::bloquearAccesibles([$loteId]);
            if ($lote['estado'] !== 'reintegrado') {
                throw new ErrorGuiado("El lote #{$loteId} no está reintegrado, así que no hay nada que reabrir.", 'Recarga la página para ver su estado actual.');
            }

            if (LoteReintegro::reabrir($loteId) !== 1) {
                throw new ErrorGuiado('Otro usuario cambió el lote al mismo tiempo. No se aplicó ningún cambio.', 'Recarga la página y vuelve a intentarlo.');
            }

            Auditoria::registrar(Auth::id(), (int) $lote['institucion_id'], 'reabrir', 'lote_reintegro', $loteId,
                ['estado' => 'reintegrado', 'reintegrado_fecha' => $lote['reintegrado_fecha'], 'reintegrado_nota' => $lote['reintegrado_nota']],
                ['estado' => 'pendiente', 'motivo' => $motivo]);
        });
    }

    /**
     * Vista previa de una unificación, SIN cambiar nada: qué lotes nuevos saldrían (uno
     * por categoría) y de qué lotes viene cada uno. Aplica las mismas reglas que unificar().
     *
     * $tipo: 'reintegro' o 'traslado' (solo se unifican lotes de un mismo tipo; los de
     * traslado, además, del mismo receptor, que se devuelve para mostrarlo).
     *
     * @param array<mixed> $loteIds
     * @return array{lotes: array, grupos: list<array{categoria_id: ?int, categoria: string, movimientos: list<int>, origenes: list<int>}>, bienesPorLote: array<int, int>,
     *     receptor: array{nombre: string, dependencia: string, documento: string}|null}
     */
    public static function previsualizarUnificacion(array $loteIds, string $tipo = 'reintegro'): array
    {
        $loteIds = self::idsUnicos($loteIds);
        $lotes = self::accesibles(LoteReintegro::buscarVarios($loteIds), $loteIds);
        ['receptor' => $receptor] = self::validarParaUnificar($lotes, $tipo);
        [$grupos, $bienesPorLote] = self::gruposParaUnificar($loteIds, $tipo);

        return ['lotes' => $lotes, 'grupos' => $grupos, 'bienesPorLote' => $bienesPorLote, 'receptor' => $receptor];
    }

    /**
     * Une los lotes pendientes seleccionados y reparte sus bienes en lotes nuevos, UNO POR
     * CATEGORÍA (con un solo lote mixto, lo separa por categoría). Los lotes de origen
     * pasan a 'unificado' y queda anotado a qué lotes nuevos fue cada uno. Todo o nada.
     *
     * Los lotes de traslado se unifican igual, solo si van al mismo receptor: los lotes
     * nuevos son de traslado y lo conservan (nunca cambia a quién se entregan los bienes).
     *
     * @param array<mixed> $loteIds
     * @return list<array{id: int, categoria: string, bienes: int}> lotes nuevos
     */
    public static function unificar(array $loteIds, ?string $descripcion, ?string $observaciones, string $tipo = 'reintegro'): array
    {
        $loteIds = self::idsUnicos($loteIds);
        $descripcion = self::textoOpcional($descripcion, 'La descripción', self::LARGO_MAXIMO_DESCRIPCION)
            ?? self::descripcionUnificacion($loteIds);
        $observaciones = self::textoOpcional($observaciones, 'Las observaciones');

        return Database::transaccion(static function () use ($loteIds, $descripcion, $observaciones, $tipo): array {
            $lotes = self::bloquearAccesibles($loteIds);
            ['institucion' => $institucionId, 'receptor' => $receptor] = self::validarParaUnificar($lotes, $tipo);
            [$grupos] = self::gruposParaUnificar($loteIds, $tipo);

            $creados = self::crearPorCategoria($institucionId, $grupos, FechaMovimiento::hoy(), $descripcion, $observaciones, $receptor);

            if (LoteReintegro::marcarUnificados($loteIds, (int) Auth::id()) !== count($loteIds)) {
                throw new ErrorGuiado('Otro usuario cambió alguno de los lotes al mismo tiempo. No se aplicó ningún cambio.',
                    'Recarga la página para ver su estado actual y vuelve a intentarlo.');
            }

            // A qué lotes nuevos fue cada lote de origen (crearPorCategoria respeta el orden de los grupos).
            $destinos = array_fill_keys($loteIds, []);
            foreach ($grupos as $i => $grupo) {
                foreach ($grupo['origenes'] as $origen) {
                    $destinos[$origen][] = $creados[$i]['id'];
                }
            }
            foreach ($lotes as $lote) {
                Auditoria::registrar(Auth::id(), $institucionId, 'unificar', 'lote_reintegro', (int) $lote['id'],
                    ['estado' => 'pendiente', 'tipo' => $tipo],
                    ['estado' => 'unificado', 'lotes_destino' => $destinos[(int) $lote['id']]]);
            }

            return $creados;
        });
    }

    /**
     * ¿La unificación dejaría todo igual? Pasa cuando cada lote nuevo vendría de un solo
     * lote y cada lote iría a un solo lote nuevo (p. ej. un lote que ya es de una sola
     * categoría, o un lote de Muebles con otro de Tecnología).
     *
     * @param list<array{origenes: list<int>}> $grupos
     */
    public static function esUnificacionSinCambios(array $grupos): bool
    {
        $vecesPorOrigen = [];
        foreach ($grupos as $grupo) {
            if (count($grupo['origenes']) !== 1) {
                return false;
            }
            $vecesPorOrigen[$grupo['origenes'][0]] = ($vecesPorOrigen[$grupo['origenes'][0]] ?? 0) + 1;
        }

        return max($vecesPorOrigen ?: [0]) <= 1;
    }

    /**
     * Descripción por defecto de los lotes nuevos: "Unificación de los lotes #3, #5 y #8"
     * o "Separación por categoría del lote #3".
     *
     * @param list<int> $loteIds
     */
    public static function descripcionUnificacion(array $loteIds): string
    {
        if (count($loteIds) === 1) {
            return "Separación por categoría del lote #{$loteIds[0]}";
        }
        if (count($loteIds) > 8) {
            return 'Unificación de ' . count($loteIds) . ' lotes';
        }

        $numeros = array_map(static fn (int $id): string => "#{$id}", $loteIds);
        $ultimo = array_pop($numeros);

        return 'Unificación de los lotes ' . implode(', ', $numeros) . ' y ' . $ultimo;
    }

    /** "Pendiente", "Reintegrado"… para los mensajes. */
    public static function etiquetaEstado(string $estado): string
    {
        return LoteReintegro::ESTADOS[$estado] ?? $estado;
    }

    /**
     * Reglas para unificar: todos del tipo esperado (no se mezclan reintegros con
     * traslados), pendientes y de una misma sede. Los de traslado, además, del MISMO
     * receptor (mismoReceptor()): el comprobante lleva uno solo. Devuelve la sede y
     * el receptor tal como lo tiene el primer lote (null si son de reintegro).
     *
     * @param non-empty-array $lotes
     * @return array{institucion: int, receptor: array{nombre: string, dependencia: string, documento: string}|null}
     */
    private static function validarParaUnificar(array $lotes, string $tipo = 'reintegro'): array
    {
        $esTraslado = $tipo === 'traslado';
        foreach ($lotes as $lote) {
            if (($lote['tipo'] ?? 'reintegro') !== $tipo) {
                throw new ErrorGuiado("El lote #{$lote['id']} es de " . ($esTraslado ? 'reintegro' : 'traslado') . ', y no se mezclan reintegros con traslados. No se aplicó ningún cambio.',
                    'Unifica ' . ($esTraslado ? 'los lotes de reintegro desde «Lotes de reintegro»' : 'los lotes de traslado desde «Lotes de traslado»') . '.');
            }
            if ($lote['estado'] !== 'pendiente') {
                throw new ErrorGuiado(self::noPendiente($lote), 'Recarga la página: verás el estado actual de cada lote.');
            }
        }

        $sedes = array_unique(array_map(static fn (array $l): int => (int) $l['institucion_id'], $lotes));
        if (count($sedes) > 1) {
            throw new ErrorGuiado('Los lotes marcados son de sedes distintas, y solo se unifican lotes de una misma sede. No se aplicó ningún cambio.',
                'Marca solo lotes de la misma sede (filtra la lista por institución) y vuelve a intentarlo.');
        }

        $receptor = null;
        if ($esTraslado) {
            $primero = reset($lotes);
            $receptor = self::receptorDeLote($primero);
            foreach ($lotes as $lote) {
                if (!self::mismoReceptor($receptor, self::receptorDeLote($lote))) {
                    throw new ErrorGuiado("El lote #{$lote['id']} va a otro receptor ({$lote['recibe_nombre']} – {$lote['recibe_dependencia']}) que el lote #{$primero['id']} "
                        . "({$receptor['nombre']} – {$receptor['dependencia']}). Solo se unifican lotes de traslado que van al mismo receptor. No se aplicó ningún cambio.",
                        'Marca solo los lotes que van a la misma persona y dependencia (la columna «Quién recibe» de la lista).');
                }
            }
        }

        return ['institucion' => (int) reset($sedes), 'receptor' => $receptor];
    }

    /**
     * Quién recibe un lote de traslado.
     *
     * @param array<string, mixed> $lote
     * @return array{nombre: string, dependencia: string, documento: string}
     */
    private static function receptorDeLote(array $lote): array
    {
        return ['nombre' => (string) ($lote['recibe_nombre'] ?? ''), 'dependencia' => (string) ($lote['recibe_dependencia'] ?? ''),
            'documento' => (string) ($lote['recibe_documento'] ?? '')];
    }

    /**
     * ¿Es el mismo receptor? Nombre, dependencia y documento iguales sin distinguir
     * mayúsculas ni espacios de más («María  Pérez» = «maría pérez»).
     *
     * @param array{nombre: string, dependencia: string, documento: string} $a
     * @param array{nombre: string, dependencia: string, documento: string} $b
     */
    public static function mismoReceptor(array $a, array $b): bool
    {
        $normal = static fn (string $texto): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $texto)));
        foreach (['nombre', 'dependencia', 'documento'] as $campo) {
            if ($normal($a[$campo]) !== $normal($b[$campo])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Grupos por categoría de los bienes de los lotes, y cuántos bienes tiene cada lote.
     *
     * @param list<int> $loteIds
     * @return array{0: list<array{categoria_id: ?int, categoria: string, movimientos: list<int>, origenes: list<int>}>, 1: array<int, int>}
     */
    private static function gruposParaUnificar(array $loteIds, string $tipo = 'reintegro'): array
    {
        $movimientos = LoteReintegro::movimientosDeLotes($loteIds, $tipo === 'traslado' ? 'traslado_externo' : 'reintegro');
        if ($movimientos === []) {
            throw new ErrorGuiado('Los lotes marcados no tienen bienes para unificar.', 'Marca lotes que tengan bienes y vuelve a intentarlo.');
        }

        $grupos = self::agruparPorCategoria($movimientos);
        if (self::esUnificacionSinCambios($grupos)) {
            throw new ErrorGuiado(count($loteIds) === 1
                ? "El lote #{$loteIds[0]} ya es de una sola categoría: no hay nada que separar."
                : 'Los lotes marcados ya están separados por categoría y no comparten ninguna: no hay nada que unificar.',
                'No hace falta hacer nada: cada lote ya tiene su comprobante por categoría.');
        }

        $bienesPorLote = array_fill_keys($loteIds, 0);
        foreach ($movimientos as $movimiento) {
            $bienesPorLote[(int) $movimiento['lote_reintegro_id']]++;
        }

        return [$grupos, $bienesPorLote];
    }

    /**
     * Bloquea los lotes y comprueba que existan todos y que sean de la sede del usuario
     * (el superusuario puede operar sobre cualquiera).
     *
     * @param list<int> $loteIds
     * @return non-empty-array
     */
    private static function bloquearAccesibles(array $loteIds): array
    {
        return self::accesibles(LoteReintegro::bloquear($loteIds), $loteIds);
    }

    /**
     * @param list<int> $loteIds
     * @return non-empty-array
     */
    private static function accesibles(array $lotes, array $loteIds): array
    {
        if ($loteIds === []) {
            throw new ErrorGuiado('No marcaste ningún lote.', 'Marca la casilla de cada lote y vuelve a pulsar el botón.');
        }
        if ($lotes === [] || count($lotes) !== count($loteIds)) {
            throw new ErrorGuiado('Alguno de los lotes marcados ya no existe. No se aplicó ningún cambio.', 'Recarga la página y vuelve a marcarlos.');
        }

        foreach ($lotes as $lote) {
            if (!Auth::esSuperusuario() && (int) $lote['institucion_id'] !== Auth::institucionId()) {
                throw new ErrorGuiado("El lote #{$lote['id']} es de otra institución. No se aplicó ningún cambio.", 'Marca solo lotes de tu institución.');
            }
        }

        return $lotes;
    }

    private static function noPendiente(array $lote): string
    {
        $estado = ($lote['tipo'] ?? 'reintegro') === 'traslado' && $lote['estado'] === 'reintegrado'
            ? 'Entregado' : self::etiquetaEstado((string) $lote['estado']);

        return "El lote #{$lote['id']} ya no está pendiente (está «{$estado}»). No se aplicó ningún cambio.";
    }

    private static function textoOpcional(?string $texto, string $nombre, int $maximo = self::LARGO_MAXIMO_NOTA): ?string
    {
        $texto = trim((string) $texto);
        if ($texto === '') {
            return null;
        }
        if (mb_strlen($texto) > $maximo) {
            throw new ErrorGuiado("{$nombre} tiene más de {$maximo} caracteres.", 'Acórtalo y vuelve a intentarlo.');
        }

        return $texto;
    }

    /**
     * @param array<mixed> $ids
     * @return list<int>
     */
    public static function idsUnicos(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    }
}

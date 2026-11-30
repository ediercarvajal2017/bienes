<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\ErrorGuiado;
use App\Models\Asignacion;
use App\Models\Auditoria;
use App\Models\Bien;
use App\Models\Movimiento;

/**
 * Salida de un bien de la institución, con la misma regla (Bien::guiaNoReintegrable) y los
 * mismos pasos para todos los caminos:
 *  - reintegro (devolución a la Alcaldía): la ficha del bien (MovimientoController), el
 *    reintegro masivo, por cantidad y la aprobación de una solicitud de un docente;
 *  - traslado a otra entidad (otro colegio, una dependencia o un funcionario de la Alcaldía):
 *    TrasladoService, con el comprobante FO-ADMI-009 marcado en TRASLADO.
 */
final class ReintegroService
{
    /** Lo que cambia entre un reintegro y un traslado a otra entidad. */
    private const SALIDAS = [
        'reintegro' => ['movimiento' => 'reintegro', 'estado' => 'reintegrado', 'auditoria' => 'reintegrar',
            'noSe' => 'No se puede reintegrar', 'renglon' => 'Reintegro de la unidad'],
        'traslado' => ['movimiento' => 'traslado_externo', 'estado' => 'trasladado', 'auditoria' => 'trasladar_externo',
            'noSe' => 'No se puede trasladar', 'renglon' => 'Traslado a otra entidad de la unidad'],
    ];

    /**
     * Registra el movimiento de reintegro, cierra la asignación, pasa el bien a
     * "reintegrado" y lo audita, todo en una transacción (se une a la que ya esté abierta).
     *
     * Si el bien es una unidad de una placa, pone al día su renglón de la cartera
     * (RenglonDePlaca). Los reintegros de muchas unidades pasan $sincronizarRenglon = false y
     * lo sincronizan una sola vez al final.
     *
     * @param array<string, mixed> $extraAuditoria datos adicionales para el registro de auditoría
     * @return int id del movimiento de reintegro creado
     * @throws \DomainException si el bien no se puede reintegrar
     */
    public static function reintegrar(
        array $bien,
        ?array $asignacionActiva,
        string $fecha,
        string $destino,
        ?string $observaciones,
        array $extraAuditoria = [],
        bool $sincronizarRenglon = true
    ): int {
        return self::registrarSalida('reintegro', $bien, $asignacionActiva, $fecha, $destino, $observaciones, $extraAuditoria, $sincronizarRenglon);
    }

    /**
     * Lo mismo que reintegrar(), para un traslado a otra entidad: el movimiento es
     * 'traslado_externo' y el bien queda "trasladado". $destino: a quién se entregó
     * («I.E. San José — María Pérez»). El lote de traslado lo arma TrasladoService.
     *
     * @param array<string, mixed> $extraAuditoria
     * @return int id del movimiento de traslado creado
     */
    public static function trasladar(
        array $bien,
        ?array $asignacionActiva,
        string $fecha,
        string $destino,
        ?string $observaciones,
        array $extraAuditoria = [],
        bool $sincronizarRenglon = true
    ): int {
        return self::registrarSalida('traslado', $bien, $asignacionActiva, $fecha, $destino, $observaciones, $extraAuditoria, $sincronizarRenglon);
    }

    /** @param array<string, mixed> $extraAuditoria */
    private static function registrarSalida(
        string $salida,
        array $bien,
        ?array $asignacionActiva,
        string $fecha,
        string $destino,
        ?string $observaciones,
        array $extraAuditoria,
        bool $sincronizarRenglon
    ): int {
        $como = self::SALIDAS[$salida];
        if ($guia = Bien::guiaNoReintegrable($bien, $asignacionActiva !== null, $salida)) {
            throw new ErrorGuiado($como['noSe'] . ' ' . ($bien['codigo_identificacion'] ?? 'el bien') . ': ' . $guia['motivo'] . '.',
                $guia['queHacer'], $guia['accion']);
        }

        $bienId = (int) $bien['id'];

        return Database::transaccion(static function () use ($como, $bien, $bienId, $asignacionActiva, $fecha, $destino, $observaciones, $extraAuditoria, $sincronizarRenglon): int {
            $movimientoId = Movimiento::crear([
                'bien_id' => $bienId,
                'tipo' => $como['movimiento'],
                'fecha' => $fecha,
                'responsable_id' => Auth::id(),
                'espacio_origen_id' => $asignacionActiva['espacio_id'] ?? null,
                'persona_origen_id' => $asignacionActiva['usuario_responsable_id'] ?? null,
                'espacio_destino_id' => null,
                'destino_texto' => $destino,
                'observaciones' => $observaciones,
            ]);

            Asignacion::cerrarActivasDe($bienId);
            Bien::cambiarEstado($bienId, $como['estado']);
            Auditoria::registrar(Auth::id(), (int) $bien['institucion_id'], $como['auditoria'], 'bien', $bienId,
                ['estado' => $bien['estado'], 'espacio_id' => $asignacionActiva['espacio_id'] ?? null,
                    'usuario_responsable_id' => $asignacionActiva['usuario_responsable_id'] ?? null],
                ['estado' => $como['estado'], 'destino' => $destino, 'fecha' => $fecha] + $extraAuditoria);

            if ($sincronizarRenglon) {
                RenglonDePlaca::sincronizarDe([$bien], $como['renglon'] . ' ' . $bien['codigo_identificacion']);
            }

            return $movimientoId;
        });
    }
}

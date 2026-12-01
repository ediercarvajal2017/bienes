<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\ErrorGuiado;
use App\Helpers\FechaMovimiento;
use App\Models\Asignacion;
use App\Models\Bien;

/**
 * Traslado de bienes a otra entidad (otro colegio, o una dependencia o un funcionario de la
 * Alcaldía), en un solo paso: el usuario elige los bienes, escribe quién recibe y la fecha;
 * MIA los saca de la institución (quedan "trasladados", ReintegroService::trasladar) y arma
 * su lote de traslado, con el comprobante FO-ADMI-009 marcado en TRASLADO. Todo o nada.
 *
 * No es el «Trasladar» interno (cambiar de espacio, de persona o de sede): ese no saca el
 * bien de la institución (CicloVidaBien).
 */
final class TrasladoService
{
    /** Lo que cabe en lotes_reintegro (migración 041) y en movimientos. */
    public const LARGO_NOMBRE = 150;
    public const LARGO_DEPENDENCIA = 150;
    public const LARGO_DOCUMENTO = 30;
    public const LARGO_OBSERVACIONES = 500;

    /**
     * Traslada los bienes elegidos. Si alguno ya no cumple la regla (lo reintegraron, quedó
     * sin asignación…), no se traslada ninguno: el comprobante debe llevar exactamente lo
     * que el usuario eligió.
     *
     * @param array<mixed> $bienIds
     * @param array<mixed> $receptor nombre, dependencia y documento de quien recibe (sin validar)
     * @return array{lote: int, bienes: int}
     */
    public static function trasladar(int $institucionId, array $bienIds, array $receptor, string $fecha, ?string $observaciones): array
    {
        $bienIds = array_values(array_unique(array_filter(array_map('intval', $bienIds), static fn (int $id): bool => $id > 0)));
        if ($bienIds === []) {
            throw new ErrorGuiado('No elegiste ningún bien para trasladar.',
                'Marca la casilla de cada bien que se traslada (o escanea su QR) y vuelve a pulsar «Trasladar».');
        }
        $receptor = self::receptorValido($receptor);
        if ($error = FechaMovimiento::error($fecha)) {
            throw new ErrorGuiado('Fecha del traslado: ' . $error, 'Elige una fecha entre el 01/01/2000 y hoy y vuelve a pulsar «Trasladar».',
                null, ['fecha' => 'Elige una fecha válida.']);
        }
        $observaciones = self::observacionesValidas($observaciones);
        $destino = self::destinoTexto($receptor);

        return Database::transaccion(static function () use ($institucionId, $bienIds, $receptor, $fecha, $observaciones, $destino): array {
            $movimientos = [];
            $trasladados = [];
            foreach ($bienIds as $bienId) {
                $bien = Bien::find($bienId);
                if ($bien === null || (int) $bien['institucion_id'] !== $institucionId) {
                    throw new ErrorGuiado('Uno de los bienes elegidos no es de esta institución o ya no existe. No se trasladó ninguno.',
                        'Recarga la lista, revisa la selección y vuelve a pulsar «Trasladar».');
                }
                $movimientos[] = ReintegroService::trasladar($bien, Asignacion::activaDe($bienId), $fecha, $destino, $observaciones,
                    ['recibe' => $receptor], false);
                $trasladados[] = $bien;
            }
            // El renglón de la cartera de cada placa tocada, una sola vez (no por unidad).
            RenglonDePlaca::sincronizarDe($trasladados, 'Traslado a otra entidad de bienes seleccionados');

            $loteId = LoteReintegroService::crearLoteDeTraslado($institucionId, $movimientos, $receptor, $fecha, null, $observaciones);

            return ['lote' => $loteId, 'bienes' => count($movimientos)];
        });
    }

    /**
     * Nombre, dependencia y documento de quien recibe: obligatorios y con su tope de largo.
     * El error marca el campo que falta.
     *
     * @param array<mixed> $receptor
     * @return array{nombre: string, dependencia: string, documento: string}
     */
    public static function receptorValido(array $receptor): array
    {
        return [
            'nombre' => self::campoReceptor($receptor, 'nombre', 'recibe_nombre', 'el nombre de quien recibe', self::LARGO_NOMBRE, 'Ej. María Pérez Gómez'),
            'dependencia' => self::campoReceptor($receptor, 'dependencia', 'recibe_dependencia', 'la dependencia o institución que recibe', self::LARGO_DEPENDENCIA, 'Ej. I.E. San José'),
            'documento' => self::campoReceptor($receptor, 'documento', 'recibe_documento', 'el documento de quien recibe', self::LARGO_DOCUMENTO, 'Ej. 43123456'),
        ];
    }

    /** @param array<mixed> $receptor */
    private static function campoReceptor(array $receptor, string $clave, string $campo, string $que, int $maximo, string $ejemplo): string
    {
        $texto = trim(preg_replace('/\s+/u', ' ', (string) ($receptor[$clave] ?? '')) ?? '');
        if ($texto === '') {
            throw new ErrorGuiado('Falta ' . $que . '.',
                "Escríbelo ({$ejemplo}): va en el comprobante como «Responsable que recibe». Luego vuelve a pulsar «Trasladar».",
                null, [$campo => 'Escribe ' . $que . '.']);
        }
        if (mb_strlen($texto) > $maximo) {
            throw new ErrorGuiado(ucfirst($que) . " tiene más de {$maximo} caracteres.", 'Acórtalo y vuelve a pulsar «Trasladar».',
                null, [$campo => "Máximo {$maximo} caracteres."]);
        }

        return $texto;
    }

    /** Las observaciones (opcionales), sin espacios de más; null si no hay. */
    public static function observacionesValidas(?string $observaciones): ?string
    {
        $observaciones = trim((string) $observaciones);
        if (mb_strlen($observaciones) > self::LARGO_OBSERVACIONES) {
            throw new ErrorGuiado('Las observaciones tienen más de ' . self::LARGO_OBSERVACIONES . ' caracteres.', 'Acórtalas y vuelve a pulsar «Trasladar».',
                null, ['observaciones' => 'Máximo ' . self::LARGO_OBSERVACIONES . ' caracteres.']);
        }

        return $observaciones !== '' ? $observaciones : null;
    }

    /**
     * A quién se entregó, para el historial del bien (movimientos.destino_texto, máximo
     * 200): «I.E. San José — María Pérez».
     *
     * @param array{nombre: string, dependencia: string, documento: string} $receptor
     */
    public static function destinoTexto(array $receptor): string
    {
        return mb_substr($receptor['dependencia'] . ' — ' . $receptor['nombre'], 0, 200);
    }
}

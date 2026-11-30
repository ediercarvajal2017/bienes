<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Aviso;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\ErrorGuiado;
use App\Core\Request;
use App\Core\Url;
use App\Core\View;
use App\Helpers\Paginador;
use App\Helpers\Uploader;
use App\Models\Auditoria;
use App\Models\Bien;
use App\Models\Hallazgo;
use App\Models\JornadaVerificacion;
use App\Models\Verificacion;
use App\Services\ReporteService;

final class VerificacionController
{
    private const POR_PAGINA_DEFECTO = 25;
    private const OPCIONES_POR_PAGINA = [10, 25, 50, 100, 0];

    public function index(): void
    {
        $institucionId = Auth::esSuperusuario() ? Auth::filtroInstitucionId() : Auth::institucionId();
        $pagina = max(1, (int) ($_GET['pagina'] ?? 1));
        $porPagina = (int) ($_GET['porPagina'] ?? self::POR_PAGINA_DEFECTO);
        if (!in_array($porPagina, self::OPCIONES_POR_PAGINA, true)) {
            $porPagina = self::POR_PAGINA_DEFECTO;
        }
        $total = JornadaVerificacion::contarListado($institucionId);

        View::layout('partials/layout', 'verificaciones/index', [
            'title' => 'Verificación física de bienes',
            'jornadas' => JornadaVerificacion::listar($institucionId, $pagina, $porPagina, ...\App\Helpers\OrdenListado::desdeConsulta(JornadaVerificacion::ORDENES)),
            'jornadaActiva' => Auth::institucionId() !== null ? JornadaVerificacion::activaPara(Auth::institucionId()) : null,
            'pagina' => $pagina,
            'porPagina' => $porPagina,
            'opcionesPorPagina' => self::OPCIONES_POR_PAGINA,
            'total' => $total,
            'totalPaginas' => Paginador::totalPaginas($total, $porPagina),
        ]);
    }

    public function crear(): void
    {
        if (Auth::institucionId() !== null && JornadaVerificacion::activaPara(Auth::institucionId())) {
            Aviso::enviar(Aviso::error('No se inició la jornada', 'Ya hay una jornada de verificación en progreso, y solo puede haber una a la vez.',
                'Termina de verificar en la jornada abierta y ciérrala con «Cerrar jornada»; después podrás iniciar otra.'));
            header('Location: ' . Url::to('/verificaciones'));
            exit;
        }

        View::layout('partials/layout', 'verificaciones/crear', [
            'title' => 'Nueva jornada de verificación',
        ]);
    }

    public function guardar(): void
    {
        $request = new Request();
        $this->verificarCsrf($request, '/verificaciones/crear');

        $institucionId = Auth::institucionId();
        if ($institucionId === null) {
            Aviso::enviar(Aviso::error('No se inició la jornada', 'Tu usuario no tiene una institución asignada.',
                'Pídele al administrador de MIA que te asigne a tu institución.'));
            header('Location: ' . Url::to('/verificaciones'));
            exit;
        }

        if (JornadaVerificacion::activaPara($institucionId)) {
            Aviso::enviar(Aviso::error('No se inició la jornada', 'Ya hay una jornada de verificación en progreso, y solo puede haber una a la vez.',
                'Termina de verificar en la jornada abierta y ciérrala con «Cerrar jornada»; después podrás iniciar otra.'));
            header('Location: ' . Url::to('/verificaciones'));
            exit;
        }

        $nombre = trim((string) $request->input('nombre'));
        $fechaInicio = (string) $request->input('fecha_inicio');

        if ($nombre === '' || $fechaInicio === '' || !strtotime($fechaInicio)) {
            Aviso::enviar(Aviso::error('No se inició la jornada', 'Faltan el nombre o una fecha de inicio válida.',
                'Escribe un nombre (por ejemplo «Verificación semestre 1») y elige la fecha de inicio.',
                null, array_filter(['nombre' => $nombre === '' ? 'Escribe el nombre.' : null, 'fecha_inicio' => $nombre !== '' ? 'Elige una fecha válida.' : null])));
            header('Location: ' . Url::to('/verificaciones/crear'));
            exit;
        }
        if (mb_strlen($nombre) > 150) {
            Aviso::enviar(Aviso::error('No se inició la jornada', 'El nombre es más largo de lo que se puede guardar.',
                'Acórtalo a 150 caracteres o menos y vuelve a intentarlo.', null, ['nombre' => 'Máximo 150 caracteres.']));
            header('Location: ' . Url::to('/verificaciones/crear'));
            exit;
        }

        // Bloqueo de la fila de la institución: dos personas iniciando una jornada al mismo
        // tiempo quedan en fila, y la segunda ve que ya existe una en progreso (antes el
        // chequeo de arriba no bastaba y podían quedar dos jornadas abiertas).
        try {
            $id = Database::transaccion(static function (\PDO $pdo) use ($institucionId, $nombre, $fechaInicio): int {
                $pdo->prepare('SELECT id FROM instituciones WHERE id = ? FOR UPDATE')->execute([$institucionId]);
                if (JornadaVerificacion::activaPara($institucionId)) {
                    throw new ErrorGuiado('Ya hay una jornada de verificación en progreso, y solo puede haber una a la vez.',
                        'Termina de verificar en la jornada abierta y ciérrala con «Cerrar jornada»; después podrás iniciar otra.');
                }

                $id = JornadaVerificacion::crear([
                    'institucion_id' => $institucionId,
                    'nombre' => $nombre,
                    'fecha_inicio' => $fechaInicio,
                    'creada_por' => Auth::id(),
                ]);
                Auditoria::registrar(Auth::id(), $institucionId, 'iniciar', 'jornada_verificacion', $id, null,
                    ['nombre' => $nombre, 'fecha_inicio' => $fechaInicio]);

                return $id;
            });
        } catch (\DomainException $e) {
            Aviso::enviar(Aviso::desdeExcepcion($e, 'No se inició la jornada', 'Recarga la página y vuelve a intentarlo.'));
            header('Location: ' . Url::to('/verificaciones'));
            exit;
        }

        Aviso::enviar(Aviso::exito('Jornada de verificación iniciada.', 'Siguiente paso: escanea el código QR de cada bien con «Escanear QR» y marca si coincide.',
            Aviso::accion('Escanear QR', '/escanear')));
        header('Location: ' . Url::to("/verificaciones/{$id}"));
        exit;
    }

    public function mostrar(string $id): void
    {
        $jornada = $this->jornadaAccesible((int) $id);
        $jornadaId = (int) $jornada['id'];
        $institucionId = (int) $jornada['institucion_id'];

        $busquedaPendientes = trim((string) ($_GET['q'] ?? ''));
        $terminoPendientes = $busquedaPendientes !== '' ? $busquedaPendientes : null;
        $pagina = $this->paginaDesdeQuery('pagina');
        $porPagina = $this->porPaginaDesdeQuery('porPagina');

        $busquedaOk = trim((string) ($_GET['qOk'] ?? ''));
        $terminoOk = $busquedaOk !== '' ? $busquedaOk : null;
        $paginaOk = $this->paginaDesdeQuery('paginaOk');
        $porPaginaOk = $this->porPaginaDesdeQuery('porPaginaOk');

        $busquedaDiscrepancia = trim((string) ($_GET['qDiscrepancia'] ?? ''));
        $terminoDiscrepancia = $busquedaDiscrepancia !== '' ? $busquedaDiscrepancia : null;
        $paginaDiscrepancia = $this->paginaDesdeQuery('paginaDiscrepancia');
        $porPaginaDiscrepancia = $this->porPaginaDesdeQuery('porPaginaDiscrepancia');

        // Por defecto solo se muestran las discrepancias sin atender: con jornadas de miles
        // de bienes, una vez resuelta una discrepancia no debe seguir compitiendo por
        // espacio en la vista de trabajo diaria — pero sigue disponible completa via el
        // selector, nunca se pierde ni se borra.
        $estadoDiscrepancia = (string) ($_GET['estadoDiscrepancia'] ?? 'pendiente');
        if (!in_array($estadoDiscrepancia, ['pendiente', 'revisada', 'todas'], true)) {
            $estadoDiscrepancia = 'pendiente';
        }
        $revisadaFiltro = match ($estadoDiscrepancia) {
            'pendiente' => false,
            'revisada' => true,
            default => null,
        };

        $totalPendientes = Verificacion::contarPendientes($jornadaId, $institucionId, $terminoPendientes);
        $totalOkFiltrado = Verificacion::contarPorResultado($jornadaId, 'ok', $terminoOk);
        $totalDiscrepanciaFiltrado = Verificacion::contarPorResultado($jornadaId, 'discrepancia', $terminoDiscrepancia, $revisadaFiltro);

        View::layout('partials/layout', 'verificaciones/mostrar', [
            'title' => 'Jornada de verificación',
            'jornada' => $jornada,
            'universo' => Verificacion::contarUniverso($institucionId),
            'verificadosOk' => Verificacion::contarPorResultado($jornadaId, 'ok'),
            'verificadosDiscrepancia' => Verificacion::contarPorResultado($jornadaId, 'discrepancia'),

            'verificadosOkDetalle' => Verificacion::listarPorResultado($jornadaId, 'ok', $terminoOk, $paginaOk, $porPaginaOk),
            'busquedaOk' => $busquedaOk,
            'paginaOk' => $paginaOk,
            'porPaginaOk' => $porPaginaOk,
            'totalOkFiltrado' => $totalOkFiltrado,
            'totalPaginasOk' => Paginador::totalPaginas($totalOkFiltrado, $porPaginaOk),

            'discrepancias' => Verificacion::listarPorResultado($jornadaId, 'discrepancia', $terminoDiscrepancia, $paginaDiscrepancia, $porPaginaDiscrepancia, $revisadaFiltro),
            'discrepanciasPorMotivo' => Verificacion::contarPorMotivo($jornadaId),
            'busquedaDiscrepancia' => $busquedaDiscrepancia,
            'paginaDiscrepancia' => $paginaDiscrepancia,
            'porPaginaDiscrepancia' => $porPaginaDiscrepancia,
            'estadoDiscrepancia' => $estadoDiscrepancia,
            'totalDiscrepanciaFiltrado' => $totalDiscrepanciaFiltrado,
            'totalPaginasDiscrepancia' => Paginador::totalPaginas($totalDiscrepanciaFiltrado, $porPaginaDiscrepancia),

            'pendientes' => Verificacion::listarPendientes($jornadaId, $institucionId, $terminoPendientes, $pagina, $porPagina),
            'busquedaPendientes' => $busquedaPendientes,
            'pagina' => $pagina,
            'porPagina' => $porPagina,
            'opcionesPorPagina' => self::OPCIONES_POR_PAGINA,
            'totalPendientes' => $totalPendientes,
            'totalPaginasPendientes' => Paginador::totalPaginas($totalPendientes, $porPagina),

            'hallazgos' => Hallazgo::pendientesDeJornada($jornadaId),

        ]);
    }

    private function paginaDesdeQuery(string $parametro): int
    {
        return max(1, (int) ($_GET[$parametro] ?? 1));
    }

    private function porPaginaDesdeQuery(string $parametro): int
    {
        $porPagina = (int) ($_GET[$parametro] ?? self::POR_PAGINA_DEFECTO);

        return in_array($porPagina, self::OPCIONES_POR_PAGINA, true) ? $porPagina : self::POR_PAGINA_DEFECTO;
    }

    /**
     * Consolidado completo de la jornada en Excel (3 hojas), sin los filtros/paginación
     * que sí aplica la pantalla — este archivo siempre trae todo, es el respaldo.
     */
    public function exportarXlsx(string $id): void
    {
        $jornada = $this->jornadaAccesible((int) $id);

        ReporteService::enviarXlsx(
            ReporteService::jornadaVerificacion($jornada, (int) $jornada['institucion_id']),
            'jornada_verificacion_' . $jornada['id']
        );
    }

    public function cerrar(string $id): void
    {
        $id = (int) $id;
        $jornada = $this->jornadaAccesible($id);

        $request = new Request();
        $this->verificarCsrf($request, "/verificaciones/{$id}");

        if ($jornada['estado'] === 'cerrada') {
            Aviso::enviar(Aviso::error('No se cerró la jornada', 'La jornada ya estaba cerrada.', 'No hace falta hacer nada: su resultado queda en esta página.'));
            header('Location: ' . Url::to("/verificaciones/{$id}"));
            exit;
        }

        // Los hallazgos sin resolver no se pierden al cerrar, pero se pide confirmarlo de
        // forma explícita para que no queden pendientes por descuido.
        $hallazgosPendientes = count(Hallazgo::pendientesDeJornada($id));
        if ($hallazgosPendientes > 0 && $request->input('confirmar_hallazgos') !== '1') {
            Aviso::enviar(Aviso::error('No se cerró la jornada', ($hallazgosPendientes === 1 ? 'Hay 1 hallazgo' : "Hay {$hallazgosPendientes} hallazgos")
                . ' sin registrar ni descartar.',
                'Regístralos como bienes o descártalos en «Hallazgos», más abajo; o confirma el cierre de todos modos.'));
            header('Location: ' . Url::to("/verificaciones/{$id}#seccion-hallazgos"));
            exit;
        }

        $observaciones = trim((string) $request->input('observaciones')) ?: null;
        if (mb_strlen((string) $observaciones) > 500) {
            Aviso::enviar(Aviso::error('No se cerró la jornada', 'Las observaciones de cierre son más largas de lo que se puede guardar.',
                'Acórtalas a 500 caracteres o menos y vuelve a cerrar.'));
            header('Location: ' . Url::to("/verificaciones/{$id}"));
            exit;
        }
        JornadaVerificacion::cerrar($id, $observaciones);
        Auditoria::registrar(Auth::id(), (int) $jornada['institucion_id'], 'cerrar', 'jornada_verificacion', $id,
            ['estado' => 'en_progreso'],
            ['estado' => 'cerrada', 'observaciones' => $observaciones, 'hallazgos_pendientes' => $hallazgosPendientes]);

        Aviso::enviar(Aviso::exito('Jornada de verificación cerrada.', 'Puedes descargar su resultado en Excel desde esta página.'));
        header('Location: ' . Url::to("/verificaciones/{$id}"));
        exit;
    }

    /**
     * Marca una discrepancia como atendida por el administrador (no cambia el resultado
     * reportado, solo su seguimiento) — botón "Marcar como revisada" en el detalle de la
     * jornada. Se valida que la verificación exista, pertenezca a la jornada indicada en la
     * URL y a una institución accesible para el usuario actual.
     */
    public function marcarRevisada(string $jornadaId, string $verificacionId): void
    {
        $jornada = $this->jornadaAccesible((int) $jornadaId);

        $request = new Request();
        $this->verificarCsrf($request, "/verificaciones/{$jornadaId}#seccion-discrepancia");

        $verificacion = Verificacion::find((int) $verificacionId);
        if (!$verificacion || (int) $verificacion['jornada_id'] !== (int) $jornada['id']) {
            http_response_code(404);
            View::render('errors/404');
            exit;
        }

        Verificacion::marcarRevisada((int) $verificacionId, (int) Auth::id());

        Aviso::enviar(Aviso::exito('Discrepancia marcada como revisada.'));
        header('Location: ' . Url::to("/verificaciones/{$jornadaId}#seccion-discrepancia"));
        exit;
    }

    /**
     * Registra el resultado de verificar un bien, desde su ficha pública /qr/{token}.
     * Requiere una jornada en progreso para la institución del bien, y — si quien
     * verifica es docente — que sea responsable del espacio donde el bien está asignado
     * (mismo criterio que el filtro de "solo mis bienes" en /bienes).
     */
    public function verificar(string $token): void
    {
        $bien = Bien::findPorToken($token);

        if (!$bien) {
            http_response_code(404);
            View::render('errors/404');
            exit;
        }

        $institucionId = (int) $bien['institucion_id'];

        if (!Auth::esSuperusuario() && $institucionId !== Auth::institucionId()) {
            http_response_code(403);
            View::render('errors/403');
            exit;
        }

        if (Auth::rol() === 'docente' && !Bien::esResponsableDe((int) $bien['id'], (int) Auth::id())) {
            http_response_code(403);
            View::render('errors/403');
            exit;
        }

        $request = new Request();
        $this->verificarCsrf($request, "/qr/{$token}");

        // Dados de baja, reintegrados y trasladados ya salieron físicamente de la institución:
        // no forman parte del inventario que la jornada debe verificar.
        if (in_array($bien['estado'], Bien::ESTADOS_FUERA_DE_CIRCULACION, true)) {
            Aviso::enviar(Aviso::error('No se verificó el bien', 'El bien está «' . Bien::etiquetaEstado($bien['estado'])
                . '»: ya no está en la institución, así que no forma parte de la verificación física.', 'Sigue con el siguiente bien.'));
            header('Location: ' . Url::to("/qr/{$token}"));
            exit;
        }

        $jornada = JornadaVerificacion::activaPara($institucionId);
        if (!$jornada) {
            Aviso::enviar(Aviso::error('No se verificó el bien', 'No hay una jornada de verificación en progreso para esta institución.',
                'Pídele al rector o al secretario que inicie la jornada en «Verificación física».'));
            header('Location: ' . Url::to("/qr/{$token}"));
            exit;
        }

        $resultado = (string) $request->input('resultado');
        if (!in_array($resultado, ['ok', 'discrepancia'], true)) {
            Aviso::enviar(Aviso::error('No se verificó el bien', 'No se eligió si el bien coincide o no.',
                'Pulsa «Coincide» o «No coincide» en la ficha del bien.'));
            header('Location: ' . Url::to("/qr/{$token}"));
            exit;
        }

        $observaciones = trim((string) $request->input('observaciones')) ?: null;
        $motivo = null;
        if (mb_strlen((string) $observaciones) > 500) {
            Aviso::enviar(Aviso::error('No se registró la verificación', 'El detalle es más largo de lo que se puede guardar.',
                'Acórtalo a 500 caracteres o menos y vuelve a enviar.'));
            header('Location: ' . Url::to("/qr/{$token}"));
            exit;
        }

        if ($resultado === 'discrepancia') {
            $motivo = (string) $request->input('motivo');
            if (!in_array($motivo, Verificacion::MOTIVOS, true)) {
                Aviso::enviar(Aviso::error('No se registró la discrepancia', 'Falta el motivo de la discrepancia.',
                    'Elige el motivo (por ejemplo «Está en otro espacio») y vuelve a enviar.'));
                header('Location: ' . Url::to("/qr/{$token}"));
                exit;
            }

            if ($motivo === 'otro' && $observaciones === null) {
                Aviso::enviar(Aviso::error('No se registró la discrepancia', 'Falta describir lo que encontraste.',
                    'Escribe en pocas palabras qué no coincide (por ejemplo «La silla está en el Aula 102») y vuelve a enviar.'));
                header('Location: ' . Url::to("/qr/{$token}"));
                exit;
            }
        }

        // Si el bien todavía no tiene foto, la verificación en terreno es la oportunidad
        // de tomarle una — solo aplica al resultado "ok" (bien confirmado físicamente).
        if ($resultado === 'ok' && empty($bien['foto_path'])) {
            try {
                if ($archivo = $request->file('foto')) {
                    $path = Uploader::storeImage($archivo, 'fotos_bienes', $bien['codigo_identificacion']);
                    if ($path) {
                        Bien::updateFoto((int) $bien['id'], $path);
                    }
                }
            } catch (\RuntimeException $e) {
                Aviso::enviar(Aviso::error('No se verificó el bien', 'La foto no se pudo guardar: ' . $e->getMessage(),
                    'Toma o elige otra foto y vuelve a enviar; también puedes verificarlo sin foto.'));
                header('Location: ' . Url::to("/qr/{$token}"));
                exit;
            }
        }

        Verificacion::registrar((int) $jornada['id'], (int) $bien['id'], (int) Auth::id(), $resultado, $motivo, $observaciones);

        Aviso::enviar($resultado === 'ok'
            ? Aviso::exito('Bien verificado: coincide con el sistema.', 'Siguiente paso: escanea el próximo bien.', Aviso::accion('Escanear otro QR', '/escanear'))
            : Aviso::exito('Discrepancia registrada para este bien.', 'Quien administra la verificación la revisará. Sigue con el próximo bien.',
                Aviso::accion('Escanear otro QR', '/escanear')));
        header('Location: ' . Url::to("/qr/{$token}"));
        exit;
    }

    private function jornadaAccesible(int $id): array
    {
        $jornada = JornadaVerificacion::find($id);

        if (!$jornada) {
            http_response_code(404);
            View::render('errors/404');
            exit;
        }

        if (!Auth::esSuperusuario() && (int) $jornada['institucion_id'] !== Auth::institucionId()) {
            http_response_code(403);
            View::render('errors/403');
            exit;
        }

        return $jornada;
    }

    private function verificarCsrf(Request $request, string $volverA): void
    {
        Csrf::verificarORedirigir($request, $volverA);
    }
}

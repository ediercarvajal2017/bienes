<?php

declare(strict_types=1);

$inicioScript = hrtime(true);

header_remove('X-Powered-By');

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/app/Helpers/funciones_vista.php';

// Encabezado Server-Timing (arranque, base, sesión y total), para medir la velocidad.
\App\Core\TiemposServidor::iniciar($inicioScript);

\App\Helpers\PoliticaContenido::enviar();

use App\Core\Env;

Env::cargar();

$appConfig = require dirname(__DIR__) . '/config/app.php';

date_default_timezone_set($appConfig['timezone']);

if ($appConfig['debug']) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);
}

App\Core\ErrorHandler::registrar($appConfig['debug'], $appConfig['storage_path'] . '/logs');

// Modo mantenimiento: deploy-hostinger.sh crea este archivo antes de respaldar y migrar,
// y lo borra al terminar. Mientras exista, nadie escribe en la base de datos.
if (is_file(__DIR__ . '/mantenimiento.flag')) {
    http_response_code(503);
    header('Retry-After: 300');
    header('Cache-Control: no-store');
    App\Core\View::render('errors/mantenimiento');
    exit;
}

// Avisos de la política de contenido (CSP) que envía el navegador: se atienden antes de abrir
// la sesión, que no necesitan (así no se crea un archivo de sesión por cada aviso).
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (new App\Core\Request())->uri === '/csp-reporte') {
    App\Helpers\ReporteCsp::recibir($appConfig['storage_path'] . '/logs');
    exit;
}

use App\Controllers\ArchivoController;
use App\Controllers\AsignacionController;
use App\Controllers\AuditoriaController;
use App\Controllers\AuthController;
use App\Controllers\BajaController;
use App\Controllers\BienController;
use App\Controllers\BienFotoCargaMasivaController;
use App\Controllers\BuscarController;
use App\Controllers\BusquedaFotoController;
use App\Controllers\CargaMasivaController;
use App\Controllers\CargoController;
use App\Controllers\CarteraController;
use App\Controllers\CategoriaController;
use App\Controllers\CuentaController;
use App\Controllers\DashboardController;
use App\Controllers\DosFactoresController;
use App\Controllers\EscaneoController;
use App\Controllers\EspacioCargaMasivaController;
use App\Controllers\EspacioController;
use App\Controllers\FacturaAdministrativaController;
use App\Controllers\FiltroInstitucionController;
use App\Controllers\FormatoPlaqueteoController;
use App\Controllers\FormatoReintegroController;
use App\Controllers\HallazgoController;
use App\Controllers\InstitucionController;
use App\Controllers\ManualController;
use App\Controllers\LoteReintegroController;
use App\Controllers\MovimientoController;
use App\Controllers\NotaController;
use App\Controllers\PapeleraController;
use App\Controllers\PasswordController;
use App\Controllers\PoliticaController;
use App\Controllers\QrController;
use App\Controllers\QrMasivoController;
use App\Controllers\ReintegroController;
use App\Controllers\ReintegroUnidadesController;
use App\Controllers\ReporteController;
use App\Controllers\SedeActivaController;
use App\Controllers\SolicitudReintegroController;
use App\Controllers\UsuarioCargaMasivaController;
use App\Controllers\UsuarioController;
use App\Controllers\VerificacionController;
use App\Core\Request;
use App\Core\Router;
use App\Core\Session;
use App\Middlewares\AuthMiddleware;
use App\Middlewares\InstitucionScopeMiddleware;
use App\Middlewares\PermissionMiddleware;
use App\Middlewares\SuperusuarioMiddleware;

Session::start();
// Tras enviar un formulario (aprobar una baja, revisar una solicitud...) los contadores del
// menú se recalculan en la siguiente página, en vez de esperar su minuto de vigencia.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    App\Services\ContadoresMenu::invalidar();
}

$router = new Router();

$router->get('/', [AuthController::class, 'redirectRoot']);
$router->get('/login', [AuthController::class, 'showLogin']);
$router->post('/login', [AuthController::class, 'login']);
$router->post('/logout', [AuthController::class, 'logout'], [AuthMiddleware::class]);

// Verificación en dos pasos. /2fa/verificar es el segundo paso del login: todavía no hay
// sesión completa (el controlador exige el estado intermedio que deja Auth::attempt).
$router->get('/2fa/verificar', [DosFactoresController::class, 'verificar']);
$router->post('/2fa/verificar', [DosFactoresController::class, 'validar']);
$router->get('/2fa/configurar', [DosFactoresController::class, 'configurar'], [AuthMiddleware::class]);
$router->post('/2fa/activar', [DosFactoresController::class, 'activar'], [AuthMiddleware::class]);
$router->get('/2fa/codigos', [DosFactoresController::class, 'codigos'], [AuthMiddleware::class]);
$router->post('/2fa/codigos', [DosFactoresController::class, 'regenerarCodigos'], [AuthMiddleware::class]);
$router->post('/2fa/desactivar', [DosFactoresController::class, 'desactivar'], [AuthMiddleware::class]);
$router->post('/2fa/dispositivos/{id}/revocar', [DosFactoresController::class, 'revocarDispositivo'], [AuthMiddleware::class]);

// Mi cuenta: seguridad de la propia cuenta (todos los roles).
$router->get('/mi-cuenta', [CuentaController::class, 'index'], [AuthMiddleware::class]);
$router->post('/mi-cuenta/contrasena', [CuentaController::class, 'cambiarContrasena'], [AuthMiddleware::class]);

// Notas rápidas: privadas de cada usuario (todos los roles), responden en JSON.
$router->get('/notas', [NotaController::class, 'index'], [AuthMiddleware::class]);
$router->post('/notas', [NotaController::class, 'crear'], [AuthMiddleware::class]);
$router->post('/notas/{id}', [NotaController::class, 'actualizar'], [AuthMiddleware::class]);
$router->post('/notas/{id}/eliminar', [NotaController::class, 'eliminar'], [AuthMiddleware::class]);

// Política de datos: la página es pública; la aceptación es obligatoria en el primer ingreso
// (AuthMiddleware redirige a /politica/aceptar mientras esté pendiente).
$router->get('/politica-de-datos', [PoliticaController::class, 'mostrar']);
$router->get('/politica/aceptar', [PoliticaController::class, 'formularioAceptar'], [AuthMiddleware::class]);
$router->post('/politica/aceptar', [PoliticaController::class, 'aceptar'], [AuthMiddleware::class]);

$router->get('/olvide-contrasena', [PasswordController::class, 'formularioOlvideContrasena']);
$router->post('/olvide-contrasena', [PasswordController::class, 'enviarEnlaceReset']);
$router->get('/restablecer-contrasena/{token}', [PasswordController::class, 'formularioReset']);
$router->post('/restablecer-contrasena/{token}', [PasswordController::class, 'restablecerPassword']);
$router->get('/olvide-correo', [PasswordController::class, 'formularioOlvideCorreo']);
$router->post('/olvide-correo', [PasswordController::class, 'buscarCorreo']);

$router->get('/dashboard', [DashboardController::class, 'index'], [
    AuthMiddleware::class,
    InstitucionScopeMiddleware::class,
]);

$router->get('/buscar', [BuscarController::class, 'index'], [
    AuthMiddleware::class,
    InstitucionScopeMiddleware::class,
]);

$router->get('/archivos/{tipo}/{archivo}', [ArchivoController::class, 'mostrar'], [AuthMiddleware::class]);

$router->post('/sede-activa', [SedeActivaController::class, 'cambiar'], [AuthMiddleware::class, InstitucionScopeMiddleware::class]);
$router->post('/filtro-institucion', [FiltroInstitucionController::class, 'establecer'], [AuthMiddleware::class]);

$router->get('/instituciones', [InstitucionController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':instituciones.ver',
]);
$router->get('/instituciones/crear', [InstitucionController::class, 'crear'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':instituciones.crear',
]);
$router->post('/instituciones', [InstitucionController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':instituciones.crear',
]);
$router->get('/instituciones/{id}/editar', [InstitucionController::class, 'editar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':instituciones.ver',
]);
$router->post('/instituciones/{id}', [InstitucionController::class, 'actualizar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':instituciones.editar',
]);
$router->post('/instituciones/{id}/estado', [InstitucionController::class, 'cambiarEstado'], [
    AuthMiddleware::class, SuperusuarioMiddleware::class,
]);

$router->get('/usuarios', [UsuarioController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.ver',
]);
$router->get('/usuarios/crear', [UsuarioController::class, 'crear'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.crear',
]);
$router->post('/usuarios', [UsuarioController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.crear',
]);

$router->get('/usuarios/carga-masiva', [UsuarioCargaMasivaController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.crear',
]);
$router->get('/usuarios/carga-masiva/plantilla.xlsx', [UsuarioCargaMasivaController::class, 'plantilla'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.crear',
]);
$router->post('/usuarios/carga-masiva/subir', [UsuarioCargaMasivaController::class, 'subir'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.crear',
]);
$router->get('/usuarios/carga-masiva/{id}', [UsuarioCargaMasivaController::class, 'mostrar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.crear',
]);
$router->post('/usuarios/carga-masiva/{id}/confirmar', [UsuarioCargaMasivaController::class, 'confirmar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.crear',
]);

$router->get('/usuarios/{id}/editar', [UsuarioController::class, 'editar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.editar',
]);
$router->post('/usuarios/{id}', [UsuarioController::class, 'actualizar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.editar',
]);
$router->post('/usuarios/{id}/estado', [UsuarioController::class, 'cambiarEstado'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.eliminar',
]);
$router->post('/usuarios/{id}/restablecer-2fa', [UsuarioController::class, 'restablecerDosFactores'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.editar',
]);
$router->post('/usuarios/{id}/eliminar', [UsuarioController::class, 'eliminar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':usuarios.eliminar',
]);

$router->get('/cargos', [CargoController::class, 'index'], [AuthMiddleware::class, SuperusuarioMiddleware::class]);
$router->post('/cargos', [CargoController::class, 'guardar'], [AuthMiddleware::class, SuperusuarioMiddleware::class]);
$router->post('/cargos/{id}', [CargoController::class, 'actualizar'], [AuthMiddleware::class, SuperusuarioMiddleware::class]);
$router->post('/cargos/{id}/estado', [CargoController::class, 'cambiarEstado'], [AuthMiddleware::class, SuperusuarioMiddleware::class]);
$router->post('/cargos/{id}/eliminar', [CargoController::class, 'eliminar'], [AuthMiddleware::class, SuperusuarioMiddleware::class]);

$router->get('/papelera', [PapeleraController::class, 'index'], [AuthMiddleware::class, SuperusuarioMiddleware::class]);
$router->post('/papelera/{tipo}/{id}/restaurar', [PapeleraController::class, 'restaurar'], [AuthMiddleware::class, SuperusuarioMiddleware::class]);

$router->get('/auditoria', [AuditoriaController::class, 'index'], [AuthMiddleware::class, SuperusuarioMiddleware::class]);

$router->get('/espacios', [EspacioController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.ver',
]);
$router->get('/espacios/crear', [EspacioController::class, 'crear'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.crear',
]);
$router->post('/espacios', [EspacioController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.crear',
]);

$router->get('/espacios/carga-masiva', [EspacioCargaMasivaController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.crear',
]);
$router->get('/espacios/carga-masiva/plantilla.xlsx', [EspacioCargaMasivaController::class, 'plantilla'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.crear',
]);
$router->post('/espacios/carga-masiva/subir', [EspacioCargaMasivaController::class, 'subir'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.crear',
]);
$router->get('/espacios/carga-masiva/{id}', [EspacioCargaMasivaController::class, 'mostrar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.crear',
]);
$router->post('/espacios/carga-masiva/{id}/confirmar', [EspacioCargaMasivaController::class, 'confirmar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.crear',
]);

$router->get('/espacios/{id}/editar', [EspacioController::class, 'editar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.ver',
]);
$router->post('/espacios/{id}', [EspacioController::class, 'actualizar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.editar',
]);
$router->post('/espacios/{id}/estado', [EspacioController::class, 'cambiarEstado'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.editar',
]);
$router->post('/espacios/{id}/eliminar', [EspacioController::class, 'eliminar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':espacios.editar',
]);

$router->get('/bienes', [BienController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->get('/bienes/crear', [BienController::class, 'crear'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.crear',
]);
$router->get('/bienes/siguiente-codigo-sin-cartera', [BienController::class, 'siguienteCodigoSinCartera'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.crear',
]);
$router->post('/bienes', [BienController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.crear',
]);

$router->get('/bienes/alta-masiva', [BienController::class, 'crearLote'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.crear',
]);
$router->post('/bienes/alta-masiva', [BienController::class, 'guardarLote'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.crear',
]);

$router->get('/bienes/qr-masivo', [QrMasivoController::class, 'formulario'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->post('/bienes/qr-masivo', [QrMasivoController::class, 'generar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->get('/bienes/qr-masivo/bodega', [QrMasivoController::class, 'bodega'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->post('/bienes/qr-masivo/bodega/confirmar', [QrMasivoController::class, 'confirmarPegados'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);

$router->get('/bienes/carga-masiva-fotos', [BienFotoCargaMasivaController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cargas.masivas',
]);
$router->post('/bienes/carga-masiva-fotos', [BienFotoCargaMasivaController::class, 'subir'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cargas.masivas',
]);

$router->get('/bienes/buscar-por-foto', [BusquedaFotoController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->get('/bienes/buscar-por-foto/pendientes', [BusquedaFotoController::class, 'pendientes'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->post('/bienes/buscar-por-foto/vector', [BusquedaFotoController::class, 'guardarVector'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->post('/bienes/buscar-por-foto/buscar', [BusquedaFotoController::class, 'buscar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);

$router->get('/bienes/{id}/editar', [BienController::class, 'editar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->post('/bienes/{id}', [BienController::class, 'actualizar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.editar',
]);

$router->post('/bienes/{id}/asignar', [MovimientoController::class, 'asignar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/bienes/{id}/trasladar', [MovimientoController::class, 'trasladar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/bienes/{id}/trasladar-sede', [MovimientoController::class, 'trasladarSede'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/bienes/{id}/reintegrar', [MovimientoController::class, 'reintegrar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/bienes/{id}/reactivar', [MovimientoController::class, 'reactivar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);

$router->get('/asignaciones', [AsignacionController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/asignaciones', [AsignacionController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);

$router->get('/reintegros', [ReintegroController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/reintegros', [ReintegroController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/reintegros/buscar-qr', [ReintegroController::class, 'buscarPorQr'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
// Reintegro por cantidad de un código con varias unidades (alta masiva).
$router->get('/reintegros/unidades', [ReintegroUnidadesController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/reintegros/unidades/{lote}', [ReintegroUnidadesController::class, 'formulario'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/reintegros/unidades/{lote}', [ReintegroUnidadesController::class, 'reintegrar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/reintegros/lotes/generar', [LoteReintegroController::class, 'pendientesDeLote'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/reintegros/lotes/generar', [LoteReintegroController::class, 'generarLote'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
// Solicitudes de reintegro (docente solicita; rector/secretario aprueba o rechaza).
$router->get('/qr/{token}/solicitar-reintegro', [SolicitudReintegroController::class, 'formulario'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reintegros.solicitar',
]);
$router->post('/qr/{token}/solicitar-reintegro', [SolicitudReintegroController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reintegros.solicitar',
]);
// El listado lo ven quien solicita y quien aprueba (el controlador valida cualquiera de los dos permisos).
$router->get('/reintegros/solicitudes', [SolicitudReintegroController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class,
]);
$router->post('/reintegros/solicitudes/{id}/aprobar', [SolicitudReintegroController::class, 'aprobar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/reintegros/solicitudes/{id}/rechazar', [SolicitudReintegroController::class, 'rechazar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/reintegros/solicitudes/{id}/cancelar', [SolicitudReintegroController::class, 'cancelar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reintegros.solicitar',
]);
$router->get('/reintegros/lotes', [LoteReintegroController::class, 'lotes'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
// Estado de los lotes: marcar como reintegrados (entregados a la Alcaldía) y reabrir
// (solo rector o superusuario: el controlador valida el rol). Antes de /lotes/{id}.
$router->post('/reintegros/lotes/marcar-reintegrados', [LoteReintegroController::class, 'marcarReintegrados'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
// Unificar lotes pendientes en lotes nuevos, uno por categoría (vista previa y confirmación).
$router->get('/reintegros/lotes/unificar', [LoteReintegroController::class, 'unificarPrevia'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/reintegros/lotes/unificar', [LoteReintegroController::class, 'unificar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/reintegros/lotes/{id}', [LoteReintegroController::class, 'loteDetalle'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/reintegros/lotes/{id}/formato.xlsx', [LoteReintegroController::class, 'loteFormato'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/reintegros/lotes/{id}/reabrir', [LoteReintegroController::class, 'reabrir'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
// Un lote de reintegro pendiente que en realidad es un traslado a otra entidad (rector).
$router->post('/reintegros/lotes/{id}/pasar-a-traslado', [LoteReintegroController::class, 'pasarATraslado'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);

// Traslados a otra entidad (otro colegio, o una dependencia o un funcionario de la Alcaldía):
// en un solo paso se eligen los bienes y quién recibe; MIA arma el lote de traslado con su
// comprobante FO-ADMI-009 marcado en TRASLADO. Mismos permisos que el reintegro.
$router->get('/traslados', [ReintegroController::class, 'trasladosIndex'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/traslados', [ReintegroController::class, 'trasladosGuardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/traslados/buscar-qr', [ReintegroController::class, 'trasladosBuscarQr'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/traslados/unidades', [ReintegroUnidadesController::class, 'trasladosIndex'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/traslados/unidades/{lote}', [ReintegroUnidadesController::class, 'trasladosFormulario'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/traslados/unidades/{lote}', [ReintegroUnidadesController::class, 'trasladar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/traslados/lotes', [LoteReintegroController::class, 'trasladosLotes'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/traslados/lotes/marcar-entregados', [LoteReintegroController::class, 'trasladosMarcarEntregados'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
// Unificar o separar por categoría lotes de traslado del mismo receptor (antes de {id}).
$router->get('/traslados/lotes/unificar', [LoteReintegroController::class, 'trasladosUnificarPrevia'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/traslados/lotes/unificar', [LoteReintegroController::class, 'trasladosUnificar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/traslados/lotes/{id}', [LoteReintegroController::class, 'trasladoDetalle'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->get('/traslados/lotes/{id}/formato.xlsx', [LoteReintegroController::class, 'trasladoFormato'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);
$router->post('/traslados/lotes/{id}/reabrir', [LoteReintegroController::class, 'trasladoReabrir'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':asignaciones.crear',
]);

$router->get('/categorias', [CategoriaController::class, 'index'], [AuthMiddleware::class, PermissionMiddleware::class . ':categorias.gestionar']);
$router->get('/categorias/por-institucion', [CategoriaController::class, 'porInstitucion'], [AuthMiddleware::class, PermissionMiddleware::class . ':bienes.crear']);
$router->post('/categorias', [CategoriaController::class, 'guardar'], [AuthMiddleware::class, PermissionMiddleware::class . ':categorias.gestionar']);
$router->post('/categorias/{id}', [CategoriaController::class, 'actualizar'], [AuthMiddleware::class, PermissionMiddleware::class . ':categorias.gestionar']);
$router->post('/categorias/{id}/estado', [CategoriaController::class, 'cambiarEstado'], [AuthMiddleware::class, PermissionMiddleware::class . ':categorias.gestionar']);
$router->post('/categorias/{id}/eliminar', [CategoriaController::class, 'eliminar'], [AuthMiddleware::class, PermissionMiddleware::class . ':categorias.gestionar']);

// Códigos QR: vista e imagen públicas (sin sesión), pensadas para escanear una etiqueta física
$router->get('/qr/{token}', [QrController::class, 'mostrar']);
$router->get('/qr/{token}/imagen', [QrController::class, 'imagen']);

$router->get('/qr/{token}/baja', [BajaController::class, 'formulario'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bajas.crear',
]);
$router->post('/qr/{token}/baja', [BajaController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bajas.crear',
]);

$router->post('/qr/{token}/verificar', [VerificacionController::class, 'verificar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);

$router->post('/qr/{token}/confirmar-etiqueta', [QrController::class, 'confirmarEtiqueta'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);

$router->get('/verificaciones', [VerificacionController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':verificaciones.gestionar',
]);
$router->get('/verificaciones/crear', [VerificacionController::class, 'crear'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':verificaciones.gestionar',
]);
$router->post('/verificaciones', [VerificacionController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':verificaciones.gestionar',
]);
$router->get('/verificaciones/{id}', [VerificacionController::class, 'mostrar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':verificaciones.gestionar',
]);
$router->post('/verificaciones/{id}/cerrar', [VerificacionController::class, 'cerrar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':verificaciones.gestionar',
]);
$router->post('/verificaciones/{jornadaId}/discrepancias/{verificacionId}/revisada', [VerificacionController::class, 'marcarRevisada'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':verificaciones.gestionar',
]);
$router->get('/verificaciones/{id}/exportar.xlsx', [VerificacionController::class, 'exportarXlsx'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':verificaciones.gestionar',
]);

$router->get('/bajas', [BajaController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bajas.crear',
]);
$router->post('/bajas/{id}/aprobar', [BajaController::class, 'aprobar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bajas.aprobar',
]);
$router->post('/bajas/{id}/rechazar', [BajaController::class, 'rechazar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bajas.aprobar',
]);

$router->get('/escanear', [EscaneoController::class, 'index'], [AuthMiddleware::class]);
$router->get('/escanear/buscar', [EscaneoController::class, 'buscar'], [AuthMiddleware::class]);

$router->get('/hallazgos/crear', [HallazgoController::class, 'crear'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->post('/hallazgos', [HallazgoController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':bienes.ver',
]);
$router->post('/hallazgos/{id}/descartar', [HallazgoController::class, 'descartar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':verificaciones.gestionar',
]);

$router->get('/manual', [ManualController::class, 'index'], [AuthMiddleware::class]);
$router->get('/manual/ui', [ManualController::class, 'ui'], [AuthMiddleware::class, SuperusuarioMiddleware::class]);

$router->get('/reportes', [ReporteController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reportes.generar',
]);
$router->get('/reportes/cartera.xlsx', [ReporteController::class, 'carteraXlsx'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reportes.generar',
]);
$router->get('/reportes/acta-a-cargo.xlsx', [ReporteController::class, 'actaACargo'], [
    AuthMiddleware::class,
    PermissionMiddleware::class . ':reportes.generar',
]);
$router->get('/reportes/cartera.csv', [ReporteController::class, 'carteraCsv'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reportes.generar',
]);
$router->get('/reportes/reintegros.xlsx', [ReporteController::class, 'reintegrosXlsx'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reportes.generar',
]);
$router->get('/reportes/reintegros-historial.xlsx', [ReporteController::class, 'reintegrosHistorialXlsx'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reportes.generar',
]);
// Solo rector y superusuario (lo verifica el controlador): trae datos personales y la auditoría.
$router->get('/reportes/exportacion-completa.zip', [ReporteController::class, 'exportacionCompleta'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reportes.generar',
]);
// Actividad de los funcionarios (Excel): también solo rector y superusuario (lo verifica el controlador).
$router->get('/reportes/actividad.xlsx', [ReporteController::class, 'actividad'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reportes.generar',
]);
// Control del inventario (Excel): calidad, valor por espacio y categoría, funcionarios inactivos.
$router->get('/reportes/control.xlsx', [ReporteController::class, 'control'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':reportes.generar',
]);

$router->get('/cartera/enviar', [CarteraController::class, 'formulario'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cartera.gestionar',
]);
$router->post('/cartera/enviar', [CarteraController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cartera.gestionar',
]);
$router->get('/cartera/enviados', [CarteraController::class, 'historial'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cartera.gestionar',
]);
$router->get('/cartera/{id}/editar', [CarteraController::class, 'formularioEditar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cartera.gestionar',
]);
$router->post('/cartera/{id}/actualizar', [CarteraController::class, 'actualizar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cartera.gestionar',
]);
$router->post('/cartera/{id}/eliminar', [CarteraController::class, 'eliminar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cartera.gestionar',
]);
// Verificar un lote de reintegro en la cartera: qué bienes del lote siguen en ella (solo lee).
$router->get('/cartera/{id}/verificacion', [CarteraController::class, 'verificacion'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cartera.gestionar',
]);
$router->get('/cartera/{id}/verificacion.xlsx', [CarteraController::class, 'verificacionXlsx'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cartera.gestionar',
]);

$router->get('/formatos-reintegro', [FormatoReintegroController::class, 'formulario'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_reintegro.gestionar',
]);
$router->post('/formatos-reintegro', [FormatoReintegroController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_reintegro.gestionar',
]);
$router->get('/formatos-reintegro/historial', [FormatoReintegroController::class, 'historial'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_reintegro.gestionar',
]);
$router->get('/formatos-reintegro/{id}/editar', [FormatoReintegroController::class, 'formularioEditar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_reintegro.gestionar',
]);
$router->post('/formatos-reintegro/{id}/actualizar', [FormatoReintegroController::class, 'actualizar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_reintegro.gestionar',
]);
$router->post('/formatos-reintegro/{id}/eliminar', [FormatoReintegroController::class, 'eliminar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_reintegro.gestionar',
]);

$router->get('/formatos-plaqueteo', [FormatoPlaqueteoController::class, 'formulario'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_plaqueteo.gestionar',
]);
$router->post('/formatos-plaqueteo', [FormatoPlaqueteoController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_plaqueteo.gestionar',
]);
$router->get('/formatos-plaqueteo/historial', [FormatoPlaqueteoController::class, 'historial'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_plaqueteo.gestionar',
]);
$router->get('/formatos-plaqueteo/{id}/editar', [FormatoPlaqueteoController::class, 'formularioEditar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_plaqueteo.gestionar',
]);
$router->post('/formatos-plaqueteo/{id}/actualizar', [FormatoPlaqueteoController::class, 'actualizar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_plaqueteo.gestionar',
]);
$router->post('/formatos-plaqueteo/{id}/eliminar', [FormatoPlaqueteoController::class, 'eliminar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':formatos_plaqueteo.gestionar',
]);

$router->get('/facturas', [FacturaAdministrativaController::class, 'formulario'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':facturas_admin.gestionar',
]);
$router->post('/facturas', [FacturaAdministrativaController::class, 'guardar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':facturas_admin.gestionar',
]);
$router->get('/facturas/historial', [FacturaAdministrativaController::class, 'historial'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':facturas_admin.gestionar',
]);
$router->get('/facturas/{id}/editar', [FacturaAdministrativaController::class, 'formularioEditar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':facturas_admin.gestionar',
]);
$router->post('/facturas/{id}/actualizar', [FacturaAdministrativaController::class, 'actualizar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':facturas_admin.gestionar',
]);
$router->post('/facturas/{id}/eliminar', [FacturaAdministrativaController::class, 'eliminar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':facturas_admin.gestionar',
]);

$router->get('/cargas-masivas', [CargaMasivaController::class, 'index'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cargas.masivas',
]);
$router->post('/cargas-masivas', [CargaMasivaController::class, 'subir'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cargas.masivas',
]);
$router->get('/cargas-masivas/plantilla.xlsx', [CargaMasivaController::class, 'plantilla'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cargas.masivas',
]);
$router->get('/cargas-masivas/{id}', [CargaMasivaController::class, 'mostrar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cargas.masivas',
]);
$router->post('/cargas-masivas/{id}/confirmar', [CargaMasivaController::class, 'confirmar'], [
    AuthMiddleware::class, InstitucionScopeMiddleware::class, PermissionMiddleware::class . ':cargas.masivas',
]);

$router->dispatch(new Request());

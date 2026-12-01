<?php

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Url;
use App\Core\View;
use App\Helpers\AyudaCampo;
use App\Models\Categoria;

?>
<?= ui('encabezado_pagina', ['titulo' => 'Bajas de bienes', 'icono' => 'baja', 'ayuda' => AyudaCampo::boton('bajas'), 'subtitulo' => 'Reportes enviados desde la ficha de cada bien, pendientes de aprobación.']) ?>


<?php View::render('partials/paginacion', ['densidad' => true,
    'pagina' => $pagina, 'porPagina' => $porPagina, 'total' => $total, 'totalPaginas' => $totalPaginas,
    'opcionesPorPagina' => $opcionesPorPagina,
    'urlBase' => Url::to('/bajas'),
]); ?>

<?php // Un clic en el título ordena todo el listado (App\Helpers\OrdenListado). ?>
<?php $columnasOrden = [
    'bien' => ['Bien', ['de la A a la Z', 'de la Z a la A']],
    'reportado' => ['Reportado por', ['de la A a la Z', 'de la Z a la A']],
    'fecha' => ['Fecha', ['de la más antigua a la más reciente', 'de la más reciente a la más antigua']],
    'estado' => ['Estado', ['de pendientes a rechazadas', 'de rechazadas a pendientes']],
]; ?>
<?= ui('filtros_activos', ['filtros' => filtro_orden($columnasOrden)]) ?>
<div data-navegable data-columnas-fijas="2" class="table-responsive">
    <table class="table table-sm table-hover align-middle bg-white tabla-cards">
        <thead>
        <tr>
            <th><span class="visually-hidden">Fotos</span></th>
            <?= th_orden('bien', $columnasOrden) ?>
            <th>Estado reportado</th>
            <th>Ubicación</th>
            <?= th_orden('reportado', $columnasOrden) ?>
            <?= th_orden('fecha', $columnasOrden) ?>
            <?= th_orden('estado', $columnasOrden) ?>
            <th></th>
        </tr>
        </thead>
        <tbody>
        <?php if ($bajas === []): ?>
            <?php View::render('partials/tabla_vacia', ['colspan' => 8, 'icono' => 'check2-circle',
                'mensaje' => 'No hay reportes de baja.']); ?>
        <?php endif; ?>
        <?php foreach ($bajas as $b): ?>
            <?php
            $admiteBaja = $b['categoria_nombre'] === Categoria::NOMBRE_CATEGORIA_PROTEGIDA;
            $pendiente = $b['estado'] === 'pendiente';
            ?>
            <tr>
                <td>
                    <?php // La foto del bien siempre (también después de darlo de baja) y, si el reporte trae una, la del estado. ?>
                    <div class="d-flex gap-1">
                        <?php foreach ([
                            [$b['bien_foto_path'] ?? null, 'Foto de ', 'Foto del bien'],
                            [$b['foto_path'] ?? null, 'Foto del estado reportado de ', 'Foto del estado reportado'],
                        ] as [$ruta, $alt, $titulo]): ?>
                            <?php if (!empty($ruta)): ?>
                                <img src="<?= \App\Helpers\EnlaceArchivo::url($ruta, 96) ?>" loading="lazy"
                                     data-lightbox-src="<?= \App\Helpers\EnlaceArchivo::url($ruta) ?>"
                                     alt="<?= htmlspecialchars($alt . $b['bien_descripcion'], ENT_QUOTES) ?>"
                                     class="miniatura-36 miniatura-ampliable" title="<?= $titulo ?> (ver en grande)">
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                </td>
                <td data-label="Bien">
                    <?= htmlspecialchars($b['bien_descripcion'], ENT_QUOTES) ?>
                    <div class="small text-muted mono"><?= htmlspecialchars($b['codigo_identificacion'], ENT_QUOTES) ?></div>
                    <?php if ($pendiente && !$admiteBaja): ?>
                        <div class="small text-danger mt-1">
                            <?= icono('advertencia', 'me-1') ?>No admite baja (categoría "<?= htmlspecialchars($b['categoria_nombre'] ?? 'sin categoría', ENT_QUOTES) ?>") —
                            <a href="<?= Url::to('/bienes/' . $b['bien_id'] . '/editar') ?>">recategorice a "<?= htmlspecialchars(Categoria::NOMBRE_CATEGORIA_PROTEGIDA, ENT_QUOTES) ?>"</a> o rechace el reporte.
                        </div>
                    <?php endif; ?>
                </td>
                <td data-label="Estado reportado"><?= htmlspecialchars($b['estado_reportado'], ENT_QUOTES) ?></td>
                <td class="text-muted" data-label="Ubicación"><?= htmlspecialchars($b['ubicacion'] ?? '—', ENT_QUOTES) ?></td>
                <td class="text-muted" data-label="Reportado por"><?= htmlspecialchars($b['nombres'] . ' ' . $b['apellidos'], ENT_QUOTES) ?></td>
                <td class="mono small" data-label="Fecha"><?= htmlspecialchars(substr($b['fecha_reporte'], 0, 10), ENT_QUOTES) ?></td>
                <td data-label="Estado">
                    <?php if ($b['estado'] === 'aprobada'): ?>
                        <span class="badge badge-solicitud badge-solicitud-aprobada">Aprobada</span>
                    <?php elseif ($b['estado'] === 'rechazada'): ?>
                        <span class="badge badge-solicitud badge-solicitud-rechazada">Rechazada</span>
                    <?php else: ?>
                        <span class="badge badge-solicitud badge-solicitud-pendiente">Pendiente</span>
                    <?php endif; ?>
                    <?php if (!$pendiente && !empty($b['resuelta_por_nombre'])): ?>
                        <div class="small text-muted mt-1">
                            por <?= htmlspecialchars($b['resuelta_por_nombre'], ENT_QUOTES) ?>
                            <?php if (!empty($b['resuelta_en'])): ?>· <?= htmlspecialchars(substr($b['resuelta_en'], 0, 10), ENT_QUOTES) ?><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($b['estado'] === 'rechazada' && !empty($b['motivo_rechazo'])): ?>
                        <div class="small text-muted">Motivo: <?= htmlspecialchars($b['motivo_rechazo'], ENT_QUOTES) ?></div>
                    <?php endif; ?>
                </td>
                <td class="text-end text-nowrap">
                    <?php if ($pendiente && (Auth::esSuperusuario() || Auth::tienePermiso('bajas.aprobar'))): ?>
                        <?php if ($admiteBaja): ?>
                            <form method="post" action="<?= Url::to('/bajas/' . $b['id'] . '/aprobar') ?>" class="d-inline"
                                  data-confirmar="¿Aprobar esta baja? El bien pasará a estado &#x27;Dado de baja&#x27;.">
                                <?= Csrf::field() ?>
                                <button type="submit" class="btn btn-sm btn-outline-secondary">Aprobar</button>
                            </form>
                        <?php endif; ?>
                        <form method="post" action="<?= Url::to('/bajas/' . $b['id'] . '/rechazar') ?>" class="d-inline"
                              data-pedir-texto="Motivo del rechazo" data-pedir-texto-campo="motivo_rechazo" data-pedir-texto-tipo="peligro"
                              data-pedir-texto-titulo="Rechazar el reporte de baja" data-pedir-texto-mensaje="El motivo queda registrado en el historial del bien." data-pedir-texto-boton="Rechazar">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="motivo_rechazo" value="">
                            <button type="submit" class="btn btn-sm btn-outline-secondary">Rechazar</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php View::render('partials/paginacion', [
    'pagina' => $pagina, 'porPagina' => $porPagina, 'total' => $total, 'totalPaginas' => $totalPaginas,
    'opcionesPorPagina' => $opcionesPorPagina,
    'urlBase' => Url::to('/bajas'),
]); ?>

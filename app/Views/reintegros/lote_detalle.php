<?php

use App\Core\Csrf;
use App\Core\Url;
use App\Helpers\FechaMovimiento;
use App\Models\LoteReintegro;

$e = static fn (?string $texto): string => htmlspecialchars((string) $texto, ENT_QUOTES);
$estado = (string) $lote['estado'];
// Lote de traslado a otra entidad (lotes_reintegro.tipo, migración 041): sus URL van bajo
// /traslados/lotes y su estado 'reintegrado' se lee «Entregado».
$esTraslado = ($lote['tipo'] ?? 'reintegro') === 'traslado';
$base = $esTraslado ? '/traslados/lotes' : '/reintegros/lotes';
// Un lote de origen o de destino puede ser de otro tipo (un lote de reintegro que pasó a traslado).
$urlDeLote = static fn (array $otro): string => Url::to((($otro['tipo'] ?? 'reintegro') === 'traslado' ? '/traslados/lotes/' : '/reintegros/lotes/') . (int) $otro['id']);
$viejo ??= [];
?>
<?php ob_start(); ?>
<?= ui('boton', ['texto' => 'Volver', 'icono' => 'volver', 'tamano' => 'sm', 'url' => Url::to($base)]) ?>
<?php if ($estado !== 'unificado'): ?>
    <?= ui('boton', ['texto' => 'Descargar comprobante (FO-ADMI-009)', 'icono' => 'exportar_excel', 'tamano' => 'sm',
        'url' => Url::to($base . '/' . $lote['id'] . '/formato.xlsx')]) ?>
<?php endif; ?>
<?= ui('encabezado_pagina', ['titulo' => ($esTraslado ? 'Lote de traslado #' : 'Lote de reintegro #') . (int) $lote['id'], 'icono' => $esTraslado ? 'traslado' : 'reintegro',
    'insignia' => ui('insignia_estado', ['tipo' => $esTraslado ? 'lote_traslado' : 'lote', 'estado' => $estado]), 'acciones' => (string) ob_get_clean()]) ?>

<?php if ($esTraslado): ?>
    <div class="card mb-3 contenedor-md">
        <div class="card-body py-3">
            <div class="d-flex align-items-center gap-1 mb-2"><h2 class="titulo-seccion mb-0">Quién recibe</h2><?= \App\Helpers\AyudaCampo::boton('lotes_traslado') ?></div>
            <div class="row g-2 small">
                <div class="col-sm-5"><span class="text-muted">Nombre:</span> <span class="fw-semibold"><?= $e($lote['recibe_nombre'] ?? '') ?></span></div>
                <div class="col-sm-4"><span class="text-muted">Dependencia:</span> <?= $e($lote['recibe_dependencia'] ?? '') ?></div>
                <div class="col-sm-3"><span class="text-muted">Documento:</span> <span class="mono"><?= $e($lote['recibe_documento'] ?? '') ?></span></div>
            </div>
        </div>
    </div>
<?php endif; ?>


<?php if ($estado === 'pendiente'): ?>
    <div class="estado-lote estado-lote-pendiente contenedor-md">
        <strong>Pendiente de entrega</strong> (lote generado <?= $e(FechaMovimiento::antiguedad((string) $lote['fecha'])) ?>).
        <?= $esTraslado
            ? 'Cuando entregues los bienes con su comprobante a quien recibe, márcalo como entregado.'
            : 'Cuando lo entregues a la Alcaldía con su comprobante, márcalo como reintegrado.' ?>
        <form method="post" action="<?= Url::to($esTraslado ? '/traslados/lotes/marcar-entregados' : '/reintegros/lotes/marcar-reintegrados') ?>" class="row g-2 align-items-end mt-1"
              data-confirmar="<?= $esTraslado
                  ? '¿Marcar el lote #' . (int) $lote['id'] . ' como entregado (ya lo recibió quien figura en el comprobante)?'
                  : '¿Marcar el lote #' . (int) $lote['id'] . ' como reintegrado (ya entregado a la Alcaldía)?' ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="lotes[]" value="<?= (int) $lote['id'] ?>">
            <input type="hidden" name="volver" value="<?= $base ?>/<?= (int) $lote['id'] ?>">
            <div class="col-sm-4">
                <?= \App\Helpers\AyudaCampo::etiqueta('campoFechaEntrega', 'Fecha de entrega', 'lote_fecha_entrega', true) ?>
                <input id="campoFechaEntrega" type="date" name="fecha_entrega" class="form-control form-control-sm" required
                       value="<?= FechaMovimiento::hoy() ?>" max="<?= FechaMovimiento::hoy() ?>">
            </div>
            <div class="col-sm-5">
                <?= \App\Helpers\AyudaCampo::etiqueta('campoNota', 'Nota (opcional)', 'lote_nota') ?>
                <input id="campoNota" type="text" name="nota" maxlength="500" class="form-control form-control-sm">
            </div>
            <div class="col-sm-3">
                <button type="submit" class="btn btn-sm btn-primary w-100"><?= icono('guardar', 'me-1') ?>Marcar como <?= $esTraslado ? 'entregado' : 'reintegrado' ?></button>
            </div>
        </form>
        <?php if ($separable && !$esTraslado): ?>
            <div class="mt-2 pt-2 border-top">
                Este lote mezcla varias categorías.
                <a href="<?= Url::to('/reintegros/lotes/unificar') . '?' . http_build_query(['lotes' => [(int) $lote['id']]]) ?>" class="btn btn-sm btn-outline-secondary ms-1">
                    <?= icono('agrupar', 'me-1') ?>Separar por categoría
                </a>
            </div>
        <?php endif; ?>
        <?php if (!$esTraslado && $puedeReabrir): ?>
            <?php // Se registró como reintegro, pero los bienes van a otra entidad (LoteReintegroService::pasarATraslado). ?>
            <details class="mt-2 pt-2 border-top" id="pasarATraslado"<?= $viejo !== [] ? ' open' : '' ?>>
                <summary>¿Estos bienes van a otra entidad y no a la Alcaldía? Pasar el lote a traslado</summary>
                <div class="d-flex align-items-center gap-1 mt-2 mb-2">
                    <span class="small">Escribe quién recibe. El lote conserva su número y su fecha; sus bienes quedan «Trasladados» y el comprobante sale con la X en TRASLADO.</span>
                    <?= \App\Helpers\AyudaCampo::boton('lote_pasar_a_traslado') ?>
                </div>
                <form method="post" action="<?= Url::to('/reintegros/lotes/' . (int) $lote['id'] . '/pasar-a-traslado') ?>"
                      data-confirmar="¿Pasar el lote #<?= (int) $lote['id'] ?> a traslado? <?= count($bienes) === 1 ? 'Su bien quedará «Trasladado»' : 'Sus ' . count($bienes) . ' bienes quedarán «Trasladados»' ?> a quien recibe y el comprobante saldrá con la X en TRASLADO.">
                    <?= Csrf::field() ?>
                    <?php \App\Core\View::render('partials/campos_receptor', ['viejo' => $viejo]); ?>
                    <button type="submit" class="btn btn-sm btn-outline-secondary"><?= icono('traslado', 'me-1') ?>Pasar a traslado</button>
                </form>
            </details>
        <?php endif; ?>
    </div>
<?php elseif ($estado === 'reintegrado'): ?>
    <div class="estado-lote estado-lote-reintegrado contenedor-md">
        <strong><?= $esTraslado ? 'Entregado' : 'Reintegrado' ?>:</strong> entregado<?= $esTraslado ? '' : ' a la Alcaldía' ?> el <span class="mono"><?= $e($lote['reintegrado_fecha']) ?></span>
        <?php if (!empty($lote['reintegrado_por_nombre'])): ?>· registrado por <?= $e($lote['reintegrado_por_nombre']) ?><?php endif; ?>.
        <?php if (!empty($lote['reintegrado_nota'])): ?><div class="mt-1"><span class="text-muted">Nota:</span> <?= $e($lote['reintegrado_nota']) ?></div><?php endif; ?>
        <?php if ($puedeReabrir): ?>
            <details class="mt-2">
                <summary class="small">¿Se marcó por error? Reabrir el lote</summary>
                <?php if (!$esTraslado): ?>
                    <div class="small text-muted mt-1">Si en realidad fue un traslado a otra entidad, reábrelo y luego usa «Pasar a traslado».</div>
                <?php endif; ?>
                <form method="post" action="<?= Url::to($base . '/' . (int) $lote['id'] . '/reabrir') ?>" class="row g-2 align-items-end mt-1"
                      data-confirmar="¿Reabrir el lote #<?= (int) $lote['id'] ?>? Volverá a quedar pendiente.">
                    <?= Csrf::field() ?>
                    <div class="col-sm-9">
                        <?= \App\Helpers\AyudaCampo::etiqueta('campoMotivo', 'Motivo', 'lote_motivo_reabrir', true) ?>
                        <input id="campoMotivo" type="text" name="motivo" maxlength="500" required class="form-control form-control-sm" placeholder="Ej. Se marcó el lote equivocado">
                    </div>
                    <div class="col-sm-3">
                        <button type="submit" class="btn btn-sm btn-outline-danger w-100">Reabrir</button>
                    </div>
                </form>
            </details>
        <?php endif; ?>
    </div>
<?php elseif ($estado === 'unificado'): ?>
    <div class="estado-lote estado-lote-unificado contenedor-md">
        <strong>Unificado</strong><?php if (!empty($lote['unificado_en'])): ?> el <span class="mono"><?= $e(substr((string) $lote['unificado_en'], 0, 10)) ?></span><?php endif; ?><?php if (!empty($lote['unificado_por_nombre'])): ?> por <?= $e($lote['unificado_por_nombre']) ?><?php endif; ?>:
        sus bienes pasaron a lotes nuevos, uno por categoría:
        <?php foreach ($destinos as $i => $destino): ?><?= $i > 0 ? ', ' : ' ' ?><a href="<?= $urlDeLote($destino) ?>" class="fw-semibold">#<?= (int) $destino['id'] ?></a> <?= $e($destino['categorias'] ?? '') ?> (<?= $e(LoteReintegro::ESTADOS[$destino['estado']] ?? $destino['estado']) ?>)<?php endforeach; ?>.
    </div>
<?php endif; ?>

<?php if (!empty($origenes)): ?>
    <p class="small text-muted contenedor-md">
        <?= icono('agrupar', 'me-1') ?>Formado a partir de
        <?= count($origenes) === 1 ? 'el lote' : 'los lotes' ?>
        <?php foreach ($origenes as $i => $origen): ?><?= $i > 0 ? ($i === count($origenes) - 1 ? ' y ' : ', ') : '' ?><a href="<?= $urlDeLote($origen) ?>">#<?= (int) $origen['id'] ?></a><?php endforeach; ?>.
    </p>
<?php endif; ?>

<div class="card mb-3 contenedor-md">
    <div class="card-body py-3 small">
        <div class="row g-2">
            <div class="col-6"><span class="text-muted">Institución:</span> <?= $e($lote['institucion_nombre']) ?></div>
            <div class="col-6"><span class="text-muted">Fecha del lote:</span> <span class="mono"><?= $e($lote['fecha']) ?></span></div>
            <div class="col-6"><span class="text-muted">Descripción:</span> <?= $e($lote['destino_texto'] ?? '—') ?></div>
            <div class="col-6"><span class="text-muted">Registrado por:</span> <?= $e($lote['registrado_por_nombres'] . ' ' . $lote['registrado_por_apellidos']) ?></div>
            <?php if (!empty($lote['observaciones'])): ?>
                <div class="col-12"><span class="text-muted">Observaciones:</span> <?= $e($lote['observaciones']) ?></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (empty($bienes)): ?>
    <p class="text-muted"><?= $estado === 'unificado' ? 'Sus bienes están ahora en los lotes nuevos (enlaces arriba).' : 'Este lote no tiene bienes.' ?></p>
<?php else: ?>
    <?php $renglones = \App\Services\ReporteService::renglonesPorPlaca($bienes); ?>
    <?= ui('herramientas_tabla', ['suelta' => true]) ?>
    <div data-navegable class="table-responsive contenedor-md">
        <table class="table table-sm bg-white tabla-cards">
            <thead>
            <tr>
                <th><span class="visually-hidden">Foto</span></th>
                <th data-ordenar>Placa</th>
                <th data-ordenar>Descripción</th>
                <th data-ordenar>Categoría</th>
                <th class="text-end" data-ordenar>Cant.</th>
                <th data-ordenar><?= $esTraslado ? 'Fecha de traslado' : 'Fecha de reintegro' ?></th>
                <th data-ordenar>Destino</th>
                <th data-ordenar>Espacio de origen</th>
                <th class="text-end" data-ordenar>Valor</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($renglones as $r): ?>
                <tr>
                    <td>
                        <?php // La foto del bien, también después de reintegrarlo o trasladarlo (de una placa, la de su primera unidad con foto). ?>
                        <?php if (!empty($r['foto_path'])): ?>
                            <img src="<?= \App\Helpers\EnlaceArchivo::url($r['foto_path'], 96) ?>" loading="lazy"
                                 data-lightbox-src="<?= \App\Helpers\EnlaceArchivo::url($r['foto_path']) ?>"
                                 alt="Foto de <?= $e($r['descripcion']) ?>" class="miniatura-36 miniatura-ampliable" title="Ver foto en grande">
                        <?php endif; ?>
                    </td>
                    <td class="mono" data-label="Placa">
                        <?= $e($r['placa']) ?>
                        <?php if ($r['cantidad'] > 1 || $r['unidades'] !== [$r['placa']]): ?>
                            <?php // Consecutivos de las unidades, sin repetir la placa: "-176, -177". ?>
                            <div class="small text-muted text-wrap texto-acotado">
                                <?= $e(implode(', ', array_map(static fn (string $u): string => str_starts_with($u, $r['placa']) ? substr($u, strlen($r['placa'])) : $u, $r['unidades']))) ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Descripción"><?= $e($r['descripcion']) ?></td>
                    <td class="text-muted" data-label="Categoría"><?= !empty($r['categoria_nombre']) ? $e($r['categoria_nombre']) : '—' ?></td>
                    <td class="text-end fw-semibold" data-label="Cant."><?= (int) $r['cantidad'] ?></td>
                    <td class="text-muted mono" data-label="<?= $esTraslado ? 'Fecha de traslado' : 'Fecha de reintegro' ?>">
                        <?= $e($r['fecha_desde']) ?><?= $r['fecha_hasta'] !== $r['fecha_desde'] ? ' → ' . $e($r['fecha_hasta']) : '' ?>
                    </td>
                    <td class="text-muted" data-label="Destino"><?= $r['destinos'] !== [] ? $e(implode(', ', $r['destinos'])) : '—' ?></td>
                    <td class="text-muted" data-label="Espacio de origen"><?= $r['origenes'] !== [] ? $e(implode(', ', $r['origenes'])) : '—' ?></td>
                    <td class="text-end" data-label="Valor"><?= number_format($r['valor'], 2) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

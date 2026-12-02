<?php

use App\Core\Csrf;
use App\Core\Url;

$e = static fn (?string $texto): string => htmlspecialchars((string) $texto, ENT_QUOTES);
$viejo ??= [];
$tipo ??= 'reintegro';
$receptor ??= null;
// Lotes de traslado: se unifican solo los del mismo receptor, que los lotes nuevos conservan.
$esTraslado = $tipo === 'traslado';
$base = $esTraslado ? '/traslados/lotes' : '/reintegros/lotes';
$separar = count($loteIds) === 1;
$tituloPagina = $separar ? 'Separar el lote #' . (int) $loteIds[0] . ' por categoría' : ($esTraslado ? 'Unificar lotes de traslado' : 'Unificar lotes');
$subtituloPagina = $esTraslado
    ? 'Revisa el resultado antes de confirmar. Los bienes quedan en un lote de traslado nuevo por categoría, con el mismo receptor y su comprobante FO-ADMI-009 en Excel marcado en TRASLADO.'
    : 'Revisa el resultado antes de confirmar. Los bienes quedan en un lote nuevo por categoría, cada uno con su comprobante FO-ADMI-009 en Excel.';
$numeros = static function (array $ids): string {
    $partes = array_map(static fn (int $id): string => "#{$id}", $ids);
    $ultimo = array_pop($partes);

    return $partes === [] ? (string) $ultimo : implode(', ', $partes) . ' y ' . $ultimo;
};
?>
<?php ob_start(); ?>
    <a href="<?= Url::to($base) ?>" class="btn btn-sm btn-outline-secondary">Volver</a>
<?= ui('encabezado_pagina', ['titulo' => $tituloPagina, 'icono' => $esTraslado ? 'traslado' : 'reintegro', 'ayuda' => \App\Helpers\AyudaCampo::boton('unificar_lotes'), 'subtitulo' => $subtituloPagina, 'acciones' => (string) ob_get_clean()]) ?>

<?php if ($esTraslado && $receptor !== null): ?>
    <div class="card mb-3 contenedor-md">
        <div class="card-body py-3">
            <div class="d-flex align-items-center gap-1 mb-2"><h2 class="titulo-seccion mb-0">Quién recibe</h2><?= \App\Helpers\AyudaCampo::boton('lotes_traslado') ?></div>
            <div class="row g-2 small">
                <div class="col-sm-5"><span class="text-muted">Nombre:</span> <span class="fw-semibold"><?= $e($receptor['nombre']) ?></span></div>
                <div class="col-sm-4"><span class="text-muted">Dependencia:</span> <?= $e($receptor['dependencia']) ?></div>
                <div class="col-sm-3"><span class="text-muted">Documento:</span> <span class="mono"><?= $e($receptor['documento']) ?></span></div>
            </div>
            <p class="small text-muted mt-2 mb-0">Los lotes nuevos conservan este receptor: no cambia a quién se entregan los bienes.</p>
        </div>
    </div>
<?php endif; ?>


<div class="row g-3 contenedor-md">
    <div class="col-md-5">
        <h2 class="h6">Lote<?= $separar ? '' : 's' ?> seleccionado<?= $separar ? '' : 's' ?></h2>
        <ul class="list-group small">
            <?php foreach ($lotes as $l): ?>
                <li class="list-group-item d-flex justify-content-between align-items-center">
                    <span>
                        <a href="<?= Url::to($base . '/' . (int) $l['id']) ?>" class="mono fw-semibold">#<?= (int) $l['id'] ?></a>
                        <span class="text-muted mono ms-1"><?= $e($l['fecha']) ?></span>
                    </span>
                    <span class="text-muted"><?= (int) ($bienesPorLote[(int) $l['id']] ?? 0) ?> bien(es)</span>
                </li>
            <?php endforeach; ?>
        </ul>
        <p class="small text-muted mt-2 mb-0">
            Al confirmar, <?= $separar ? 'este lote queda' : 'estos lotes quedan' ?> como <strong>Unificado</strong>, con enlace a los lotes nuevos.
        </p>
    </div>

    <div class="col-md-7">
        <h2 class="h6">Se crearán <?= count($grupos) ?> lote<?= count($grupos) === 1 ? '' : 's' ?> nuevo<?= count($grupos) === 1 ? '' : 's' ?></h2>
        <?php foreach ($grupos as $grupo): ?>
            <div class="card mb-2">
                <div class="card-body py-2 px-3 d-flex justify-content-between align-items-center gap-2">
                    <div>
                        <span class="badge badge-neutro fs-6"><?= $e($grupo['categoria']) ?></span>
                        <div class="small text-muted mt-1">Viene de <?= $e($numeros($grupo['origenes'])) ?></div>
                    </div>
                    <div class="text-end">
                        <span class="fs-5 fw-semibold"><?= count($grupo['movimientos']) ?></span>
                        <div class="small text-muted"><?= count($grupo['movimientos']) === 1 ? 'bien' : 'bienes' ?></div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<form method="post" action="<?= Url::to($base . '/unificar') ?>" class="card mt-3 contenedor-md"
      data-confirmar="¿Confirmar? Se crearán <?= count($grupos) ?> lote(s) nuevo(s) y <?= $separar ? 'el lote seleccionado quedará' : 'los ' . count($loteIds) . ' lotes seleccionados quedarán' ?> como Unificado.">
    <?= Csrf::field() ?>
    <?php foreach ($loteIds as $id): ?>
        <input type="hidden" name="lotes[]" value="<?= (int) $id ?>">
    <?php endforeach; ?>
    <div class="card-body py-3">
        <h2 class="h6 mb-3">Datos de los lotes nuevos (opcional)</h2>
        <div class="row g-3">
            <div class="col-md-6">
                <?= \App\Helpers\AyudaCampo::etiqueta('campoDescripcion', 'Descripción', 'unificar_descripcion') ?>
                <input id="campoDescripcion" type="text" name="descripcion" maxlength="200" class="form-control form-control-sm"
                       placeholder="<?= $e($descripcionSugerida) ?>" value="<?= $e($viejo['descripcion'] ?? '') ?>">
            </div>
            <div class="col-md-6">
                <?= \App\Helpers\AyudaCampo::etiqueta('campoObservaciones', 'Observaciones', 'lote_observaciones') ?>
                <input id="campoObservaciones" type="text" name="observaciones" maxlength="500" class="form-control form-control-sm"
                       value="<?= $e($viejo['observaciones'] ?? '') ?>">
            </div>
        </div>
        <div class="d-flex gap-2 mt-3">
            <button type="submit" class="btn btn-primary" id="botonConfirmarUnificar">
                <?= icono('agrupar', 'me-1') ?><?= $separar ? 'Confirmar separación' : 'Confirmar unificación' ?>
            </button>
            <a href="<?= Url::to($base) ?>" class="btn btn-outline-secondary">Cancelar</a>
        </div>
    </div>
</form>

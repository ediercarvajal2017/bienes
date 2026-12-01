<?php
/**
 * Quién recibe un traslado a otra entidad: nombre, dependencia y documento. Van en el
 * comprobante FO-ADMI-009 como «Responsable que recibe» (ver TrasladoService::receptorValido,
 * que aplica los mismos topes de largo en el servidor).
 *
 * Variables: $viejo (array, lo que se había escrito si el envío volvió con un error).
 */

use App\Helpers\AyudaCampo;
use App\Services\TrasladoService;

$viejo ??= [];
$valor = static fn (string $campo): string => htmlspecialchars((string) ($viejo[$campo] ?? ''), ENT_QUOTES);
?>
<div class="row g-3 mb-3">
    <div class="col-md-5">
        <?= AyudaCampo::etiqueta('campoRecibeNombre', 'Nombre de quien recibe', 'traslado_recibe_nombre', true) ?>
        <input id="campoRecibeNombre" type="text" name="recibe_nombre" class="form-control form-control-sm<?= clase_invalido('recibe_nombre') ?>" required
               maxlength="<?= TrasladoService::LARGO_NOMBRE ?>" autocomplete="off" placeholder="Ej. María Pérez Gómez" value="<?= $valor('recibe_nombre') ?>">
        <?= error_campo('recibe_nombre') ?>
    </div>
    <div class="col-md-4">
        <?= AyudaCampo::etiqueta('campoRecibeDependencia', 'Dependencia o institución', 'traslado_recibe_dependencia', true) ?>
        <input id="campoRecibeDependencia" type="text" name="recibe_dependencia" class="form-control form-control-sm<?= clase_invalido('recibe_dependencia') ?>" required
               maxlength="<?= TrasladoService::LARGO_DEPENDENCIA ?>" autocomplete="off" placeholder="Ej. I.E. San José" value="<?= $valor('recibe_dependencia') ?>">
        <?= error_campo('recibe_dependencia') ?>
    </div>
    <div class="col-md-3">
        <?= AyudaCampo::etiqueta('campoRecibeDocumento', 'Documento', 'traslado_recibe_documento', true) ?>
        <input id="campoRecibeDocumento" type="text" name="recibe_documento" class="form-control form-control-sm<?= clase_invalido('recibe_documento') ?>" required
               maxlength="<?= TrasladoService::LARGO_DOCUMENTO ?>" autocomplete="off" inputmode="numeric" placeholder="Ej. 43123456" value="<?= $valor('recibe_documento') ?>">
        <?= error_campo('recibe_documento') ?>
    </div>
</div>

import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { PHP_BIN } from '../playwright.config.js';
import { datos, comoRol, bd } from './helpers/datos.js';
import { confirmar } from './helpers/confirmacion.js';
import { seleccionarTomSelect } from './helpers/tomSelect.js';

/**
 * Un bien «Sin cartera» (donación, compra propia) no está en la cartera de la Alcaldía: sale
 * solo por baja. Un bien reintegrado no puede pasar a «Sin cartera» (seguiría en su lote y en
 * el comprobante como si fuera de la cartera): primero el rector lo reactiva, y puede hacerlo
 * en el mismo guardado. La carga masiva aplica la misma regla.
 */
test.beforeEach(() => test.skip(datos().remoto === true, 'Necesita la base de pruebas local'));

let contador = 0;

/** Un bien de Muebles reintegrado, en un lote de reintegro sin entregar (por SQL, rápido). */
function crearReintegradoEnLote() {
    const d = datos();
    const codigo = `PW-SCB-${Date.now()}-${++contador}`;
    bd(`INSERT INTO bienes (institucion_id, codigo_identificacion, descripcion, categoria_id, fecha_ingreso, valor, estado, qr_token, created_by)
        SELECT ${d.instituciones.A}, '${codigo}', 'PW DONACION REINTEGRADA', id, '2024-01-15', 90000, 'reintegrado', UUID(), ${d.usuarios.superusuario.id}
          FROM categorias_bienes WHERE institucion_id = ${d.instituciones.A} AND nombre = 'Muebles' LIMIT 1;
        INSERT INTO lotes_reintegro (institucion_id, fecha, registrado_por) VALUES (${d.instituciones.A}, CURDATE(), ${d.usuarios.superusuario.id});
        SET @lote := LAST_INSERT_ID();
        INSERT INTO movimientos (bien_id, tipo, lote_reintegro_id, fecha, responsable_id, espacio_origen_id, destino_texto)
        SELECT id, 'reintegro', @lote, CURDATE(), ${d.usuarios.superusuario.id}, ${d.espacios.aulaA}, 'Bodega de reintegro'
          FROM bienes WHERE codigo_identificacion = '${codigo}';`);
    const id = Number(bd(`SELECT id FROM bienes WHERE codigo_identificacion = '${codigo}'`));
    const lote = Number(bd(`SELECT lote_reintegro_id FROM movimientos WHERE bien_id = ${id}`));
    return { codigo, id, lote };
}

const estadoYCategoria = (id) => bd(`SELECT CONCAT_WS('|', b.estado, c.nombre) FROM bienes b JOIN categorias_bienes c ON c.id = b.categoria_id WHERE b.id = ${id}`);

/** .xlsx de carga masiva (columnas A-H) con las filas dadas; los valores van como texto. */
function crearExcel(filas) {
    const ruta = path.join(os.tmpdir(), `carga-sc-${Date.now()}-${Math.random().toString(16).slice(2)}.xlsx`);
    const codigo = `require 'vendor/autoload.php';
        $filas = json_decode($argv[2], true); $libro = new PhpOffice\\PhpSpreadsheet\\Spreadsheet(); $hoja = $libro->getActiveSheet();
        $hoja->fromArray(['Codigo', 'Descripcion', 'Marca', 'Fecha_Ingreso', 'Valor', 'Ubicacion', 'Categoria', 'Responsable_individual'], null, 'A1');
        foreach ($filas as $i => $fila) { foreach ($fila as $j => $valor) {
            if ($valor !== '') { $hoja->getCell([$j + 1, $i + 2])->setValueExplicit((string) $valor, PhpOffice\\PhpSpreadsheet\\Cell\\DataType::TYPE_STRING); }
        } }
        (new PhpOffice\\PhpSpreadsheet\\Writer\\Xlsx($libro))->save($argv[1]);`;
    execFileSync(PHP_BIN, ['-r', codigo, ruta, JSON.stringify(filas)]);
    return ruta;
}

test('un bien reintegrado no pasa a «Sin cartera» sin reactivarlo; reactivándolo en el mismo guardado, sí', async ({ browser }) => {
    const { id, lote } = crearReintegradoEnLote();
    const contexto = await comoRol(browser, 'rector');
    const pagina = await contexto.newPage();

    // Sin reactivar: no se guarda nada y el aviso dice qué hacer.
    await pagina.goto(`bienes/${id}/editar`);
    await confirmar(pagina, () => seleccionarTomSelect(pagina, 'categoriaBien', 'Sin cartera'));
    await pagina.locator('#botonGuardarBien').click();
    const aviso = pagina.locator('.alert-danger').first();
    await expect(aviso).toContainText('No puede pasar a «Sin cartera»');
    await expect(aviso).toContainText('sale solo por baja');
    await expect(aviso).toContainText('Reactivar');
    expect(estadoYCategoria(id)).toBe('reintegrado|Muebles');
    expect(bd(`SELECT lote_reintegro_id FROM movimientos WHERE bien_id = ${id}`), 'sigue en su lote').toBe(String(lote));

    // Reactivar y pasar a «Sin cartera» en el mismo guardado: sale de su lote, que queda vacío y se elimina.
    await pagina.goto(`bienes/${id}/editar`);
    await confirmar(pagina, () => seleccionarTomSelect(pagina, 'categoriaBien', 'Sin cartera'));
    // MIA trae el código sugerido de «Sin cartera» por detrás: se espera a que termine antes de
    // seguir llenando (con la máquina cargada, el motivo se escribía antes y se enviaba vacío).
    await expect(pagina.locator('#codigoIdentificacion')).toHaveValue(/^\d{10}$/);
    await pagina.selectOption('#accionBien', 'reactivar');
    const motivo = pagina.locator('#accionMotivo');
    await motivo.fill('Era una donación, no es de la cartera');
    await expect(motivo).toHaveValue('Era una donación, no es de la cartera');
    await pagina.getByRole('button', { name: 'Guardar y reactivar' }).click();
    await expect(pagina.locator('.alert-success')).toContainText(`Salió del lote de reintegro #${lote}, que aún no se había entregado.`);
    expect(estadoYCategoria(id)).toBe('activo|Sin cartera');
    expect(bd(`SELECT COUNT(*) FROM lotes_reintegro WHERE id = ${lote}`)).toBe('0');
    await contexto.close();
});

test('la carga masiva no pasa a «Sin cartera» un bien reintegrado', async ({ browser }) => {
    const { codigo, id } = crearReintegradoEnLote();
    const contexto = await comoRol(browser, 'rector');
    const pagina = await contexto.newPage();

    const archivo = crearExcel([[codigo, 'PW DONACION REINTEGRADA', '', '', '', '', 'Sin cartera', '']]);
    await pagina.goto('cargas-masivas');
    await pagina.setInputFiles('input[name="archivo"]', archivo);
    await pagina.getByRole('button', { name: 'Analizar archivo' }).click();
    await expect(pagina).toHaveURL(/\/cargas-masivas\/\d+/);
    fs.unlinkSync(archivo);

    const fila = pagina.locator('tr', { has: pagina.locator('td[data-label="Código"]', { hasText: codigo }) });
    await expect(fila).toContainText('No puede pasar a «Sin cartera»');
    await expect(fila).toContainText('Primero el rector lo reactiva desde su ficha');
    expect(estadoYCategoria(id)).toBe('reintegrado|Muebles');
    await contexto.close();
});

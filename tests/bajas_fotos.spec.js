import { test, expect } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { datos, comoRol, bd } from './helpers/datos.js';
import { confirmar } from './helpers/confirmacion.js';
import { seleccionarTomSelect } from './helpers/tomSelect.js';

/**
 * Un bien dado de baja conserva su foto: en «Bajas» cada reporte muestra la foto del bien y,
 * si el reporte trae una, al lado la foto del estado. Antes solo salía la del reporte, así
 * que un bien reportado sin foto quedaba en la lista como si no tuviera. El detalle de un lote
 * de reintegro (o de traslado) también muestra la foto de cada bien.
 */
test.beforeEach(() => test.skip(datos().remoto === true, 'Necesita la base de pruebas local'));

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const FOTO = path.join(__dirname, 'fixtures', 'foto_bien_baja.jpg'); // propia: foto_busqueda.jpg es de la búsqueda por foto
let contador = 0;

/** Registra un bien «Sin cartera» con foto (desde el formulario) y devuelve su código y su QR. */
async function registrarConFoto(pagina) {
    const descripcion = `pw bien con foto para baja ${Date.now()}-${++contador}`;
    await pagina.goto('bienes/crear');
    await seleccionarTomSelect(pagina, 'categoriaBien', 'Sin cartera');
    await expect(pagina.locator('#codigoIdentificacion')).toHaveValue(/^\d{10}$/);
    await pagina.locator('#campo-descripcion').fill(descripcion);
    await pagina.setInputFiles('input[name="foto"]', FOTO);
    await pagina.getByRole('button', { name: 'Registrar bien' }).click();
    await expect(pagina).toHaveURL(/\/bienes\/\d+\/editar/);
    const id = Number(pagina.url().match(/bienes\/(\d+)\/editar/)[1]);
    expect(bd(`SELECT foto_path FROM bienes WHERE id = ${id}`)).toMatch(/^fotos_bienes\//);
    return { descripcion, codigo: bd(`SELECT codigo_identificacion FROM bienes WHERE id = ${id}`), token: bd(`SELECT qr_token FROM bienes WHERE id = ${id}`) };
}

async function reportarYAprobar(pagina, bien, conFoto) {
    await pagina.goto(`qr/${bien.token}/baja`);
    await pagina.locator('input[name="estado_reportado"]').fill('Dañado');
    await pagina.locator('textarea[name="descripcion"]').fill('Se quemó el motor');
    if (conFoto) {
        await pagina.setInputFiles('input[name="foto"]', FOTO);
    }
    await pagina.getByRole('button', { name: 'Enviar reporte' }).click();
    await expect(pagina).toHaveURL(new RegExp(`/qr/${bien.token}$`));

    await pagina.goto('bajas');
    const fila = pagina.locator('tr', { hasText: bien.codigo });
    await confirmar(pagina, () => fila.getByRole('button', { name: 'Aprobar' }).click());
    await expect(pagina.locator('.alert-success')).toContainText('Baja aprobada.');
    return pagina.locator('tr', { hasText: bien.codigo });
}

/** La miniatura está y la imagen cargó de verdad (el archivo sigue en el servidor). */
async function esperarFotoCargada(imagen) {
    await expect(imagen).toBeVisible();
    await expect.poll(() => imagen.evaluate((img) => img.complete && img.naturalWidth > 0)).toBe(true);
}

test('dado de baja, el bien sigue con su foto en «Bajas», en su ficha y en su QR', async ({ browser }) => {
    const contexto = await comoRol(browser, 'rector');
    const pagina = await contexto.newPage();

    // Reportado SIN foto: en «Bajas» se ve la foto del bien.
    const sinFotoEnElReporte = await registrarConFoto(pagina);
    const fila = await reportarYAprobar(pagina, sinFotoEnElReporte, false);
    await expect(fila.locator('.badge')).toHaveText('Aprobada');
    await esperarFotoCargada(fila.locator(`img[alt="Foto de ${sinFotoEnElReporte.descripcion}"]`));
    await expect(fila.locator('img[alt^="Foto del estado reportado"]')).toHaveCount(0);

    // Su ficha y su QR también la conservan.
    expect(bd(`SELECT CONCAT_WS('|', estado, foto_path IS NOT NULL) FROM bienes WHERE codigo_identificacion = '${sinFotoEnElReporte.codigo}'`)).toBe('dado_de_baja|1');
    await pagina.goto(`qr/${sinFotoEnElReporte.token}`);
    await esperarFotoCargada(pagina.locator('img.foto-ficha'));

    // Reportado CON foto: se ven las dos, la del bien y la del estado.
    const conFotoEnElReporte = await registrarConFoto(pagina);
    const filaConDos = await reportarYAprobar(pagina, conFotoEnElReporte, true);
    await esperarFotoCargada(filaConDos.locator(`img[alt="Foto de ${conFotoEnElReporte.descripcion}"]`));
    await esperarFotoCargada(filaConDos.locator(`img[alt="Foto del estado reportado de ${conFotoEnElReporte.descripcion}"]`));
    await contexto.close();
});

test('el detalle de un lote de reintegro y uno de traslado muestran la foto de cada bien', async ({ browser }) => {
    const d = datos();
    const contexto = await comoRol(browser, 'rector');
    const pagina = await contexto.newPage();

    // Un bien de Muebles con foto (desde el formulario, así el archivo existe de verdad).
    const descripcion = `PW SILLA CON FOTO EN LOTE ${Date.now()}`;
    await pagina.goto('bienes/crear');
    await pagina.locator('#codigoIdentificacion').fill(`PW-LF-${Date.now()}`);
    await seleccionarTomSelect(pagina, 'categoriaBien', 'Muebles');
    await pagina.locator('#campo-descripcion').fill(descripcion);
    await pagina.setInputFiles('input[name="foto"]', FOTO);
    await pagina.getByRole('button', { name: 'Registrar bien' }).click();
    await expect(pagina).toHaveURL(/\/bienes\/\d+\/editar/);
    const id = Number(pagina.url().match(/bienes\/(\d+)\/editar/)[1]);

    // Reintegrado y en un lote sin entregar (por SQL, rápido).
    bd(`UPDATE bienes SET estado = 'reintegrado' WHERE id = ${id};
        INSERT INTO lotes_reintegro (institucion_id, fecha, registrado_por) VALUES (${d.instituciones.A}, CURDATE(), ${d.usuarios.superusuario.id});
        SET @lote := LAST_INSERT_ID();
        INSERT INTO movimientos (bien_id, tipo, lote_reintegro_id, fecha, responsable_id, destino_texto)
        VALUES (${id}, 'reintegro', @lote, CURDATE(), ${d.usuarios.superusuario.id}, 'Bodega de reintegro');`);
    const lote = bd(`SELECT lote_reintegro_id FROM movimientos WHERE bien_id = ${id}`);

    await pagina.goto(`reintegros/lotes/${lote}`);
    const fila = pagina.locator('tr', { hasText: descripcion });
    await esperarFotoCargada(fila.locator(`img[alt="Foto de ${descripcion}"]`));

    // El lote de traslado usa la misma pantalla: también muestra la foto.
    bd(`UPDATE movimientos SET lote_reintegro_id = NULL WHERE bien_id = ${id};
        UPDATE bienes SET estado = 'trasladado' WHERE id = ${id};
        INSERT INTO lotes_reintegro (institucion_id, tipo, fecha, registrado_por, recibe_nombre, recibe_dependencia, recibe_documento)
        VALUES (${d.instituciones.A}, 'traslado', CURDATE(), ${d.usuarios.superusuario.id}, 'María Pérez', 'I.E. San José', '43123456');
        SET @lote := LAST_INSERT_ID();
        INSERT INTO movimientos (bien_id, tipo, lote_reintegro_id, fecha, responsable_id, destino_texto)
        VALUES (${id}, 'traslado_externo', @lote, CURDATE(), ${d.usuarios.superusuario.id}, 'I.E. San José — María Pérez');`);
    const loteTraslado = bd(`SELECT lote_reintegro_id FROM movimientos WHERE bien_id = ${id} AND tipo = 'traslado_externo'`);
    await pagina.goto(`traslados/lotes/${loteTraslado}`);
    await expect(pagina.getByRole('heading', { name: `Lote de traslado #${loteTraslado}` })).toBeVisible();
    await esperarFotoCargada(pagina.locator('tr', { hasText: descripcion }).locator(`img[alt="Foto de ${descripcion}"]`));
    await contexto.close();
});

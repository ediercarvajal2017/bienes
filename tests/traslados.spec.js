import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { PHP_BIN } from '../playwright.config.js';
import { datos, comoRol, bd } from './helpers/datos.js';
import { confirmar } from './helpers/confirmacion.js';

/**
 * Traslado a otra entidad (otro colegio, o una dependencia o un funcionario de la Alcaldía):
 * en un solo paso se eligen los bienes y quién recibe; los bienes quedan «Trasladados» y
 * MIA arma el lote de traslado con el comprobante FO-ADMI-009 marcado en TRASLADO.
 */
test.beforeEach(() => test.skip(datos().remoto === true, 'Necesita la base de pruebas local'));

let contador = 0;

/** Dos bienes de Muebles asignados al aula A (por SQL, rápido). */
function crearBienesAsignados(cuantos = 2) {
    const d = datos();
    const prefijo = `PW-TR-${Date.now()}-${++contador}`;
    const categoria = `(SELECT id FROM categorias_bienes WHERE institucion_id = ${d.instituciones.A} AND nombre = 'Muebles' LIMIT 1)`;
    const valores = Array.from({ length: cuantos }, (_, i) => `(${d.instituciones.A}, '${prefijo}-${i + 1}', 'PW bien para trasladar ${i + 1}',
        ${categoria}, '2024-01-15', 250000, 'activo', UUID(), ${d.usuarios.superusuario.id})`).join(',');
    bd(`INSERT INTO bienes (institucion_id, codigo_identificacion, descripcion, categoria_id, fecha_ingreso, valor, estado, qr_token, created_by)
        VALUES ${valores};
        INSERT INTO asignaciones (bien_id, espacio_id, fecha_asignacion, activa, asignado_por)
        SELECT id, ${d.espacios.aulaA}, '2024-02-01', 1, ${d.usuarios.superusuario.id} FROM bienes WHERE codigo_identificacion LIKE '${prefijo}-%';`);
    const ids = bd(`SELECT id FROM bienes WHERE codigo_identificacion LIKE '${prefijo}-%' ORDER BY codigo_identificacion`).split('\n').filter(Boolean).map(Number);
    return { prefijo, ids };
}

async function sesionDe(browser, rol) {
    const contexto = await comoRol(browser, rol);
    return { contexto, pagina: await contexto.newPage() };
}

async function escribirReceptor(pagina) {
    await pagina.locator('#campoRecibeNombre').fill('María Pérez Gómez');
    await pagina.locator('#campoRecibeDependencia').fill('I.E. San José');
    await pagina.locator('#campoRecibeDocumento').fill('43123456');
}

/** Celdas de la primera hoja de un .xlsx descargado. */
function celdasDelExcel(cuerpo, celdas) {
    const ruta = path.join(os.tmpdir(), `traslado-${Date.now()}-${Math.random().toString(16).slice(2)}.xlsx`);
    fs.writeFileSync(ruta, cuerpo);
    try {
        return JSON.parse(execFileSync(PHP_BIN, ['-r',
            `require 'vendor/autoload.php'; $h = PhpOffice\\PhpSpreadsheet\\IOFactory::load($argv[1])->getSheet(0); $o = [];
             foreach (array_slice($argv, 2) as $c) { $o[$c] = $h->getCell($c)->getValue(); } echo json_encode($o);`,
            ruta, ...celdas,
        ], { encoding: 'utf8' }));
    } finally {
        fs.unlinkSync(ruta);
    }
}

test('trasladar dos bienes: quedan Trasladados, con su lote y el comprobante marcado en TRASLADO', async ({ browser }) => {
    const { prefijo, ids } = crearBienesAsignados(2);
    const { contexto, pagina } = await sesionDe(browser, 'rector');

    await pagina.goto(`traslados?q=${encodeURIComponent(prefijo)}`);
    await expect(pagina.getByRole('heading', { name: 'Trasladar a otra entidad' })).toBeVisible();
    await escribirReceptor(pagina);
    await pagina.locator('#seleccionarTodos').check();
    await expect(pagina.locator('.boton-reintegrar').first()).toContainText('Trasladar (2)');
    await confirmar(pagina, () => pagina.locator('.boton-reintegrar').first().click());

    // Abre el lote de traslado recién creado.
    await expect(pagina).toHaveURL(/\/traslados\/lotes\/\d+$/);
    await expect(pagina.locator('.alert-success')).toContainText('2 bienes trasladados.');
    const lote = Number(new URL(pagina.url()).pathname.split('/').pop());
    await expect(pagina.getByRole('heading', { name: `Lote de traslado #${lote}` })).toBeVisible();
    await expect(pagina.locator('main')).toContainText('María Pérez Gómez');

    // En la base: trasladados, sin asignación, con su movimiento en el lote y el receptor.
    expect(bd(`SELECT GROUP_CONCAT(estado) FROM bienes WHERE id IN (${ids})`)).toBe('trasladado,trasladado');
    expect(bd(`SELECT COUNT(*) FROM asignaciones WHERE bien_id IN (${ids}) AND activa = 1`)).toBe('0');
    expect(bd(`SELECT COUNT(*) FROM movimientos WHERE bien_id IN (${ids}) AND tipo = 'traslado_externo' AND lote_reintegro_id = ${lote}`)).toBe('2');
    expect(bd(`SELECT CONCAT_WS('|', tipo, estado, recibe_nombre, recibe_dependencia, recibe_documento) FROM lotes_reintegro WHERE id = ${lote}`))
        .toBe('traslado|pendiente|María Pérez Gómez|I.E. San José|43123456');

    // El comprobante: X en TRASLADO (E6), REINTEGRO sin marcar (G6) y quien recibe.
    const excel = await contexto.request.get(`traslados/lotes/${lote}/formato.xlsx`);
    expect(excel.status()).toBe(200);
    const celdas = celdasDelExcel(await excel.body(), ['E6', 'G6', 'A12', 'D12', 'H12', 'H30']);
    expect(celdas).toEqual({ E6: 'X', G6: null, A12: 'María Pérez Gómez', D12: 'I.E. San José', H12: '43123456', H30: '43123456' });

    // Se marca como entregado.
    await confirmar(pagina, () => pagina.getByRole('button', { name: 'Marcar como entregado' }).click());
    await expect(pagina.locator('.alert-success')).toContainText('Lote marcado como entregado.');
    expect(bd(`SELECT estado FROM lotes_reintegro WHERE id = ${lote}`)).toBe('reintegrado');

    // Aparece en «Lotes de traslado» (pestaña Entregados) y no en los de reintegro.
    await pagina.goto('traslados/lotes?estado=reintegrado');
    await expect(pagina.locator(`tr[data-url$="/traslados/lotes/${lote}"]`)).toContainText('Entregado');
    await pagina.goto('reintegros/lotes?estado=todos');
    await expect(pagina.locator(`tr[data-url$="/lotes/${lote}"]`)).toHaveCount(0);
    // Con la URL de reintegro (p. ej. un enlace guardado) se lleva a la del traslado.
    const conUrlVieja = await contexto.request.get(`reintegros/lotes/${lote}`, { maxRedirects: 0 });
    expect(conUrlVieja.status(), 'un lote de traslado no se abre como de reintegro').toBe(302);
    expect(conUrlVieja.headers().location).toMatch(new RegExp(`/traslados/lotes/${lote}$`));
    await contexto.close();
});

/** Un lote de reintegro sin entregar con 3 unidades de una placa (todas) y un bien suelto, como lo deja MIA (por SQL). */
function crearLoteDeReintegro(estado = 'pendiente') {
    const d = datos();
    const placa = `PWPT${Date.now()}${++contador}`;
    const categoria = `(SELECT id FROM categorias_bienes WHERE institucion_id = ${d.instituciones.A} AND nombre = 'Muebles' LIMIT 1)`;
    const unidades = Array.from({ length: 3 }, (_, i) => `(${d.instituciones.A}, '${placa}-00${i + 1}', 'SILLAS DE PRUEBA', '${placa}',
        ${categoria}, '2024-01-15', 100000, 'reintegrado', UUID(), ${d.usuarios.superusuario.id})`).join(',');
    bd(`INSERT INTO bienes (institucion_id, codigo_identificacion, descripcion, lote, categoria_id, fecha_ingreso, valor, estado, qr_token, created_by)
        VALUES (${d.instituciones.A}, '${placa}', '0 SILLAS DE PRUEBA', NULL, ${categoria}, '2024-01-10', 0, 'reintegrado', UUID(), ${d.usuarios.superusuario.id}),
               (${d.instituciones.A}, '${placa}-PC', 'COMPUTADOR DE PRUEBA', NULL, ${categoria}, '2024-01-10', 900000, 'reintegrado', UUID(), ${d.usuarios.superusuario.id}),
        ${unidades};
        INSERT INTO lotes_reintegro (institucion_id, fecha, estado, reintegrado_fecha, registrado_por)
        VALUES (${d.instituciones.A}, '2026-11-20', '${estado}', ${estado === 'reintegrado' ? "'2026-11-25'" : 'NULL'}, ${d.usuarios.superusuario.id});
        SET @lote := LAST_INSERT_ID();
        INSERT INTO movimientos (bien_id, tipo, lote_reintegro_id, fecha, responsable_id, espacio_origen_id, destino_texto)
        SELECT id, 'reintegro', @lote, '2026-11-20', ${d.usuarios.superusuario.id}, ${d.espacios.aulaA}, 'Bodega de reintegro'
          FROM bienes WHERE lote = '${placa}' OR codigo_identificacion = '${placa}-PC';`);
    const lote = Number(bd(`SELECT MAX(lote_reintegro_id) FROM movimientos m JOIN bienes b ON b.id = m.bien_id WHERE b.codigo_identificacion = '${placa}-PC'`));
    return { placa, lote };
}

const resumenDelLote = (lote) => bd(`SELECT CONCAT_WS('|', tipo, estado, COALESCE(recibe_nombre, '-'), (SELECT GROUP_CONCAT(DISTINCT m.tipo) FROM movimientos m WHERE m.lote_reintegro_id = l.id),
    (SELECT GROUP_CONCAT(DISTINCT b.estado) FROM movimientos m JOIN bienes b ON b.id = m.bien_id WHERE m.lote_reintegro_id = l.id)) FROM lotes_reintegro l WHERE id = ${lote}`);

test('un lote de reintegro sin entregar pasa a traslado: mismo número, bienes Trasladados y comprobante en TRASLADO', async ({ browser }) => {
    const { placa, lote } = crearLoteDeReintegro();
    expect(resumenDelLote(lote)).toBe('reintegro|pendiente|-|reintegro|reintegrado');

    // El secretario no ve la opción y, aunque envíe el formulario, no puede.
    const secretario = await sesionDe(browser, 'secretario');
    await secretario.pagina.goto(`reintegros/lotes/${lote}`);
    await expect(secretario.pagina.getByText('Pasar el lote a traslado')).toHaveCount(0);
    const token = await secretario.pagina.locator('input[name="_csrf"]').first().inputValue();
    const intento = await secretario.contexto.request.post(`reintegros/lotes/${lote}/pasar-a-traslado`, {
        form: { _csrf: token, recibe_nombre: 'X', recibe_dependencia: 'Y', recibe_documento: '1' }, maxRedirects: 0 });
    expect(intento.status()).toBe(403);
    await secretario.contexto.close();

    const { contexto, pagina } = await sesionDe(browser, 'rector');

    // Sin quién recibe (petición directa, sin el navegador): no cambia nada y el campo queda marcado.
    await pagina.goto(`reintegros/lotes/${lote}`);
    const csrf = await pagina.locator('#pasarATraslado input[name="_csrf"]').inputValue();
    await contexto.request.post(`reintegros/lotes/${lote}/pasar-a-traslado`, {
        form: { _csrf: csrf, recibe_nombre: '', recibe_dependencia: 'I.E. San José', recibe_documento: '43123456' }, maxRedirects: 0 });
    expect(resumenDelLote(lote), 'sin quién recibe no cambia nada').toBe('reintegro|pendiente|-|reintegro|reintegrado');
    await pagina.goto(`reintegros/lotes/${lote}`);
    await expect(pagina.locator('.avisos-pagina .alert-danger, .alert-danger').first()).toContainText('No se pasó el lote a traslado');
    await expect(pagina.locator('#pasarATraslado')).toHaveAttribute('open', '');
    await expect(pagina.locator('#campoRecibeDependencia'), 'conserva lo escrito').toHaveValue('I.E. San José');

    // La caja abierta se lee bien en modo claro y oscuro.
    for (const tema of ['light', 'dark']) {
        await pagina.evaluate((t) => { localStorage.setItem('sigebi-theme', t); }, tema);
        await pagina.goto(`reintegros/lotes/${lote}`);
        await pagina.locator('#pasarATraslado summary').click();
        const { violations } = await new AxeBuilder({ page: pagina }).include('#pasarATraslado').withTags(['wcag2a', 'wcag2aa']).analyze();
        expect(violations.filter((v) => ['serious', 'critical'].includes(v.impact)).map((v) => `${v.id}: ${v.nodes.map((n) => n.target).join(' | ')}`), tema).toEqual([]);
    }
    await pagina.evaluate(() => { localStorage.removeItem('sigebi-theme'); });

    // Con quién recibe: el lote pasa a traslado en un solo paso.
    await pagina.goto(`reintegros/lotes/${lote}`);
    await pagina.locator('#pasarATraslado summary').click();
    await escribirReceptor(pagina);
    await confirmar(pagina, () => pagina.getByRole('button', { name: 'Pasar a traslado' }).click());
    await expect(pagina).toHaveURL(new RegExp(`/traslados/lotes/${lote}$`));
    await expect(pagina.locator('.alert-success')).toContainText(`El lote #${lote} pasó a traslado.`);
    await expect(pagina.locator('.alert-success')).toContainText('Sus 4 bienes quedaron «Trasladados» a I.E. San José — María Pérez Gómez');
    await expect(pagina.getByRole('heading', { name: `Lote de traslado #${lote}` })).toBeVisible();

    expect(resumenDelLote(lote)).toBe('traslado|pendiente|María Pérez Gómez|traslado_externo|trasladado');
    expect(bd(`SELECT GROUP_CONCAT(DISTINCT destino_texto) FROM movimientos WHERE lote_reintegro_id = ${lote}`)).toBe('I.E. San José — María Pérez Gómez');
    expect(bd(`SELECT CONCAT_WS('|', fecha, estado) FROM lotes_reintegro WHERE id = ${lote}`), 'conserva su fecha').toBe('2026-11-20|pendiente');
    expect(bd(`SELECT estado FROM bienes WHERE codigo_identificacion = '${placa}' AND lote IS NULL`), 'el renglón de la placa también').toBe('trasladado');
    expect(bd(`SELECT COUNT(*) FROM auditoria WHERE accion = 'pasar_a_traslado' AND ((entidad = 'lote_reintegro' AND entidad_id = ${lote})
        OR (entidad = 'bien' AND entidad_id IN (SELECT bien_id FROM movimientos WHERE lote_reintegro_id = ${lote})))`), 'el lote y sus 4 bienes').toBe('5');

    // El comprobante sale con la X en TRASLADO y quien recibe.
    const excel = await contexto.request.get(`traslados/lotes/${lote}/formato.xlsx`);
    expect(excel.status()).toBe(200);
    const celdas = celdasDelExcel(await excel.body(), ['E6', 'G6', 'A12', 'H12']);
    expect([celdas.E6, celdas.G6 ?? '', celdas.A12, String(celdas.H12)]).toEqual(['X', '', 'María Pérez Gómez', '43123456']);

    // El enlace viejo lleva al lote de traslado; ya no se puede pasar otra vez.
    await pagina.goto(`reintegros/lotes/${lote}`);
    await expect(pagina).toHaveURL(new RegExp(`/traslados/lotes/${lote}$`));
    await expect(pagina.getByText('Pasar el lote a traslado')).toHaveCount(0);
    await contexto.close();
});

test('un lote de reintegro ya entregado no pasa a traslado: primero se reabre', async ({ browser }) => {
    const { lote } = crearLoteDeReintegro('reintegrado');
    const { contexto, pagina } = await sesionDe(browser, 'rector');

    await pagina.goto(`reintegros/lotes/${lote}`);
    await expect(pagina.getByText('Pasar el lote a traslado')).toHaveCount(0);
    await pagina.getByText('¿Se marcó por error? Reabrir el lote').click();
    await expect(pagina.locator('main')).toContainText('Si en realidad fue un traslado a otra entidad, reábrelo y luego usa «Pasar a traslado».');

    const csrf = await pagina.locator('input[name="_csrf"]').first().inputValue();
    await contexto.request.post(`reintegros/lotes/${lote}/pasar-a-traslado`, {
        form: { _csrf: csrf, recibe_nombre: 'María Pérez Gómez', recibe_dependencia: 'I.E. San José', recibe_documento: '43123456' }, maxRedirects: 0 });
    expect(resumenDelLote(lote), 'el lote entregado no cambia').toBe('reintegro|reintegrado|-|reintegro|reintegrado');
    await pagina.goto(`reintegros/lotes/${lote}`);
    await expect(pagina.locator('.alert-danger').first()).toContainText('ya se entregó a la Alcaldía como reintegro');
    await contexto.close();
});

test('sin quién recibe no se traslada nada y el campo queda marcado', async ({ browser }) => {
    const { prefijo, ids } = crearBienesAsignados(1);
    const { contexto, pagina } = await sesionDe(browser, 'rector');

    await pagina.goto(`traslados?q=${encodeURIComponent(prefijo)}`);
    await pagina.locator('#campoRecibeNombre').fill('María Pérez Gómez');
    await pagina.locator('#campoRecibeDependencia').fill('I.E. San José');
    await pagina.locator('#seleccionarTodos').check();
    // Se salta la validación del navegador para que el servidor reciba el documento vacío.
    await pagina.evaluate(() => { document.getElementById('formReintegro').setAttribute('data-sin-validar', ''); document.getElementById('campoRecibeDocumento').removeAttribute('required'); });
    await confirmar(pagina, () => pagina.locator('.boton-reintegrar').first().click());

    await expect(pagina).toHaveURL(/\/traslados/);
    await expect(pagina.locator('.alert-danger')).toContainText('Falta el documento de quien recibe.');
    await expect(pagina.locator('#campoRecibeDocumento')).toHaveClass(/is-invalid/);
    await expect(pagina.locator('#campoRecibeNombre'), 'conserva lo escrito').toHaveValue('María Pérez Gómez');
    expect(bd(`SELECT estado FROM bienes WHERE id = ${ids[0]}`)).toBe('activo');
    await contexto.close();
});

test('trasladar por cantidad: la cartera de la placa baja y el lote lleva las unidades', async ({ browser }) => {
    const d = datos();
    const placa = `PWTU${Date.now()}${++contador}`;
    const categoria = `(SELECT id FROM categorias_bienes WHERE institucion_id = ${d.instituciones.A} AND nombre = 'Muebles' LIMIT 1)`;
    const unidades = Array.from({ length: 5 }, (_, i) => `(${d.instituciones.A}, '${placa}-00${i + 1}', 'SILLAS DE PRUEBA', '${placa}',
        ${categoria}, '2024-01-15', 100000, 'activo', UUID(), ${d.usuarios.superusuario.id})`).join(',');
    bd(`INSERT INTO bienes (institucion_id, codigo_identificacion, descripcion, lote, categoria_id, fecha_ingreso, valor, estado, qr_token, created_by)
        VALUES (${d.instituciones.A}, '${placa}', '5 SILLAS DE PRUEBA', NULL, ${categoria}, '2024-01-10', 500000, 'activo', UUID(), ${d.usuarios.superusuario.id}),
        ${unidades};
        INSERT INTO asignaciones (bien_id, espacio_id, fecha_asignacion, activa, asignado_por)
        SELECT id, ${d.espacios.aulaA}, '2024-02-01', 1, ${d.usuarios.superusuario.id} FROM bienes WHERE lote = '${placa}';`);
    const { contexto, pagina } = await sesionDe(browser, 'rector');

    await pagina.goto(`traslados/unidades/${placa}`);
    await expect(pagina.getByRole('heading', { name: `Trasladar por cantidad · Placa ${placa}` })).toBeVisible();
    await pagina.locator(`input[name="cantidad[e${d.espacios.aulaA}-u0]"]`).fill('2');
    await escribirReceptor(pagina);
    await confirmar(pagina, () => pagina.locator('#botonReintegrarUnidades').click());

    await expect(pagina).toHaveURL(/\/traslados\/lotes\/\d+$/);
    await expect(pagina.locator('.alert-success')).toContainText(`Se trasladaron 2 unidades de la placa ${placa}.`);
    const lote = Number(new URL(pagina.url()).pathname.split('/').pop());
    expect(bd(`SELECT COUNT(*) FROM bienes WHERE lote = '${placa}' AND estado = 'trasladado'`)).toBe('2');
    expect(bd(`SELECT descripcion FROM bienes WHERE codigo_identificacion = '${placa}' AND lote IS NULL`), 'el renglón de la cartera baja').toBe('3 SILLAS DE PRUEBA');
    expect(bd(`SELECT COUNT(*) FROM movimientos WHERE lote_reintegro_id = ${lote} AND tipo = 'traslado_externo'`)).toBe('2');
    await contexto.close();
});

test('un bien trasladado ya no se mueve ni cambia de estado, y el rector lo reactiva sacándolo de su lote', async ({ browser }) => {
    const { prefijo, ids } = crearBienesAsignados(1);
    const { contexto, pagina } = await sesionDe(browser, 'rector');
    await pagina.goto(`traslados?q=${encodeURIComponent(prefijo)}`);
    await escribirReceptor(pagina);
    await pagina.locator('#seleccionarTodos').check();
    await confirmar(pagina, () => pagina.locator('.boton-reintegrar').first().click());
    await expect(pagina).toHaveURL(/\/traslados\/lotes\/\d+$/);
    const lote = Number(new URL(pagina.url()).pathname.split('/').pop());

    // El detalle del lote y la insignia «Trasladado» se leen bien en modo claro y oscuro.
    for (const tema of ['light', 'dark']) {
        await pagina.evaluate((t) => { localStorage.setItem('sigebi-theme', t); }, tema);
        for (const ruta of [`traslados/lotes/${lote}`, `bienes?q=${encodeURIComponent(prefijo)}&estado=trasladado`]) {
            await pagina.goto(ruta);
            const { violations } = await new AxeBuilder({ page: pagina }).withTags(['wcag2a', 'wcag2aa']).analyze();
            expect(violations.filter((v) => ['serious', 'critical'].includes(v.impact)).map((v) => `${v.id}: ${v.nodes.map((n) => n.target).join(' | ')}`), `${ruta} (${tema})`).toEqual([]);
        }
    }
    await pagina.evaluate(() => { localStorage.removeItem('sigebi-theme'); });

    // Ya no aparece para asignar, y en su ficha el estado no se elige.
    await pagina.goto(`asignaciones?q=${encodeURIComponent(prefijo)}`);
    await expect(pagina.locator('main')).not.toContainText(`${prefijo}-1`);
    await pagina.goto(`bienes/${ids[0]}/editar`);
    await expect(pagina.locator('#ubicacionActual')).toContainText('Ya no está en la institución (Trasladado)');
    await expect(pagina.locator('#campoEstadoBien')).toBeDisabled();
    await expect(pagina.locator('#campoEstadoBien')).toHaveValue('Trasladado');

    // Reactivar: vuelve a activo y sale del lote, que queda vacío y se elimina.
    await pagina.selectOption('#accionBien', 'reactivar');
    await pagina.locator('#accionMotivo').fill('El otro colegio lo devolvió');
    await pagina.getByRole('button', { name: 'Guardar y reactivar' }).click();
    await expect(pagina.locator('.alert-success')).toContainText(`Salió del lote de traslado #${lote}, que aún no se había entregado.`);
    expect(bd(`SELECT estado FROM bienes WHERE id = ${ids[0]}`)).toBe('activo');
    expect(bd(`SELECT COUNT(*) FROM lotes_reintegro WHERE id = ${lote}`)).toBe('0');
    await contexto.close();
});

test('el docente no ve los traslados', async ({ browser }) => {
    const { contexto, pagina } = await sesionDe(browser, 'docente');
    expect((await contexto.request.get('traslados')).status()).toBe(403);
    expect((await contexto.request.get('traslados/lotes')).status()).toBe(403);
    await pagina.goto('bienes');
    await expect(pagina.getByRole('link', { name: 'Lotes de traslado' })).toHaveCount(0);
    await contexto.close();
});

/** Lote de traslado PENDIENTE con un bien trasladado por cada categoría ('Muebles', 'Tecnolog'…), hacia el receptor dado (por SQL). */
function crearLoteDeTraslado(categorias, receptor, fecha = '2024-10-01') {
    const d = datos();
    const sufijo = `${Date.now()}-${++contador}`;
    const destino = `${receptor.dependencia} — ${receptor.nombre}`;
    const bienes = categorias.map((categoria, i) => `
        INSERT INTO bienes (institucion_id, codigo_identificacion, descripcion, categoria_id, fecha_ingreso, valor, estado, qr_token, created_by)
        VALUES (${d.instituciones.A}, 'PW-UT-${sufijo}-${i}', 'PW BIEN DE TRASLADO ${sufijo}-${i}',
                (SELECT id FROM categorias_bienes WHERE institucion_id = ${d.instituciones.A} AND nombre LIKE '${categoria}%' ORDER BY id LIMIT 1),
                '2024-01-15', 1000, 'trasladado', UUID(), ${d.usuarios.superusuario.id});
        INSERT INTO movimientos (bien_id, tipo, fecha, responsable_id, destino_texto, lote_reintegro_id)
        VALUES (LAST_INSERT_ID(), 'traslado_externo', '${fecha}', ${d.usuarios.rector.id}, '${destino}', @lote);`).join('');

    return Number(bd(`
        INSERT INTO lotes_reintegro (institucion_id, tipo, fecha, recibe_nombre, recibe_dependencia, recibe_documento, registrado_por)
        VALUES (${d.instituciones.A}, 'traslado', '${fecha}', '${receptor.nombre}', '${receptor.dependencia}', '${receptor.documento}', ${d.usuarios.rector.id});
        SET @lote = LAST_INSERT_ID();
        ${bienes}
        SELECT @lote;`));
}

// Sin tildes: bd() pasa el SQL por la línea de comandos y en Windows las tildes llegan como «?».
// La comparación con tildes y mayúsculas la cubre TrasladosTest::testSoloSeUnificanLotesDelMismoReceptor.
const MARIA = { nombre: 'Maria Perez Gomez', dependencia: 'IE San Jose', documento: '43123456' };
const filaDeLoteTraslado = (pagina, lote) => pagina.locator('tbody tr', { has: pagina.locator('td[data-label="Lote"] .mono', { hasText: new RegExp(`^#${lote}$`) }) });
const destinosDe = (origenes) => bd(`SELECT DISTINCT lote_destino_id FROM lotes_reintegro_unificaciones
    WHERE lote_origen_id IN (${origenes.join(',')}) ORDER BY lote_destino_id`).split('\n').filter(Boolean).map(Number);

test('unificar por categoría lotes de traslado del mismo receptor: lotes nuevos con ese receptor y su comprobante', async ({ browser }) => {
    const loteMixto = crearLoteDeTraslado(['Muebles', 'Tecnolog'], MARIA, '2024-10-01');
    // El mismo receptor escrito con otras mayúsculas y espacios de más.
    const loteMuebles = crearLoteDeTraslado(['Muebles', 'Muebles'], { nombre: 'maria  perez gomez', dependencia: 'IE SAN JOSE', documento: '43123456' }, '2024-10-02');
    const { contexto, pagina } = await sesionDe(browser, 'rector');

    await pagina.goto('traslados/lotes?estado=pendiente&desde=2024-10-01&hasta=2024-10-02');
    await filaDeLoteTraslado(pagina, loteMixto).locator('.casilla-lote').check();
    await filaDeLoteTraslado(pagina, loteMuebles).locator('.casilla-lote').check();
    await pagina.locator('#botonUnificar').click();

    // Vista previa: quién recibe y los lotes que saldrán, sin cambiar nada todavía.
    await expect(pagina).toHaveURL(/\/traslados\/lotes\/unificar\?/);
    await expect(pagina.getByRole('heading', { name: 'Unificar lotes de traslado' })).toBeVisible();
    await expect(pagina.locator('main')).toContainText('Maria Perez Gomez');
    await expect(pagina.getByRole('heading', { name: 'Se crearán 2 lotes nuevos' })).toBeVisible();
    for (const tema of ['light', 'dark']) {
        await pagina.evaluate((t) => { localStorage.setItem('sigebi-theme', t); }, tema);
        await pagina.reload();
        const { violations } = await new AxeBuilder({ page: pagina }).withTags(['wcag2a', 'wcag2aa']).analyze();
        expect(violations.filter((v) => ['serious', 'critical'].includes(v.impact)).map((v) => `${v.id}: ${v.nodes.map((n) => n.target).join(' | ')}`), tema).toEqual([]);
    }
    await pagina.evaluate(() => { localStorage.removeItem('sigebi-theme'); });
    await pagina.reload();
    expect(bd(`SELECT GROUP_CONCAT(estado) FROM lotes_reintegro WHERE id IN (${loteMixto}, ${loteMuebles})`)).toBe('pendiente,pendiente');

    await confirmar(pagina, () => pagina.locator('#botonConfirmarUnificar').click());
    await expect(pagina).toHaveURL(/\/traslados\/lotes\?estado=pendiente$/);
    await expect(pagina.locator('.alert-success')).toContainText(/2 lotes nuevos, uno por categoría: #\d+ Muebles \(3 bienes\) y #\d+ Tecnología \(1 bien\)\./);

    // Los de origen quedan "unificado"; los nuevos son de traslado, con el receptor del primero y los 4 bienes.
    expect(bd(`SELECT GROUP_CONCAT(estado) FROM lotes_reintegro WHERE id IN (${loteMixto}, ${loteMuebles})`)).toBe('unificado,unificado');
    const nuevos = destinosDe([loteMixto, loteMuebles]);
    expect(nuevos).toHaveLength(2);
    expect(bd(`SELECT GROUP_CONCAT(DISTINCT CONCAT_WS('|', tipo, estado, recibe_nombre, recibe_dependencia, recibe_documento)) FROM lotes_reintegro WHERE id IN (${nuevos.join(',')})`))
        .toBe('traslado|pendiente|Maria Perez Gomez|IE San Jose|43123456');
    expect(bd(`SELECT COUNT(*) FROM movimientos WHERE lote_reintegro_id IN (${nuevos.join(',')}) AND tipo = 'traslado_externo'`), 'ningún bien se pierde').toBe('4');
    expect(bd(`SELECT GROUP_CONCAT(DISTINCT b.estado) FROM movimientos m JOIN bienes b ON b.id = m.bien_id WHERE m.lote_reintegro_id IN (${nuevos.join(',')})`),
        'los bienes siguen trasladados').toBe('trasladado');

    // El comprobante del lote nuevo de Muebles: X en TRASLADO y quien recibe.
    const loteNuevoMuebles = Number(bd(`SELECT m.lote_reintegro_id FROM movimientos m JOIN bienes b ON b.id = m.bien_id
        JOIN categorias_bienes c ON c.id = b.categoria_id WHERE m.lote_reintegro_id IN (${nuevos.join(',')}) AND c.nombre = 'Muebles' LIMIT 1`));
    const excel = await contexto.request.get(`traslados/lotes/${loteNuevoMuebles}/formato.xlsx`);
    expect(excel.status()).toBe(200);
    const celdas = celdasDelExcel(await excel.body(), ['E6', 'G6', 'A12']);
    expect([celdas.E6, celdas.G6 ?? '', celdas.A12]).toEqual(['X', '', 'Maria Perez Gomez']);

    // El nuevo dice de dónde salió, con enlaces a los lotes de traslado de origen.
    await pagina.goto(`traslados/lotes/${loteNuevoMuebles}`);
    await expect(pagina.getByText(`Formado a partir de los lotes #${loteMixto} y #${loteMuebles}.`)).toBeVisible();
    await expect(pagina.getByRole('link', { name: `#${loteMixto}` }).first()).toHaveAttribute('href', new RegExp(`/traslados/lotes/${loteMixto}$`));
    await contexto.close();
});

test('unificar traslados: otro receptor o un lote de reintegro no se mezclan, y no cambia nada', async ({ browser }) => {
    const loteMaria = crearLoteDeTraslado(['Muebles'], MARIA);
    const loteJuan = crearLoteDeTraslado(['Muebles'], { nombre: 'Juan Gomez', dependencia: 'Secretaria de Educacion', documento: '1000200' });
    const loteReintegro = crearLoteDeReintegro().lote;
    const { contexto, pagina } = await sesionDe(browser, 'rector');

    await pagina.goto(`traslados/lotes/unificar?lotes[]=${loteMaria}&lotes[]=${loteJuan}`);
    await expect(pagina).toHaveURL(/\/traslados\/lotes$/);
    await expect(pagina.locator('.alert-danger').first()).toContainText(`El lote #${loteJuan} va a otro receptor`);

    await pagina.goto(`traslados/lotes/unificar?lotes[]=${loteMaria}&lotes[]=${loteReintegro}`);
    await expect(pagina.locator('.alert-danger').first()).toContainText(`El lote #${loteReintegro} es de reintegro`);

    // Aunque se envíe el formulario directamente, tampoco cambia nada.
    const csrf = await pagina.locator('input[name="_csrf"]').first().inputValue();
    const cuerpo = new URLSearchParams([['_csrf', csrf], ['lotes[]', String(loteMaria)], ['lotes[]', String(loteJuan)]]);
    await contexto.request.post('traslados/lotes/unificar', { data: cuerpo.toString(), headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, maxRedirects: 0 });
    expect(bd(`SELECT GROUP_CONCAT(estado ORDER BY id) FROM lotes_reintegro WHERE id IN (${loteMaria}, ${loteJuan}, ${loteReintegro})`)).toBe('pendiente,pendiente,pendiente');
    expect(destinosDe([loteMaria, loteJuan, loteReintegro])).toEqual([]);
    await contexto.close();
});

test('separar por categoría un lote de traslado que las mezcla, desde su detalle', async ({ browser }) => {
    const loteMixto = crearLoteDeTraslado(['Muebles', 'Tecnolog'], MARIA);
    const { contexto, pagina } = await sesionDe(browser, 'rector');

    await pagina.goto(`traslados/lotes/${loteMixto}`);
    await pagina.getByRole('link', { name: 'Separar por categoría' }).click();
    await expect(pagina.getByRole('heading', { name: `Separar el lote #${loteMixto} por categoría` })).toBeVisible();
    await confirmar(pagina, () => pagina.locator('#botonConfirmarUnificar').click());
    await expect(pagina.locator('.alert-success')).toContainText('2 lotes nuevos, uno por categoría');

    const nuevos = destinosDe([loteMixto]);
    expect(nuevos).toHaveLength(2);
    expect(bd(`SELECT GROUP_CONCAT(DISTINCT CONCAT_WS('|', tipo, recibe_nombre)) FROM lotes_reintegro WHERE id IN (${nuevos.join(',')})`)).toBe('traslado|Maria Perez Gomez');
    expect(bd(`SELECT estado FROM lotes_reintegro WHERE id = ${loteMixto}`)).toBe('unificado');
    await contexto.close();
});

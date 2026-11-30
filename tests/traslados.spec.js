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
    const celdas = celdasDelExcel(await excel.body(), ['E6', 'G6', 'A12', 'D12', 'H12', 'H28']);
    expect(celdas).toEqual({ E6: 'X', G6: null, A12: 'María Pérez Gómez', D12: 'I.E. San José', H12: '43123456', H28: '43123456' });

    // Se marca como entregado.
    await confirmar(pagina, () => pagina.getByRole('button', { name: 'Marcar como entregado' }).click());
    await expect(pagina.locator('.alert-success')).toContainText('Lote marcado como entregado.');
    expect(bd(`SELECT estado FROM lotes_reintegro WHERE id = ${lote}`)).toBe('reintegrado');

    // Aparece en «Lotes de traslado» (pestaña Entregados) y no en los de reintegro.
    await pagina.goto('traslados/lotes?estado=reintegrado');
    await expect(pagina.locator(`tr[data-url$="/traslados/lotes/${lote}"]`)).toContainText('Entregado');
    await pagina.goto('reintegros/lotes?estado=todos');
    await expect(pagina.locator(`tr[data-url$="/lotes/${lote}"]`)).toHaveCount(0);
    expect((await contexto.request.get(`reintegros/lotes/${lote}`)).status(), 'un lote de traslado no se abre como de reintegro').toBe(404);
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

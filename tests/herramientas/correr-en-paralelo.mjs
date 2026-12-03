#!/usr/bin/env node
/**
 * Corre TODA la suite de Playwright repartida en grupos que corren a la vez, cada uno
 * completamente aislado de los demás:
 *   - su propia base de pruebas (sigebi_test_1, sigebi_test_2…), recreada desde cero;
 *   - su propio servidor PHP (puerto 8091, 8092…) y, por eso, sus propias sesiones;
 *   - sus propios archivos subidos, sesiones guardadas y resultados (PW_ESTADO, PW_ALMACENAMIENTO, PW_SALIDA).
 * Ninguna prueba ve los datos de otra: es la misma suite de siempre, en menos tiempo.
 *
 * Reparto: la unidad es un archivo de pruebas, salvo responsive.spec.js, que se divide por
 * dispositivo (7 proyectos "responsive-*"). Cada unidad va al grupo con menos trabajo,
 * empezando por las más largas, con lo que tardó en la corrida anterior
 * (playwright/duraciones.json).
 *
 * Una prueba que falla se repite UNA vez (--retries=1): si pasa, se informa como «inestable»
 * con su nombre (para corregirla después) en vez de obligar a repetir toda la suite.
 *
 * Uso:  node tests/herramientas/correr-en-paralelo.mjs   (PW_GRUPOS=4 por defecto)
 * Sale con código 1 si alguna prueba falló de verdad.
 */
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

const GRUPOS = Math.max(1, Number(process.env.PW_GRUPOS || 4));
const REPETICIONES = Number(process.env.PW_REPETICIONES ?? 1);
const CLI = path.resolve('node_modules/@playwright/test/cli.js');
const DURACIONES = path.resolve('playwright/duraciones.json');
const RESPONSIVE = 'tests/responsive.spec.js';
const DISPOSITIVOS = ['responsive-movil-320', 'responsive-android', 'responsive-iphone', 'responsive-tablet',
    'responsive-tablet-horizontal', 'responsive-escritorio', 'responsive-grande'];
const inicio = Date.now();

const minutos = (ms) => `${Math.floor(ms / 60000)}:${String(Math.round((ms % 60000) / 1000)).padStart(2, '0')}`;

// 1) Unidades de trabajo y cuánto tardó cada una la última vez (las nuevas, el promedio).
const archivos = fs.readdirSync('tests').filter((f) => f.endsWith('.spec.js')).map((f) => `tests/${f}`).sort();
const unidades = archivos.flatMap((a) => (a === RESPONSIVE ? DISPOSITIVOS.map((d) => `${a}@${d}`) : [a]));
let duraciones = {};
try {
    duraciones = JSON.parse(fs.readFileSync(DURACIONES, 'utf8'));
} catch {
    // Primera corrida: todas valen lo mismo.
}
const conocidas = unidades.map((u) => duraciones[u]).filter((d) => typeof d === 'number');
const promedio = conocidas.length > 0 ? conocidas.reduce((s, d) => s + d, 0) / conocidas.length : 10;

// 2) Reparto: de la más larga a la más corta, cada una al grupo que lleva menos tiempo.
const grupos = Array.from({ length: GRUPOS }, (_, i) => ({ numero: i + 1, archivos: [], dispositivos: [], segundos: 0 }));
for (const unidad of [...unidades].sort((a, b) => (duraciones[b] ?? promedio) - (duraciones[a] ?? promedio))) {
    const destino = grupos.reduce((menor, g) => (g.segundos < menor.segundos ? g : menor));
    const [archivo, dispositivo] = unidad.split('@');
    if (dispositivo) {
        destino.dispositivos.push(dispositivo);
    } else {
        destino.archivos.push(archivo);
    }
    destino.segundos += duraciones[unidad] ?? promedio;
}

console.log(`Pruebas de navegador: ${archivos.length} archivos en ${GRUPOS} grupos aislados que corren a la vez.`);

// Argumentos de un grupo: sus archivos y, si le tocan dispositivos de responsive, ese archivo
// limitado a sus proyectos (más los que necesitan los demás archivos).
function argumentos(grupo) {
    const lista = [...grupo.archivos];
    const proyectos = [];
    if (grupo.dispositivos.length > 0) {
        lista.push(RESPONSIVE);
        proyectos.push('setup', 'authenticated', 'guest', ...grupo.dispositivos);
    }
    return [...lista, ...proyectos.map((p) => `--project=${p}`)];
}

// 3) Cada grupo con su base, su puerto y sus carpetas.
function correrGrupo(grupo) {
    const estado = `playwright/grupo-${grupo.numero}`;
    fs.mkdirSync(estado, { recursive: true });
    const json = path.resolve(estado, 'resultado.json');
    fs.rmSync(json, { force: true });
    const salida = fs.createWriteStream(path.resolve(estado, 'salida.txt'));
    const entorno = {
        ...process.env,
        TEST_DB_DATABASE: `sigebi_test_${grupo.numero}`,
        TEST_PUERTO: String(8090 + grupo.numero),
        PW_ESTADO: estado,
        PW_ALMACENAMIENTO: `storage/pruebas-${grupo.numero}`,
        PW_SALIDA: `test-results/grupo-${grupo.numero}`,
        PLAYWRIGHT_JSON_OUTPUT_NAME: json,
        PW_EN_PARALELO: '1',
        FORCE_COLOR: '0',
    };
    const empezo = Date.now();

    return new Promise((resolver) => {
        const proceso = spawn(process.execPath, [CLI, 'test', ...argumentos(grupo), '--reporter=dot,json', `--retries=${REPETICIONES}`], { env: entorno });
        proceso.stdout.pipe(salida);
        proceso.stderr.pipe(salida);
        proceso.on('close', (codigo) => {
            let reporte = null;
            try {
                reporte = JSON.parse(fs.readFileSync(json, 'utf8'));
            } catch {
                // Sin reporte: el grupo no llegó a correr (se informa abajo).
            }
            const s = reporte?.stats ?? {};
            console.log(`  Grupo ${grupo.numero}: ${s.expected ?? 0} pasaron, ${s.unexpected ?? '?'} fallaron, ${s.flaky ?? 0} inestables (${minutos(Date.now() - empezo)})`);
            resolver({ grupo, codigo, reporte, estado });
        });
    });
}

const resultados = await Promise.all(grupos.filter((g) => g.archivos.length + g.dispositivos.length > 0).map(correrGrupo));

// 4) Resumen: totales, fallas e inestables con su nombre, y duraciones para la próxima vez.
const totales = { expected: 0, unexpected: 0, flaky: 0, skipped: 0 };
const fallaron = [];
const inestables = [];
const nuevasDuraciones = { ...duraciones };
let gruposRotos = 0;

function recorrer(suite, archivo, acumulado) {
    for (const spec of suite.specs ?? []) {
        for (const prueba of spec.tests ?? []) {
            const ms = (prueba.results ?? []).reduce((s, r) => s + (r.duration ?? 0), 0);
            const unidad = archivo === RESPONSIVE ? `${archivo}@${prueba.projectName}` : archivo;
            acumulado[unidad] = (acumulado[unidad] ?? 0) + ms;
            const nombre = `${archivo}${archivo === RESPONSIVE ? ` [${prueba.projectName}]` : ''} › ${spec.title}`;
            if (prueba.status === 'unexpected') {
                fallaron.push(nombre);
            } else if (prueba.status === 'flaky') {
                inestables.push(nombre);
            }
        }
    }
    for (const hija of suite.suites ?? []) {
        recorrer(hija, archivo, acumulado);
    }
}

for (const { grupo, codigo, reporte, estado } of resultados) {
    if (!reporte) {
        gruposRotos++;
        console.log(`  El grupo ${grupo.numero} no terminó (código ${codigo}). Últimas líneas de ${estado}/salida.txt:`);
        console.log(fs.readFileSync(path.resolve(estado, 'salida.txt'), 'utf8').split('\n').slice(-25).join('\n'));
        continue;
    }
    for (const clave of Object.keys(totales)) {
        totales[clave] += reporte.stats?.[clave] ?? 0;
    }
    const porUnidad = {};
    for (const suite of reporte.suites ?? []) {
        recorrer(suite, `tests/${path.basename(suite.file ?? suite.title)}`, porUnidad);
    }
    for (const [unidad, ms] of Object.entries(porUnidad)) {
        if (unidad.includes('.spec.js')) {
            nuevasDuraciones[unidad] = Math.round(ms / 100) / 10;
        }
    }
    if (codigo !== 0 && (reporte.stats?.unexpected ?? 0) === 0) {
        gruposRotos++;
        console.log(`  El grupo ${grupo.numero} terminó con código ${codigo}. Revisa ${estado}/salida.txt.`);
    }
}

if (gruposRotos === 0) {
    delete nuevasDuraciones[RESPONSIVE]; // ahora se mide por dispositivo
    fs.writeFileSync(DURACIONES, JSON.stringify(Object.fromEntries(Object.entries(nuevasDuraciones).sort()), null, 2));
}

console.log(`Total: ${totales.expected} pasaron, ${totales.unexpected} fallaron, ${totales.flaky} inestables, ${totales.skipped} omitidas, en ${minutos(Date.now() - inicio)}.`);
if (inestables.length > 0) {
    console.log('Inestables (fallaron y pasaron al repetirlas; conviene corregirlas):');
    inestables.forEach((n) => console.log(`  - ${n}`));
}
if (fallaron.length > 0) {
    console.log('Fallaron:');
    fallaron.forEach((n) => console.log(`  - ${n}`));
}
process.exit(fallaron.length > 0 || gruposRotos > 0 ? 1 : 0);

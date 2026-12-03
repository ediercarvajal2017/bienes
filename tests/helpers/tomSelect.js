/**
 * MIA reemplaza cualquier <select class="selector-buscable"> por un control de
 * Tom Select (ver public/assets/js/selector-buscable.js) — el <select> original queda
 * en el DOM pero oculto para el usuario; lo que se ve y se puede clickear es un
 * <input id="{id}-ts-control"> que al escribir filtra opciones dentro de
 * <div id="{id}-ts-dropdown"><div role="option">...</div></div>.
 *
 * OJO con clickear ese <input> directamente: en modo single, en cuanto el select ya
 * tiene un valor (clase "has-items"/"input-hidden" en el wrapper), Tom Select saca el
 * input de la vista moviéndolo a una coordenada X muy negativa (comprobado: x:-9741px)
 * hasta que el usuario interactúa con el control visible — Playwright entonces falla
 * con "element is outside of the viewport", aunque el elemento "exista". Por eso acá
 * se clickea primero el contenedor .ts-control (siempre visible, es el que el usuario
 * ve y clickea de verdad), que es lo que hace que Tom Select reposicione el input.
 */
async function abrirControl(page, selectId) {
    await cerrarMenusAbiertos(page);
    await page.locator(`#${selectId} + .ts-wrapper .ts-control`).click();
}

/**
 * Cierra cualquier menú de Tom Select que haya quedado abierto. Con el equipo cargado, Tom
 * Select a veces vuelve a abrir el menú anterior un instante después de cerrarlo, y ese menú
 * tapa el control siguiente (el clic le llega a una de sus opciones).
 */
async function cerrarMenusAbiertos(page) {
    const abiertos = page.locator('.ts-dropdown:visible');
    for (let intento = 1; intento <= 5 && (await abiertos.count()) > 0; intento++) {
        await page.locator('body').click({ position: { x: 5, y: 5 } });
        await abiertos.first().waitFor({ state: 'hidden', timeout: 2_000 }).catch(() => {});
    }
}

/**
 * En modo "single" (institución, espacio, etc.), Tom Select cierra el menú solo al
 * elegir una opción. En modo "multiple" (responsables) NO lo cierra -sigue abierto
 * por si querés marcar otra más- así que sin esto el menú queda tapando el resto de
 * la página y un clic siguiente (p. ej. el botón "Guardar") puede terminar
 * cerrándolo en vez de activar ese botón. Escape lo cierra en ambos casos.
 */
async function cerrarMenu(page, selectId) {
    // "Click afuera" (lo que haría una persona real para cerrar el menú), no Escape:
    // con Escape el menú SÍ queda oculto según Playwright, pero un clic inmediato
    // después sobre otro botón a veces no llega a activarlo -algo en el control
    // todavía reacciona a ese primer clic como si fuera el que lo cierra-. Clickear
    // afuera antes deja el control ya sin foco cuando se hace el clic real siguiente.
    //
    // Con el equipo cargado (p. ej. varias corridas en paralelo), el clic afuera puede llegar
    // mientras Tom Select todavía procesa la opción elegida y el menú se vuelve a abrir un
    // instante después: se repite el clic afuera, como haría una persona, hasta que el menú
    // quede cerrado de verdad (se comprueba que siga cerrado un momento después).
    const menu = page.locator(`#${selectId}-ts-dropdown`);
    for (let intento = 1; intento <= 5; intento++) {
        await page.locator('body').click({ position: { x: 5, y: 5 } });
        try {
            await menu.waitFor({ state: 'hidden', timeout: 2_000 });
        } catch {
            continue; // sigue abierto: otro clic afuera
        }
        await page.waitForTimeout(300);
        if (await menu.isHidden()) {
            return;
        }
    }
    // Último recurso: cerrarlo con la propia API de Tom Select.
    await page.evaluate((id) => {
        const control = document.getElementById(id)?.tomselect;
        control?.blur();
        control?.close();
    }, selectId);
    await menu.waitFor({ state: 'hidden' });
}

/**
 * El superusuario elige la institución en una pantalla que la pide (#selectorInstitucion):
 * la página navega a ?institucion=N. El filtro del encabezado vive en la SESIÓN, y otra
 * prueba pudo dejar una institución elegida: la pantalla ya viene con ella y elegir la misma
 * no navega. Por eso, si ya hay una elegida, primero se vuelve a «Ver todas las instituciones».
 */
export async function elegirInstitucionEnLaPagina(page) {
    if ((await page.locator('#selectorInstitucion').inputValue()) !== '') {
        const token = await page.locator('input[name="_csrf"]').first().inputValue();
        await page.request.post('filtro-institucion', { form: { _csrf: token, institucion_id: '0' }, maxRedirects: 0 });
        await page.goto(page.url().split('?')[0]);
    }
    await Promise.all([
        page.waitForURL(/institucion=\d+/),
        seleccionarPrimeraOpcionTomSelect(page, 'selectorInstitucion'),
    ]);
}

export async function seleccionarTomSelect(page, selectId, textoBusqueda) {
    await abrirControl(page, selectId);
    const control = page.locator(`#${selectId}-ts-control`);
    await control.fill(textoBusqueda);
    const dropdown = page.locator(`#${selectId}-ts-dropdown`);
    // Tom Select filtra el menú de forma asíncrona (con su propio debounce) -- clickear
    // ".first()" apenas se llena el campo puede caer sobre la lista todavía sin filtrar
    // (la opción que estaba en foco antes de escribir), eligiendo la opción equivocada
    // sin que el test lo note. En cambio, esperar la opción que de verdad contiene el
    // texto buscado usa el auto-wait de Playwright en vez de un timeout a ciegas.
    const opcion = dropdown.locator('[role="option"]').filter({ hasText: textoBusqueda }).first();
    await opcion.click();
    await cerrarMenu(page, selectId);
}

/**
 * Igual, pero sin filtrar por texto: útil cuando cualquier opción sirve (por ejemplo
 * el selector "Institución" de facturas/formatos/cartera para un superusuario, donde
 * el test no necesita una institución en particular, solo alguna real).
 *
 * Excluye la opción en blanco ("-- Selecciona --", value=""): estos selects se crean
 * con allowEmptyOption:true (ver selector-buscable.js), así que esa opción SÍ aparece
 * como [role="option"] seleccionable en el menú — sin este filtro, "la primera opción"
 * termina siendo "ninguna opción", que es exactamente lo que NO queremos.
 */
export async function seleccionarPrimeraOpcionTomSelect(page, selectId) {
    await abrirControl(page, selectId);
    await page.locator(`#${selectId}-ts-dropdown [role="option"]:not([data-value=""])`).first().click();
    await cerrarMenu(page, selectId);
}

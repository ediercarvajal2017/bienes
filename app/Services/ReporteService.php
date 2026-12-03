<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\BinderSinFormulas;
use App\Helpers\FiltrosBienes;
use App\Models\Bien;
use App\Models\Movimiento;
use App\Models\Verificacion;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Drawing as MedidaDibujo;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Font;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * @phpstan-import-type Filtros from FiltrosBienes
 */
final class ReporteService
{
    /**
     * Cartera de bienes en Excel, escrita por partes (ExcelPorFlujo). Con $filtros (los de la
     * lista de bienes, ver FiltrosBienes) trae solo lo que coincide y agrega una hoja
     * "Filtros" que dice cuáles se aplicaron; sin filtros, la hoja "Cartera por placa".
     *
     * @param Filtros|null $filtros
     */
    public static function enviarCarteraXlsx(?int $institucionId, ?array $filtros = null): void
    {
        $libro = ExcelPorFlujo::descarga('cartera_bienes');
        self::escribirCartera($libro, $institucionId, $filtros);
        $libro->cerrar();
        exit;
    }

    /**
     * Las hojas de la cartera (las usan la descarga y las pruebas).
     *
     * @param Filtros|null $filtros
     */
    public static function escribirCartera(ExcelPorFlujo $libro, ?int $institucionId, ?array $filtros = null): void
    {
        $bienes = self::filasCartera($institucionId, $filtros);
        $libro->hoja('Cartera de bienes', self::ENCABEZADOS_CARTERA, $bienes);

        $descripcion = $filtros !== null ? FiltrosBienes::descripcion($filtros) : [];
        if ($descripcion === []) {
            // Cartera completa: además, cuánto queda de cada placa (los códigos con varias
            // unidades en una sola fila, con su cantidad).
            self::hojaCarteraPorPlaca($libro, $institucionId);
        } else {
            $libro->hoja('Filtros', ['Filtro', 'Valor'], [...$descripcion, ['Bienes', count($bienes)]]);
        }
    }

    private const ENCABEZADOS_CARTERA = ['Código', 'Descripción', 'Marca', 'Categoría', 'Ubicación', 'Responsable',
        'Tipo de responsabilidad', 'Estado', 'Valor', 'Fecha de ingreso'];

    /**
     * Las filas de la cartera (una por bien), las mismas para el Excel y para el CSV.
     *
     * @param Filtros|null $filtros
     *
     * @return list<list<mixed>>
     */
    private static function filasCartera(?int $institucionId, ?array $filtros): array
    {
        $tipos = ['grupal' => 'Grupal', 'individual' => 'Individual'];
        // porPagina = 0: sentinel de Bien::listar() para traer todas las filas sin
        // paginar — un reporte exportado nunca debe quedar truncado a una página.
        $bienes = $filtros === null
            ? Bien::listar($institucionId, null, 1, 0)
            : Bien::listar($institucionId, $filtros['q'], 1, 0, false, $filtros['categoria'], $filtros['estado'],
                $filtros['espacio'], $filtros['responsable'], $filtros['tipo']);

        return array_values(array_map(static fn (array $b): array => [
            $b['codigo_identificacion'],
            $b['descripcion'],
            $b['marca'],
            $b['categoria_nombre'],
            $b['espacio_nombre'] ?? '',
            $b['responsables_nombres'] ?? '',
            $tipos[$b['tipo_responsabilidad'] ?? ''] ?? 'Sin asignar',
            self::etiquetaEstado($b['estado']),
            (float) $b['valor'],
            $b['fecha_ingreso'],
        ], $bienes));
    }

    /**
     * La cartera en CSV, escrita fila por fila sin armar antes un libro de Excel: con la
     * cartera completa (5 876 bienes) bajó de 4 s a menos de medio segundo. El archivo es el
     * mismo que escribía PhpSpreadsheet (ver lineaCsv()).
     *
     * @param Filtros|null $filtros
     */
    public static function enviarCarteraCsv(?int $institucionId, ?array $filtros): void
    {
        $filas = self::filasCartera($institucionId, $filtros);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="cartera_bienes.csv"');
        header('Cache-Control: max-age=0');
        $salida = fopen('php://output', 'w');
        if ($salida === false) {
            throw new \RuntimeException('No se pudo escribir el CSV.');
        }
        fwrite($salida, self::lineaCsv(self::ENCABEZADOS_CARTERA));
        foreach ($filas as $fila) {
            fwrite($salida, self::lineaCsv($fila));
        }
        fclose($salida);
        exit;
    }

    /**
     * Una línea de CSV igual a la del escritor de PhpSpreadsheet que se usaba antes: cada
     * valor entre comillas, coma de separador y las celdas vacías como en el Excel (fromArray
     * deja en blanco lo que es igual a null: vacío, null y el cero). Un texto que empieza con
     * =, +, -, @, tabulador o retorno lleva un apóstrofo delante, para que Excel no lo tome
     * como fórmula; un número negativo sigue siendo número.
     *
     * @param list<mixed> $valores
     */
    public static function lineaCsv(array $valores): string
    {
        $campos = [];
        foreach ($valores as $valor) {
            $texto = $valor == null ? '' : (is_scalar($valor) ? (string) $valor : '');
            if (is_string($valor) && $texto !== '' && !is_numeric($texto)
                && in_array($texto[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $texto = "'" . $texto;
            }
            $campos[] = '"' . str_replace('"', '""', $texto) . '"';
        }

        return implode(',', $campos) . PHP_EOL;
    }

    /**
     * Hoja "Cartera por placa": una fila por código (los de varias unidades, como la placa
     * 200033042 con 178 sillas, en una sola fila) con lo que queda en cartera, lo reintegrado,
     * lo trasladado a otra entidad y lo dado de baja. Al reintegrar unidades, la cantidad en cartera de su placa baja.
     */
    private static function hojaCarteraPorPlaca(ExcelPorFlujo $libro, ?int $institucionId): void
    {
        $conInstitucion = $institucionId === null;
        $encabezados = ['Placa', 'Descripción', 'Marca', 'Categoría', 'Cantidad en cartera', 'Reintegradas', 'Trasladadas', 'Dadas de baja', 'Valor unitario', 'Valor en cartera'];

        $filas = [];
        foreach (Bien::carteraPorPlaca($institucionId) as $p) {
            $valores = [(string) $p['placa'], $p['descripcion'], $p['marca'] ?? null, $p['categoria_nombre'] ?? null,
                (int) $p['en_cartera'], (int) $p['reintegradas'], (int) $p['trasladadas'], (int) $p['dadas_de_baja'], (float) $p['valor_unitario'], (float) $p['valor_en_cartera']];
            $filas[] = $conInstitucion ? [$p['institucion_nombre'], ...$valores] : $valores;
        }

        // Los ceros se ven (no quedan en blanco) y la placa siempre va como texto (sin perder
        // ceros ni volverse número).
        $libro->hoja('Cartera por placa', $conInstitucion ? ['Institución', ...$encabezados] : $encabezados, $filas,
            false, [$conInstitucion ? 1 : 0], true);
    }

    /** Planilla de reintegros pendientes en Excel, escrita por partes (ExcelPorFlujo). */
    public static function enviarPlanillaReintegros(?int $institucionId): void
    {
        $libro = ExcelPorFlujo::descarga('planilla_reintegros');
        self::escribirPlanillaReintegros($libro, $institucionId);
        $libro->cerrar();
        exit;
    }

    public static function escribirPlanillaReintegros(ExcelPorFlujo $libro, ?int $institucionId): void
    {
        $filas = [];
        // Igual que en la cartera: porPagina = 0 trae todas las filas sin paginar.
        foreach (Bien::pendientesDeReintegro($institucionId, null, 1, 0) as $b) {
            $filas[] = [
                $b['codigo_identificacion'],
                $b['descripcion'],
                $b['categoria_nombre'] ?? '',
                $b['responsables_nombres'] ?? '',
                $b['espacio_nombre'] ?? '',
                $b['fecha_asignacion'],
                (float) $b['valor'],
            ];
        }
        $libro->hoja('Reintegros pendientes', ['Código', 'Descripción', 'Categoría', 'Responsable', 'Ubicación', 'Fecha de asignación', 'Valor'], $filas);
    }

    /** Historial de bienes reintegrados en Excel, escrito por partes (ExcelPorFlujo). */
    public static function enviarHistorialReintegros(?int $institucionId): void
    {
        $libro = ExcelPorFlujo::descarga('historial_reintegros');
        self::escribirHistorialReintegros($libro, $institucionId);
        $libro->cerrar();
        exit;
    }

    public static function escribirHistorialReintegros(ExcelPorFlujo $libro, ?int $institucionId): void
    {
        $filas = [];
        foreach (Movimiento::historialReintegros($institucionId) as $m) {
            $filas[] = [
                $m['codigo_identificacion'],
                $m['descripcion'],
                $m['fecha_reintegro'],
                $m['destino_texto'],
                trim($m['responsable_nombres'] . ' ' . $m['responsable_apellidos']),
                $m['observaciones'] ?? '',
                (float) $m['valor'],
            ];
        }
        $libro->hoja('Bienes reintegrados', ['Código', 'Descripción', 'Fecha de reintegro', 'Destino', 'Registrado por', 'Observaciones', 'Valor'], $filas);
    }

    private const REINTEGRO_BODEGA_NOMBRE = 'BODEGA DE REINTEGRO';
    private const REINTEGRO_BODEGA_DEPENDENCIA = 'BIENES MUEBLES';
    private const REINTEGRO_BODEGA_DOCUMENTO = '111111111';
    private const REINTEGRO_RESOLUCION = 'Resolución número SSS202250105520 DEL 10 DE OCTUBRE DE 2022';
    private const REINTEGRO_BIENES_POR_HOJA = 8;
    private const REINTEGRO_LOGO = __DIR__ . '/../../storage/plantillas/comprobante_reintegro_logo.png';
    private const REINTEGRO_TEXTO_LEGAL = __DIR__ . '/../../storage/plantillas/comprobante_reintegro_legal.png';

    /**
     * Comprobante oficial FO-ADMI-009 "Comprobante traslado y reintegro" (versión 6)
     * que exige la Alcaldía para recibir bienes reintegrados — reproduce ese formato
     * exacto en Excel. El "responsable que entrega" siempre es el rector de la
     * institución (así lo exige la Alcaldía, sin importar quién operó el reintegro
     * en el sistema); el "responsable que recibe" es la bodega de reintegro, un dato
     * fijo que no depende de la institución. Los bienes se agrupan por categoría
     * (cada categoría en sus propias hojas) y, dentro de cada categoría, se reparten
     * en bloques de self::REINTEGRO_BIENES_POR_HOJA si no caben en un solo comprobante.
     * "Sin categoría" es solo un resguardo para lotes antiguos: el flujo de reintegro
     * ya exige categoría, así que en lotes nuevos no debería aparecer.
     *
     * Cada hoja sale lista para imprimir en carta horizontal a doble cara: la tabla en una
     * cara y la resolución con el texto legal en la otra (dibujarComprobanteReintegro).
     */
    public static function comprobanteReintegroLote(array $lote, array $bienes, array $rector): Spreadsheet
    {
        $spreadsheet = self::libroNuevo();
        $spreadsheet->removeSheetByIndex(0);

        // Un renglón por placa: las unidades de un mismo código (alta masiva) se suman en
        // CANT. en vez de ocupar un renglón cada una.
        $grupos = [];
        foreach (self::renglonesPorPlaca($bienes) as $renglon) {
            $grupos[$renglon['categoria_nombre'] ?? 'Sin categoría'][] = $renglon;
        }
        if ($grupos === []) {
            $grupos = ['Sin bienes' => []];
        }

        foreach ($grupos as $categoria => $bienesCategoria) {
            $paginas = array_chunk($bienesCategoria, self::REINTEGRO_BIENES_POR_HOJA) ?: [[]];
            $totalPaginas = count($paginas);

            foreach ($paginas as $indice => $bienesPagina) {
                $sheet = $spreadsheet->createSheet();
                $titulo = 'Comprobante - ' . $categoria . ($totalPaginas > 1 ? ' ' . ($indice + 1) : '');
                $sheet->setTitle(self::tituloHojaValido($titulo));
                self::dibujarComprobanteReintegro($sheet, $lote, $bienesPagina, $rector);
            }
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Junta los bienes de un lote de reintegro en un renglón por PLACA: las unidades de un
     * mismo código con varias unidades (alta masiva, bienes.lote) suman su cantidad (p. ej.
     * placa 200033042, CANT. 3); un bien suelto es un renglón con cantidad 1. Respeta el
     * orden en que llegan los bienes. Lo usan el comprobante FO-ADMI-009 y el detalle del lote.
     *
     * El "renglón de la cartera" de una placa (bien sin lote con el mismo código que sus
     * unidades: Bien::resumenDeCodigo) no es una unidad más: si llega junto a unidades de su
     * placa, no suma cantidad ni valor (antes 8 sillas salían como 9). Solo, cuenta como un bien.
     *
     * foto_path: la foto del bien, o la de la primera unidad de la placa que tenga (para el
     * detalle del lote; el comprobante no la usa).
     *
     * @param array<int, array<string, mixed>> $bienes filas de LoteReintegro::bienesDe()
     * @return list<array{placa: string, descripcion: string, marca: ?string, categoria_nombre: ?string, cantidad: int,
     *     unidades: list<string>, fecha_desde: ?string, fecha_hasta: ?string, destinos: list<string>, origenes: list<string>, valor: float,
     *     foto_path: ?string}>
     */
    public static function renglonesPorPlaca(array $bienes): array
    {
        // 0) Placas que traen unidades (alta masiva) en este lote: su renglón de la cartera no suma.
        $placasConUnidades = [];
        foreach ($bienes as $bien) {
            if (!empty($bien['lote'])) {
                $placasConUnidades[(string) $bien['lote']] = true;
            }
        }

        // 1) Las unidades de cada placa (dentro de su categoría), en el orden en que llegan.
        $grupos = [];
        foreach ($bienes as $bien) {
            if (empty($bien['lote']) && isset($placasConUnidades[(string) $bien['codigo_identificacion']])) {
                continue;
            }
            $placa = !empty($bien['lote']) ? (string) $bien['lote'] : (string) $bien['codigo_identificacion'];
            $clave = ($bien['categoria_nombre'] ?? '') . '|' . $placa;
            $grupos[$clave] ??= ['placa' => $placa, 'bienes' => []];
            $grupos[$clave]['bienes'][] = $bien;
        }

        // 2) Un renglón por placa, con la cantidad y lo que comparten sus unidades.
        $renglones = [];
        foreach ($grupos as $grupo) {
            $unidades = $grupo['bienes'];
            $primera = $unidades[0];
            $fechas = array_values(array_filter(
                array_map(static fn (array $b): string => (string) ($b['fecha_reintegro'] ?? ''), $unidades),
                static fn (string $f): bool => $f !== ''
            ));
            $renglones[] = [
                'placa' => $grupo['placa'],
                'descripcion' => (string) $primera['descripcion'],
                'marca' => isset($primera['marca']) ? (string) $primera['marca'] : null,
                'categoria_nombre' => isset($primera['categoria_nombre']) ? (string) $primera['categoria_nombre'] : null,
                'cantidad' => count($unidades),
                'unidades' => array_map(static fn (array $b): string => (string) $b['codigo_identificacion'], $unidades),
                'fecha_desde' => $fechas === [] ? null : min($fechas),
                'fecha_hasta' => $fechas === [] ? null : max($fechas),
                'destinos' => self::textosDistintos($unidades, 'destino_texto'),
                'origenes' => self::textosDistintos($unidades, 'espacio_origen_nombre'),
                'valor' => (float) array_sum(array_map(static fn (array $b): float => (float) ($b['valor'] ?? 0), $unidades)),
                'foto_path' => array_values(array_filter(array_map(static fn (array $b): string => (string) ($b['foto_path'] ?? ''), $unidades)))[0] ?? null,
            ];
        }

        return $renglones;
    }

    /**
     * Los valores distintos y no vacíos de un campo, en orden de aparición.
     *
     * @param array<int, array<string, mixed>> $filas
     * @return list<string>
     */
    private static function textosDistintos(array $filas, string $campo): array
    {
        $textos = [];
        foreach ($filas as $fila) {
            $texto = trim((string) ($fila[$campo] ?? ''));
            if ($texto !== '' && !in_array($texto, $textos, true)) {
                $textos[] = $texto;
            }
        }

        return $textos;
    }

    /**
     * Los nombres de hoja de Excel no aceptan : \ / ? * [ ] y están limitados a 31
     * caracteres; el nombre de una categoría lo escribe un administrador sin esa
     * restricción en mente, así que hay que sanearlo antes de usarlo como título.
     */
    private static function tituloHojaValido(string $titulo): string
    {
        $titulo = str_replace([':', '\\', '/', '?', '*', '[', ']'], '-', $titulo);

        return mb_substr($titulo, 0, 31);
    }

    /** Alto de una hoja carta horizontal (pulgadas). El comprobante se imprime en carta, a doble cara. */
    private const CARTA_ALTO_PULG = 8.5;

    /**
     * Medidas del formato oficial FO-ADMI-009 (archivo de referencia de la Alcaldía revisado
     * con el usuario el 2026-12-02): márgenes en pulgadas, ancho de las columnas A a K y alto
     * de cada fila. Si la Alcaldía cambia el formato, se ajusta aquí.
     */
    private const COMPROBANTE_MARGENES = ['top' => 0.46, 'bottom' => 0.55, 'left' => 0.51, 'right' => 0.71, 'header' => 0.31, 'footer' => 0.31];
    private const COMPROBANTE_ANCHOS = ['A' => 16.71, 'B' => 11, 'C' => 8, 'D' => 13, 'E' => 13, 'F' => 13, 'G' => 13, 'H' => 11, 'I' => 11, 'J' => 11, 'K' => 11];
    private const COMPROBANTE_ALTO_FILA = 15.75;
    private const COMPROBANTE_ALTO_FILA_FIRMAS = 19.5;

    /** Cara 1: la tabla (filas 1 a 32). Cara 2: la resolución (fila 33) y el texto legal (desde la 35). */
    private const COMPROBANTE_FIN_TABLA = 32;
    private const COMPROBANTE_FILA_RESOLUCION = 33;
    private const COMPROBANTE_FILA_TEXTO_LEGAL = 35;

    /** Tamaño del logo en el formato oficial, y tamaño real de la imagen del texto legal (px). */
    private const COMPROBANTE_LOGO_PX = [154, 58];
    private const COMPROBANTE_TEXTO_LEGAL_PX = [756, 577];

    /** Caracteres que caben en cada renglón de las observaciones: C23:K23 y los tres de A24:K26. */
    private const COMPROBANTE_OBSERVACIONES_CABEN = [100, 125, 125, 125];

    /**
     * Dibuja una hoja del comprobante FO-ADMI-009 igual al formato oficial, lista para
     * imprimir en carta horizontal a doble cara sin configurar nada:
     *  - cara 1 (página 1): toda la tabla, a la escala que la deja entera en la hoja;
     *  - cara 2 (página 2): la resolución y el texto legal, tan grande como quepa sin
     *    deformarlo.
     * Cada hoja del libro son exactamente esas dos páginas, así que al imprimir el libro
     * completo a doble cara cada comprobante queda en una sola hoja de papel.
     */
    private static function dibujarComprobanteReintegro(Worksheet $sheet, array $lote, array $bienes, array $rector): void
    {
        // Lote de traslado a otra entidad (migración 041): X en TRASLADO y recibe quien se
        // escribió en el traslado. Lote de reintegro: X en REINTEGRO y recibe la bodega.
        $esTraslado = ($lote['tipo'] ?? 'reintegro') === 'traslado';

        foreach (self::COMPROBANTE_ANCHOS as $columna => $ancho) {
            $sheet->getColumnDimension($columna)->setWidth($ancho);
        }
        for ($fila = 1; $fila <= 34; $fila++) {
            $alto = match (true) {
                $fila === 2, $fila === 3, $fila >= 32 => 15.0,
                $fila >= 23 => self::COMPROBANTE_ALTO_FILA_FIRMAS, // observaciones y firmas (23 a 31)
                default => self::COMPROBANTE_ALTO_FILA,
            };
            $sheet->getRowDimension($fila)->setRowHeight($alto);
        }

        // Encabezado del formato.
        $sheet->mergeCells('A2:B2')->setCellValue('A2', 'Cód. FO-ADMI-009');
        $sheet->mergeCells('C2:I2')->setCellValue('C2', 'Formato');
        $sheet->mergeCells('J2:K4');
        $sheet->mergeCells('A3:B4')->setCellValue('A3', 'Versión.6');
        $sheet->mergeCells('C3:I4')->setCellValue('C3', 'FO-ADMI Comprobante traslado y reintegro');
        $sheet->mergeCells('A5:K5');

        // Tipo de comprobante y fecha.
        $sheet->mergeCells('A6:A7')->setCellValue('A6', 'COMPROBANTE');
        $sheet->mergeCells('B6:C7');
        $sheet->mergeCells('D6:D7')->setCellValue('D6', ' TRASLADO');
        $sheet->mergeCells('E6:E7')->setCellValue('E6', $esTraslado ? 'X' : '');
        $sheet->mergeCells('F6:F7')->setCellValue('F6', 'REINTEGRO');
        $sheet->mergeCells('G6:G7')->setCellValue('G6', $esTraslado ? '' : 'X');
        $sheet->mergeCells('H6:H7')->setCellValue('H6', 'FECHA');
        $sheet->setCellValue('I6', 'DÍA');
        $sheet->setCellValue('J6', 'MES');
        $sheet->setCellValue('K6', 'AÑO');
        [$anio, $mes, $dia] = array_pad(explode('-', (string) $lote['fecha']), 3, '');
        $sheet->setCellValue('I7', (int) $dia);
        $sheet->setCellValue('J7', (int) $mes);
        $sheet->setCellValue('K7', (int) $anio);

        // Responsable que entrega: siempre el rector, dato exigido por la Alcaldía.
        $sheet->mergeCells('A8:C8')->setCellValue('A8', 'RESPONSABLE QUE ENTREGA');
        $sheet->mergeCells('D8:G8')->setCellValue('D8', 'DEPENDENCIA');
        $sheet->mergeCells('H8:K8')->setCellValue('H8', 'DOC. DE IDENTIDAD');
        $sheet->mergeCells('A9:C10')->setCellValueExplicit('A9', trim($rector['nombres'] . ' ' . $rector['apellidos']), DataType::TYPE_STRING);
        $sheet->mergeCells('D9:G10')->setCellValueExplicit('D9', (string) $lote['institucion_nombre'], DataType::TYPE_STRING);
        $sheet->mergeCells('H9:K10')->setCellValueExplicit('H9', (string) $rector['documento'], DataType::TYPE_STRING);

        // Responsable que recibe: en un reintegro, la bodega de reintegro (dato fijo que no
        // depende de la institución); en un traslado, quien se escribió al registrarlo.
        $recibe = $esTraslado
            ? [(string) ($lote['recibe_nombre'] ?? ''), (string) ($lote['recibe_dependencia'] ?? ''), (string) ($lote['recibe_documento'] ?? '')]
            : [self::REINTEGRO_BODEGA_NOMBRE, self::REINTEGRO_BODEGA_DEPENDENCIA, self::REINTEGRO_BODEGA_DOCUMENTO];
        $sheet->mergeCells('A11:C11')->setCellValue('A11', 'RESPONSABLE QUE RECIBE');
        $sheet->mergeCells('D11:G11')->setCellValue('D11', 'DEPENDENCIA');
        $sheet->mergeCells('H11:K11')->setCellValue('H11', 'DOC. DE IDENTIDAD');
        $sheet->mergeCells('A12:C13')->setCellValueExplicit('A12', $recibe[0], DataType::TYPE_STRING);
        $sheet->mergeCells('D12:G13')->setCellValueExplicit('D12', $recibe[1], DataType::TYPE_STRING);
        $sheet->mergeCells('H12:K13')->setCellValueExplicit('H12', $recibe[2], DataType::TYPE_STRING);

        // Bienes: siempre 8 renglones, como el formato impreso, aunque el lote tenga menos.
        $sheet->mergeCells('A14:B14')->setCellValue('A14', 'PLACA');
        $sheet->setCellValue('C14', 'CANT.');
        $sheet->mergeCells('D14:G14')->setCellValue('D14', 'ARTÍCULO');
        $sheet->mergeCells('H14:K14')->setCellValue('H14', 'MARCA');
        for ($fila = 15; $fila <= 22; $fila++) {
            $sheet->mergeCells("A{$fila}:B{$fila}");
            $sheet->mergeCells("D{$fila}:G{$fila}");
            $sheet->mergeCells("H{$fila}:K{$fila}");
        }
        $fila = 15;
        foreach (array_slice($bienes, 0, self::REINTEGRO_BIENES_POR_HOJA) as $renglon) {
            $sheet->setCellValueExplicit("A{$fila}", (string) $renglon['placa'], DataType::TYPE_STRING);
            $sheet->setCellValue("C{$fila}", (int) $renglon['cantidad']);
            $sheet->setCellValueExplicit("D{$fila}", (string) $renglon['descripcion'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("H{$fila}", (string) ($renglon['marca'] ?? ''), DataType::TYPE_STRING);
            $fila++;
        }

        // Observaciones: la etiqueta, su renglón (C23:K23) y tres renglones más (A24:K26).
        $observaciones = $esTraslado
            ? trim(($lote['destino_texto'] ?? '') . (!empty($lote['destino_texto']) && !empty($lote['observaciones']) ? '. ' : '') . ($lote['observaciones'] ?? ''))
            : trim(($lote['observaciones'] ?? '') . (!empty($lote['destino_texto']) ? ' Destino: ' . $lote['destino_texto'] : ''));
        $sheet->mergeCells('A23:B23')->setCellValue('A23', 'Observaciones:');
        $sheet->mergeCells('C23:K23');
        foreach (['A24:K24', 'A25:K25', 'A26:K26'] as $rango) {
            $sheet->mergeCells($rango);
        }
        foreach (self::renglonesDeObservaciones($observaciones) as $i => $renglon) {
            $sheet->setCellValueExplicit($i === 0 ? 'C23' : 'A' . (23 + $i), $renglon, DataType::TYPE_STRING);
        }

        // Firmas.
        $sheet->mergeCells('A27:C27')->setCellValue('A27', 'RESP. QUE ENTREGA');
        $sheet->mergeCells('D27:E27')->setCellValue('D27', 'JEFE DEP. ENTREGA');
        $sheet->setCellValue('F27', 'U. BIENES MUEBLES');
        $sheet->mergeCells('G27:I27')->setCellValue('G27', 'RESP. QUE RECIBE');
        $sheet->mergeCells('J27:K27')->setCellValue('J27', 'JEFE. DEP. RECIBE');
        foreach (['A28:C29', 'D28:E30', 'F28:F30', 'G28:I29', 'J28:K30', 'B30:C30', 'H30:I30', 'A31:K31', 'A32:K32'] as $rango) {
            $sheet->mergeCells($rango);
        }
        $sheet->setCellValue('A30', 'C.C.');
        $sheet->setCellValueExplicit('B30', (string) $rector['documento'], DataType::TYPE_STRING);
        $sheet->setCellValue('G30', 'C.C.');
        if ($esTraslado) {
            $sheet->setCellValueExplicit('H30', $recibe[2], DataType::TYPE_STRING);
        }

        // Cara 2: la resolución y el texto legal.
        $sheet->mergeCells('A' . self::COMPROBANTE_FILA_RESOLUCION . ':K' . self::COMPROBANTE_FILA_RESOLUCION)
            ->setCellValue('A' . self::COMPROBANTE_FILA_RESOLUCION, self::REINTEGRO_RESOLUCION);

        self::estilosComprobante($sheet);
        self::paginaComprobante($sheet);
    }

    /** Estilos del formato oficial: borde medio en toda la tabla, etiquetas grises y en negrita. */
    private static function estilosComprobante(Worksheet $sheet): void
    {
        $centrado = ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER];
        $sheet->getStyle('A2:K31')->applyFromArray(['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_MEDIUM]]]);

        foreach (['A2:K4', 'A6:K7', 'A14:K14'] as $rango) {
            $sheet->getStyle($rango)->applyFromArray(['font' => ['bold' => true], 'alignment' => $centrado]);
        }
        foreach (['A8:K8', 'A11:K11', 'A27:K27'] as $rango) {
            $sheet->getStyle($rango)->getFont()->setBold(true);
        }
        foreach (['A9:K10', 'A12:K13', 'C15:C22'] as $rango) {
            $sheet->getStyle($rango)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        }
        $sheet->getStyle('A23')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Relleno gris solo en las etiquetas, nunca donde se escribe un dato.
        foreach (['A6:A7', 'D6:D7', 'F6:F7', 'H6:H7', 'I6', 'J6', 'K6', 'A8:K8', 'A11:K11', 'A14:K14'] as $rango) {
            $sheet->getStyle($rango)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('C0C0C0');
        }

        // Un nombre, una descripción o una observación larga se achica para verse entera,
        // en vez de quedar cortada por el borde de la celda.
        foreach (['A9:K10', 'A12:K13', 'A15:K22', 'C23:K23', 'A24:K26', 'A27:K27', 'B30:C30', 'H30:I30'] as $rango) {
            $sheet->getStyle($rango)->getAlignment()->setShrinkToFit(true);
        }

        self::insertarImagen($sheet, self::REINTEGRO_LOGO, 'J2', self::COMPROBANTE_LOGO_PX[0], self::COMPROBANTE_LOGO_PX[1], 0, 2);
    }

    /**
     * Página carta horizontal con los márgenes del formato oficial, centrada y ajustada a
     * 1 página de ancho: Excel calcula la escala con la impresora de quien imprime (a 100 %
     * la tabla mide casi lo mismo que el ancho útil, y cada impresora mide un poco distinto).
     * El alto queda automático para que se respete el salto de página: la tabla en la cara 1;
     * la resolución y el texto legal en la cara 2. El texto legal va tan grande como quepa en
     * esa cara a escala 100 % (con cualquier escala menor cabe igual), sin deformarlo.
     */
    private static function paginaComprobante(Worksheet $sheet): void
    {
        $m = self::COMPROBANTE_MARGENES;
        $margenes = $sheet->getPageMargins();
        $margenes->setTop($m['top'])->setBottom($m['bottom'])->setLeft($m['left'])->setRight($m['right'])->setHeader($m['header'])->setFooter($m['footer']);

        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setHorizontalCentered(true);
        $sheet->setBreak('A' . self::COMPROBANTE_FIN_TABLA, Worksheet::BREAK_ROW);
        $sheet->setShowGridlines(false);

        // Texto legal: el alto que queda en la cara 2 debajo de la resolución.
        $anchoTablaPx = self::anchoColumnasPx($sheet, array_keys(self::COMPROBANTE_ANCHOS));
        $altoUtilPt = (self::CARTA_ALTO_PULG - $m['top'] - $m['bottom']) * 72;
        $encimaPt = 0.0;
        for ($fila = self::COMPROBANTE_FILA_RESOLUCION; $fila < self::COMPROBANTE_FILA_TEXTO_LEGAL; $fila++) {
            $encimaPt += (float) $sheet->getRowDimension($fila)->getRowHeight();
        }
        [$anchoNatural, $altoNatural] = self::COMPROBANTE_TEXTO_LEGAL_PX;
        $alto = MedidaDibujo::pointsToPixels((int) floor($altoUtilPt - $encimaPt - 6));
        $ancho = (int) floor($alto * $anchoNatural / $altoNatural);
        if ($ancho > $anchoTablaPx) {
            $ancho = $anchoTablaPx;
            $alto = (int) floor($ancho * $altoNatural / $anchoNatural);
        }
        self::insertarImagen($sheet, self::REINTEGRO_TEXTO_LEGAL, 'A' . self::COMPROBANTE_FILA_TEXTO_LEGAL, $ancho, $alto, intdiv($anchoTablaPx - $ancho, 2), 0);
    }

    /**
     * Reparte las observaciones en los renglones del formato (C23:K23 y A24:K26), cortando
     * entre palabras. Lo que no cabe se agrega al último renglón, que se achica para
     * mostrarlo entero: no se pierde nada.
     *
     * @return list<string> de 1 a 4 renglones
     */
    public static function renglonesDeObservaciones(string $texto): array
    {
        $palabras = preg_split('/\s+/u', trim($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $renglones = [''];
        $caben = self::COMPROBANTE_OBSERVACIONES_CABEN;
        foreach ($palabras as $palabra) {
            $i = count($renglones) - 1;
            $actual = $renglones[$i];
            $propuesto = $actual === '' ? $palabra : "{$actual} {$palabra}";
            if ($actual === '' || mb_strlen($propuesto) <= $caben[$i] || $i === count($caben) - 1) {
                $renglones[$i] = $propuesto;
            } else {
                $renglones[] = $palabra;
            }
        }

        return $renglones;
    }

    /** Inserta una imagen de storage/plantillas con su tamaño y desplazamiento (px), si existe. */
    private static function insertarImagen(Worksheet $sheet, string $ruta, string $celda, int $ancho, int $alto, int $desplazamientoX, int $desplazamientoY): void
    {
        if (!is_file($ruta)) {
            return;
        }
        $dibujo = new Drawing();
        $dibujo->setPath($ruta);
        $dibujo->setResizeProportional(false);
        $dibujo->setCoordinates($celda);
        $dibujo->setWidth($ancho);
        $dibujo->setHeight($alto);
        $dibujo->setOffsetX($desplazamientoX);
        $dibujo->setOffsetY($desplazamientoY);
        $dibujo->setWorksheet($sheet);
    }

    private static function anchoColumnasPx(Worksheet $sheet, array $columnas): int
    {
        $fuente = new Font();
        $total = 0;
        foreach ($columnas as $columna) {
            $total += MedidaDibujo::cellDimensionToPixels((float) $sheet->getColumnDimension($columna)->getWidth(), $fuente);
        }

        return $total;
    }

    /**
     * Consolidado completo de una jornada de verificación, en 3 hojas — sin paginar ni
     * filtrar (a diferencia de la pantalla en pantalla, que sí pagina/filtra para no
     * saturar la vista de trabajo diaria): "Sin novedad", "Discrepancias" (con su estado
     * de revisión y quién/cuándo la atendió) y "Pendientes". Este archivo es el respaldo
     * que se puede archivar o compartir con quien pida cuentas de la jornada.
     */
    /**
     * Bienes de un lote de reintegro que siguen en la cartera de la Alcaldía
     * (App\Services\VerificacionCartera), para enviarlo a la Alcaldía y pedir que los descargue.
     *
     * @param list<array<string, mixed>> $filas filas de VerificacionCartera::verificar()
     */
    public static function bienesSinDescargar(array $envio, array $lote, array $filas, int $totalLote): Spreadsheet
    {
        $spreadsheet = self::libroNuevo();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Siguen en la cartera');

        $totalSiguen = (int) array_sum(array_map(static fn (array $f): int => (int) $f['siguen'], $filas));
        $sheet->setCellValue('A1', 'Bienes reintegrados que siguen en la cartera de la Alcaldía');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $sheet->setCellValue('A2', 'Institución: ' . $lote['institucion_nombre']);
        $sheet->setCellValue('A3', 'Lote de reintegro #' . (int) $lote['id'] . ', entregado a la Alcaldía el ' . $lote['reintegrado_fecha']);
        $sheet->setCellValue('A4', 'Cartera recibida el ' . $envio['fecha_envio'] . ': ' . $totalSiguen . ' de ' . $totalLote . ' bienes del lote siguen en ella.');

        $sheet->fromArray(['Placa', 'Descripción', 'Siguen en la cartera', 'La cartera dice', 'Deberían quedar', 'Reintegrado el'], null, 'A6');
        $sheet->getStyle('A6:F6')->getFont()->setBold(true);
        $fila = 7;
        foreach ($filas as $f) {
            // La placa como texto: 200033042 no debe volverse 2,00E+08 ni perder ceros.
            $sheet->setCellValueExplicit("A{$fila}", (string) $f['placa'], DataType::TYPE_STRING);
            $sheet->fromArray([
                $f['descripcion'],
                (int) $f['siguen'],
                (int) $f['cartera_dice'],
                $f['deberian_quedar'] !== null ? (int) $f['deberian_quedar'] : '',
                $f['fecha_desde'] . ($f['fecha_hasta'] !== $f['fecha_desde'] ? ' a ' . $f['fecha_hasta'] : ''),
            ], null, "B{$fila}");
            $fila++;
        }
        self::autoajustarColumnas($sheet, 'A', 'F');
        $sheet->getColumnDimension('A')->setAutoSize(false)->setWidth(16);

        return $spreadsheet;
    }

    public static function jornadaVerificacion(array $jornada, int $institucionId): Spreadsheet
    {
        $jornadaId = (int) $jornada['id'];
        $spreadsheet = self::libroNuevo();

        $sheetOk = $spreadsheet->getActiveSheet();
        $sheetOk->setTitle('Sin novedad');
        self::encabezadoJornada($sheetOk, $jornada);

        $fila = 5;
        $sheetOk->fromArray(['Código', 'Descripción', 'Ubicación', 'Responsable(s)', 'Verificado por', 'Fecha'], null, "A{$fila}");
        $fila++;
        foreach (Verificacion::listarPorResultado($jornadaId, 'ok', null, 1, 0) as $v) {
            $sheetOk->fromArray([
                $v['codigo_identificacion'],
                $v['descripcion'],
                $v['espacio_nombre'] ?? '',
                $v['responsables_nombres'] ?? '',
                trim($v['nombres'] . ' ' . $v['apellidos']),
                substr($v['updated_at'], 0, 16),
            ], null, "A{$fila}");
            $fila++;
        }
        self::autoajustarColumnas($sheetOk, 'A', 'F');

        $sheetDiscrepancias = $spreadsheet->createSheet();
        $sheetDiscrepancias->setTitle('Discrepancias');
        $sheetDiscrepancias->fromArray(
            ['Código', 'Descripción', 'Ubicación', 'Responsable(s)', 'Motivo', 'Observación', 'Reportado por', 'Fecha reporte', 'Estado', 'Revisado por', 'Fecha revisión'],
            null,
            'A1'
        );
        $fila = 2;
        // revisada = null: trae TODAS (atendidas y sin atender), a diferencia de la
        // pantalla, que por defecto solo muestra las pendientes.
        foreach (Verificacion::listarPorResultado($jornadaId, 'discrepancia', null, 1, 0, null) as $d) {
            $sheetDiscrepancias->fromArray([
                $d['codigo_identificacion'],
                $d['descripcion'],
                $d['espacio_nombre'] ?? '',
                $d['responsables_nombres'] ?? '',
                Verificacion::etiquetaMotivo($d['motivo'] ?? null),
                $d['observaciones'] ?? '',
                trim($d['nombres'] . ' ' . $d['apellidos']),
                substr($d['updated_at'], 0, 16),
                empty($d['revisada']) ? 'Sin atender' : 'Revisada',
                !empty($d['revisor_nombres']) ? trim($d['revisor_nombres'] . ' ' . $d['revisor_apellidos']) : '',
                !empty($d['revisada_en']) ? substr($d['revisada_en'], 0, 16) : '',
            ], null, "A{$fila}");
            $fila++;
        }
        self::autoajustarColumnas($sheetDiscrepancias, 'A', 'K');

        $sheetPendientes = $spreadsheet->createSheet();
        $sheetPendientes->setTitle('Pendientes');
        $sheetPendientes->fromArray(['Código', 'Descripción', 'Ubicación'], null, 'A1');
        $fila = 2;
        foreach (Verificacion::listarPendientes($jornadaId, $institucionId, null, 1, 0) as $p) {
            $sheetPendientes->fromArray([
                $p['codigo_identificacion'],
                $p['descripcion'],
                $p['espacio_nombre'] ?? '',
            ], null, "A{$fila}");
            $fila++;
        }
        self::autoajustarColumnas($sheetPendientes, 'A', 'C');

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    private static function encabezadoJornada(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, array $jornada): void
    {
        $sheet->setCellValue('A1', 'Jornada: ' . $jornada['nombre']);
        $sheet->setCellValue('A2', 'Iniciada: ' . $jornada['fecha_inicio']);
        $sheet->setCellValue('A3', $jornada['estado'] === 'cerrada'
            ? 'Cerrada: ' . substr((string) $jornada['fecha_cierre'], 0, 16)
            : 'En progreso');
    }

    public static function enviarXlsx(Spreadsheet $spreadsheet, string $nombreArchivo): void
    {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $nombreArchivo . '.xlsx"');
        header('Cache-Control: max-age=0');
        (new Xlsx($spreadsheet))->save('php://output');
        exit;
    }

    /**
     * Libro nuevo para un reporte: los textos que empiezan con "=" se guardan como texto,
     * no como fórmula (ver BinderSinFormulas).
     */
    private static function libroNuevo(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->setValueBinder(new BinderSinFormulas());

        return $spreadsheet;
    }

    /** Filas que se miran para calcular el ancho de cada columna. */
    private const FILAS_PARA_ANCHO = 300;

    /**
     * Ancho de cada columna según su texto más largo en las primeras filas (entre 8 y 60
     * caracteres). Antes era setAutoSize(true): PhpSpreadsheet medía el texto de TODAS las
     * celdas al guardar, y con la cartera completa (5 876 bienes) eso solo tardaba 4 s.
     */
    private static function autoajustarColumnas(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $desde, string $hasta): void
    {
        $ultima = max(1, min($sheet->getHighestDataRow(), self::FILAS_PARA_ANCHO));
        $muestra = $sheet->rangeToArray("{$desde}1:{$hasta}{$ultima}", null, false, false, false);
        $columnas = range($desde, $hasta);
        foreach ($columnas as $i => $columna) {
            $largo = 0;
            foreach ($muestra as $fila) {
                $valor = $fila[$i] ?? null;
                $texto = is_scalar($valor) || $valor instanceof \Stringable ? (string) $valor : '';
                $largo = max($largo, mb_strlen($texto));
            }
            $sheet->getColumnDimension($columna)->setAutoSize(false)->setWidth(min(60, max(8, $largo + 2)));
        }
    }

    private static function etiquetaEstado(string $estado): string
    {
        return match ($estado) {
            'activo' => 'Activo',
            'reintegrado' => 'Reintegrado',
            'trasladado' => 'Trasladado',
            'en_reparacion' => 'En reparación',
            'dado_de_baja' => 'Dado de baja',
            default => $estado,
        };
    }
}

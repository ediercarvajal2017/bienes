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

    /**
     * Inserta una imagen ajustada a un área de celdas (conservando su proporción,
     * para no verla deforme), y la centra dentro de esa área si sobra espacio.
     */
    private static function insertarImagenAjustada(
        Worksheet $sheet,
        string $ruta,
        string $celda,
        array $columnas,
        array $filas,
        int $anchoNatural,
        int $altoNatural
    ): void {
        if (!is_file($ruta)) {
            return;
        }

        $anchoDisponible = self::anchoColumnasPx($sheet, $columnas);
        $altoDisponible = self::altoFilasPx($sheet, $filas);

        $escala = min($anchoDisponible / $anchoNatural, $altoDisponible / $altoNatural);
        $ancho = (int) round($anchoNatural * $escala);
        $alto = (int) round($altoNatural * $escala);

        $dibujo = new Drawing();
        $dibujo->setPath($ruta);
        $dibujo->setResizeProportional(false);
        $dibujo->setCoordinates($celda);
        $dibujo->setWidth($ancho);
        $dibujo->setHeight($alto);
        $dibujo->setOffsetX((int) round(($anchoDisponible - $ancho) / 2));
        $dibujo->setOffsetY((int) round(($altoDisponible - $alto) / 2));
        $dibujo->setWorksheet($sheet);
    }

    /**
     * Inserta una imagen al ancho exacto de un rango de columnas (p. ej. el ancho
     * completo de la tabla de bienes), conservando su proporción original.
     */
    private static function insertarImagenAlAncho(
        Worksheet $sheet,
        string $ruta,
        string $celda,
        array $columnas,
        int $anchoNatural,
        int $altoNatural
    ): void {
        if (!is_file($ruta)) {
            return;
        }

        $ancho = self::anchoColumnasPx($sheet, $columnas);
        $alto = (int) round($altoNatural * ($ancho / $anchoNatural));

        $dibujo = new Drawing();
        $dibujo->setPath($ruta);
        $dibujo->setResizeProportional(false);
        $dibujo->setCoordinates($celda);
        $dibujo->setWidth($ancho);
        $dibujo->setHeight($alto);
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

    private static function altoFilasPx(Worksheet $sheet, array $filas): int
    {
        $total = 0;
        foreach ($filas as $fila) {
            $total += MedidaDibujo::pointsToPixels($sheet->getRowDimension($fila)->getRowHeight());
        }

        return $total;
    }

    private static function dibujarComprobanteReintegro(Worksheet $sheet, array $lote, array $bienes, array $rector): void
    {
        // Lote de traslado a otra entidad (migración 041): X en TRASLADO y recibe quien se
        // escribió en el traslado. Lote de reintegro: X en REINTEGRO y recibe la bodega.
        $esTraslado = ($lote['tipo'] ?? 'reintegro') === 'traslado';
        foreach (['A', 'B'] as $columna) {
            $sheet->getColumnDimension($columna)->setWidth(11);
        }
        $sheet->getColumnDimension('C')->setWidth(8);
        foreach (['D', 'E', 'F', 'G'] as $columna) {
            $sheet->getColumnDimension($columna)->setWidth(13);
        }
        foreach (['H', 'I', 'J', 'K'] as $columna) {
            $sheet->getColumnDimension($columna)->setWidth(11);
        }
        // Alto explícito de las filas del logo (2 a 4): sin esto, PhpSpreadsheet no
        // reporta un alto de fila (usa -1) y no se puede calcular el área disponible
        // para ajustar el logo a la celda.
        $sheet->getRowDimension(2)->setRowHeight(15);
        $sheet->getRowDimension(3)->setRowHeight(15);
        $sheet->getRowDimension(4)->setRowHeight(15.75);

        $negrita = ['font' => ['bold' => true]];
        $centrado = ['alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER]];
        $bordeFino = ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]]];
        $grisEtiqueta = ['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'C0C0C0']]];

        $sheet->mergeCells('A2:B2')->setCellValue('A2', 'Cód. FO-ADMI-009');
        $sheet->mergeCells('C2:I2')->setCellValue('C2', 'Formato');
        $sheet->mergeCells('J2:K4');
        $sheet->mergeCells('A3:B4')->setCellValue('A3', 'Versión.6');
        $sheet->mergeCells('C3:I4')->setCellValue('C3', 'FO-ADMI Comprobante traslado y reintegro');
        $sheet->mergeCells('A5:K5');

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
        $sheet->mergeCells('A9:C10')->setCellValue('A9', trim($rector['nombres'] . ' ' . $rector['apellidos']));
        $sheet->mergeCells('D9:G10')->setCellValue('D9', $lote['institucion_nombre']);
        $sheet->mergeCells('H9:K10')->setCellValueExplicit('H9', $rector['documento'], DataType::TYPE_STRING);

        // Responsable que recibe: en un reintegro, la bodega de reintegro (dato fijo que no
        // depende de la institución); en un traslado, quien se escribió al registrarlo.
        $recibe = $esTraslado
            ? [(string) ($lote['recibe_nombre'] ?? ''), (string) ($lote['recibe_dependencia'] ?? ''), (string) ($lote['recibe_documento'] ?? '')]
            : [self::REINTEGRO_BODEGA_NOMBRE, self::REINTEGRO_BODEGA_DEPENDENCIA, self::REINTEGRO_BODEGA_DOCUMENTO];
        $sheet->mergeCells('A11:C11')->setCellValue('A11', 'RESPONSABLE QUE RECIBE');
        $sheet->mergeCells('D11:G11')->setCellValue('D11', 'DEPENDENCIA');
        $sheet->mergeCells('H11:K11')->setCellValue('H11', 'DOC. DE IDENTIDAD');
        $sheet->mergeCells('A12:C13')->setCellValue('A12', $recibe[0]);
        $sheet->mergeCells('D12:G13')->setCellValue('D12', $recibe[1]);
        $sheet->mergeCells('H12:K13')->setCellValueExplicit('H12', $recibe[2], DataType::TYPE_STRING);

        $sheet->mergeCells('A14:B14')->setCellValue('A14', 'PLACA');
        $sheet->setCellValue('C14', 'CANT.');
        $sheet->mergeCells('D14:G14')->setCellValue('D14', 'ARTÍCULO');
        $sheet->mergeCells('H14:K14')->setCellValue('H14', 'MARCA');

        $fila = 15;
        foreach ($bienes as $renglon) {
            $sheet->mergeCells("A{$fila}:B{$fila}")->setCellValueExplicit("A{$fila}", $renglon['placa'], DataType::TYPE_STRING);
            $sheet->setCellValue("C{$fila}", $renglon['cantidad']);
            $sheet->mergeCells("D{$fila}:G{$fila}")->setCellValue("D{$fila}", $renglon['descripcion']);
            $sheet->mergeCells("H{$fila}:K{$fila}")->setCellValue("H{$fila}", $renglon['marca'] ?? '');
            $fila++;
        }
        // Filas vacías hasta completar la plantilla (siempre 8 renglones, como el
        // formato oficial impreso), aunque el lote tenga menos bienes.
        for (; $fila <= 22; $fila++) {
            $sheet->mergeCells("A{$fila}:B{$fila}");
            $sheet->mergeCells("D{$fila}:G{$fila}");
            $sheet->mergeCells("H{$fila}:K{$fila}");
        }

        $sheet->setCellValue('A23', 'Observaciones:');
        $observaciones = $esTraslado
            ? trim(($lote['destino_texto'] ?? '') . (!empty($lote['destino_texto']) && !empty($lote['observaciones']) ? '. ' : '') . ($lote['observaciones'] ?? ''))
            : trim(($lote['observaciones'] ?? '') . (!empty($lote['destino_texto']) ? ' Destino: ' . $lote['destino_texto'] : ''));
        $sheet->mergeCells('B23:K23')->setCellValue('B23', $observaciones);
        $sheet->mergeCells('A24:K24');

        $sheet->mergeCells('A25:C25')->setCellValue('A25', 'RESP. QUE ENTREGA');
        $sheet->mergeCells('D25:E25')->setCellValue('D25', 'JEFE DEP. ENTREGA');
        $sheet->setCellValue('F25', 'U. BIENES MUEBLES');
        $sheet->mergeCells('G25:I25')->setCellValue('G25', 'RESP. QUE RECIBE');
        $sheet->mergeCells('J25:K25')->setCellValue('J25', 'JEFE. DEP. RECIBE');
        $sheet->mergeCells('A26:C27');
        $sheet->mergeCells('D26:E28');
        $sheet->mergeCells('F26:F28');
        $sheet->mergeCells('G26:I27');
        $sheet->mergeCells('J26:K28');
        $sheet->setCellValue('A28', 'C.C.');
        $sheet->mergeCells('B28:C28')->setCellValueExplicit('B28', $rector['documento'], DataType::TYPE_STRING);
        $sheet->setCellValue('G28', 'C.C.');
        $sheet->mergeCells('H28:I28');
        if ($esTraslado) {
            $sheet->setCellValueExplicit('H28', $recibe[2], DataType::TYPE_STRING);
        }

        $sheet->mergeCells('A29:K29');
        $sheet->mergeCells('A30:K30');
        $sheet->mergeCells('A31:K31')->setCellValue('A31', self::REINTEGRO_RESOLUCION);

        $sheet->getStyle('A2:K4')->applyFromArray($negrita);
        $sheet->getStyle('A2:K4')->applyFromArray($centrado);
        $sheet->getStyle('A2:K4')->applyFromArray($bordeFino);
        $sheet->getStyle('A6:K7')->applyFromArray($negrita);
        $sheet->getStyle('A6:K7')->applyFromArray($centrado);
        $sheet->getStyle('A8:K8')->applyFromArray($negrita);
        $sheet->getStyle('A9:K10')->applyFromArray($centrado);
        $sheet->getStyle('A11:K11')->applyFromArray($negrita);
        $sheet->getStyle('A12:K13')->applyFromArray($centrado);
        $sheet->getStyle('A14:K14')->applyFromArray($negrita);
        $sheet->getStyle('A14:K14')->applyFromArray($centrado);
        $sheet->getStyle('C15:C22')->applyFromArray($centrado);
        $sheet->getStyle('A25:K25')->applyFromArray($negrita);
        $sheet->getStyle('A6:K22')->applyFromArray($bordeFino);

        // Relleno gris: igual que en el formato original, solo en las etiquetas de
        // encabezado, nunca en las celdas donde se escribe un dato.
        foreach (['A6:A7', 'D6:D7', 'F6:F7', 'H6:H7', 'I6', 'J6', 'K6', 'A8:K8', 'A11:K11', 'A14:K14'] as $rango) {
            $sheet->getStyle($rango)->applyFromArray($grisEtiqueta);
        }

        self::insertarImagenAjustada($sheet, self::REINTEGRO_LOGO, 'J2', ['J', 'K'], [2, 3, 4], 162, 61);
        self::insertarImagenAlAncho($sheet, self::REINTEGRO_TEXTO_LEGAL, 'A33', ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K'], 832, 364);
        $sheet->getStyle('A25:K28')->applyFromArray($bordeFino);

        // Página lista para imprimir tal como en el formato original de la Alcaldía,
        // sin que quien la descargue tenga que configurar nada a mano: horizontal,
        // tamaño A4 y los mismos márgenes del archivo oficial.
        $pageSetup = $sheet->getPageSetup();
        $pageSetup->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $pageSetup->setPaperSize(PageSetup::PAPERSIZE_A4);
        $pageSetup->setFitToPage(false);
        $pageSetup->setScale(100);

        $margenes = $sheet->getPageMargins();
        $margenes->setTop(0.98425196850394);
        $margenes->setBottom(0.15748031496063);
        $margenes->setLeft(0.51181102362205);
        $margenes->setRight(0.70866141732283);
        $margenes->setHeader(0.31496062992126);
        $margenes->setFooter(0.31496062992126);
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

<?php
/**
 * Generador de Plantilla XLSX para Importación de Pedidos
 * Compatible con PhpSpreadsheet ^2.x
 *
 * Columnas: Núm.Orden | Fecha Ing. | Destinatario | Teléfono | Dirección | Comentario |
 *   Zona | Código Postal | País | Depto. | Municipio | Barrio | Entre Calles |
 *   Estado | Fecha Ent. | Total | Moneda | Cliente | Proveedor | Es Combo |
 *   Producto 1 | Cantidad 1 | ... | Producto 5 | Cantidad 5
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$idClienteLogueado = $_SESSION['user_id'] ?? '7';

$autoload = __DIR__ . '/../vendor/autoload.php';
if (!file_exists($autoload)) {
    http_response_code(500);
    die('PhpSpreadsheet no instalado. Ejecuta: composer install');
}
require_once $autoload;
require_once __DIR__ . '/../modelo/conexion.php';
require_once __DIR__ . '/../services/MailAmericasSVCatalogService.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

// ── Helper: convertir columna numérica + fila → coordenada A1 ────────────────
function coord(int $col, int $row): string {
    return Coordinate::stringFromColumnIndex($col) . $row;
}

// ── Número de productos por fila ────────────────────────────────────────────
$MAX_PRODUCTOS = 5;

// ── Encabezados de columnas fijas (en orden) ────────────────────────────────
$headersFijos = [
    'Núm. Orden',
    'Fecha Ing.',
    'Destinatario',
    'Teléfono',
    'Dirección',
    'Comentario',
    'Zona',
    'Código Postal',
    'País (texto libre)',
    'Depto. (texto libre)',
    'Municipio (texto libre)',
    'Barrio (texto libre)',
    'Entre Calles',
    'Estado',
    'Fecha Ent.',
    'Total',
    'Moneda',
    'Cliente (ID)',
    'Proveedor (ID)',
    'Es Combo (0/1)',
    'País Recolección',
    'Depto. Recolección',
    'Municipio Recolección',
    'Dirección Recolección',
    'Contacto Recolección',
    'Teléfono Recolección',
    'Referencia Recolección',
];
$numFijos = count($headersFijos);

// Construir array completo de encabezados (fijos + multi-producto)
$headers = $headersFijos;
for ($i = 1; $i <= $MAX_PRODUCTOS; $i++) {
    $headers[] = "Producto $i";
    $headers[] = "Cantidad $i";
}
$totalCols = count($headers);

// ── Obtener catálogos geográficos según integración del cliente/proveedor ────
$esClienteMailAmericasSV = false;
$esClienteC807 = false;
$catalogosGeo = [];
try {
    $db = (new Conexion())->conectar();

    $uidTemplate = (int)$idClienteLogueado;
    if ($uidTemplate > 0) {
        $esClienteMailAmericasSV = MailAmericasSVCatalogService::tieneReglaActiva($uidTemplate, $uidTemplate, $db);

        if (!$esClienteMailAmericasSV) {
            $stmtC807 = $db->prepare("
                SELECT 1
                FROM forwarding_rules fr
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
                WHERE fr.id_cliente = :id_cliente AND fp.slug = 'c807' AND fr.activo = 1 AND fp.activo = 1
                LIMIT 1
            ");
            $stmtC807->execute([':id_cliente' => $uidTemplate]);
            $esClienteC807 = (bool)$stmtC807->fetchColumn();
        }
    }

    if ($esClienteMailAmericasSV) {
        $catalogosGeo = MailAmericasSVCatalogService::listarMunicipios(null, $db);
    } elseif ($esClienteC807) {
        // Exclusivo C807: Cargar únicamente catálogo oficial de C807
        $stmtCat = $db->query("
            SELECT d.nombre AS departamento, m.nombre AS municipio, 'El Salvador' AS pais
            FROM c807_departamentos d
            INNER JOIN c807_municipios m ON m.c807_departamento_id = d.id
            ORDER BY d.nombre ASC, m.nombre ASC
        ");
        $catalogosGeo = $stmtCat->fetchAll(PDO::FETCH_ASSOC);

        if (empty($catalogosGeo)) {
            // Fallback por si aún no se sincronizó la tabla c807_*
            $stmtCat = $db->query("
                SELECT d.nombre AS departamento, m.nombre AS municipio, 'El Salvador' AS pais
                FROM departamentos d
                INNER JOIN municipios m ON m.id_departamento = d.id
                LEFT JOIN paises p ON p.id = d.id_pais
                WHERE p.nombre LIKE '%Salvador%' OR d.id_pais = 2
                ORDER BY d.nombre ASC, m.nombre ASC
            ");
            $catalogosGeo = $stmtCat->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        // Cliente estándar: cargar catálogo general de su país o general
        $stmtCat = $db->query("
            SELECT d.nombre AS departamento, m.nombre AS municipio, IFNULL(p.nombre, 'General') AS pais
            FROM departamentos d
            INNER JOIN municipios m ON m.id_departamento = d.id
            LEFT JOIN paises p ON p.id = d.id_pais
            ORDER BY p.nombre ASC, d.nombre ASC, m.nombre ASC
        ");
        $catalogosGeo = $stmtCat->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Exception $e) {
    $catalogosGeo = [];
    $esClienteMailAmericasSV = false;
    $esClienteC807 = false;
}

// ── Fila de ejemplo ─────────────────────────────────────────────────────────
$ejemplo = $esClienteMailAmericasSV ? [
    '28028424',                                                    // A: numero_orden
    date('d/m/Y'),                                                 // B: fecha_ingreso
    'Juan Pérez García',                                           // C: destinatario
    '50371234567',                                                 // D: telefono
    'Colonia Escalón, Calle El Mirador #123',                      // E: direccion
    'Entregar en horario laboral',                                 // F: comentario
    'Centro',                                                      // G: zona
    '1501',                                                        // H: codigo_postal
    'El Salvador',                                                 // I: pais
    'La Libertad',                                                 // J: departamento
    'Santa Tecla',                                                 // K: municipio
    'Colonia Escalón',                                             // L: barrio
    '',                                                            // M: entre_calles
    'En ruta o proceso',                                           // N: estado
    '',                                                            // O: fecha_entrega
    '25',                                                          // P: precio_total_local
    'USD',                                                         // Q: moneda
    $idClienteLogueado,                                            // R: cliente (ID)
    '12',                                                          // S: id_proveedor
    '0',                                                           // T: es_combo
    // Datos de Recolección (Origen - Opcionales)
    '', '', '', '', '', '', '',
    // Productos
    'PRODUCTO EJEMPLO',     '1',
    '',                     '',
    '',                     '',
    '',                     '',
    '',                     '',
] : [
    '28028424',                                                    // A: numero_orden
    '26/05/2025',                                                  // B: fecha_ingreso
    'Juan Pérez García',                                           // C: destinatario
    '50245173646',                                                 // D: telefono
    'Zona 5, calle principal, colonia oportunidad 4ta av lote 1',  // E: direccion
    '14.302022, -90.799585',                                       // F: comentario
    'Norte',                                                       // G: zona
    'GT3155',                                                      // H: codigo_postal
    'Guatemala',                                                   // I: pais
    'Guatemala',                                                   // J: departamento
    'Guatemala',                                                   // K: municipio
    '',                                                            // L: barrio
    '',                                                            // M: entre_calles
    'En ruta o proceso',                                           // N: estado
    '',                                                            // O: fecha_entrega
    '870',                                                         // P: precio_total_local
    'GTQ',                                                         // Q: moneda
    $idClienteLogueado,                                            // R: cliente (ID)
    '12',                                                          // S: id_proveedor
    '1',                                                           // T: es_combo
    // Datos de Recolección (Origen - Opcionales)
    'Nicaragua',                                                   // U: pais_recoleccion
    'Managua',                                                     // V: departamento_recoleccion
    'Tipitapa',                                                    // W: municipio_recoleccion
    'Km 15 Carretera Norte, Bodega 4',                             // X: direccion_recoleccion
    'Distribuidora Central',                                       // Y: contacto_recoleccion
    '+50588888888',                                                // Z: telefono_recoleccion
    'Frente a gasolinera',                                         // AA: referencia_recoleccion
    // Productos
    'INMUSTEN',             '2',   // AB-AC: Producto 1 / Cantidad 1
    'FLEXOSAMINE CAPSULAS', '1',   // AD-AE: Producto 2 / Cantidad 2
    '',                     '',
    '',                     '',
    '',                     '',
];

// ── Crear Spreadsheet ────────────────────────────────────────────────────────
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Pedidos');

// ── Escribir encabezados (fila 1) ────────────────────────────────────────────
foreach ($headers as $idx => $label) {
    $sheet->getCell(coord($idx + 1, 1))->setValue($label);
}

// ── Escribir fila de ejemplo (fila 2) ────────────────────────────────────────
foreach ($ejemplo as $idx => $valor) {
    $sheet->getCell(coord($idx + 1, 2))->setValue($valor);
}

// ── Escribir filas vacías 3–7 (con id_cliente pre-rellenado) ─────────────────
$clienteCol = 18; // columna R
for ($row = 3; $row <= 7; $row++) {
    $sheet->getCell(coord($clienteCol, $row))->setValue($idClienteLogueado);
}

// ── Estilos encabezados fijos (azul oscuro) ──────────────────────────────────
$lastFijoLetter   = Coordinate::stringFromColumnIndex($numFijos);
$lastTotalLetter  = Coordinate::stringFromColumnIndex($totalCols);
$firstProdLetter  = Coordinate::stringFromColumnIndex($numFijos + 1);

$sheet->getStyle("A1:{$lastFijoLetter}1")->applyFromArray([
    'fill' => [
        'fillType'   => Fill::FILL_SOLID,
        'startColor' => ['rgb' => '1F4E79'],
    ],
    'font' => [
        'color' => ['rgb' => 'FFFFFF'],
        'bold'  => true,
        'size'  => 10,
        'name'  => 'Calibri',
    ],
    'alignment' => [
        'horizontal' => Alignment::HORIZONTAL_CENTER,
        'vertical'   => Alignment::VERTICAL_CENTER,
        'wrapText'   => true,
    ],
    'borders' => [
        'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']],
    ],
]);

// ── Estilos encabezados multi-producto (verde oscuro) ────────────────────────
if ($numFijos < $totalCols) {
    $sheet->getStyle("{$firstProdLetter}1:{$lastTotalLetter}1")->applyFromArray([
        'fill' => [
            'fillType'   => Fill::FILL_SOLID,
            'startColor' => ['rgb' => '1D6A3A'],
        ],
        'font' => [
            'color' => ['rgb' => 'FFFFFF'],
            'bold'  => true,
            'size'  => 10,
            'name'  => 'Calibri',
        ],
        'alignment' => [
            'horizontal' => Alignment::HORIZONTAL_CENTER,
            'vertical'   => Alignment::VERTICAL_CENTER,
            'wrapText'   => true,
        ],
        'borders' => [
            'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'FFFFFF']],
        ],
    ]);
}

// ── Estilo fila de ejemplo (fondo azul claro) ────────────────────────────────
$sheet->getStyle("A2:{$lastTotalLetter}2")->applyFromArray([
    'fill' => [
        'fillType'   => Fill::FILL_SOLID,
        'startColor' => ['rgb' => 'EBF5FB'],
    ],
    'font' => ['size' => 10, 'name' => 'Calibri'],
    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
    'borders' => [
        'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'BDC3C7']],
    ],
]);

// ── Estilo filas vacías ──────────────────────────────────────────────────────
$sheet->getStyle("A3:{$lastTotalLetter}7")->applyFromArray([
    'font' => ['size' => 10, 'name' => 'Calibri'],
    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
    'borders' => [
        'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D5D8DC']],
    ],
]);

// ── Anchos de columnas ───────────────────────────────────────────────────────
$anchos = [
    1  => 14,  // Núm. Orden
    2  => 13,  // Fecha Ing.
    3  => 22,  // Destinatario
    4  => 16,  // Teléfono
    5  => 45,  // Dirección
    6  => 28,  // Comentario
    7  => 12,  // Zona
    8  => 14,  // Código Postal
    9  => 16,  // País
    10 => 18,  // Depto.
    11 => 18,  // Municipio
    12 => 16,  // Barrio
    13 => 14,  // Entre Calles
    14 => 20,  // Estado
    15 => 13,  // Fecha Ent.
    16 => 10,  // Total
    17 => 10,  // Moneda
    18 => 10,  // Cliente ID
    19 => 12,  // Proveedor ID
    20 => 13,  // Es Combo
    21 => 16,  // País Recolección
    22 => 18,  // Depto. Recolección
    23 => 18,  // Municipio Recolección
    24 => 40,  // Dirección Recolección
    25 => 22,  // Contacto Recolección
    26 => 16,  // Teléfono Recolección
    27 => 25,  // Referencia Recolección
];
foreach ($anchos as $colNum => $width) {
    $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($colNum))->setWidth($width);
}
// Columnas de productos
for ($i = 1; $i <= $MAX_PRODUCTOS; $i++) {
    $prodCol = $numFijos + ($i - 1) * 2 + 1;
    $cantCol = $prodCol + 1;
    $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($prodCol))->setWidth(22);
    $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($cantCol))->setWidth(11);
}

// ── Alturas de filas ─────────────────────────────────────────────────────────
$sheet->getRowDimension(1)->setRowHeight(32);
for ($row = 2; $row <= 7; $row++) {
    $sheet->getRowDimension($row)->setRowHeight(18);
}

// ── Congelar primera fila ────────────────────────────────────────────────────
$sheet->freezePane('A2');

// ── Formato teléfono como texto ──────────────────────────────────────────────
$telLetter = Coordinate::stringFromColumnIndex(4);
$sheet->getStyle("{$telLetter}2:{$telLetter}7")
    ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

// ── Formato fechas ───────────────────────────────────────────────────────────
foreach ([2, 15] as $fecCol) {
    $fecLetter = Coordinate::stringFromColumnIndex($fecCol);
    $sheet->getStyle("{$fecLetter}2:{$fecLetter}7")
        ->getNumberFormat()->setFormatCode('DD/MM/YYYY');
}

// ── Hoja de Catálogos Geográficos ───────────────────────────────────────────
$catSheet = $spreadsheet->createSheet();
$catSheet->setTitle('Catálogos');

$rowCat = 2;
$uniqueDeptos = [];

if ($esClienteMailAmericasSV) {
    $catSheet->getStyle('A1:E1')->applyFromArray([
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D6A3A']],
        'font' => ['color' => ['rgb' => 'FFFFFF'], 'bold' => true, 'size' => 11, 'name' => 'Calibri'],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
    ]);

    $catSheet->setCellValue('A1', 'DEPARTAMENTO');
    $catSheet->setCellValue('B1', 'MUNICIPIO');
    $catSheet->setCellValue('C1', 'CÓDIGO POSTAL');
    $catSheet->setCellValue('D1', 'TIEMPO DE ENTREGA');
    $catSheet->setCellValue('E1', 'PAÍS');

    $catSheet->getColumnDimension('A')->setWidth(24);
    $catSheet->getColumnDimension('B')->setWidth(30);
    $catSheet->getColumnDimension('C')->setWidth(16);
    $catSheet->getColumnDimension('D')->setWidth(20);
    $catSheet->getColumnDimension('E')->setWidth(18);

    foreach ($catalogosGeo as $cg) {
        $dep    = trim((string)($cg['departamento'] ?? ''));
        $mun    = trim((string)($cg['municipio'] ?? $cg['ciudad'] ?? ''));
        $cp     = trim((string)($cg['codigo_postal'] ?? ''));
        $tiempo = trim((string)($cg['tiempo_entrega'] ?? ''));
        $pais   = trim((string)($cg['pais'] ?? 'El Salvador'));

        $catSheet->setCellValue("A{$rowCat}", $dep);
        $catSheet->setCellValue("B{$rowCat}", $mun);
        $catSheet->setCellValueExplicit("C{$rowCat}", $cp, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $catSheet->setCellValue("D{$rowCat}", $tiempo);
        $catSheet->setCellValue("E{$rowCat}", $pais);

        if ($dep !== '' && !in_array($dep, $uniqueDeptos, true)) {
            $uniqueDeptos[] = $dep;
        }
        $rowCat++;
    }

    // Columna G con departamentos únicos para lista desplegable
    $uniqueDeptoCol = 'G';
    $catSheet->getStyle('G1')->applyFromArray([
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
        'font' => ['color' => ['rgb' => 'FFFFFF'], 'bold' => true, 'size' => 11, 'name' => 'Calibri'],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
    ]);
    $catSheet->setCellValue('G1', 'DEPTOS ÚNICOS');
    $catSheet->getColumnDimension('G')->setWidth(25);
} else {
    $catSheet->getStyle('A1:C1')->applyFromArray([
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1D6A3A']],
        'font' => ['color' => ['rgb' => 'FFFFFF'], 'bold' => true, 'size' => 11, 'name' => 'Calibri'],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
    ]);

    $catSheet->setCellValue('A1', 'DEPARTAMENTO');
    $catSheet->setCellValue('B1', 'MUNICIPIO');
    $catSheet->setCellValue('C1', 'PAÍS');

    $catSheet->getColumnDimension('A')->setWidth(25);
    $catSheet->getColumnDimension('B')->setWidth(30);
    $catSheet->getColumnDimension('C')->setWidth(20);

    foreach ($catalogosGeo as $cg) {
        $dep = trim($cg['departamento']);
        $mun = trim($cg['municipio']);
        $pais = trim($cg['pais']);

        $catSheet->setCellValue("A{$rowCat}", $dep);
        $catSheet->setCellValue("B{$rowCat}", $mun);
        $catSheet->setCellValue("C{$rowCat}", $pais);

        if ($dep !== '' && !in_array($dep, $uniqueDeptos, true)) {
            $uniqueDeptos[] = $dep;
        }
        $rowCat++;
    }

    // Columna E con departamentos únicos para lista desplegable
    $uniqueDeptoCol = 'E';
    $catSheet->getStyle('E1')->applyFromArray([
        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
        'font' => ['color' => ['rgb' => 'FFFFFF'], 'bold' => true, 'size' => 11, 'name' => 'Calibri'],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
    ]);
    $catSheet->setCellValue('E1', 'DEPTOS ÚNICOS');
    $catSheet->getColumnDimension('E')->setWidth(25);
}

$rowUD = 2;
foreach ($uniqueDeptos as $ud) {
    $catSheet->setCellValue("{$uniqueDeptoCol}{$rowUD}", $ud);
    $rowUD++;
}

$totalDeptosUnicos = max(2, $rowUD - 1);
$catSheet->freezePane('A2');

// Data Validation en columna J (Depto) de la hoja principal (Pedidos)
$deptoColLetter = Coordinate::stringFromColumnIndex(10); // Columna J
for ($r = 2; $r <= 200; $r++) {
    $validation = $sheet->getCell("{$deptoColLetter}{$r}")->getDataValidation();
    $validation->setType(DataValidation::TYPE_LIST);
    $validation->setErrorStyle(DataValidation::STYLE_INFORMATION);
    $validation->setAllowBlank(true);
    $validation->setShowInputMessage(true);
    $validation->setShowErrorMessage(true);
    $validation->setShowDropDown(true);
    $validation->setErrorTitle('Departamento de Catálogo');
    $validation->setError('Selecciona un departamento de la lista o consulta la pestaña Catálogos.');
    $validation->setFormula1("'Catálogos'!\${$uniqueDeptoCol}\$2:\${$uniqueDeptoCol}\${$totalDeptosUnicos}");
}

// ── Hoja de instrucciones ────────────────────────────────────────────────────
$instrSheet = $spreadsheet->createSheet();
$instrSheet->setTitle('Instrucciones');

$requiereDeptoMuniSV = ($esClienteC807 || $esClienteMailAmericasSV);
$textoDeptoExtra = $esClienteMailAmericasSV
    ? ' Requerido para cobertura MailAmericas El Salvador.'
    : ($esClienteC807 ? ' Requerido para C807.' : '');
$textoNotaCobertura = $esClienteMailAmericasSV
    ? '• Cobertura MailAmericas El Salvador: DEPARTAMENTO y MUNICIPIO son obligatorios. Si dejas Código Postal vacío, el sistema lo asignará automáticamente desde la pestaña "Catálogos" (donde también puedes ver el TIEMPO DE ENTREGA: Next day / 48 horas).'
    : ($esClienteC807
        ? '• Envíos para C807 / El Salvador: DEPARTAMENTO y MUNICIPIO son obligatorios para rutear la entrega.'
        : '• Puedes consultar la pestaña "Catálogos" para verificar departamentos y municipios válidos.');

$instrucciones = [
    ['CAMPO / COLUMNA',        'REQ.',  'DESCRIPCIÓN Y VALORES ACEPTADOS'],
    ['A: numero_orden',        'SÍ',    'ID externo único del pedido (número entero). Ej: 28028424'],
    ['B: fecha_ingreso',       'No',    'Fecha de ingreso en formato DD/MM/YYYY. Ej: 26/05/2025'],
    ['C: destinatario',        'SÍ',    'Nombre completo del destinatario'],
    ['D: telefono',            'SÍ',    $esClienteMailAmericasSV ? 'Teléfono con código de país. Ej: 50371234567' : 'Teléfono con código de país. Ej: 50245173646'],
    ['E: direccion',           'SÍ',    'Dirección completa de entrega'],
    ['F: comentario',          'SÍ',    'Notas de entrega o coordenadas GPS. Ej: 14.302022, -90.799585'],
    ['G: zona',                'No',    'Zona de reparto. Ej: Norte, Sur, Centro'],
    ['H: codigo_postal',       'No',    $esClienteMailAmericasSV ? 'Código postal de 4 dígitos (Ej: 1501). Opcional: se completa automáticamente según Departamento y Municipio de "Catálogos".' : 'Código postal. Ej: GT3155'],
    ['I: pais',                'No',    'País en texto libre. Ej: El Salvador, Guatemala'],
    ['J: departamento',        $requiereDeptoMuniSV ? 'SÍ*' : 'No', 'Departamento de entrega. Usa el desplegable o consulta la pestaña "Catálogos".' . $textoDeptoExtra],
    ['K: municipio',           $requiereDeptoMuniSV ? 'SÍ*' : 'No', 'Municipio de entrega. Debe coincidir con el catálogo en la pestaña "Catálogos".' . $textoDeptoExtra],
    ['L: barrio',              'No',    'Barrio o colonia en texto libre'],
    ['M: entre_calles',        'No',    'Referencia de calles cruzadas'],
    ['N: estado',              'No',    'Nombre del estado del pedido. Ej: En ruta o proceso, Pendiente'],
    ['O: fecha_entrega',       'No',    'Fecha de entrega prometida en formato DD/MM/YYYY'],
    ['P: precio_total_local',  'SÍ',    $esClienteMailAmericasSV ? 'Precio total en moneda local (número mayor a 0). Ej: 25' : 'Precio total en moneda local (número mayor a 0). Ej: 870'],
    ['Q: moneda',              'No',    'Código de moneda. Ej: USD, GTQ'],
    ['R: cliente',             'SÍ',    'ID numérico del cliente dueño del pedido (pre-rellenado en la plantilla)'],
    ['S: id_proveedor',        'SÍ',    'ID numérico del proveedor de mensajería'],
    ['T: es_combo',            'SÍ',    '1 = combo / multi-producto  |  0 = estándar (un solo producto)'],
    ['U: pais_recoleccion',         'No',    'País origen de recolección (opcional; si se omite, pedido sin recolección)'],
    ['V: departamento_recoleccion', 'No*',   'Departamento de recolección (obligatorio si se especifica recolección)'],
    ['W: municipio_recoleccion',    'No*',   'Municipio de recolección (obligatorio si se especifica recolección)'],
    ['X: direccion_recoleccion',    'No*',   'Dirección completa de recolección (obligatoria si se especifica recolección)'],
    ['Y: contacto_recoleccion',     'No',    'Persona o negocio que entrega el paquete en recolección'],
    ['Z: telefono_recoleccion',     'No',    'Teléfono del punto de recolección'],
    ['AA: referencia_recoleccion',  'No',    'Referencia o indicaciones del punto de recolección'],
    ['AB-AC: Producto 1 / Cantidad 1', 'SÍ*', 'Nombre exacto del producto + cantidad. El producto DEBE existir en el sistema.'],
    ['AD-AE: Producto 2 / Cantidad 2', 'No',  'Segundo producto (opcional). Dejar vacío si no aplica.'],
    ['AF-AG: Producto 3 / Cantidad 3', 'No',  'Tercer producto (opcional).'],
    ['AH-AI: Producto 4 / Cantidad 4', 'No',  'Cuarto producto (opcional).'],
    ['AJ-AK: Producto 5 / Cantidad 5', 'No',  'Quinto producto (opcional).'],
    ['', '', ''],
    ['⚠️ NOTAS IMPORTANTES', '', ''],
    ['', '', $textoNotaCobertura],
    ['', '', '• Consulta la pestaña "Catálogos" para copiar los nombres exactos de departamentos y municipios.'],
    ['', '', '• Recolección (Origen): es 100% opcional. Si se llena cualquier campo de recolección, país, departamento, municipio y dirección son obligatorios.'],
    ['', '', '• Los productos deben existir previamente en el sistema.'],
    ['', '', '• Si el nombre del producto no coincide exactamente → fila RECHAZADA.'],
    ['', '', '• Para 1 solo producto: es_combo=0, usar solo Producto 1 / Cantidad 1.'],
    ['', '', '• Para combos/multi: es_combo=1, llenar Producto 1, Producto 2, etc.'],
    ['', '', '• Usa "Vista Previa" antes de importar para detectar errores y advertencias fila por fila.'],
];

// Encabezado instrucciones
$instrSheet->getStyle('A1:C1')->applyFromArray([
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
    'font' => ['color' => ['rgb' => 'FFFFFF'], 'bold' => true, 'size' => 11, 'name' => 'Calibri'],
    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
]);

foreach ($instrucciones as $rowIdx => $row) {
    $instrSheet->getCell('A' . ($rowIdx + 1))->setValue($row[0]);
    $instrSheet->getCell('B' . ($rowIdx + 1))->setValue($row[1]);
    $instrSheet->getCell('C' . ($rowIdx + 1))->setValue($row[2]);
}

// Color columna REQ.
for ($r = 2; $r <= count($instrucciones); $r++) {
    $val = $instrSheet->getCell('B' . $r)->getValue();
    if ($val === 'SÍ' || $val === 'SÍ*' || $val === 'No*') {
        $instrSheet->getStyle('B' . $r)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'C0392B']],
        ]);
    } elseif ($val === 'No') {
        $instrSheet->getStyle('B' . $r)->applyFromArray([
            'font' => ['color' => ['rgb' => '2E86C1']],
        ]);
    }
}

// Fila de notas
$notaRow = 36; // fila de "NOTAS IMPORTANTES"
$instrSheet->getStyle("A{$notaRow}")->applyFromArray([
    'font' => ['bold' => true, 'color' => ['rgb' => '873600'], 'size' => 11],
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FDEBD0']],
]);

$instrSheet->getColumnDimension('A')->setWidth(30);
$instrSheet->getColumnDimension('B')->setWidth(8);
$instrSheet->getColumnDimension('C')->setWidth(80);
$instrSheet->getStyle('C1:C' . count($instrucciones))->getAlignment()->setWrapText(true);
$instrSheet->freezePane('A2');

// ── Activar hoja principal ────────────────────────────────────────────────────
$spreadsheet->setActiveSheetIndex(0);

// ── Propiedades del documento ─────────────────────────────────────────────────
$spreadsheet->getProperties()
    ->setCreator('PaqueteriaCZ')
    ->setTitle('Plantilla Importación Pedidos')
    ->setDescription('Plantilla multi-producto para importación masiva de pedidos')
    ->setKeywords('pedidos importacion xlsx plantilla');

// ── Enviar como descarga ──────────────────────────────────────────────────────
if (ob_get_length()) ob_clean();

$filename = 'plantilla_pedidos_' . date('Ymd') . '.xlsx';
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');
header('Pragma: public');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;

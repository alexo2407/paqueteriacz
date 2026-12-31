<?php

class LogisticaController {

    /*
     * Dashboard del Cliente Logística
     */
    public function dashboard() {
        require_once "modelo/logistica.php";
        require_once "modelo/pedido.php";
        require_once __DIR__ . '/../utils/permissions.php';
        
        $userId = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        
        // IMPORTANTE: isCliente() verifica ROL_CLIENTE (ID 5) que en BD se llama "Proveedor"
        $isProveedor = isCliente();
        
        // Paginación — tab "En Proceso"
        $page    = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $perPage = 20;
        $offset  = ($page - 1) * $perPage;

        // Paginación — tab "Historial Completo" (parámetro page_h para no conflictuar)
        $pageH      = isset($_GET['page_h']) && is_numeric($_GET['page_h']) ? max(1, (int)$_GET['page_h']) : 1;
        $perPageH   = 20;
        $offsetH    = ($pageH - 1) * $perPageH;

        // Filtros — todos los parámetros GET sanitizados
        // Tab "En Proceso": SIN default de fecha → muestra TODOS los pedidos activos
        // (sin importar mes de ingreso; el filtro de estados 1, 2 y 4 ya los acota)
        $fechaDesde = isset($_GET['fecha_desde']) && $_GET['fecha_desde'] !== ''
            ? $_GET['fecha_desde']
            : '';
        $fechaHasta = isset($_GET['fecha_hasta']) && $_GET['fecha_hasta'] !== ''
            ? $_GET['fecha_hasta']
            : '';
        $search    = trim($_GET['search']    ?? '');
        $idCliente = isset($_GET['id_cliente']) && is_numeric($_GET['id_cliente']) ? (int)$_GET['id_cliente'] : 0;
        $idEstado  = isset($_GET['id_estado'])  && is_numeric($_GET['id_estado'])  ? (int)$_GET['id_estado']  : 0;

        $filtros = [
            'fecha_desde' => $fechaDesde,
            'fecha_hasta' => $fechaHasta,
            'search'      => $search,
            'id_cliente'  => $idCliente,
            'id_estado'   => $idEstado,
        ];
        // Tab "Historial Completo": defaults al 1° del mes actual hasta hoy
        $filtrosHistorial = [
            'fecha_desde' => isset($_GET['fecha_desde']) && $_GET['fecha_desde'] !== '' ? $_GET['fecha_desde'] : date('Y-m-01'),
            'fecha_hasta' => isset($_GET['fecha_hasta']) && $_GET['fecha_hasta'] !== '' ? $_GET['fecha_hasta'] : date('Y-m-d'),
            'search'      => $search,
            'id_cliente'  => $idCliente,
            'id_estado'   => $idEstado,
        ];

        // 1. Notificaciones
        $notificaciones = LogisticaModel::obtenerNotificacionesCliente($userId, 10, $isProveedor);
        
        // 2. Pedidos activos paginados (tab "En Proceso" — excluye estados finales)
        $historial    = LogisticaModel::obtenerHistorialCliente($userId, $filtros, $isProveedor, $perPage, $offset, true);
        $totalPedidos = LogisticaModel::contarPedidos($userId, $filtros, $isProveedor, true);
        $totalPages   = max(1, ceil($totalPedidos / $perPage));

        // 3. Historial completo: TODOS los estados, con paginación independiente
        $historialCompleto     = LogisticaModel::obtenerHistorialCliente($userId, $filtrosHistorial, $isProveedor, $perPageH, $offsetH, false);
        $totalHistorial        = LogisticaModel::contarPedidos($userId, $filtrosHistorial, $isProveedor, false);
        $totalPagesH           = max(1, ceil($totalHistorial / $perPageH));

        // 4. Datos para dropdowns
        $estados  = LogisticaModel::obtenerEstados();
        $clientes = LogisticaModel::obtenerClientesDelProveedor($userId, $isProveedor);

        // 5. BI: Efectividad de proveedores de mensajería (filtrado por este cliente)
        // NOTA: $isProveedor = isCliente() tiene naming legacy confuso.
        // isCliente() devuelve TRUE para ROL_CLIENTE (NutraTrade = quien crea pedidos = id_cliente en pedidos)
        // isCliente() devuelve FALSE para ROL_PROVEEDOR (quien distribuye = id_proveedor en pedidos)
        // Para el BI de proveedores mensajería:
        //   - Si el usuario es ROL_CLIENTE ($isProveedor=true): filtrar por id_cliente = $userId
        //   - Si el usuario es ROL_PROVEEDOR ($isProveedor=false): no aplica filtro de cliente en BI
        $clienteIdParaBI = $isProveedor ? (int)$userId : null;
        $fechaBIDesde    = date('Y-m-01');
        $fechaBIHasta    = date('Y-m-t');
        $proveedoresMensajeriaBI = [];
        if ($clienteIdParaBI) {
            require_once 'modelo/pedido.php';
            $proveedoresMensajeriaBI = PedidosModel::obtenerProveedoresMensajeriaBI(
                $fechaBIDesde,
                $fechaBIHasta,
                $clienteIdParaBI
            );
        }

        // Filtros tab "Liquidados"
        $liqDesde   = isset($_GET['liq_desde']) && $_GET['liq_desde'] !== '' ? $_GET['liq_desde'] : date('Y-m-01');
        $liqHasta   = isset($_GET['liq_hasta']) && $_GET['liq_hasta'] !== '' ? $_GET['liq_hasta'] : date('Y-m-t');
        $liqSearch  = trim($_GET['liq_search'] ?? '');
        $filtrosLiq = [
            'liq_desde'  => $liqDesde,
            'liq_hasta'  => $liqHasta,
            'search'     => $liqSearch,
            'id_cliente' => $idCliente,
        ];

        $liquidadosData = LogisticaModel::obtenerLiquidados($userId, $isProveedor, $filtrosLiq, 200, 0);

        return [
            'notificaciones'         => $notificaciones,
            'historial'              => $historial,
            'historialCompleto'      => $historialCompleto,
            'estados'                => $estados,
            'clientes'               => $clientes,
            'filtros'                => $filtros,
            'filtrosHistorial'       => $filtrosHistorial,
            'filtrosLiq'             => $filtrosLiq,
            'liquidados'             => $liquidadosData['rows'],
            'liquidadosTotal'        => $liquidadosData['total'],
            'liquidadosSuma'         => $liquidadosData['suma'],
            'proveedoresMensajeriaBI' => $proveedoresMensajeriaBI,
            'pagination'             => [
                'current_page' => $page,
                'per_page'     => $perPage,
                'total'        => $totalPedidos,
                'total_pages'  => $totalPages,
            ],
            'paginationH'            => [
                'current_page' => $pageH,
                'per_page'     => $perPageH,
                'total'        => $totalHistorial,
                'total_pages'  => $totalPagesH,
            ],
        ];

    }

    /*
     * Exportar pedidos a Excel con los mismos filtros del dashboard
     */
    public function exportarExcel() {
        require_once "modelo/logistica.php";
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../vendor/autoload.php';
        require_once __DIR__ . '/../helpers/helpers.php';

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        // Sanitizar filtros
        $tab = $_GET['tab'] ?? 'all';
        $soloActivos = ($tab === 'pedidos'); // Tab "En Proceso" → estados 1, 2 y 4 (En bodega, En ruta, Reprogramado)

        $filtros = [
            'fecha_desde' => $_GET['fecha_desde'] ?? '',
            'fecha_hasta' => $_GET['fecha_hasta'] ?? '',
            'search'      => $_GET['search'] ?? '',
            'id_cliente'  => isset($_GET['id_cliente']) && is_numeric($_GET['id_cliente']) ? (int)$_GET['id_cliente'] : 0,
            // Tab "En Proceso": respetar id_estado del GET (afecta estados 1, 2 y 4 según el IN del modelo)
            'id_estado'   => isset($_GET['id_estado']) && is_numeric($_GET['id_estado']) ? (int)$_GET['id_estado'] : 0,
        ];

        // Obtener TODOS los pedidos (sin paginación) - límite de seguridad 10 000
        $pedidos = LogisticaModel::obtenerHistorialCliente($userId, $filtros, $isProveedor, 10001, 0, $soloActivos);

        if (count($pedidos) > 10000) {
            // Excede límite seguro — mostrar mensaje
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'El resultado excede 10,000 filas. Aplica más filtros para reducir el rango.']);
            exit;
        }

        // Crear spreadsheet
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Pedidos');

        // Obtener productos detallados (array estructurado) para columnas dinámicas
        $pedidoIds = array_column($pedidos, 'id');
        $productosPorPedidoDetalle = LogisticaModel::obtenerProductosPorPedidosDetallado(array_map('intval', $pedidoIds));

        // Máximo de productos en cualquier pedido del lote
        $maxProductos = 1;
        foreach ($productosPorPedidoDetalle as $prods) {
            if (count($prods) > $maxProductos) $maxProductos = count($prods);
        }

        // Encabezados fijos A–Y
        $headersFixed = [
            'A1' => 'Núm. Orden',
            'B1' => 'Fecha Ingreso',
            'C1' => 'Destinatario',
            'D1' => 'Teléfono',
            'E1' => 'Dirección',
            'F1' => 'Comentario',
            'G1' => 'Zona',
            'H1' => 'Código Postal',
            'I1' => 'País',
            'J1' => 'Departamento',
            'K1' => 'Municipio',
            'L1' => 'Barrio',
            'M1' => 'CP (texto libre)',
            'N1' => 'Depto. (texto libre)',
            'O1' => 'Municipio (texto libre)',
            'P1' => 'Barrio (texto libre)',
            'Q1' => 'Entre Calles',
            'R1' => 'Estado',
            'S1' => 'Fecha Entrega / Reprogramación',
            'T1' => 'Fecha Liquidación',
            'U1' => 'Total',
            'V1' => 'Moneda',
            'W1' => 'Cliente',
            'X1' => 'Proveedor',
            'Y1' => 'Courier Service',
        ];

        $boldStyle = [
            'font' => ['bold' => true],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9E1F2']],
        ];
        $boldStyleProd = [
            'font' => ['bold' => true],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2EFDA']],
        ];

        // Escribir encabezados fijos
        foreach ($headersFixed as $cell => $label) {
            $sheet->setCellValue($cell, $label);
            $sheet->getStyle($cell)->applyFromArray($boldStyle);
        }

        // Encabezados dinámicos de productos a partir de columna Z (índice 26)
        // Y reservada para Courier Service; M–Q para campos opcionales de dirección especial
        $colInicioProd = 26; // Z = 26 en PhpSpreadsheet (A=1)
        for ($i = 0; $i < $maxProductos; $i++) {
            $num         = $i + 1;
            $colNombre   = $colInicioProd + ($i * 2);
            $colCantidad = $colInicioProd + ($i * 2) + 1;
            $cellN = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colNombre)   . '1';
            $cellC = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colCantidad) . '1';
            $sheet->setCellValue($cellN, "Producto {$num}");
            $sheet->setCellValue($cellC, "Cantidad {$num}");
            $sheet->getStyle($cellN)->applyFromArray($boldStyleProd);
            $sheet->getStyle($cellC)->applyFromArray($boldStyleProd);
        }

        // Preparar conexión y query para fallback de CP (solo se usa si datos directos faltan)
        require_once __DIR__ . '/../services/AddressService.php';
        $dbExcel = (new Conexion())->conectar();
        $cpSql = "
            SELECT d.nombre AS nom_depto,
                   mu.nombre AS nom_muni,
                   b.nombre AS nom_barrio
            FROM codigos_postales cp
            LEFT JOIN departamentos d  ON d.id  = cp.id_departamento
            LEFT JOIN municipios    mu ON mu.id = cp.id_municipio
            LEFT JOIN barrios       b  ON b.id  = cp.id_barrio
            WHERE cp.codigo_postal = :cp
              AND cp.id_departamento IS NOT NULL
            LIMIT 1
        ";

        // Estilo para datos inferidos por fallback: fondo amarillo suave
        $styleInferido = [
            'fill' => [
                'fillType'   => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'FFF2CC'],
            ],
        ];

        // Datos
        $fila = 2;
        foreach ($pedidos as $p) {
            $fechaFmt     = localDate($p['fecha_ingreso'] ?? null, 'd/m/Y', '');
            $fechaEntrega = localDate($p['fecha_entrega'] ?? null, 'd/m/Y', '');
            $fechaLiq     = localDate($p['fecha_liquidacion'] ?? null, 'd/m/Y', '');

            // El modelo ya resuelve depto/muni via COALESCE(FK, cp_hom) en SQL.
            // Solo queda como fallback PHP el caso residual: CP sin prefijo de país.
            $nomPais      = $p['nombre_pais']         ?? '';
            $nomDepto     = $p['nombre_departamento'] ?? '';
            $nomMuni      = $p['nombre_municipio']    ?? '';
            $nomBarrio    = $p['nombre_barrio']       ?? '';
            $cpDisplay    = $p['codigo_postal']       ?? '';
            $deptoInferid = false;
            $muniInferido = false;

            // Fallback país: si id_pais no está seteado, inferir desde id_moneda
            if (!$nomPais && !empty($p['id_moneda'])) {
                try {
                    $stPais = $dbExcel->prepare("SELECT nombre FROM paises WHERE id_moneda_local = :m LIMIT 1");
                    $stPais->execute([':m' => (int)$p['id_moneda']]);
                    $nomPais = $stPais->fetchColumn() ?: '';
                } catch (Exception $e) { /* silently continue */ }
            }

            // Campos opcionales de dirección especial (para columnas T–X)
            $locationField   = trim($p['Location']          ?? '');
            $betweenStrField = trim($p['betweenStreets']     ?? '');
            $deptNameField   = trim($p['departmentName']     ?? '');
            $muniNameField   = trim($p['municipalitiesName'] ?? '');
            $postalCodeField = trim($p['postalCode']         ?? '');

            // Fallback PHP (CP homologación): solo se ejecuta si el SQL no resolvió depto/muni.
            // Nivel 0: búsqueda exacta con el CP tal como viene → dato confirmado, sin (*)
            // Nivel 1: agrega prefijo del país (CP transformado) → dato inferido, con (*)
            if ((!$nomDepto || !$nomMuni || !$nomBarrio) && !empty($p['codigo_postal'])) {
                try {
                    $cpBruto = strtoupper(trim($p['codigo_postal']));

                    // Nivel 0: búsqueda exacta — si lo encuentra, dato es confirmado (sin *)
                    $st = $dbExcel->prepare($cpSql);
                    $st->execute([':cp' => $cpBruto]);
                    $cpRow = $st->fetch(PDO::FETCH_ASSOC);
                    if ($cpRow) {
                        if (!$nomDepto  && !empty($cpRow['nom_depto']))  $nomDepto  = $cpRow['nom_depto'];
                        if (!$nomMuni   && !empty($cpRow['nom_muni']))   $nomMuni   = $cpRow['nom_muni'];
                        if (!$nomBarrio && !empty($cpRow['nom_barrio'])) $nomBarrio = $cpRow['nom_barrio'];
                    }

                    // Nivel 1: agrega prefijo del país (ej. "10110" → "CR10110")
                    // Solo si aún faltan datos y el CP no tenía ya el prefijo
                    $idPaisEfectivo = null;
                    if ((!$nomDepto || !$nomMuni || !$nomBarrio)) {
                        if (!empty($p['id_pais'])) {
                            $idPaisEfectivo = (int)$p['id_pais'];
                        } elseif (!empty($p['id_moneda'])) {
                            $stP = $dbExcel->prepare("SELECT id FROM paises WHERE id_moneda_local = :m LIMIT 1");
                            $stP->execute([':m' => (int)$p['id_moneda']]);
                            $idPaisEfectivo = (int)($stP->fetchColumn() ?: 0) ?: null;
                        }
                        if ($idPaisEfectivo) {
                            require_once __DIR__ . '/../services/AddressService.php';
                            $cpConPrefijo = AddressService::normalizarCP($p['codigo_postal'], $idPaisEfectivo);
                            if ($cpConPrefijo !== $cpBruto) {
                                $st = $dbExcel->prepare($cpSql);
                                $st->execute([':cp' => $cpConPrefijo]);
                                $cpRow = $st->fetch(PDO::FETCH_ASSOC);
                                if ($cpRow) {
                                    if (!$nomDepto && !empty($cpRow['nom_depto'])) {
                                        $nomDepto     = $cpRow['nom_depto'] . ' (*)';  // CP transformado → inferido
                                        $deptoInferid = true;
                                    }
                                    if (!$nomMuni && !empty($cpRow['nom_muni'])) {
                                        $nomMuni      = $cpRow['nom_muni'] . ' (*)';
                                        $muniInferido = true;
                                    }
                                    if (!$nomBarrio && !empty($cpRow['nom_barrio'])) {
                                        $nomBarrio = $cpRow['nom_barrio'] . ' (*)';
                                    }
                                    $cpDisplay = $cpConPrefijo;
                                }
                            }
                        }
                    }

                    // Nivel 2: ceros a la izquierda (ej. "574" → "0574")
                    if ((!$nomDepto || !$nomMuni || !$nomBarrio) && ctype_digit($cpBruto)) {
                        $cpPadded = str_pad($cpBruto, 4, '0', STR_PAD_LEFT);
                        if ($cpPadded !== $cpBruto) {
                            $st = $dbExcel->prepare($cpSql);
                            $st->execute([':cp' => $cpPadded]);
                            $cpRow = $st->fetch(PDO::FETCH_ASSOC);
                            if ($cpRow) {
                                if (!$nomDepto && !empty($cpRow['nom_depto'])) {
                                    $nomDepto     = $cpRow['nom_depto'] . ' (*)';
                                    $deptoInferid = true;
                                }
                                if (!$nomMuni && !empty($cpRow['nom_muni'])) {
                                    $nomMuni      = $cpRow['nom_muni'] . ' (*)';
                                    $muniInferido = true;
                                }
                                if (!$nomBarrio && !empty($cpRow['nom_barrio'])) {
                                    $nomBarrio = $cpRow['nom_barrio'] . ' (*)';
                                }
                                $cpDisplay = $cpPadded;
                            }
                        }
                    }

                    // Nivel 3: prefijo + ceros a la izquierda (ej. "574" → "GT0574")
                    if ((!$nomDepto || !$nomMuni || !$nomBarrio) && ctype_digit($cpBruto) && $idPaisEfectivo) {
                        $cpPadPrefijo = AddressService::normalizarCP(str_pad($cpBruto, 4, '0', STR_PAD_LEFT), $idPaisEfectivo);
                        if ($cpPadPrefijo !== $cpBruto) {
                            $st = $dbExcel->prepare($cpSql);
                            $st->execute([':cp' => $cpPadPrefijo]);
                            $cpRow = $st->fetch(PDO::FETCH_ASSOC);
                            if ($cpRow) {
                                if (!$nomDepto && !empty($cpRow['nom_depto'])) {
                                    $nomDepto     = $cpRow['nom_depto'] . ' (*)';
                                    $deptoInferid = true;
                                }
                                if (!$nomMuni && !empty($cpRow['nom_muni'])) {
                                    $nomMuni      = $cpRow['nom_muni'] . ' (*)';
                                    $muniInferido = true;
                                }
                                if (!$nomBarrio && !empty($cpRow['nom_barrio'])) {
                                    $nomBarrio = $cpRow['nom_barrio'] . ' (*)';
                                }
                                $cpDisplay = $cpPadPrefijo;
                            }
                        }
                    }
                } catch (Exception $e) {
                    // silently continue
                }
            }

            $sheet->setCellValue("A{$fila}", $p['numero_orden']        ?? '');
            $sheet->setCellValue("B{$fila}", $fechaFmt);
            $sheet->setCellValue("C{$fila}", $p['destinatario']        ?? '');
            $sheet->setCellValue("D{$fila}", $p['telefono']            ?? '');
            $sheet->setCellValue("E{$fila}", $p['direccion']           ?? '');
            $sheet->setCellValue("F{$fila}", $p['comentario']          ?? '');
            $sheet->setCellValue("G{$fila}", $p['zona']                ?? '');
            $sheet->setCellValue("H{$fila}", $cpDisplay);
            $sheet->setCellValue("I{$fila}", $nomPais);
            $sheet->setCellValue("J{$fila}", $nomDepto);
            $sheet->setCellValue("K{$fila}", $nomMuni);
            $sheet->setCellValue("L{$fila}", $nomBarrio);
            // Campos opcionales de dirección especial (M–Q): CP, jerarquía geográfica
            $sheet->setCellValue("M{$fila}", $postalCodeField);
            $sheet->setCellValue("N{$fila}", $deptNameField);
            $sheet->setCellValue("O{$fila}", $muniNameField);
            $sheet->setCellValue("P{$fila}", $locationField);
            $sheet->setCellValue("Q{$fila}", $betweenStrField);
            // Resto de datos del pedido (R–X)
            $sheet->setCellValue("R{$fila}", $p['estado']              ?? '');
            $sheet->setCellValue("S{$fila}", $fechaEntrega);
            $sheet->setCellValue("T{$fila}", $fechaLiq);
            $sheet->setCellValue("U{$fila}", $p['precio_total_local']  ?? 0);
            $sheet->setCellValue("V{$fila}", $p['moneda']              ?? '');
            $sheet->setCellValue("W{$fila}", $p['nombre_cliente']      ?? '');
            $sheet->setCellValue("X{$fila}", $p['nombre_proveedor']    ?? '');
            $sheet->setCellValue("Y{$fila}", $p['courier_service']     ?? '');

            // Pintar de amarillo las celdas con valores inferidos por fallback
            if ($deptoInferid) $sheet->getStyle("J{$fila}")->applyFromArray($styleInferido);
            if ($muniInferido) $sheet->getStyle("K{$fila}")->applyFromArray($styleInferido);

            // Columnas dinámicas de productos
            $prodsDelPedido = $productosPorPedidoDetalle[(int)$p['id']] ?? [];
            for ($i = 0; $i < $maxProductos; $i++) {
                $colN = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colInicioProd + ($i * 2));
                $colC = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colInicioProd + ($i * 2) + 1);
                $sheet->setCellValue("{$colN}{$fila}", isset($prodsDelPedido[$i]) ? $prodsDelPedido[$i]['nombre']   : '');
                $sheet->setCellValue("{$colC}{$fila}", isset($prodsDelPedido[$i]) ? $prodsDelPedido[$i]['cantidad'] : '');
            }

            $fila++;
        }

        // Auto-size todas las columnas (fijas + dinámicas)
        $lastColIdx = $colInicioProd + ($maxProductos * 2) - 1;
        $lastCol    = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($lastColIdx);
        foreach (range('A', $lastCol) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Limitar ancho de columnas de texto largo
        $sheet->getColumnDimension('E')->setAutoSize(false)->setWidth(45); // Dirección
        $sheet->getColumnDimension('F')->setAutoSize(false)->setWidth(45); // Comentario
        $sheet->getColumnDimension('M')->setAutoSize(false)->setWidth(20); // CP libre
        $sheet->getColumnDimension('N')->setAutoSize(false)->setWidth(30); // Depto. libre
        $sheet->getColumnDimension('O')->setAutoSize(false)->setWidth(30); // Municipio libre
        $sheet->getColumnDimension('P')->setAutoSize(false)->setWidth(40); // Barrio libre
        $sheet->getColumnDimension('Q')->setAutoSize(false)->setWidth(40); // Entre Calles

        // Nombre del archivo
        $timestamp = date('Ymd_Hi');
        $filename  = "pedidos_{$timestamp}.xlsx";

        // Headers HTTP para descarga
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename=\"{$filename}\"");
        header('Cache-Control: max-age=0');

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    /*
     * Obtener datos de un pedido para ver detalle (Cliente Logística)
     */
    public function obtenerDatosPedido($id) {
        require_once "modelo/logistica.php";
        require_once __DIR__ . '/../utils/permissions.php';
        
        $userId = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $id     = (int)$id;
        $isProveedor = isCliente();

        require_once "modelo/pedido.php";
        $pedido = PedidosModel::obtenerPedidoPorId($id);

        if (!$pedido) return null;
        
        $hasAccess = isSuperAdmin() || ($isProveedor
            ? ($pedido['id_proveedor'] == $userId)
            : ($pedido['id_cliente']   == $userId));
        
        if (!$hasAccess) return null;

        $historialCambios = LogisticaModel::obtenerHistorialCambiosPedido($id);
        $estados          = LogisticaModel::obtenerEstados();

        return [
            'pedido'   => $pedido,
            'historial' => array_reverse($historialCambios),
            'estados'  => $estados,
        ];
    }

    /*
     * Cambiar estado de un pedido (Cliente Logística)
     */
    public function cambiarEstado($id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ' . RUTA_URL . 'logistica/dashboard');
            exit;
        }

        require_once "modelo/logistica.php";
        require_once "modelo/pedido.php";
        require_once __DIR__ . '/../utils/session.php';
        require_once __DIR__ . '/../utils/permissions.php';

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $id          = (int)$id;
        $isProveedor = isCliente();
        $isAdmin     = isSuperAdmin();

        $pedido = PedidosModel::obtenerPedidoPorId($id);
        if (!$pedido) {
            header('Location: ' . RUTA_URL . 'logistica/dashboard');
            exit;
        }
        
        $hasAccess = $isAdmin || ($isProveedor
            ? ($pedido['id_proveedor'] == $userId)
            : ($pedido['id_cliente']   == $userId));
        
        if (!$hasAccess) {
            header('Location: ' . RUTA_URL . 'logistica/dashboard');
            exit;
        }

        $nuevoEstado      = $_POST['estado']             ?? '';
        $observaciones    = $_POST['observaciones']      ?? '';
        $fechaEntrega     = $_POST['fecha_entrega']      ?? null;
        $fechaLiquidacion = $_POST['fecha_liquidacion']  ?? null;

        $isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
        $idEstadoNuevo = !empty($nuevoEstado) ? LogisticaModel::obtenerIdEstadoPorNombre($nuevoEstado) : null;

        if ($idEstadoNuevo && !canTransitionFromDeliveredState((int)($pedido['id_estado'] ?? 0), (int)$idEstadoNuevo)) {
            $msgBloqueo = getDeliveredStateAdminOnlyMessage();
            if ($isAjax) {
                if (ob_get_length()) ob_clean();
                header('Content-Type: application/json', true, 403);
                echo json_encode([
                    'success' => false,
                    'message' => $msgBloqueo,
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            set_flash('error', $msgBloqueo);
            if (isset($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], 'dashboard') !== false) {
                header('Location: ' . RUTA_URL . 'logistica/dashboard');
            } else {
                header('Location: ' . RUTA_URL . 'logistica/ver/' . $id);
            }
            exit;
        }

        $success = false;
        if (!empty($nuevoEstado)) {
            $success = LogisticaModel::actualizarEstado($id, $nuevoEstado, $observaciones, $userId, $fechaEntrega, $fechaLiquidacion);
        }

        if ($isAjax) {
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success' => $success,
                'message' => $success ? 'Estado actualizado correctamente' : 'Error al actualizar el estado',
            ]);
            exit;
        }

        if (isset($_SERVER['HTTP_REFERER']) && strpos($_SERVER['HTTP_REFERER'], 'dashboard') !== false) {
             header('Location: ' . RUTA_URL . 'logistica/dashboard?msg=actualizado');
        } else {
             header('Location: ' . RUTA_URL . 'logistica/ver/' . $id);
        }
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Bulk update — preview
    // ─────────────────────────────────────────────────────────────────────────

    public function bulkPreview(): void
    {
        ob_start();
        header('Content-Type: application/json');

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente(); // ROL_CLIENTE = proveedor logístico

        // Solo Cliente (proveedor) o Admin
        if (!$isProveedor && !isSuperAdmin()) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Sin permiso para esta operación.']);
            exit;
        }

        if (empty($_FILES['archivo']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'No se recibió ningún archivo.']);
            exit;
        }

        require_once __DIR__ . '/../utils/BulkParser.php';
        require_once __DIR__ . '/../modelo/logistica.php';

        try {
            $parsed = BulkParser::parseFile($_FILES['archivo']);
        } catch (RuntimeException $e) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            exit;
        }

        // Validar encabezados
        $headerError = BulkParser::validateHeaders($parsed['headers']);
        if ($headerError) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => $headerError]);
            exit;
        }

        if (empty($parsed['rows'])) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'El archivo no contiene filas de datos.']);
            exit;
        }

        $preview = LogisticaModel::bulkPreview($parsed['rows'], $userId, $isProveedor, isSuperAdmin());

        // Guardar las filas validadas en sesión para el commit
        $jobId = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
        $_SESSION['bulk_job_' . $jobId] = [
            'rows'    => $preview['rows_validadas'],
            'user_id' => $userId,
            'archivo' => $_FILES['archivo']['name'] ?? 'bulk',
            'ts'      => time(),
        ];

        ob_clean();
        echo json_encode([
            'ok'           => true,
            'job_id'       => $jobId,
            'summary'      => $preview['summary'],
            'errores'      => $preview['errores'],
            'advertencias' => $preview['advertencias'],
            'preview_rows' => array_slice($preview['rows_validadas'], 0, 30),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Bulk update — commit
    // ─────────────────────────────────────────────────────────────────────────

    public function bulkCommit(): void
    {
        ob_start();
        header('Content-Type: application/json');

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        if (!$isProveedor && !isSuperAdmin()) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Sin permiso para esta operación.']);
            exit;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $jobId = trim($input['job_id'] ?? '');

        if (empty($jobId) || !isset($_SESSION['bulk_job_' . $jobId])) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no encontrado o expirado. Suba el archivo nuevamente.']);
            exit;
        }

        $job  = $_SESSION['bulk_job_' . $jobId];

        // Expirar job tras 30 minutos
        if (time() - ($job['ts'] ?? 0) > 1800) {
            unset($_SESSION['bulk_job_' . $jobId]);
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'La sesión expiró. Suba el archivo nuevamente.']);
            exit;
        }

        // Verificar que el job pertenece al usuario actual
        if ((int)($job['user_id'] ?? 0) !== (int)$userId) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no válido para este usuario.']);
            exit;
        }

        require_once __DIR__ . '/../modelo/logistica.php';

        $result = LogisticaModel::bulkCommit($job['rows'], $userId, $job['archivo'] ?? 'bulk', isSuperAdmin());

        // Limpiar sesión
        unset($_SESSION['bulk_job_' . $jobId]);

        ob_clean();
        echo json_encode([
            'ok'      => true,
            'summary' => $result,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Bulk Informativo — Preview
    // ─────────────────────────────────────────────────────────────────────────

    public function bulkInformativoPreview(): void
    {
        ob_start();
        header('Content-Type: application/json');

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        if (!$isProveedor && !isProveedor() && !isSuperAdmin()) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Sin permiso para esta operación.']);
            exit;
        }

        if (empty($_FILES['archivo']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'No se recibió ningún archivo o hubo un error al subirlo.']);
            exit;
        }

        require_once __DIR__ . '/../utils/BulkParser.php';
        require_once __DIR__ . '/../modelo/logistica.php';

        try {
            $parsed = BulkParser::parseFile($_FILES['archivo']);
        } catch (RuntimeException $e) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            exit;
        }

        $headerError = BulkParser::validateHeadersInformativo($parsed['headers']);
        if ($headerError) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => $headerError]);
            exit;
        }

        if (empty($parsed['rows'])) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'El archivo no contiene filas de datos.']);
            exit;
        }

        $normalizedRows = BulkParser::normalizeInformativoRows($parsed['rows']);
        $preview = LogisticaModel::bulkInformativoPreview($normalizedRows, $userId, $isProveedor);

        // Guardar job en sesión
        $jobId = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );

        $_SESSION['bulk_info_job_' . $jobId] = [
            'rows'    => $preview['rows_validadas'],
            'user_id' => $userId,
            'archivo' => $_FILES['archivo']['name'] ?? 'bulk_info',
            'ts'      => time(),
        ];

        ob_clean();
        echo json_encode([
            'ok'           => true,
            'job_id'       => $jobId,
            'summary'      => $preview['summary'],
            'errores'      => $preview['errores'],
            'advertencias' => $preview['advertencias'],
            'preview_rows' => array_slice($preview['rows_validadas'], 0, 50),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Bulk Informativo — Commit
    // ─────────────────────────────────────────────────────────────────────────

    public function bulkInformativoCommit(): void
    {
        ob_start();
        header('Content-Type: application/json');

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        if (!$isProveedor && !isProveedor() && !isSuperAdmin()) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Sin permiso para esta operación.']);
            exit;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $jobId = trim($input['job_id'] ?? '');

        if (empty($jobId) || !isset($_SESSION['bulk_info_job_' . $jobId])) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no encontrado o expirado. Suba el archivo nuevamente.']);
            exit;
        }

        $job = $_SESSION['bulk_info_job_' . $jobId];

        if (time() - ($job['ts'] ?? 0) > 1800) {
            unset($_SESSION['bulk_info_job_' . $jobId]);
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'La sesión expiró. Suba el archivo nuevamente.']);
            exit;
        }

        if ((int)($job['user_id'] ?? 0) !== (int)$userId) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no válido para este usuario.']);
            exit;
        }

        require_once __DIR__ . '/../modelo/logistica.php';
        $result = LogisticaModel::bulkInformativoCommit($job['rows'], $userId, $job['archivo'] ?? 'bulk_info');

        unset($_SESSION['bulk_info_job_' . $jobId]);

        ob_clean();
        echo json_encode([
            'ok'      => true,
            'summary' => $result,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Bulk HL Express — Preview: validar archivo CSV/XLSX de code_city
    // ─────────────────────────────────────────────────────────────────────────

    public function bulkHLPreview(): void
    {
        ob_start();
        header('Content-Type: application/json');

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente(); // ROL_CLIENTE = proveedor logístico

        if (!$isProveedor && !isProveedor() && !isSuperAdmin()) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Sin permiso para esta operación.']);
            exit;
        }

        if (empty($_FILES['archivo']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'No se recibió ningún archivo.']);
            exit;
        }

        require_once __DIR__ . '/../utils/BulkParser.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../modelo/forwarding.php';

        try {
            $parsed = BulkParser::parseFile($_FILES['archivo']);
        } catch (RuntimeException $e) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
            exit;
        }

        // Validar encabezados específicos para HL Express
        $headerError = BulkParser::validateHeadersHL($parsed['headers']);
        if ($headerError) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => $headerError]);
            exit;
        }

        if (empty($parsed['rows'])) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'El archivo no contiene filas de datos.']);
            exit;
        }

        $db   = (new Conexion())->conectar();
        $rows = $parsed['rows'];

        // Recopilar identificadores
        $idPedidos = [];
        $numOrden  = [];
        foreach ($rows as $row) {
            $ip = isset($row['id_pedido'])    && $row['id_pedido']    !== null ? (int)$row['id_pedido']    : null;
            $no = isset($row['numero_orden']) && $row['numero_orden'] !== null ? (string)$row['numero_orden'] : null;
            if ($ip) $idPedidos[] = $ip;
            if ($no) $numOrden[]  = $no;
        }

        // Consulta batch
        $pedidosById    = [];
        $pedidosByOrden = [];

        if (!empty($idPedidos)) {
            $ph   = implode(',', array_fill(0, count($idPedidos), '?'));
            $sql  = "SELECT id, numero_orden, destinatario, id_proveedor, id_cliente, code_city FROM pedidos WHERE id IN ($ph)";
            $paramsId = $idPedidos;
            if (!isSuperAdmin()) {
                $sql .= ' AND (id_proveedor = ? OR id_cliente = ?)';
                $paramsId[] = $userId;
                $paramsId[] = $userId;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($paramsId);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $pedidosById[(int)$p['id']] = $p;
            }
        }

        if (!empty($numOrden)) {
            $ph     = implode(',', array_fill(0, count($numOrden), '?'));
            $sql    = "SELECT id, numero_orden, destinatario, id_proveedor, id_cliente, code_city FROM pedidos WHERE CAST(numero_orden AS CHAR) IN ($ph)";
            $params = $numOrden;
            if (!isSuperAdmin()) {
                $sql .= ' AND (id_proveedor = ? OR id_cliente = ?)';
                $params[] = $userId;
                $params[] = $userId;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                $key = (string)$p['numero_orden'];
                if (isset($pedidosByOrden[$key])) {
                    $pedidosByOrden[$key] = 'AMBIGUO';
                } else {
                    $pedidosByOrden[$key] = $p;
                }
            }
        }

        // Obtener clientes con regla HL Express activa (aplica tanto para Cliente como para Proveedor que atiende esos clientes)
        $clientesConReglaHL = [];
        try {
            $stmtHL = $db->query("
                SELECT DISTINCT r.id_cliente FROM forwarding_rules r
                INNER JOIN forwarding_providers p ON p.id = r.id_provider
                WHERE p.slug = 'hlexpress' AND p.activo = 1 AND r.activo = 1
            ");
            foreach ($stmtHL->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
                $clientesConReglaHL[(int)$cid] = true;
            }
        } catch (Exception $e) {
            // Silently continue
        }

        // Validar cada fila y construir preview
        $rowsValidadas = [];
        $errores       = [];
        $advertencias  = [];

        foreach ($rows as $row) {
            $line     = $row['_line'] ?? '?';
            $ip       = isset($row['id_pedido'])    && $row['id_pedido']    !== null ? (int)$row['id_pedido']    : null;
            $no       = isset($row['numero_orden']) && $row['numero_orden'] !== null ? (string)$row['numero_orden'] : null;
            $codeCity = isset($row['code_city'])    && $row['code_city']    !== null ? trim((string)$row['code_city']) : null;

            if ($ip === null && $no === null) {
                $errores[] = "Línea {$line}: Falta id_pedido y numero_orden.";
                continue;
            }

            if (empty($codeCity)) {
                $errores[] = "Línea {$line}: El campo code_city está vacío.";
                continue;
            }

            // Resolver pedido
            $pedido = null;
            if ($ip !== null) {
                $pedido = $pedidosById[$ip] ?? null;
                if ($pedido === null) {
                    $errores[] = "Línea {$line}: id_pedido {$ip} no encontrado.";
                    continue;
                }
            } else {
                $match = $pedidosByOrden[$no] ?? null;
                if ($match === null) {
                    $errores[] = "Línea {$line}: numero_orden {$no} no encontrado.";
                    continue;
                }
                if ($match === 'AMBIGUO') {
                    $errores[] = "Línea {$line}: numero_orden {$no} pertenece a más de un pedido — use id_pedido.";
                    continue;
                }
                $pedido = $match;
            }

            // Verificar propiedad del pedido si no es superadmin
            if (!isSuperAdmin() && (int)$pedido['id_proveedor'] !== (int)$userId && (int)$pedido['id_cliente'] !== (int)$userId) {
                $errores[] = "Línea {$line}: El pedido {$pedido['id']} no pertenece a su cuenta.";
                continue;
            }

            $codeCityActual = trim($pedido['code_city'] ?? '');
            // Normalizar: '0' se trata igual que vacío (valor por defecto en BD)
            if ($codeCityActual === '0') $codeCityActual = '';

            // Advertencia si no hubo cambio
            if ($codeCity === $codeCityActual) {
                $advertencias[] = "Línea {$line}: Pedido {$pedido['numero_orden']} ya tiene ese mismo code_city ({$codeCity}). Sin cambio.";
            }

            // ¿Ya fue enviado exitosamente a HL Express?
            // Buscamos cualquier log exitoso del pedido con proveedor hlexpress
            $yaEnviado = false;
            try {
                $stmtLog = $db->prepare("
                    SELECT COUNT(*) FROM forwarding_log fl
                    INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                    WHERE fl.id_pedido = :pid AND fp.slug = 'hlexpress' AND fl.status = 'success'
                ");
                $stmtLog->execute([':pid' => (int)$pedido['id']]);
                $yaEnviado = (int)$stmtLog->fetchColumn() > 0;
            } catch (Exception $e) { /* silently */ }

            $rowsValidadas[] = [
                '_line'            => $line,
                'id_pedido'        => (int)$pedido['id'],
                'numero_orden'     => (string)$pedido['numero_orden'],
                'destinatario'     => $pedido['destinatario'] ?? '',
                'code_city_actual' => $codeCityActual,
                'code_city_nuevo'  => $codeCity,
                'ya_enviado'       => $yaEnviado,
                'forwarding_aplica'=> isset($clientesConReglaHL[(int)($pedido['id_cliente'] ?? 0)]),
            ];
        }

        $totalValidas = count($rowsValidadas);
        $sinCambio    = count(array_filter($rowsValidadas, fn($r) => $r['code_city_actual'] === $r['code_city_nuevo']));
        $conCambio    = $totalValidas - $sinCambio;

        // Guardar job en sesión
        $jobId = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
        $_SESSION['bulk_hl_job_' . $jobId] = [
            'rows'    => $rowsValidadas,
            'user_id' => $userId,
            'archivo' => $_FILES['archivo']['name'] ?? 'bulk_hl',
            'ts'      => time(),
        ];

        ob_clean();
        echo json_encode([
            'ok'      => true,
            'job_id'  => $jobId,
            'summary' => [
                'total'      => $totalValidas + count($errores),
                'validas'    => $totalValidas,
                'errores'    => count($errores),
                'advertencias' => count($advertencias),
                'con_cambio' => $conCambio,
                'sin_cambio' => $sinCambio,
            ],
            'errores'      => $errores,
            'advertencias' => $advertencias,
            'preview_rows' => array_slice($rowsValidadas, 0, 30),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Bulk HL Express — Commit: aplicar code_city y disparar forwarding
    // ─────────────────────────────────────────────────────────────────────────

    public function bulkHLCommit(): void
    {
        ob_start();
        header('Content-Type: application/json');

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        if (!$isProveedor && !isProveedor() && !isSuperAdmin()) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Sin permiso para esta operación.']);
            exit;
        }

        $input = json_decode(file_get_contents('php://input'), true);
        $jobId = trim($input['job_id'] ?? '');

        if (empty($jobId) || !isset($_SESSION['bulk_hl_job_' . $jobId])) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no encontrado o expirado. Suba el archivo nuevamente.']);
            exit;
        }

        $job = $_SESSION['bulk_hl_job_' . $jobId];

        if (time() - ($job['ts'] ?? 0) > 1800) {
            unset($_SESSION['bulk_hl_job_' . $jobId]);
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'La sesión expiró. Suba el archivo nuevamente.']);
            exit;
        }

        if ((int)($job['user_id'] ?? 0) !== (int)$userId) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no válido para este usuario.']);
            exit;
        }

        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../modelo/pedido.php';

        $db          = (new Conexion())->conectar();
        $actualizados = 0;
        $sinCambio    = 0;
        $fwdDisparado = 0;
        $fallidos     = 0;
        $failedRows   = [];

        // Cargar ForwardingService si está disponible
        $fwdEnabled = defined('FORWARDING_ENABLED') && FORWARDING_ENABLED;
        if ($fwdEnabled) {
            $fwdFile = __DIR__ . '/../services/ForwardingService.php';
            if (file_exists($fwdFile)) {
                require_once $fwdFile;
                require_once __DIR__ . '/../modelo/forwarding.php';
            } else {
                $fwdEnabled = false;
            }
        }

        foreach ($job['rows'] as $row) {
            $idPedido      = (int)$row['id_pedido'];
            $codeCityNuevo = $row['code_city_nuevo'];
            $codeCityAntes = $row['code_city_actual'];
            $yaEnviado     = $row['ya_enviado'] ?? false;
            $idCliente     = 0;

            try {
                // Si no hay cambio real, omitir
                if ($codeCityNuevo === $codeCityAntes) {
                    $sinCambio++;
                    continue;
                }

                // Actualizar code_city en la BD
                $stmt = $db->prepare("UPDATE pedidos SET code_city = :code_city WHERE id = :id");
                $stmt->execute([':code_city' => $codeCityNuevo, ':id' => $idPedido]);
                $actualizados++;

                // Disparar forwarding si no fue enviado aún y el forwarding está habilitado
                if ($fwdEnabled && !$yaEnviado) {
                    // Obtener id_cliente del pedido
                    $stmtC = $db->prepare("SELECT id_cliente FROM pedidos WHERE id = :id");
                    $stmtC->execute([':id' => $idPedido]);
                    $idCliente = (int)($stmtC->fetchColumn() ?: 0);

                    if ($idCliente > 0) {
                        try {
                            ForwardingService::evaluarYReenviar($idPedido, $idCliente);
                            $fwdDisparado++;
                        } catch (Exception $fwdEx) {
                            error_log("bulkHLCommit: forwarding falló pedido {$idPedido}: " . $fwdEx->getMessage());
                            // No cuenta como fallo del bulk, el code_city ya se actualizó
                        }
                    }
                }
            } catch (Exception $e) {
                $fallidos++;
                $failedRows[] = "Pedido #{$idPedido} ({$row['numero_orden']}): " . $e->getMessage();
                error_log("bulkHLCommit error pedido {$idPedido}: " . $e->getMessage());
            }
        }

        unset($_SESSION['bulk_hl_job_' . $jobId]);

        ob_clean();
        echo json_encode([
            'ok'      => true,
            'summary' => [
                'total'           => count($job['rows']),
                'actualizados'    => $actualizados,
                'forwarding_disparado' => $fwdDisparado,
                'sin_cambios'     => $sinCambio,
                'fallidos'        => $fallidos,
                'failed_rows'     => $failedRows,
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Reintentar forwarding a HL Express — POST logistica/reintentarHL
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * POST logistica/reintentarHL
     * Body JSON: { "id_pedido": 1234 }
     * Vuelve a ejecutar ForwardingService::evaluarYReenviar() para el pedido indicado.
     * Solo disponible si el pedido aún no fue enviado exitosamente.
     */
    public function reintentarForwardingHL(): void
    {
        ob_start();
        header('Content-Type: application/json');

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        if (!$isProveedor && !isSuperAdmin()) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Sin permiso para esta operación.']);
            exit;
        }

        $input    = json_decode(file_get_contents('php://input'), true);
        $idPedido = (int)($input['id_pedido'] ?? 0);

        if ($idPedido <= 0) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'id_pedido inválido.']);
            exit;
        }

        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../modelo/forwarding.php';

        $db = (new Conexion())->conectar();

        // Verificar que el pedido existe y el usuario tiene acceso
        $stmt = $db->prepare("SELECT id, id_cliente, id_proveedor, numero_orden FROM pedidos WHERE id = :id");
        $stmt->execute([':id' => $idPedido]);
        $pedido = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pedido) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => "Pedido #{$idPedido} no encontrado."]);
            exit;
        }

        // Verificar propiedad: proveedor solo puede reintentar sus pedidos
        if ($isProveedor && (int)$pedido['id_proveedor'] !== (int)$userId) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'El pedido no pertenece a su cuenta.']);
            exit;
        }

        // Verificar que no haya sido enviado ya exitosamente (cualquier regla HL Express)
        $stmtChk = $db->prepare("
            SELECT COUNT(*) FROM forwarding_log fl
            INNER JOIN forwarding_rules fr ON fr.id = fl.id_rule
            INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
            WHERE fl.id_pedido = :pid AND fp.slug = 'hlexpress' AND fl.status = 'success'
        ");
        $stmtChk->execute([':pid' => $idPedido]);
        if ((int)$stmtChk->fetchColumn() > 0) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Este pedido ya fue enviado exitosamente a HL Express. No se requiere reintento.']);
            exit;
        }

        // Cargar ForwardingService
        $fwdFile = __DIR__ . '/../services/ForwardingService.php';
        if (!file_exists($fwdFile)) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'ForwardingService no disponible en este entorno.']);
            exit;
        }
        require_once $fwdFile;

        try {
            $resultados = ForwardingService::evaluarYReenviar($idPedido, (int)$pedido['id_cliente'], false, true);

            if (empty($resultados)) {
                ob_clean();
                echo json_encode(['ok' => false, 'error' => 'No hay reglas de forwarding activas para este pedido.']);
                exit;
            }

            // Verificar si algún resultado fue exitoso
            $alguno_exitoso = false;
            $mensajes       = [];
            foreach ($resultados as $r) {
                if (!empty($r['success']) && empty($r['skipped'])) {
                    $alguno_exitoso = true;
                }
                if (!empty($r['message'])) {
                    $mensajes[] = $r['message'];
                }
            }

            if ($alguno_exitoso) {
                ob_clean();
                echo json_encode([
                    'ok'      => true,
                    'message' => 'Pedido enviado exitosamente a HL Express.',
                ], JSON_UNESCAPED_UNICODE);
            } else {
                $errMsg = implode(' | ', $mensajes) ?: 'El reintento no fue exitoso.';
                ob_clean();
                echo json_encode(['ok' => false, 'error' => $errMsg], JSON_UNESCAPED_UNICODE);
            }
        } catch (Exception $e) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    /**
     * GET logistica/plantilla_csv?tab=...&fecha_desde=...&fecha_hasta=...&id_cliente=...&id_estado=...&search=...
     * Descarga un CSV con los pedidos filtrados listos para editar:
     *   numero_orden | destinatario | estado_actual | estado | comentario | motivo
     * Las columnas "estado" y "comentario" van vacías para que el usuario las complete y
     * suba el archivo al bulk-update.
     */
    /*
     * Exportar pedidos LIQUIDADOS a Excel con los filtros del tab Liquidados
     */
    public function exportarLiquidadosExcel(): void
    {
        require_once "modelo/logistica.php";
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../vendor/autoload.php';
        require_once __DIR__ . '/../helpers/helpers.php';

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        // Sanitizar filtros (idéntico al controlador dashboard)
        $liqDesde  = isset($_GET['liq_desde']) && $_GET['liq_desde'] !== '' ? $_GET['liq_desde'] : '';
        $liqHasta  = isset($_GET['liq_hasta']) && $_GET['liq_hasta'] !== '' ? $_GET['liq_hasta'] : '';
        $liqSearch = trim($_GET['liq_search'] ?? '');
        $idCliente = isset($_GET['id_cliente']) && is_numeric($_GET['id_cliente']) ? (int)$_GET['id_cliente'] : 0;

        $filtros = [
            'liq_desde'  => $liqDesde,
            'liq_hasta'  => $liqHasta,
            'search'     => $liqSearch,
            'id_cliente' => $idCliente,
        ];

        // Obtener TODOS los liquidados (sin paginación) — límite seguro 10 000
        $result = LogisticaModel::obtenerLiquidados($userId, $isProveedor, $filtros, 10001, 0);
        $rows   = $result['rows'];

        if (count($rows) > 10000) {
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'El resultado excede 10,000 filas. Aplica más filtros.']);
            exit;
        }

        // Crear spreadsheet
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Liquidados');

        // Estilo encabezado
        $boldStyle = [
            'font' => ['bold' => true],
            'fill' => [
                'fillType'   => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'D5E8D4'],   // verde suave
            ],
        ];

        // Encabezados
        $headers = [
            'A1' => 'Núm. Orden',
            'B1' => 'Destinatario',
            'C1' => 'Teléfono',
            'D1' => 'Fecha Ingreso',
            'E1' => 'Fecha Liquidación',
            'F1' => 'Total',
            'G1' => 'Moneda',
            'H1' => 'Cliente',
            'I1' => 'Proveedor',
        ];

        foreach ($headers as $cell => $label) {
            $sheet->setCellValue($cell, $label);
            $sheet->getStyle($cell)->applyFromArray($boldStyle);
        }

        // Datos
        $row = 2;
        foreach ($rows as $liq) {
            $fechaIngreso     = localDate($liq['fecha_ingreso'] ?? null, 'd/m/Y', '');
            $fechaLiquidacion = localDate($liq['fecha_liquidacion'] ?? null, 'd/m/Y', '');

            $sheet->setCellValue("A{$row}", $liq['numero_orden']       ?? '');
            $sheet->setCellValue("B{$row}", $liq['destinatario']       ?? '');
            $sheet->setCellValue("C{$row}", $liq['telefono']           ?? '');
            $sheet->setCellValue("D{$row}", $fechaIngreso);
            $sheet->setCellValue("E{$row}", $fechaLiquidacion);
            $sheet->setCellValue("F{$row}", $liq['precio_total_local'] ?? 0);
            $sheet->setCellValue("G{$row}", $liq['moneda']             ?? '');
            $sheet->setCellValue("H{$row}", $liq['nombre_cliente']     ?? '');
            $sheet->setCellValue("I{$row}", $liq['nombre_proveedor']   ?? '');
            $row++;
        }

        // Fila de total al final
        if (!empty($rows)) {
            $totalRow = $row;
            $sheet->setCellValue("E{$totalRow}", 'TOTAL:');
            $sheet->setCellValue("F{$totalRow}", $result['suma']);
            $totalStyle = ['font' => ['bold' => true], 'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D5E8D4']]];
            $sheet->getStyle("A{$totalRow}:I{$totalRow}")->applyFromArray($totalStyle);
        }

        // Auto-size columnas A–I
        foreach (range('A', 'I') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Nombre del archivo con rango de fechas
        $desde    = $liqDesde  ? str_replace('-', '', $liqDesde)  : 'inicio';
        $hasta    = $liqHasta  ? str_replace('-', '', $liqHasta)  : date('Ymd');
        $filename = "liquidados_{$desde}_{$hasta}.xlsx";

        if (ob_get_length()) ob_clean();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename=\"{$filename}\"");
        header('Cache-Control: max-age=0');

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Exportar plantilla informativa CSV
    // ─────────────────────────────────────────────────────────────────────────

    public function exportarPlantillaInformativaCSV(): void
    {
        require_once 'modelo/logistica.php';
        require_once __DIR__ . '/../utils/permissions.php';

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        if (!$isProveedor && !isProveedor() && !isSuperAdmin()) {
            http_response_code(403);
            echo 'Sin permiso.';
            exit;
        }

        $esVacia = isset($_GET['vacia']) && (int)$_GET['vacia'] === 1;

        $timestamp = date('Ymd_Hi');
        $filename  = $esVacia ? "plantilla_informativa_vacia.csv" : "plantilla_informativa_{$timestamp}.csv";

        if (ob_get_length()) ob_clean();
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"{$filename}\"");
        header('Cache-Control: max-age=0');

        $out = fopen('php://output', 'w');
        fputs($out, "\xEF\xBB\xBF"); // UTF-8 BOM

        $headers = ['numero_orden', 'destinatario', 'telefono', 'direccion', 'departamento', 'municipio', 'entre_calles', 'ubicacion', 'codigo_postal', 'courier'];
        fputcsv($out, $headers);

        if ($esVacia) {
            // Filas de ejemplo
            fputcsv($out, ['100234', 'Juan Pérez', '5551234567', 'Av. Central #123', 'Guatemala', 'Guatemala', 'Entre 4ta y 5ta calle', 'Zona 1', '01001', 'Mensajería Express']);
            fputcsv($out, ['100235', 'María Gómez', '5559876543', 'Calle Las Flores #45', 'Sacatepéquez', 'Antigua Guatemala', 'Frente al parque', 'Centro', '03001', 'HL Express']);
            fclose($out);
            exit;
        }

        // Obtener pedidos filtrados
        $filtros = [
            'fecha_desde' => $_GET['fecha_desde'] ?? '',
            'fecha_hasta' => $_GET['fecha_hasta'] ?? '',
            'search'      => $_GET['search']      ?? '',
            'id_cliente'  => isset($_GET['id_cliente']) && is_numeric($_GET['id_cliente']) ? (int)$_GET['id_cliente'] : 0,
            'id_estado'   => isset($_GET['id_estado'])  && is_numeric($_GET['id_estado'])  ? (int)$_GET['id_estado']  : 0,
        ];
        $soloActivos = (($_GET['tab'] ?? 'all') === 'pedidos');
        $pedidos = LogisticaModel::obtenerHistorialCliente($userId, $filtros, $isProveedor, 10001, 0, $soloActivos);

        foreach ($pedidos as $p) {
            $depto = !empty($p['departmentName']) ? $p['departmentName'] : ($p['nombre_departamento'] ?? '');
            $muni  = !empty($p['municipalitiesName']) ? $p['municipalitiesName'] : ($p['nombre_municipio'] ?? '');
            $cp    = !empty($p['postalCode']) ? $p['postalCode'] : ($p['codigo_postal'] ?? '');

            fputcsv($out, [
                $p['numero_orden']    ?? '',
                $p['destinatario']    ?? '',
                $p['telefono']        ?? '',
                $p['direccion']       ?? '',
                $depto,
                $muni,
                $p['betweenStreets']  ?? '',
                $p['Location']        ?? '',
                $cp,
                $p['courier_service'] ?? '',
            ]);
        }

        fclose($out);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Exportar plantilla informativa Excel (.xlsx)
    // ─────────────────────────────────────────────────────────────────────────

    public function exportarPlantillaInformativaExcel(): void
    {
        require_once 'modelo/logistica.php';
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../vendor/autoload.php';

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        if (!$isProveedor && !isProveedor() && !isSuperAdmin()) {
            http_response_code(403);
            echo 'Sin permiso.';
            exit;
        }

        $esVacia = isset($_GET['vacia']) && (int)$_GET['vacia'] === 1;

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Datos Informativos');

        // Estilo cabecera
        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType'   => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1F4E79'], // Azul ejecutivo oscuro
            ],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical'   => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
            ]
        ];

        $headers = [
            'A1' => 'numero_orden',
            'B1' => 'destinatario',
            'C1' => 'telefono',
            'D1' => 'direccion',
            'E1' => 'departamento',
            'F1' => 'municipio',
            'G1' => 'entre_calles',
            'H1' => 'ubicacion',
            'I1' => 'codigo_postal',
            'J1' => 'courier',
        ];

        foreach ($headers as $cell => $val) {
            $sheet->setCellValue($cell, $val);
        }
        $sheet->getStyle('A1:J1')->applyFromArray($headerStyle);
        $sheet->getRowDimension('1')->setRowHeight(26);

        if ($esVacia) {
            $sheet->setCellValue('A2', '100234');
            $sheet->setCellValue('B2', 'Juan Pérez');
            $sheet->setCellValue('C2', '5551234567');
            $sheet->setCellValue('D2', 'Av. Central #123');
            $sheet->setCellValue('E2', 'Guatemala');
            $sheet->setCellValue('F2', 'Guatemala');
            $sheet->setCellValue('G2', 'Entre 4ta y 5ta calle');
            $sheet->setCellValue('H2', 'Zona 1');
            $sheet->setCellValue('I2', '01001');
            $sheet->setCellValue('J2', 'Mensajería Express');

            $sheet->setCellValue('A3', '100235');
            $sheet->setCellValue('B3', 'María Gómez');
            $sheet->setCellValue('C3', '5559876543');
            $sheet->setCellValue('D3', 'Calle Las Flores #45');
            $sheet->setCellValue('E3', 'Sacatepéquez');
            $sheet->setCellValue('F3', 'Antigua Guatemala');
            $sheet->setCellValue('G3', 'Frente al parque');
            $sheet->setCellValue('H3', 'Centro');
            $sheet->setCellValue('I3', '03001');
            $sheet->setCellValue('J3', 'HL Express');
        } else {
            $filtros = [
                'fecha_desde' => $_GET['fecha_desde'] ?? '',
                'fecha_hasta' => $_GET['fecha_hasta'] ?? '',
                'search'      => $_GET['search']      ?? '',
                'id_cliente'  => isset($_GET['id_cliente']) && is_numeric($_GET['id_cliente']) ? (int)$_GET['id_cliente'] : 0,
                'id_estado'   => isset($_GET['id_estado'])  && is_numeric($_GET['id_estado'])  ? (int)$_GET['id_estado']  : 0,
            ];
            $soloActivos = (($_GET['tab'] ?? 'all') === 'pedidos');
            $pedidos = LogisticaModel::obtenerHistorialCliente($userId, $filtros, $isProveedor, 10001, 0, $soloActivos);

            $row = 2;
            foreach ($pedidos as $p) {
                $depto = !empty($p['departmentName']) ? $p['departmentName'] : ($p['nombre_departamento'] ?? '');
                $muni  = !empty($p['municipalitiesName']) ? $p['municipalitiesName'] : ($p['nombre_municipio'] ?? '');
                $cp    = !empty($p['postalCode']) ? $p['postalCode'] : ($p['codigo_postal'] ?? '');

                // Asegurar numero_orden y telefono como texto para no perder ceros o notación científica
                $sheet->setCellValueExplicit("A{$row}", $p['numero_orden'] ?? '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValue("B{$row}", $p['destinatario'] ?? '');
                $sheet->setCellValueExplicit("C{$row}", $p['telefono'] ?? '', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValue("D{$row}", $p['direccion'] ?? '');
                $sheet->setCellValue("E{$row}", $depto);
                $sheet->setCellValue("F{$row}", $muni);
                $sheet->setCellValue("G{$row}", $p['betweenStreets'] ?? '');
                $sheet->setCellValue("H{$row}", $p['Location'] ?? '');
                $sheet->setCellValueExplicit("I{$row}", $cp, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValue("J{$row}", $p['courier_service'] ?? '');
                $row++;
            }
        }

        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $timestamp = date('Ymd_Hi');
        $filename  = $esVacia ? "plantilla_informativa_vacia.xlsx" : "plantilla_informativa_{$timestamp}.xlsx";

        if (ob_get_length()) ob_clean();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename=\"{$filename}\"");
        header('Cache-Control: max-age=0');

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    public function exportarPlantillaCSV(): void
    {
        require_once 'modelo/logistica.php';
        require_once __DIR__ . '/../utils/permissions.php';

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente();

        // Sólo cliente logístico o admin
        if (!$isProveedor && !isSuperAdmin()) {
            http_response_code(403);
            echo 'Sin permiso.';
            exit;
        }

        // Sanitizar filtros (idéntico a exportarExcel)
        $filtros = [
            'fecha_desde' => $_GET['fecha_desde'] ?? '',
            'fecha_hasta' => $_GET['fecha_hasta'] ?? '',
            'search'      => $_GET['search']      ?? '',
            'id_cliente'  => isset($_GET['id_cliente']) && is_numeric($_GET['id_cliente']) ? (int)$_GET['id_cliente'] : 0,
            'id_estado'   => isset($_GET['id_estado'])  && is_numeric($_GET['id_estado'])  ? (int)$_GET['id_estado']  : 0,
        ];

        // Decidir si el tab activo excluye estados finales o no
        $soloActivos = (($_GET['tab'] ?? 'all') === 'pedidos');

        // Obtener TODOS los pedidos que coincidan (sin paginación), límite 10 000
        $pedidos = LogisticaModel::obtenerHistorialCliente($userId, $filtros, $isProveedor, 10001, 0, $soloActivos);

        if (count($pedidos) > 10000) {
            http_response_code(400);
            echo 'El resultado excede 10,000 filas. Aplica más filtros.';
            exit;
        }

        // Construir CSV en memoria
        $timestamp = date('Ymd_Hi');
        $filename  = "plantilla_bulk_{$timestamp}.csv";

        if (ob_get_length()) ob_clean();
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"{$filename}\"");
        header('Cache-Control: max-age=0');

        $out = fopen('php://output', 'w');
        // BOM para que Excel abra bien en Windows con UTF-8
        fputs($out, "\xEF\xBB\xBF");

        // Encabezado: columnas reconocidas por BulkParser + referencias de solo lectura
        fputcsv($out, ['numero_orden', 'estado_actual', 'estado', 'comentario', 'motivo', 'fecha_entrega', 'fecha_liquidacion', 'numero_traking']);

        foreach ($pedidos as $p) {
            fputcsv($out, [
                $p['numero_orden']      ?? '',
                $p['estado']            ?? '',   // referencia — NO se sube de vuelta
                '',                               // <-- nuevo estado
                '',                               // <-- comentario opcional
                '',                               // <-- motivo opcional
                '',                               // <-- fecha_entrega (solo si estado = Reprogramado)
                '',                               // <-- fecha_liquidacion (solo si estado = Entregado - liquidado)
                $p['numero_traking']    ?? '',    // <-- número de tracking (dejar vacío para no sobreescribir)
            ]);
        }

        fclose($out);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Exportar plantilla CSV de pedidos sin code_city (para bulk HL Express)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * GET logistica/plantilla_csv_hl_sin_code_city
     * Descarga un CSV con todos los pedidos del usuario que aún no tienen
     * code_city asignado, listos para completar y subir al modal de carga masiva HL Express.
     * Columnas: numero_orden, destinatario, code_city (vacío para completar)
     */
    public function exportarPlantillaHLSinCodeCity(): void
    {
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../utils/permissions.php';

        $userId      = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        $isProveedor = isCliente(); // ROL_CLIENTE = proveedor logístico

        if (!$isProveedor && !isProveedor() && !isSuperAdmin()) {
            http_response_code(403);
            echo 'Sin permiso.';
            exit;
        }

        $db = (new Conexion())->conectar();

        // Traer pedidos activos sin code_city del usuario (como proveedor o como cliente con regla HL)
        // Se filtran solo pedidos activos (estados 1: En bodega, 2: En ruta, 4: Reprogramado, o NULL)
        // para evitar incluir pedidos históricos/viejos que ya fueron entregados, cancelados o liquidados sin integración.
        if (isSuperAdmin()) {
            $stmt = $db->prepare("
                SELECT p.numero_orden, p.destinatario, p.code_city
                FROM pedidos p
                INNER JOIN forwarding_rules fr ON fr.id_cliente = p.id_cliente
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
                WHERE fp.slug = 'hlexpress'
                  AND fp.activo = 1
                  AND fr.activo = 1
                  AND (p.id_estado IS NULL OR p.id_estado IN (1, 2, 4))
                  AND (p.code_city IS NULL OR p.code_city = '' OR p.code_city = '0')
                ORDER BY p.id DESC
                LIMIT 10000
            ");
            $stmt->execute();
        } else {
            $stmt = $db->prepare("
                SELECT p.numero_orden, p.destinatario, p.code_city
                FROM pedidos p
                INNER JOIN forwarding_rules fr ON fr.id_cliente = p.id_cliente
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
                WHERE (p.id_proveedor = :uid OR p.id_cliente = :uid)
                  AND fp.slug = 'hlexpress'
                  AND fp.activo = 1
                  AND fr.activo = 1
                  AND (p.id_estado IS NULL OR p.id_estado IN (1, 2, 4))
                  AND (p.code_city IS NULL OR p.code_city = '' OR p.code_city = '0')
                ORDER BY p.id DESC
                LIMIT 10000
            ");
            $stmt->execute([':uid' => (int)$userId]);
        }

        $pedidos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $timestamp = date('Ymd_Hi');
        $filename  = "pedidos_sin_code_city_{$timestamp}.csv";

        if (ob_get_length()) ob_clean();
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"{$filename}\"");
        header('Cache-Control: max-age=0');

        $out = fopen('php://output', 'w');
        // BOM UTF-8 para que Excel abra correctamente en Windows
        fputs($out, "\xEF\xBB\xBF");

        // Encabezados
        fputcsv($out, ['numero_orden', 'destinatario', 'code_city']);

        foreach ($pedidos as $p) {
            fputcsv($out, [
                (string)($p['numero_orden'] ?? ''),   // cast a string para que bigint no se trunque
                $p['destinatario'] ?? '',
                '',   // <-- código de ciudad a completar
            ]);
        }

        fclose($out);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Centro de Notificaciones Logísticas
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Retorna datos para la vista de notificaciones logísticas.
     */
    public function notificaciones(): array {
        require_once 'modelo/logistica_notification.php';

        $userId = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;
        if ($userId <= 0) {
            return ['notificaciones' => [], 'pendientes' => [], 'unread_count' => 0, 'pagination' => []];
        }

        $page   = max(1, (int)($_GET['page'] ?? 1));
        $limit  = 20;
        $offset = ($page - 1) * $limit;
        $onlyUnread = isset($_GET['unread']) && $_GET['unread'] === 'true';
        $search = trim($_GET['q'] ?? '');

        $notificaciones = LogisticaNotificationModel::obtenerPorUsuario($userId, $limit, $offset, $onlyUnread, $search);
        $total          = LogisticaNotificationModel::contarTotalPorUsuario($userId, $onlyUnread, $search);
        $unreadCount    = LogisticaNotificationModel::contarNoLeidas($userId);
        $pendientes     = LogisticaNotificationModel::obtenerPendientes($userId);

        // Decodificar payload JSON en cada notificación
        foreach ($notificaciones as &$n) {
            if (isset($n['payload']) && is_string($n['payload'])) {
                $n['payload'] = json_decode($n['payload'], true) ?? [];
            }
        }
        unset($n);

        foreach ($pendientes as &$p) {
            if (isset($p['payload']) && is_string($p['payload'])) {
                $p['payload'] = json_decode($p['payload'], true) ?? [];
            }
        }
        unset($p);

        $totalPages = max(1, (int)ceil($total / $limit));

        return [
            'notificaciones' => $notificaciones,
            'pendientes'     => $pendientes,
            'unread_count'   => $unreadCount,
            'search_query'   => $search,
            'pagination'     => [
                'current_page' => $page,
                'total_pages'  => $totalPages,
                'total_items'  => $total,
                'limit'        => $limit,
            ],
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HL Express: Helpers de aislamiento por usuario y cuenta
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Determina si el usuario actual tiene permiso sobre un pedido de HL Express.
     */
    private function usuarioTieneAccesoPedidoHL(array $pedido, int $userId, bool $isAdmin): bool
    {
        if ($isAdmin) {
            return true;
        }
        if ($userId <= 0) {
            return false;
        }
        return ((int)($pedido['id_proveedor'] ?? 0) === $userId)
            || ((int)($pedido['id_cliente'] ?? 0) === $userId);
    }

    /**
     * Instancia HLExpressProvider a partir de una fila de forwarding_providers.
     */
    private function instanciarHLExpressDesdeRow(array $providerData): HLExpressProvider
    {
        require_once __DIR__ . '/../services/providers/HLExpressProvider.php';

        $credentials   = json_decode($providerData['credentials']    ?? '{}', true) ?: [];
        $defaultConfig = json_decode($providerData['default_config'] ?? '{}', true) ?: [];
        $config = array_merge($defaultConfig, [
            'auth_endpoint'  => $providerData['auth_endpoint']  ?? '/api/AccountApi',
            'order_endpoint' => $providerData['order_endpoint'] ?? '/shipments',
            'auth_method'    => $providerData['auth_method']    ?? 'api_key',
        ]);

        return new HLExpressProvider($providerData['base_url'], $credentials, $config);
    }

    /**
     * Normaliza URLs o rutas relativas de guide_link de HL Express para compararlas
     * sin depender del esquema (http/https), dominio ni encoding (%2F vs /).
     */
    private function normalizarRutaGuiaHL(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            $path  = (string)(parse_url($url, PHP_URL_PATH) ?? '');
            $query = (string)(parse_url($url, PHP_URL_QUERY) ?? '');
        } else {
            $parts = explode('?', $url, 2);
            $path  = $parts[0] ?? '';
            $query = $parts[1] ?? '';
        }

        $normPath  = ltrim(rawurldecode($path), '/');
        $normQuery = $query !== '' ? rawurldecode($query) : '';

        return strtolower($normPath . ($normQuery !== '' ? '?' . $normQuery : ''));
    }

    /**
     * Resuelve las cuentas HL Express activas que le corresponden al usuario y
     * el índice de pedidos autorizados por cada id_provider.
     *
     * @return array{providers: array<int, array>, allowed_by_provider: array<int, array>}
     */
    private function obtenerContextoHLExpressUsuario(PDO $db, int $userId, bool $isAdmin): array
    {
        if ($isAdmin) {
            $stmtProv = $db->query("SELECT * FROM forwarding_providers WHERE slug = 'hlexpress' AND activo = 1 ORDER BY id ASC");
            $providers = [];
            foreach ($stmtProv->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $providers[(int)$row['id']] = $row;
            }
            return [
                'providers'           => $providers,
                'allowed_by_provider' => [],
            ];
        }

        if ($userId <= 0) {
            return [
                'providers'           => [],
                'allowed_by_provider' => [],
            ];
        }

        $stmt = $db->prepare("
            SELECT
                fl.id_provider,
                fl.id_pedido,
                p.numero_orden,
                p.numero_traking,
                fl.external_order_id,
                JSON_UNQUOTE(JSON_EXTRACT(fl.response_payload, '$.id')) AS hl_id,
                JSON_UNQUOTE(JSON_EXTRACT(fl.response_payload, '$.tracking_number')) AS hl_tracking,
                JSON_UNQUOTE(JSON_EXTRACT(fl.response_payload, '$.order_number')) AS hl_order_number
            FROM forwarding_log fl
            INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
            INNER JOIN pedidos p ON p.id = fl.id_pedido
            WHERE fp.slug = 'hlexpress'
              AND fp.activo = 1
              AND fl.status = 'success'
              AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)
        ");
        $stmt->execute([
            ':uid1' => $userId,
            ':uid2' => $userId,
        ]);

        $norm = static function ($value): string {
            $v = strtoupper(trim((string)($value ?? '')));
            return ($v === '' || $v === 'NULL') ? '' : $v;
        };

        $allowedByProvider = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $provId   = (int)$row['id_provider'];
            $idPedido = (int)$row['id_pedido'];
            if ($provId <= 0 || $idPedido <= 0) {
                continue;
            }

            if (!isset($allowedByProvider[$provId])) {
                $allowedByProvider[$provId] = [
                    'hl_ids'            => [],
                    'trackings'         => [],
                    'hl_order_numbers'  => [],
                    'raw_order_numbers' => [],
                ];
            }

            $hlId    = $norm($row['hl_id'] ?? '');
            $hlTrk   = $norm($row['hl_tracking'] ?? '');
            $extId   = $norm($row['external_order_id'] ?? '');
            $pedTrk  = $norm($row['numero_traking'] ?? '');
            $hlOrd   = $norm($row['hl_order_number'] ?? '');
            $rawOrd  = $norm(ltrim((string)($row['numero_orden'] ?? ''), '#'));

            if ($hlId !== '') {
                $allowedByProvider[$provId]['hl_ids'][$hlId] = $idPedido;
            }
            if ($extId !== '') {
                $allowedByProvider[$provId]['trackings'][$extId] = $idPedido;
                if (preg_match('/^[0-9A-F\-]{36}$/', $extId)) {
                    $allowedByProvider[$provId]['hl_ids'][$extId] = $idPedido;
                }
            }
            if ($hlTrk !== '') {
                $allowedByProvider[$provId]['trackings'][$hlTrk] = $idPedido;
            }
            if ($pedTrk !== '') {
                $allowedByProvider[$provId]['trackings'][$pedTrk] = $idPedido;
            }
            if ($hlOrd !== '') {
                $allowedByProvider[$provId]['hl_order_numbers'][$hlOrd] = $idPedido;
            }

            // Fallback únicamente para filas legacy sin hl_id ni tracking/external_order_id
            if ($hlId === '' && $hlTrk === '' && $extId === '' && $rawOrd !== '') {
                $allowedByProvider[$provId]['raw_order_numbers'][$rawOrd] = $idPedido;
            }
        }

        if (empty($allowedByProvider)) {
            return [
                'providers'           => [],
                'allowed_by_provider' => [],
            ];
        }

        $provIds = array_keys($allowedByProvider);
        $ph = implode(',', array_fill(0, count($provIds), '?'));
        $stmtProv = $db->prepare("SELECT * FROM forwarding_providers WHERE id IN ($ph) AND activo = 1 ORDER BY id ASC");
        $stmtProv->execute($provIds);

        $providers = [];
        foreach ($stmtProv->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $providers[(int)$row['id']] = $row;
        }

        return [
            'providers'           => $providers,
            'allowed_by_provider' => $allowedByProvider,
        ];
    }

    /**
     * Comprueba si un envío/novedad devuelto por HL Express pertenece al usuario
     * y devuelve su id_pedido local o null si no está autorizado.
     */
    private function resolverPedidoAutorizadoDeItemHL(array $item, array $allowedSet, bool $isIncident = false): ?int
    {
        $ship = $isIncident ? ($item['shipment'] ?? $item) : $item;

        $hlId = strtoupper(trim((string)($ship['id'] ?? $item['id'] ?? '')));
        $trk  = strtoupper(trim((string)($ship['tracking_number'] ?? $item['tracking_number'] ?? '')));
        $ord  = strtoupper(trim((string)($ship['order_number'] ?? $item['order_number'] ?? '')));

        if ($hlId !== '' && isset($allowedSet['hl_ids'][$hlId])) {
            return (int)$allowedSet['hl_ids'][$hlId];
        }
        if ($trk !== '' && isset($allowedSet['trackings'][$trk])) {
            return (int)$allowedSet['trackings'][$trk];
        }
        if ($ord !== '' && isset($allowedSet['hl_order_numbers'][$ord])) {
            return (int)$allowedSet['hl_order_numbers'][$ord];
        }
        if ($ord !== '' && !empty($allowedSet['raw_order_numbers'])) {
            $ordNoHash = ltrim($ord, '#');
            if (isset($allowedSet['raw_order_numbers'][$ordNoHash])) {
                return (int)$allowedSet['raw_order_numbers'][$ordNoHash];
            }
            $ordNumeric = preg_replace('/^[A-Z]+(\d+)$/', '$1', $ordNoHash);
            if ($ordNumeric !== '' && isset($allowedSet['raw_order_numbers'][$ordNumeric])) {
                return (int)$allowedSet['raw_order_numbers'][$ordNumeric];
            }
        }

        return null;
    }

    /**
     * Consulta los envíos de HL Express autorizados para el usuario en sesión.
     */
    private function consultarEnviosHLExpressAutorizados(array $filtersBase): array
    {
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../utils/permissions.php';

        $userId  = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdmin = isSuperAdmin();

        if (!$isAdmin && $userId <= 0) {
            throw new Exception('Sesión no autorizada.', 401);
        }

        $db  = (new Conexion())->conectar();
        $ctx = $this->obtenerContextoHLExpressUsuario($db, $userId, $isAdmin);

        if (empty($ctx['providers'])) {
            return [];
        }

        $items       = [];
        $errors      = [];
        $exitosos    = 0;
        $totalProvs  = count($ctx['providers']);

        foreach ($ctx['providers'] as $pid => $providerData) {
            try {
                $hlExpress  = $this->instanciarHLExpressDesdeRow($providerData);
                $allowedSet = $ctx['allowed_by_provider'][$pid] ?? [];
                $page       = 1;
                $maxPages   = 5;

                do {
                    $apiFilters          = $filtersBase;
                    $apiFilters['limit'] = 1000;
                    $apiFilters['page']  = $page;

                    $result   = $hlExpress->getShipmentsFiltered($apiFilters);
                    $rows     = $result['data'] ?? [];
                    $lastPage = max(1, (int)($result['last_page'] ?? 1));

                    foreach ($rows as $s) {
                        if (!is_array($s)) {
                            continue;
                        }
                        $localPedidoId = null;
                        if (!$isAdmin) {
                            $localPedidoId = $this->resolverPedidoAutorizadoDeItemHL($s, $allowedSet, false);
                            if ($localPedidoId === null) {
                                continue;
                            }
                        }
                        $s['_provider_id'] = (int)$pid;
                        if ($localPedidoId !== null) {
                            $s['_local_pedido_id'] = $localPedidoId;
                        }
                        $items[] = $s;
                    }

                    $page++;
                } while ($page <= $lastPage && $page <= $maxPages);

                $exitosos++;
            } catch (Exception $e) {
                $errors[] = ($providerData['nombre'] ?? "Proveedor #{$pid}") . ': ' . $e->getMessage();
                error_log("consultarEnviosHLExpressAutorizados provider {$pid} error: " . $e->getMessage());
            }
        }

        if ($exitosos === 0 && !empty($errors)) {
            $msg = $totalProvs === 1 ? $errors[0] : implode(' | ', $errors);
            throw new Exception($msg);
        }

        usort($items, static function (array $a, array $b): int {
            return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        });

        return $items;
    }

    /**
     * Consulta las novedades de HL Express autorizadas para el usuario en sesión.
     */
    private function consultarNovedadesHLExpressAutorizadas(array $filtersBase): array
    {
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../utils/permissions.php';

        $userId  = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdmin = isSuperAdmin();

        if (!$isAdmin && $userId <= 0) {
            throw new Exception('Sesión no autorizada.', 401);
        }

        $db  = (new Conexion())->conectar();
        $ctx = $this->obtenerContextoHLExpressUsuario($db, $userId, $isAdmin);

        if (empty($ctx['providers'])) {
            return [];
        }

        $items      = [];
        $errors     = [];
        $exitosos   = 0;
        $totalProvs = count($ctx['providers']);

        foreach ($ctx['providers'] as $pid => $providerData) {
            try {
                $hlExpress  = $this->instanciarHLExpressDesdeRow($providerData);
                $allowedSet = $ctx['allowed_by_provider'][$pid] ?? [];

                $apiFilters          = $filtersBase;
                $apiFilters['limit'] = 1000;
                unset($apiFilters['page']);

                $result = $hlExpress->getIncidentsFiltered($apiFilters);
                $rows   = $result['data'] ?? [];

                foreach ($rows as $inc) {
                    if (!is_array($inc)) {
                        continue;
                    }
                    $localPedidoId = null;
                    if (!$isAdmin) {
                        $localPedidoId = $this->resolverPedidoAutorizadoDeItemHL($inc, $allowedSet, true);
                        if ($localPedidoId === null) {
                            continue;
                        }
                    }
                    $inc['_provider_id'] = (int)$pid;
                    if ($localPedidoId !== null) {
                        $inc['_local_pedido_id'] = $localPedidoId;
                    }
                    $items[] = $inc;
                }

                $exitosos++;
            } catch (Exception $e) {
                $errors[] = ($providerData['nombre'] ?? "Proveedor #{$pid}") . ': ' . $e->getMessage();
                error_log("consultarNovedadesHLExpressAutorizadas provider {$pid} error: " . $e->getMessage());
            }
        }

        if ($exitosos === 0 && !empty($errors)) {
            $msg = $totalProvs === 1 ? $errors[0] : implode(' | ', $errors);
            throw new Exception($msg);
        }

        usort($items, static function (array $a, array $b): int {
            return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        });

        return $items;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HL Express: Listar, Exportar y Resolver Novedades (bulk)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Buscar un pedido local por número de orden.
     * GET logistica/buscarPedidoPorOrden?numero_orden=ORD-001
     * Retorna: { success, id, numero_orden }
     */
    public function buscarPedidoPorOrden() {
        require_once "modelo/pedido.php";
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../utils/permissions.php';

        $userId  = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdmin = isSuperAdmin();
        if (!$isAdmin && $userId <= 0) {
            header('Content-Type: application/json', true, 401);
            echo json_encode(['success' => false, 'message' => 'Sesión no autorizada.']);
            exit;
        }

        $numeroOrden = trim((string)($_GET['numero_orden'] ?? ''));
        $shipmentId  = trim((string)($_GET['shipment_id'] ?? ''));
        if ($numeroOrden === '' && $shipmentId === '') {
            header('Content-Type: application/json', true, 400);
            echo json_encode(['success' => false, 'message' => 'Parámetro numero_orden o shipment_id requerido.']);
            exit;
        }

        $db     = (new Conexion())->conectar();
        $pedido = null;

        // 0. Prioridad: búsqueda exacta por shipment_id / external_order_id en forwarding_log de HL Express
        if ($shipmentId !== '') {
            try {
                $sqlSid = "
                    SELECT p.id, p.numero_orden, p.id_proveedor, p.id_cliente
                    FROM forwarding_log fl
                    INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                    INNER JOIN pedidos p ON p.id = fl.id_pedido
                    WHERE fp.slug = 'hlexpress'
                      AND fl.status = 'success'
                      AND (JSON_UNQUOTE(JSON_EXTRACT(fl.response_payload, '$.id')) = :sid1 OR fl.external_order_id = :sid2)
                ";
                $paramsSid = [':sid1' => $shipmentId, ':sid2' => $shipmentId];
                if (!$isAdmin) {
                    $sqlSid .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                    $paramsSid[':uid1'] = $userId;
                    $paramsSid[':uid2'] = $userId;
                }
                $sqlSid .= " ORDER BY fl.id DESC LIMIT 1";
                $stSid = $db->prepare($sqlSid);
                $stSid->execute($paramsSid);
                $pedido = $stSid->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Exception $e) {
                error_log('[buscarPedidoPorOrden] Lookup shipment_id error: ' . $e->getMessage());
            }
        }

        // 1. Búsqueda por numero_orden respetando propiedad del pedido
        if (!$pedido && $numeroOrden !== '') {
            $buscar = ltrim($numeroOrden, '#');
            $candidatos = [$buscar, '#' . $buscar];
            if (preg_match('/^[A-Za-z]+(\d+)$/', $buscar, $mMatch)) {
                $candidatos[] = $mMatch[1];
            }
            $candidatos = array_values(array_unique(array_filter($candidatos, static fn($v) => $v !== '')));

            foreach ($candidatos as $cand) {
                $sqlOrd = "SELECT p.id, p.numero_orden, p.id_proveedor, p.id_cliente FROM pedidos p WHERE p.numero_orden = :ord";
                $paramsOrd = [':ord' => $cand];
                if (!$isAdmin) {
                    $sqlOrd .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                    $paramsOrd[':uid1'] = $userId;
                    $paramsOrd[':uid2'] = $userId;
                }
                $sqlOrd .= " ORDER BY p.id DESC LIMIT 1";
                $stOrd = $db->prepare($sqlOrd);
                $stOrd->execute($paramsOrd);
                $rowOrd = $stOrd->fetch(PDO::FETCH_ASSOC);
                if ($rowOrd) {
                    $pedido = $rowOrd;
                    break;
                }
            }

            // 2. Fallback en forwarding_log (con filtro de dueño cuando no es admin)
            if (!$pedido) {
                try {
                    $sqlF1 = "
                        SELECT p.id, p.numero_orden, p.id_proveedor, p.id_cliente
                        FROM forwarding_log fl
                        INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                        INNER JOIN pedidos p ON p.id = fl.id_pedido
                        WHERE fp.slug = 'hlexpress'
                          AND fl.status = 'success'
                          AND JSON_UNQUOTE(JSON_EXTRACT(fl.response_payload, '$.order_number')) = :on
                    ";
                    $paramsF1 = [':on' => $buscar];
                    if (!$isAdmin) {
                        $sqlF1 .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                        $paramsF1[':uid1'] = $userId;
                        $paramsF1[':uid2'] = $userId;
                    }
                    $sqlF1 .= " ORDER BY fl.id DESC LIMIT 1";
                    $stmt = $db->prepare($sqlF1);
                    $stmt->execute($paramsF1);
                    $pedido = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

                    if (!$pedido) {
                        $sqlF2 = "
                            SELECT p.id, p.numero_orden, p.id_proveedor, p.id_cliente
                            FROM pedidos p
                            INNER JOIN forwarding_log fl ON fl.id_pedido = p.id
                            INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                            WHERE fp.slug = 'hlexpress'
                              AND fl.status = 'success'
                              AND :on LIKE CONCAT('%', p.numero_orden)
                        ";
                        $paramsF2 = [':on' => $buscar];
                        if (!$isAdmin) {
                            $sqlF2 .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                            $paramsF2[':uid1'] = $userId;
                            $paramsF2[':uid2'] = $userId;
                        }
                        $sqlF2 .= " ORDER BY fl.id DESC LIMIT 1";
                        $stmt2 = $db->prepare($sqlF2);
                        $stmt2->execute($paramsF2);
                        $pedido = $stmt2->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                } catch (Exception $e) {
                    error_log('[buscarPedidoPorOrden] Fallback forwarding_log error: ' . $e->getMessage());
                }
            }
        }

        if (!$pedido) {
            $ref = $numeroOrden !== '' ? $numeroOrden : $shipmentId;
            header('Content-Type: application/json', true, 404);
            echo json_encode(['success' => false, 'message' => "Pedido '{$ref}' no encontrado o no pertenece a tu cuenta."]);
            exit;
        }
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'id' => (int)$pedido['id'], 'numero_orden' => $pedido['numero_orden']]);
        exit;
    }


    /**
     * Listar todas las novedades activas de HL Express (paginado).
     * GET logistica/listarNovedadesHLExpress
     * Params: page, limit, is_solved, order_number, tracking_number, start_date, end_date, status_id
     */
    public function listarNovedadesHLExpress() {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
            exit;
        }

        try {
            $requestedPage  = max(1, (int)($_GET['page']  ?? 1));
            $requestedLimit = min(50, max(10, (int)($_GET['limit'] ?? 20)));

            $filters = [];
            if (!empty($_GET['is_solved']))       $filters['is_solved']       = $_GET['is_solved'];
            if (!empty($_GET['order_number']))    $filters['order_number']    = trim($_GET['order_number']);
            if (!empty($_GET['tracking_number'])) $filters['tracking_number'] = trim($_GET['tracking_number']);
            if (!empty($_GET['start_date']))      $filters['start_date']      = trim($_GET['start_date']);
            if (!empty($_GET['end_date']))        $filters['end_date']        = trim($_GET['end_date']);
            if (!empty($_GET['status_id']))       $filters['status_id']       = (int)$_GET['status_id'];

            // Por defecto solo mostramos no resueltas
            if (!isset($filters['is_solved'])) {
                $filters['is_solved'] = 'No';
            }

            $allItems    = $this->consultarNovedadesHLExpressAutorizadas($filters);
            $total       = count($allItems);
            $lastPage    = max(1, (int)ceil($total / $requestedLimit));
            $currentPage = min($requestedPage, $lastPage);
            $paged       = array_slice($allItems, ($currentPage - 1) * $requestedLimit, $requestedLimit);

            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success'      => true,
                'data'         => array_values($paged),
                'total'        => $total,
                'current_page' => $currentPage,
                'last_page'    => $lastPage,
                'per_page'     => $requestedLimit,
            ]);
            exit;

        } catch (Exception $e) {
            error_log("LogisticaController::listarNovedadesHLExpress error: " . $e->getMessage());
            $httpCode = in_array((int)$e->getCode(), [401, 403], true) ? (int)$e->getCode() : 500;
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json', true, $httpCode);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    /**
     * Consultar detalle completo de un envío de HL Express por su ID.
     * GET logistica/consultarDetalleEnvioHLExpress/<shipmentId>
     */
    public function consultarDetalleEnvioHLExpress($shipmentId) {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
            exit;
        }

        ob_start();

        require_once "modelo/forwarding.php";
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../utils/permissions.php';

        try {
            $shipmentId = trim((string)$shipmentId);
            if ($shipmentId === '') {
                throw new Exception("ID de envío de HL Express no proporcionado.", 400);
            }

            $userId  = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
            $isAdmin = isSuperAdmin();
            if (!$isAdmin && $userId <= 0) {
                throw new Exception("Sesión no autorizada.", 401);
            }

            $db = (new Conexion())->conectar();
            $sql = "
                SELECT fl.id_provider
                FROM forwarding_log fl
                INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                INNER JOIN pedidos p ON p.id = fl.id_pedido
                WHERE fp.slug = 'hlexpress'
                  AND fl.status = 'success'
                  AND (JSON_UNQUOTE(JSON_EXTRACT(fl.response_payload, '$.id')) = :sid1 OR fl.external_order_id = :sid2)
            ";
            $params = [':sid1' => $shipmentId, ':sid2' => $shipmentId];
            if (!$isAdmin) {
                $sql .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                $params[':uid1'] = $userId;
                $params[':uid2'] = $userId;
            }
            $sql .= " ORDER BY fl.id DESC LIMIT 1";
            $stLog = $db->prepare($sql);
            $stLog->execute($params);
            $matchedProviderId = (int)($stLog->fetchColumn() ?: 0);

            $shipment = null;
            if ($matchedProviderId > 0) {
                $providerData = ForwardingModel::obtenerProveedorPorId($matchedProviderId);
                if (!$providerData) {
                    throw new Exception("Proveedor HL Express no configurado en la plataforma.");
                }
                $hlExpress = $this->instanciarHLExpressDesdeRow($providerData);
                $shipment  = $hlExpress->getShipmentById($shipmentId);
            } elseif (!$isAdmin) {
                throw new Exception("No tienes permisos para consultar este envío de HL Express.", 403);
            } else {
                // SuperAdmin: si no está en forwarding_log, probar provider_id explícito y luego todas las cuentas activas
                $hintProviderId = (int)($_GET['provider_id'] ?? 0);
                $candidates = [];
                if ($hintProviderId > 0) {
                    $hintRow = ForwardingModel::obtenerProveedorPorId($hintProviderId);
                    if ($hintRow && ($hintRow['slug'] ?? '') === 'hlexpress' && (int)($hintRow['activo'] ?? 0) === 1) {
                        $candidates[$hintProviderId] = $hintRow;
                    }
                }
                $stAll = $db->query("SELECT * FROM forwarding_providers WHERE slug = 'hlexpress' AND activo = 1 ORDER BY id ASC");
                foreach ($stAll->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $rid = (int)$row['id'];
                    if (!isset($candidates[$rid])) {
                        $candidates[$rid] = $row;
                    }
                }
                if (empty($candidates)) {
                    throw new Exception("Proveedor HL Express no configurado en la plataforma.");
                }
                $lastErr = null;
                foreach ($candidates as $candRow) {
                    try {
                        $hlExpress = $this->instanciarHLExpressDesdeRow($candRow);
                        $shipment  = $hlExpress->getShipmentById($shipmentId);
                        if (is_array($shipment) && !empty($shipment)) {
                            break;
                        }
                    } catch (Exception $eCand) {
                        $lastErr = $eCand;
                    }
                }
                if ($shipment === null) {
                    throw $lastErr ?? new Exception("No se encontró el envío en ninguna cuenta activa de HL Express.");
                }
            }

            // Extraer historial de estados y obtener el último evento registrado
            $history = $shipment['shipment_status_history'] ?? [];
            $ultimoEstado = null;
            if (is_array($history) && !empty($history)) {
                // Tomar el último elemento del array
                $ultimoEstado = end($history);
            }

            $motivoRetorno = $ultimoEstado['shipment_return_reason']['name'] ?? null;
            $observaciones = $ultimoEstado['observations'] ?? null;

            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success'         => true,
                'shipment'        => $shipment,
                'ultimo_estado'   => $ultimoEstado,
                'novedad_detalle' => [
                    'motivo_retorno' => $motivoRetorno,
                    'motivo_id'      => $ultimoEstado['shipment_return_reason']['id'] ?? null,
                    'observaciones'  => $observaciones,
                    'fecha'          => $ultimoEstado['created_at'] ?? null,
                    'estado_id'      => $ultimoEstado['shipment_status_id'] ?? ($shipment['shipment_status_id'] ?? null),
                    'estado_nombre'  => $ultimoEstado['shipment_status']['name'] ?? null,
                ],
                'history'         => is_array($history) ? array_values($history) : [],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;

        } catch (Exception $e) {
            error_log("LogisticaController::consultarDetalleEnvioHLExpress error: " . $e->getMessage());
            $httpCode = in_array((int)$e->getCode(), [400, 401, 403], true) ? (int)$e->getCode() : 500;
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json', true, $httpCode);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    /**
     * Listar envíos de HL Express con filtros y paginación real.
     * GET logistica/listarEnviosHLExpress
     * Params: page, limit, status_id, tracking_number, order_number, start_date, end_date
     */
    public function listarEnviosHLExpress() {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
            exit;
        }

        try {
            $requestedPage  = max(1, (int)($_GET['page']  ?? 1));
            $requestedLimit = min(50, max(10, (int)($_GET['limit'] ?? 20)));

            $filters = [];
            if (!empty($_GET['status_id']))       $filters['status_id']       = (int)$_GET['status_id'];
            if (!empty($_GET['tracking_number'])) $filters['tracking_number'] = trim($_GET['tracking_number']);
            if (!empty($_GET['order_number']))    $filters['order_number']    = trim($_GET['order_number']);
            if (!empty($_GET['start_date']))      $filters['start_date']      = trim($_GET['start_date']);
            if (!empty($_GET['end_date']))        $filters['end_date']        = trim($_GET['end_date']);

            $allItems    = $this->consultarEnviosHLExpressAutorizados($filters);
            $total       = count($allItems);
            $lastPage    = max(1, (int)ceil($total / $requestedLimit));
            $currentPage = min($requestedPage, $lastPage);
            $paged       = array_slice($allItems, ($currentPage - 1) * $requestedLimit, $requestedLimit);

            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success'      => true,
                'data'         => array_values($paged),
                'total'        => $total,
                'current_page' => $currentPage,
                'last_page'    => $lastPage,
                'per_page'     => $requestedLimit,
            ]);
            exit;

        } catch (Exception $e) {
            error_log("LogisticaController::listarEnviosHLExpress error: " . $e->getMessage());
            $httpCode = in_array((int)$e->getCode(), [401, 403], true) ? (int)$e->getCode() : 500;
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json', true, $httpCode);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    /**
     * Exportar novedades activas de HL Express a Excel.
     * GET logistica/exportarNovedadesExcel
     */
    public function exportarNovedadesExcel() {
        require_once "modelo/pedido.php";
        require_once "modelo/forwarding.php";
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../vendor/autoload.php';

        try {
            $isAdmin = isSuperAdmin();
            $filters = [];
            $filters['is_solved'] = !empty($_GET['is_solved']) ? trim($_GET['is_solved']) : 'No';
            if (!empty($_GET['order_number']))    $filters['order_number']    = trim($_GET['order_number']);
            if (!empty($_GET['tracking_number'])) $filters['tracking_number'] = trim($_GET['tracking_number']);
            if (!empty($_GET['start_date']))      $filters['start_date']      = trim($_GET['start_date']);
            if (!empty($_GET['end_date']))        $filters['end_date']        = trim($_GET['end_date']);
            if (!empty($_GET['status_id']))       $filters['status_id']       = (int)$_GET['status_id'];

            $allIncidents = $this->consultarNovedadesHLExpressAutorizadas($filters);
            $hlProvidersCache = [];

            // Crear spreadsheet
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Novedades HL Express');

            $boldStyle = [
                'font' => ['bold' => true],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FFC000']],
            ];
            $infoStyle = [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '2E75B6']],
            ];

            // Columnas base (A–K) informativas + Columnas de resolución (L–Q)
            $headers = [
                'A1' => 'FECHA DE LA ORDEN',
                'B1' => 'NOMBRE Y APELLIDOS',
                'C1' => 'TELEFONO',
                'D1' => 'GUIA',
                'E1' => 'ESTATUS',
                'F1' => 'DEPARTAMENTO',
                'G1' => 'CIUDAD',
                'H1' => 'FECHA DE NOVEDAD 1',
                'I1' => 'HORA DE NOVEDAD 1',
                'J1' => 'NOVEDAD 1',
                'K1' => 'NUMERO_ORDEN',
                // Columnas a rellenar / revisar por el usuario:
                'L1' => 'ACCION',
                'M1' => 'NUEVA_SOLUCION',
                'N1' => 'NUEVO_NOMBRE',
                'O1' => 'NUEVO_TELEFONO',
                'P1' => 'NUEVA_DIRECCION',
                'Q1' => 'NUEVO_CODE_CITY',
            ];

            foreach ($headers as $cell => $label) {
                $sheet->setCellValue($cell, $label);
                $col = substr($cell, 0, 1);
                // Columnas de resolución (L–Q) en azul, columnas informativas (A–K) en naranja
                $sheet->getStyle($cell)->applyFromArray(ord($col) >= ord('L') ? $infoStyle : $boldStyle);
            }

            // Añadir comentario en celda L1 explicando valores válidos
            $comment = $sheet->getComment('L1');
            $comment->getText()->createTextRun('Valores válidos: reintentar | devolver');

            $row = 2;
            foreach ($allIncidents as $inc) {
                $shipment = $inc['shipment'] ?? [];
                $dest     = $shipment['shipment_destination'] ?? [];

                // 1. Buscar pedido local autorizado (priorizar _local_pedido_id resuelto por forwarding_log)
                $pedLoc = null;
                if (!empty($inc['_local_pedido_id'])) {
                    $pedLoc = (new PedidosModel())->obtenerPedidoPorId((int)$inc['_local_pedido_id']);
                } elseif ($isAdmin) {
                    $cleanOrd = ltrim($shipment['order_number'] ?? '', '#');
                    if (preg_match('/^[A-Za-z]+(\d+)$/', $cleanOrd, $mM)) $cleanOrd = $mM[1];
                    $pedLoc = (new PedidosModel())->obtenerPedidoPorNumero($cleanOrd);
                    if (!$pedLoc && !empty($shipment['tracking_number'])) {
                        $pedLoc = (new PedidosModel())->obtenerPedidoPorTracking($shipment['tracking_number']);
                    }
                    if (!$pedLoc && !empty($shipment['order_number'])) {
                        $pedLoc = (new PedidosModel())->obtenerPedidoPorNumero($shipment['order_number']);
                    }
                }

                // 2. Extraer Fecha de la Orden (Prioridad: local fecha_ingreso / created_at -> shipment created_at)
                $rawFechaOrden = $pedLoc['fecha_ingreso'] ?? $pedLoc['created_at'] ?? $shipment['created_at'] ?? null;
                $fechaOrden = '';
                if (!empty($rawFechaOrden)) {
                    try {
                        $dtOrd = new DateTime($rawFechaOrden);
                        if (str_ends_with(trim($rawFechaOrden), 'Z')) {
                            $dtOrd->setTimezone(new DateTimeZone('America/Panama'));
                        }
                        $fechaOrden = $dtOrd->format('d-m-Y');
                    } catch (Exception $eOrd) {
                        $fechaOrden = substr($rawFechaOrden, 0, 10);
                    }
                }

                // 3. Extraer Departamento y Ciudad
                $rawAddr = $dest['raw_address'] ?? $dest['address'] ?? '';
                $parts = array_map('trim', explode(',', $rawAddr));
                $depto = $dest['state']['name'] ?? $dest['city']['state']['name'] ?? ($pedLoc['departmentName'] ?? '');
                if (empty($depto) && isset($parts[1]) && !empty($parts[1])) {
                    $depto = $parts[1];
                }
                $ciudad = $dest['city']['name'] ?? ($pedLoc['municipalitiesName'] ?? '');
                if (empty($ciudad) && isset($parts[2]) && !empty($parts[2])) {
                    $ciudad = $parts[2];
                }

                // 4. Extraer Fecha y Hora de la Novedad
                $fechaNovedad = '';
                $horaNovedad  = '';
                if (!empty($inc['created_at'])) {
                    try {
                        $dtNov = new DateTime($inc['created_at']);
                        if (str_ends_with(trim($inc['created_at']), 'Z')) {
                            $dtNov->setTimezone(new DateTimeZone('America/Panama'));
                        }
                        $fechaNovedad = $dtNov->format('d-m-Y');
                        $horaNovedad  = $dtNov->format('H:i');
                    } catch (Exception $eNov) {
                        $fechaNovedad = substr($inc['created_at'], 0, 10);
                    }
                }

                // 5. Motivo de la novedad
                $novedadMotivo = $inc['shipment_return_reason']['name']
                              ?? $inc['shipment_return_reason_name']
                              ?? $inc['return_reason']['name']
                              ?? $inc['reason_name']
                              ?? $inc['reason']
                              ?? $inc['novedad']
                              ?? $inc['ultimo_evento']
                              ?? $inc['description']
                              ?? '';

                if (empty($novedadMotivo) && !empty($shipment['id'])) {
                    try {
                        $provIdRow = (int)($inc['_provider_id'] ?? 0);
                        if ($provIdRow > 0) {
                            if (!array_key_exists($provIdRow, $hlProvidersCache)) {
                                $pRowCache = ForwardingModel::obtenerProveedorPorId($provIdRow);
                                $hlProvidersCache[$provIdRow] = $pRowCache ? $this->instanciarHLExpressDesdeRow($pRowCache) : null;
                            }
                            $hlProvRow = $hlProvidersCache[$provIdRow];
                            if ($hlProvRow) {
                                $detHL = $hlProvRow->getShipmentById($shipment['id']);
                                $history = $detHL['shipment_status_history'] ?? [];
                                if (is_array($history) && !empty($history)) {
                                    $lastH = end($history);
                                    $novedadMotivo = $lastH['shipment_return_reason']['name'] ?? $lastH['observations'] ?? '';
                                }
                            }
                        }
                    } catch (Exception $eDet) {}
                }

                // 6. Código de ciudad (pre-rellenado para resolución)
                $cityCodePre = $dest['city_dane_code'] ?? $dest['zip_code'] ?? $dest['code_city'] ?? ($pedLoc['code_city'] ?? $pedLoc['codigo_postal'] ?? '');

                $sheet->setCellValue("A{$row}", $fechaOrden);
                $sheet->setCellValue("B{$row}", $dest['full_name']           ?? ($pedLoc['destinatario'] ?? ''));
                $sheet->setCellValue("C{$row}", $dest['phone_number']        ?? ($pedLoc['telefono'] ?? ''));
                $sheet->setCellValue("D{$row}", $shipment['tracking_number'] ?? ($pedLoc['numero_traking'] ?? ''));
                $sheet->setCellValue("E{$row}", $inc['incident_type']['name'] ?? ($inc['status'] ?? 'NOVEDAD'));
                $sheet->setCellValue("F{$row}", $depto);
                $sheet->setCellValue("G{$row}", $ciudad);
                $sheet->setCellValue("H{$row}", $fechaNovedad);
                $sheet->setCellValue("I{$row}", $horaNovedad);
                $sheet->setCellValue("J{$row}", $novedadMotivo);
                $sheet->setCellValue("K{$row}", $shipment['order_number']    ?? ($pedLoc['numero_orden'] ?? ''));
                // L–Q quedan para que el usuario las llene/revise
                $sheet->setCellValue("L{$row}", ''); // accion
                $sheet->setCellValue("M{$row}", ''); // nueva_solucion
                $sheet->setCellValue("N{$row}", $dest['full_name']    ?? ($pedLoc['destinatario'] ?? '')); // nuevo_nombre (pre-rellenado)
                $sheet->setCellValue("O{$row}", $dest['phone_number'] ?? ($pedLoc['telefono'] ?? ''));     // nuevo_telefono (pre-rellenado)
                $sheet->setCellValue("P{$row}", $dest['address']      ?? ($pedLoc['direccion'] ?? ''));    // nueva_direccion (pre-rellenado)
                $sheet->setCellValue("Q{$row}", $cityCodePre);                                             // nuevo_code_city (pre-rellenado)

                $row++;
            }

            // Auto-size columnas
            foreach (range('A', 'Q') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }
            $sheet->getColumnDimension('B')->setAutoSize(false)->setWidth(25);
            $sheet->getColumnDimension('D')->setAutoSize(false)->setWidth(18);
            $sheet->getColumnDimension('F')->setAutoSize(false)->setWidth(20);
            $sheet->getColumnDimension('G')->setAutoSize(false)->setWidth(20);
            $sheet->getColumnDimension('J')->setAutoSize(false)->setWidth(35);
            $sheet->getColumnDimension('M')->setAutoSize(false)->setWidth(35);
            $sheet->getColumnDimension('P')->setAutoSize(false)->setWidth(40);
            $sheet->getColumnDimension('Q')->setAutoSize(false)->setWidth(20);

            // Fijar la primera fila como encabezado
            $sheet->freezePane('A2');

            // ── Hoja 2: Instrucciones de uso ─────────────────────────────────────
            $instrSheet = $spreadsheet->createSheet();
            $instrSheet->setTitle('Instrucciones');
            $spreadsheet->setActiveSheetIndex(0); // volver al índice 0 después

            // Estilos para la hoja de instrucciones
            $titleStyle = [
                'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                           'startColor' => ['rgb' => '1F4E79']],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ];
            $sectionStyle = [
                'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                           'startColor' => ['rgb' => '2E75B6']],
            ];
            $colHeaderStyle = [
                'font' => ['bold' => true],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                           'startColor' => ['rgb' => 'D6E4F0']],
                'borders' => ['bottom' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                                           'color' => ['rgb' => '2E75B6']]],
            ];
            $infoRowStyle = [
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                           'startColor' => ['rgb' => 'FFF2CC']],
            ];
            $editRowStyle = [
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                           'startColor' => ['rgb' => 'DDEEFF']],
            ];
            $warnStyle = [
                'font' => ['bold' => true, 'color' => ['rgb' => 'C00000']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                           'startColor' => ['rgb' => 'FFE0E0']],
            ];

            // Título principal
            $instrSheet->mergeCells('A1:D1');
            $instrSheet->setCellValue('A1', '📋  INSTRUCCIONES DE USO — Novedades HL Express');
            $instrSheet->getStyle('A1')->applyFromArray($titleStyle);
            $instrSheet->getRowDimension(1)->setRowHeight(28);

            // Subtítulo
            $instrSheet->mergeCells('A2:D2');
            $instrSheet->setCellValue('A2', 'Complete las columnas azules (L–Q) en la hoja "Novedades HL Express" y suba el archivo para procesar las resoluciones.');
            $instrSheet->getStyle('A2')->getFont()->setItalic(true)->setSize(10);
            $instrSheet->getRowDimension(2)->setRowHeight(18);

            // ── Sección 1: Descripción de columnas informativas ──
            $instrSheet->mergeCells('A4:D4');
            $instrSheet->setCellValue('A4', 'COLUMNAS INFORMATIVAS (no editar — fondo naranja)');
            $instrSheet->getStyle('A4')->applyFromArray($sectionStyle);

            $instrSheet->setCellValue('A5', 'Columna');
            $instrSheet->setCellValue('B5', 'Nombre');
            $instrSheet->setCellValue('C5', 'Descripción');
            $instrSheet->setCellValue('D5', 'Ejemplo');
            $instrSheet->getStyle('A5:D5')->applyFromArray($colHeaderStyle);

            $infoColumns = [
                ['A', 'FECHA DE LA ORDEN',   'Fecha de creación del pedido en formato DD-MM-YYYY.',      '17-08-2026'],
                ['B', 'NOMBRE Y APELLIDOS',  'Nombre completo del destinatario del envío.',              'Orlando Pérez'],
                ['C', 'TELEFONO',            'Teléfono de contacto del destinatario.',                   '67812882'],
                ['D', 'GUIA',                'Número de tracking/guía de HL Express (WPA...).',          'WPA2000963046'],
                ['E', 'ESTATUS',             'Estado actual del envío en HL Express.',                   'NOVEDAD'],
                ['F', 'DEPARTAMENTO',        'Departamento o provincia de destino.',                    'PANAMA'],
                ['G', 'CIUDAD',              'Ciudad o municipio de destino.',                           'BETHANIA'],
                ['H', 'FECHA DE NOVEDAD 1',  'Fecha en que ocurrió el evento de novedad (DD-MM-YYYY).',  '18-08-2026'],
                ['I', 'HORA DE NOVEDAD 1',   'Hora en que se registró la novedad (HH:mm).',              '15:15'],
                ['J', 'NOVEDAD 1',           'Motivo o causa de la novedad registrada.',                 'No contesta Cliente.'],
                ['K', 'NUMERO_ORDEN',        'Número de orden interno asociado al envío.',               'ORD-20726'],
            ];

            $r = 6;
            foreach ($infoColumns as [$col, $name, $desc, $ex]) {
                $instrSheet->setCellValue("A{$r}", $col);
                $instrSheet->setCellValue("B{$r}", $name);
                $instrSheet->setCellValue("C{$r}", $desc);
                $instrSheet->setCellValue("D{$r}", $ex);
                $instrSheet->getStyle("A{$r}:D{$r}")->applyFromArray($infoRowStyle);
                $r++;
            }

            // ── Sección 2: Columnas a rellenar ──
            $r++;
            $instrSheet->mergeCells("A{$r}:D{$r}");
            $instrSheet->setCellValue("A{$r}", 'COLUMNAS A COMPLETAR (fondo azul — obligatorias para procesar)');
            $instrSheet->getStyle("A{$r}:D{$r}")->applyFromArray($sectionStyle);
            $r++;

            $instrSheet->setCellValue("A{$r}", 'Columna');
            $instrSheet->setCellValue("B{$r}", 'Nombre');
            $instrSheet->setCellValue("C{$r}", 'Descripción');
            $instrSheet->setCellValue("D{$r}", 'Valores válidos / Ejemplo');
            $instrSheet->getStyle("A{$r}:D{$r}")->applyFromArray($colHeaderStyle);
            $r++;

            $editColumns = [
                ['L', 'ACCION',          '⚠️ OBLIGATORIO. Define si se reintenta la entrega o se devuelve al remitente.',
                                         'reintentar   ó   devolver'],
                ['M', 'NUEVA_SOLUCION',  'Instrucciones u observaciones para el operador de HL Express (cómo entregar, nuevo punto, etc.).',
                                         'Llamar al cliente antes de ir. Dejar con vecino si no contesta.'],
                ['N', 'NUEVO_NOMBRE',    'Nombre del destinatario actualizado (opcional si no cambió).',
                                         'Orlando Pérez'],
                ['O', 'NUEVO_TELEFONO',  'Teléfono de contacto actualizado (opcional si no cambió).',
                                         '67812882'],
                ['P', 'NUEVA_DIRECCION', 'Dirección de entrega actualizada (opcional si no cambió).',
                                         'Calle 8 Nte, Casa 12, Bethania'],
                ['Q', 'NUEVO_CODE_CITY', 'Código de ciudad actualizado HL Express (opcional si no cambió).',
                                         '100075918'],
            ];

            foreach ($editColumns as [$col, $name, $desc, $ex]) {
                $instrSheet->setCellValue("A{$r}", $col);
                $instrSheet->setCellValue("B{$r}", $name);
                $instrSheet->setCellValue("C{$r}", $desc);
                $instrSheet->setCellValue("D{$r}", $ex);
                $instrSheet->getStyle("A{$r}:D{$r}")->applyFromArray($editRowStyle);
                $r++;
            }

            // ── Sección 3: Reglas de la columna "ACCION" ──
            $r++;
            $instrSheet->mergeCells("A{$r}:D{$r}");
            $instrSheet->setCellValue("A{$r}", 'VALORES VÁLIDOS PARA LA COLUMNA "ACCION"');
            $instrSheet->getStyle("A{$r}:D{$r}")->applyFromArray($sectionStyle);
            $r++;

            $instrSheet->setCellValue("A{$r}", 'reintentar');
            $instrSheet->setCellValue("B{$r}", 'HL Express volverá a intentar la entrega con la información actualizada (nombre, teléfono, dirección, instrucciones).');
            $instrSheet->mergeCells("B{$r}:D{$r}");
            $instrSheet->getStyle("A{$r}:D{$r}")->applyFromArray(['fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E2EFDA']]]);
            $instrSheet->getStyle("A{$r}")->getFont()->setBold(true);
            $r++;

            $instrSheet->setCellValue("A{$r}", 'devolver');
            $instrSheet->setCellValue("B{$r}", 'El paquete será devuelto al remitente. No se necesitan datos adicionales (nombre/teléfono/dirección).');
            $instrSheet->mergeCells("B{$r}:D{$r}");
            $instrSheet->getStyle("A{$r}:D{$r}")->applyFromArray(['fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'FCE4D6']]]);
            $instrSheet->getStyle("A{$r}")->getFont()->setBold(true);
            $r++;

            // ── Sección 4: Advertencias ──
            $r++;
            $instrSheet->mergeCells("A{$r}:D{$r}");
            $instrSheet->setCellValue("A{$r}", '⚠️  IMPORTANTE — Antes de subir el archivo');
            $instrSheet->getStyle("A{$r}:D{$r}")->applyFromArray($warnStyle);
            $r++;

            $warns = [
                '• No elimine ni reordene columnas. El sistema las procesa por posición o encabezado.',
                '• No cambie los valores de las columnas A–K (información de lectura).',
                '• La columna "ACCION" (L) debe contener exactamente: reintentar  o  devolver (en minúsculas).',
                '• Si deja "ACCION" en blanco, esa fila será ignorada al procesar.',
                '• Los campos NUEVO_NOMBRE, NUEVO_TELEFONO y NUEVA_DIRECCION vienen pre-rellenados; solo modifíquelos si hay cambios.',
                '• El archivo se procesa en lote: todas las filas con "ACCION" completada serán enviadas a HL Express.',
            ];
            foreach ($warns as $w) {
                $instrSheet->mergeCells("A{$r}:D{$r}");
                $instrSheet->setCellValue("A{$r}", $w);
                $instrSheet->getStyle("A{$r}")->getFont()->setSize(9);
                $r++;
            }

            // Auto-size instrSheet
            $instrSheet->getColumnDimension('A')->setWidth(12);
            $instrSheet->getColumnDimension('B')->setWidth(25);
            $instrSheet->getColumnDimension('C')->setWidth(70);
            $instrSheet->getColumnDimension('D')->setWidth(45);
            foreach (range(1, $r) as $rowIdx) {
                $instrSheet->getRowDimension($rowIdx)->setRowHeight(16);
            }
            $instrSheet->getRowDimension(1)->setRowHeight(28);
            $instrSheet->getStyle("C1:D{$r}")->getAlignment()
                ->setWrapText(true)
                ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP);

            // Asegurar que la primera hoja quede activa al abrir
            $spreadsheet->setActiveSheetIndex(0);
            // ── Fin hoja instrucciones ────────────────────────────────────────────

            $timestamp = date('Ymd_Hi');
            $filename  = "novedades_hlexpress_{$timestamp}.xlsx";

            if (ob_get_length()) ob_clean();
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header("Content-Disposition: attachment; filename=\"{$filename}\"");
            header('Cache-Control: max-age=0');

            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save('php://output');
            exit;

        } catch (Exception $e) {
            error_log("LogisticaController::exportarNovedadesExcel error: " . $e->getMessage());
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json', true, 500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    /**
     * Proxy seguro para servir el PDF de guía de HL Express.
     * GET logistica/proxyGuiaPDF?url=<ruta_relativa>
     *
     * El iframe no puede cargar PDFs de dominios externos con X-Frame-Options.
     * Este proxy descarga el PDF en el backend (con la API Key) y lo sirve
     * desde nuestro propio dominio para que el iframe funcione sin restricciones.
     */
    public function proxyGuiaPDF() {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            http_response_code(405); exit;
        }

        $input = trim($_GET['url'] ?? $_GET['path'] ?? '');
        if (empty($input)) {
            http_response_code(400);
            echo 'Parámetro url o path requerido.';
            exit;
        }

        require_once "modelo/forwarding.php";
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../utils/permissions.php';

        $userId  = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdmin = isSuperAdmin();
        if (!$isAdmin && $userId <= 0) {
            http_response_code(403);
            echo 'No autorizado.';
            exit;
        }

        try {
            $db              = (new Conexion())->conectar();
            $normalizedInput = $this->normalizarRutaGuiaHL($input);
            $trackingHint    = trim((string)($_GET['tracking'] ?? ''));

            // Extraer identificador del PDF (key o nombre de archivo) para acotar la búsqueda en SQL
            $needle = '';
            $decodedInput = rawurldecode($input);
            if (preg_match('/([0-9a-f\-]{20,}\.pdf)/i', $decodedInput, $mPdf)) {
                $needle = $mPdf[1];
            } elseif (preg_match('/key=([^&]+)/i', $input, $mKey)) {
                $needle = basename(rawurldecode($mKey[1]));
            }

            $sql = "
                SELECT fl.id_provider,
                       JSON_UNQUOTE(JSON_EXTRACT(fl.response_payload, '$.guide_link')) AS guide_link
                FROM forwarding_log fl
                INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                INNER JOIN pedidos p ON p.id = fl.id_pedido
                WHERE fp.slug = 'hlexpress'
                  AND fl.status = 'success'
            ";
            $params = [];
            if (!$isAdmin) {
                $sql .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                $params[':uid1'] = $userId;
                $params[':uid2'] = $userId;
            }
            if ($needle !== '') {
                $sql .= " AND fl.response_payload LIKE :needle";
                $params[':needle'] = '%' . $needle . '%';
            } elseif ($trackingHint !== '') {
                $sql .= " AND (fl.external_order_id = :trk1 OR p.numero_traking = :trk2)";
                $params[':trk1'] = $trackingHint;
                $params[':trk2'] = $trackingHint;
            }
            $sql .= " ORDER BY fl.id DESC LIMIT 200";

            $stMatch = $db->prepare($sql);
            $stMatch->execute($params);

            $matchedProviderId = 0;
            foreach ($stMatch->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $logGuide = (string)($row['guide_link'] ?? '');
                if ($logGuide !== '' && $this->normalizarRutaGuiaHL($logGuide) === $normalizedInput) {
                    $matchedProviderId = (int)$row['id_provider'];
                    break;
                }
            }

            // Reintento por tracking únicamente si el needle no coincidió por encoding distinto
            if ($matchedProviderId === 0 && $needle !== '' && $trackingHint !== '') {
                $sqlTrk = "
                    SELECT fl.id_provider,
                           JSON_UNQUOTE(JSON_EXTRACT(fl.response_payload, '$.guide_link')) AS guide_link
                    FROM forwarding_log fl
                    INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                    INNER JOIN pedidos p ON p.id = fl.id_pedido
                    WHERE fp.slug = 'hlexpress'
                      AND fl.status = 'success'
                      AND (fl.external_order_id = :trk1 OR p.numero_traking = :trk2)
                ";
                $paramsTrk = [':trk1' => $trackingHint, ':trk2' => $trackingHint];
                if (!$isAdmin) {
                    $sqlTrk .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                    $paramsTrk[':uid1'] = $userId;
                    $paramsTrk[':uid2'] = $userId;
                }
                $sqlTrk .= " ORDER BY fl.id DESC LIMIT 10";
                $stTrk = $db->prepare($sqlTrk);
                $stTrk->execute($paramsTrk);
                foreach ($stTrk->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $logGuide = (string)($row['guide_link'] ?? '');
                    if ($logGuide !== '' && $this->normalizarRutaGuiaHL($logGuide) === $normalizedInput) {
                        $matchedProviderId = (int)$row['id_provider'];
                        break;
                    }
                }
            }

            if ($matchedProviderId > 0) {
                $providerData = ForwardingModel::obtenerProveedorPorId($matchedProviderId);
            } elseif (!$isAdmin) {
                http_response_code(403);
                echo 'No tienes permisos para acceder a esta guía.';
                exit;
            } else {
                $hintProviderId = (int)($_GET['provider_id'] ?? 0);
                $providerData = null;
                if ($hintProviderId > 0) {
                    $hintRow = ForwardingModel::obtenerProveedorPorId($hintProviderId);
                    if ($hintRow && ($hintRow['slug'] ?? '') === 'hlexpress') {
                        $providerData = $hintRow;
                    }
                }
                if (!$providerData) {
                    $providerData = ForwardingModel::obtenerProveedorPorSlug('hlexpress');
                }
            }

            if (!$providerData) throw new Exception('Proveedor no configurado.');

            $credentials = json_decode($providerData['credentials'] ?? '{}', true) ?: [];
            $apiKey = $credentials['password'] ?? $credentials['apiKey'] ?? '';
            $configuredBaseUrl = rtrim($providerData['base_url'] ?? 'https://shippmentapi.hlexpresspanama.com', '/');
            $configuredHost = parse_url($configuredBaseUrl, PHP_URL_HOST);

            if (str_starts_with($input, 'http://') || str_starts_with($input, 'https://')) {
                $inputHost = parse_url($input, PHP_URL_HOST);
                // Validar que el host coincida con el host configurado o hlexpresspanama.com para evitar SSRF
                if ($inputHost !== $configuredHost && !str_ends_with($inputHost ?? '', 'hlexpresspanama.com')) {
                    http_response_code(400);
                    echo 'Host de guía no permitido.';
                    exit;
                }
                $pdfUrl = $input;
            } else {
                $rawPath = ltrim($input, '/');
                $pdfUrl = $configuredBaseUrl . '/' . $rawPath;
            }

            $ch = curl_init($pdfUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_HTTPHEADER     => [
                    'Accept: application/pdf',
                    'X-API-KEY: ' . $apiKey,
                ],
            ]);

            $pdfData   = curl_exec($ch);
            $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) throw new Exception('Error de conexión: ' . $curlError);
            if ($httpCode !== 200) throw new Exception("HL Express devolvió HTTP {$httpCode}.");

            // Servir el PDF desde nuestro dominio (el iframe lo cargará sin restricciones)
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="guia.pdf"');
            header('Content-Length: ' . strlen($pdfData));
            header('Cache-Control: private, max-age=300');
            // NO enviar X-Frame-Options para permitir la carga en iframe
            header_remove('X-Frame-Options');
            echo $pdfData;
            exit;

        } catch (Exception $e) {
            error_log('proxyGuiaPDF error: ' . $e->getMessage());
            http_response_code(502);
            echo 'No se pudo obtener el PDF: ' . $e->getMessage();
            exit;
        }
    }

    /**
     * Exportar envíos filtrados de HL Express a Excel.
     * GET logistica/exportarEnviosExcel
     * Params: status_id, tracking_number, order_number, start_date, end_date
     */
    public function exportarEnviosExcel() {
        require_once __DIR__ . '/../vendor/autoload.php';

        try {
            // Construir filtros desde GET
            $filters = [];
            if (!empty($_GET['status_id']))       $filters['status_id']       = (int)$_GET['status_id'];
            if (!empty($_GET['tracking_number'])) $filters['tracking_number'] = trim($_GET['tracking_number']);
            if (!empty($_GET['order_number']))    $filters['order_number']    = trim($_GET['order_number']);
            if (!empty($_GET['start_date']))      $filters['start_date']      = trim($_GET['start_date']);
            if (!empty($_GET['end_date']))        $filters['end_date']        = trim($_GET['end_date']);

            // Mapa de estados HL Express
            $statusNames = [
                1=>'Guía Generada', 2=>'Bodega Origen', 3=>'En Ruta', 4=>'Entregado',
                5=>'Novedad', 6=>'Cancelado', 8=>'En Camino', 9=>'Devolución Proveedor',
                10=>'Recolección', 11=>'Recogido Transportadora', 12=>'En Tránsito',
                13=>'Bodega Destino', 14=>'Siniestro', 15=>'Incautado',
                16=>'En Proceso Devolución', 17=>'Novedad (En bodega)',
                18=>'Recibido Punto Venta', 19=>'Tránsito Dev. Proveedor',
                20=>'Novedad Devolución', 21=>'Devolución en Bodega',
                22=>'Devolución en Ruta', 23=>'Guía Indemnizada', 25=>'Abandono',
            ];

            // Obtener todos los envíos autorizados para el usuario en sesión
            $allShipments = $this->consultarEnviosHLExpressAutorizados($filters);

            // ── Crear Spreadsheet ─────────────────────────────────────────────
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Envíos HL Express');

            $headerStyle = [
                'font' => ['bold' => true, 'color' => ['rgb' => '000000']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                           'startColor' => ['rgb' => 'BDD7EE']],
                'borders' => ['bottom' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_MEDIUM,
                                           'color' => ['rgb' => '2E75B6']]],
                'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER],
            ];

            $headers = [
                'A1' => 'Tracking / Guía',
                'B1' => 'Número de Orden',
                'C1' => 'Destinatario',
                'D1' => 'Teléfono',
                'E1' => 'Dirección',
                'F1' => 'Ciudad',
                'G1' => 'Estado',
                'H1' => 'COD (¿Sí?)',
                'I1' => 'Total COD',
                'J1' => 'Precio Envío',
                'K1' => 'Link Guía PDF',
                'L1' => 'Fecha Creación',
            ];

            foreach ($headers as $cell => $label) {
                $sheet->setCellValue($cell, $label);
                $sheet->getStyle($cell)->applyFromArray($headerStyle);
            }

            $hlBaseUrl = 'https://shippmentapi.hlexpresspanama.com/';
            $row = 2;
            foreach ($allShipments as $s) {
                $dest   = $s['shipment_destination'] ?? [];
                $city   = $dest['city']['name'] ?? ($s['city']['name'] ?? '');
                $estado = $statusNames[$s['shipment_status_id'] ?? 0] ?? ('Estado #' . ($s['shipment_status_id'] ?? '?'));
                $pdfUrl = !empty($s['guide_link'])
                    ? (str_starts_with($s['guide_link'], 'http') ? $s['guide_link'] : $hlBaseUrl . ltrim($s['guide_link'], '/'))
                    : '';
                $fecha  = !empty($s['created_at'])
                    ? (new \DateTime($s['created_at']))->setTimezone(new \DateTimeZone('America/Panama'))->format('d/m/Y H:i')
                    : '';

                $sheet->setCellValue("A{$row}", $s['tracking_number'] ?? '');
                $sheet->setCellValue("B{$row}", $s['order_number']    ?? '');
                $sheet->setCellValue("C{$row}", $dest['full_name']    ?? '');
                $sheet->setCellValue("D{$row}", $dest['phone_number'] ?? '');
                $sheet->setCellValue("E{$row}", $dest['address']      ?? '');
                $sheet->setCellValue("F{$row}", $city);
                $sheet->setCellValue("G{$row}", $estado);
                $sheet->setCellValue("H{$row}", ($s['is_cod'] ?? false) ? 'Sí' : 'No');
                $sheet->setCellValue("I{$row}", $s['total_cod']       ?? 0);
                $sheet->setCellValue("J{$row}", $s['shipment_price']  ?? 0);
                if ($pdfUrl) {
                    $sheet->getCell("K{$row}")->getHyperlink()->setUrl($pdfUrl);
                    $sheet->setCellValue("K{$row}", 'Ver PDF');
                    $sheet->getStyle("K{$row}")->getFont()->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF0563C1'))->setUnderline(true);
                }
                $sheet->setCellValue("L{$row}", $fecha);

                // Fila alternada
                if ($row % 2 === 0) {
                    $sheet->getStyle("A{$row}:L{$row}")->getFill()
                        ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                        ->getStartColor()->setRGB('F2F9FF');
                }

                // Formato numérico para COD y precio
                $sheet->getStyle("I{$row}")->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle("J{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

                $row++;
            }

            // Auto-size columnas
            foreach (range('A', 'L') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }
            $sheet->getColumnDimension('E')->setAutoSize(false)->setWidth(45);
            $sheet->getColumnDimension('G')->setAutoSize(false)->setWidth(22);

            // Freeze encabezado y auto-filtro
            $sheet->freezePane('A2');
            $sheet->setAutoFilter("A1:L" . max(1, $row - 1));

            // Fila de totales
            if ($row > 2) {
                $totalRow = $row;
                $sheet->setCellValue("H{$totalRow}", 'TOTAL:');
                $sheet->setCellValue("I{$totalRow}", "=SUM(I2:I" . ($row - 1) . ")");
                $sheet->setCellValue("J{$totalRow}", "=SUM(J2:J" . ($row - 1) . ")");
                $sheet->getStyle("H{$totalRow}:J{$totalRow}")->getFont()->setBold(true);
                $sheet->getStyle("I{$totalRow}:J{$totalRow}")->getNumberFormat()->setFormatCode('#,##0.00');
                $sheet->getStyle("H{$totalRow}:J{$totalRow}")->getFill()
                    ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('BDD7EE');
            }

            // ── Metadatos del filtro ──────────────────────────────────────────
            $spreadsheet->getProperties()
                ->setTitle('Envíos HL Express')
                ->setSubject('Exportación de envíos')
                ->setDescription('Generado el ' . date('Y-m-d H:i'));

            $timestamp = date('Ymd_Hi');
            $filename  = "envios_hlexpress_{$timestamp}.xlsx";

            if (ob_get_length()) ob_clean();
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header("Content-Disposition: attachment; filename=\"{$filename}\"");
            header('Cache-Control: max-age=0');

            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save('php://output');
            exit;

        } catch (Exception $e) {
            error_log("LogisticaController::exportarEnviosExcel error: " . $e->getMessage());
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json', true, 500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    /**
     * Resolver novedades de HL Express de forma masiva desde un Excel subido.
     * POST logistica/resolverNovedadesMasivo
     */
    public function resolverNovedadesMasivo() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
            exit;
        }

        require_once "modelo/forwarding.php";
        require_once "modelo/logistica.php";
        require_once "modelo/pedido.php";
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../services/providers/HLExpressProvider.php';
        require_once __DIR__ . '/../vendor/autoload.php';

        if (empty($_FILES['archivo']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) {
            header('Content-Type: application/json', true, 400);
            echo json_encode(['success' => false, 'message' => 'No se recibió ningún archivo.']);
            exit;
        }

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdminMasivo = isSuperAdmin();
        if (!$isAdminMasivo && $userId <= 0) {
            header('Content-Type: application/json', true, 401);
            echo json_encode(['success' => false, 'message' => 'Sesión no autorizada.']);
            exit;
        }

        try {
            // Cargar el Excel
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($_FILES['archivo']['tmp_name']);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($_FILES['archivo']['tmp_name']);
            $sheet = $spreadsheet->getActiveSheet();
            $rows  = $sheet->toArray(null, true, true, true);

            // Detectar encabezados en fila 1 con soporte para variantes y mayúsculas/minúsculas
            $colMap = [];
            foreach (($rows[1] ?? []) as $colKey => $rawHeader) {
                if ($rawHeader === null || $rawHeader === '') continue;
                $norm = strtolower(trim((string)$rawHeader));
                $normClean = str_replace(['á', 'é', 'í', 'ó', 'ú', 'ñ', ' '], ['a', 'e', 'i', 'o', 'u', 'n', '_'], $norm);
                $colMap[$norm] = $colKey;
                $colMap[$normClean] = $colKey;
            }

            // Identificar columnas necesarias
            $colOrden    = $colMap['numero_orden'] ?? $colMap['orden'] ?? $colMap['numero_de_orden'] ?? $colMap['order_number'] ?? null;
            $colGuia     = $colMap['guia'] ?? $colMap['tracking_number'] ?? $colMap['tracking'] ?? $colMap['numero_guia'] ?? null;
            $colAccion   = $colMap['accion'] ?? $colMap['action'] ?? null;
            $colSolucion = $colMap['nueva_solucion'] ?? $colMap['solucion'] ?? $colMap['instrucciones'] ?? $colMap['nueva_instruccion'] ?? null;
            $colNombre   = $colMap['nuevo_nombre'] ?? $colMap['nombre_y_apellidos'] ?? $colMap['nombre'] ?? $colMap['destinatario'] ?? null;
            $colTelefono = $colMap['nuevo_telefono'] ?? $colMap['telefono'] ?? null;
            $colDireccion= $colMap['nueva_direccion'] ?? $colMap['direccion'] ?? null;
            $colCityCode = $colMap['nuevo_code_city'] ?? $colMap['code_city'] ?? $colMap['codigo_ciudad'] ?? $colMap['ciudad'] ?? null;

            if (!$colAccion || (!$colOrden && !$colGuia)) {
                header('Content-Type: application/json', true, 400);
                echo json_encode(['success' => false, 'message' => "El archivo debe contener al menos la columna 'ACCION' y la columna 'NUMERO_ORDEN' o 'GUIA'."]);
                exit;
            }

            $dbMasivo         = (new Conexion())->conectar();
            $hlProvidersCache = [];

            $exitosos   = 0;
            $errores    = [];
            $resultados = []; // Por fila
            $advertencias = [];

            foreach ($rows as $rowNum => $row) {
                if ($rowNum === 1) continue; // Saltar encabezado

                $numeroOrden = $colOrden ? trim($row[$colOrden] ?? '') : '';
                $guia        = $colGuia  ? trim($row[$colGuia]  ?? '') : '';
                $accion      = strtolower(trim($row[$colAccion] ?? ''));
                $itemRef     = $numeroOrden ?: $guia;

                if (empty($accion) || empty($itemRef)) continue;
                if (!in_array($accion, ['reintentar', 'devolver'])) {
                    $errores[] = "Fila {$rowNum} ({$itemRef}): acción inválida '{$accion}'. Use 'reintentar' o 'devolver'.";
                    $resultados[] = [
                        'fila'   => $rowNum,
                        'orden'  => $itemRef,
                        'accion' => $accion,
                        'estado' => 'error',
                        'msg'    => "Acción inválida '{$accion}'. Use 'reintentar' o 'devolver'.",
                    ];
                    continue;
                }

                $isReturn = ($accion === 'devolver');

                // Obtener campos de corrección
                $nuevaSolucion  = $colSolucion  ? trim($row[$colSolucion]  ?? '') : '';
                $nuevoNombre    = $colNombre    ? trim($row[$colNombre]    ?? '') : '';
                $nuevoTelefono  = $colTelefono  ? trim($row[$colTelefono]  ?? '') : '';
                $nuevaDireccion = $colDireccion ? trim($row[$colDireccion] ?? '') : '';
                $nuevoCityCode  = $colCityCode  ? trim($row[$colCityCode]  ?? '') : '';

                // Validar campos para reintentar
                if (!$isReturn && (empty($nuevaSolucion) || empty($nuevoNombre) || empty($nuevoTelefono) || empty($nuevaDireccion))) {
                    $errores[] = "Fila {$rowNum} ({$itemRef}): para 'reintentar' se requieren nueva_solucion, nuevo_nombre, nuevo_telefono y nueva_direccion.";
                    $resultados[] = [
                        'fila'   => $rowNum,
                        'orden'  => $itemRef,
                        'accion' => $accion,
                        'estado' => 'error',
                        'msg'    => "Para 'reintentar' se requieren nueva_solucion, nuevo_nombre, nuevo_telefono y nueva_direccion.",
                    ];
                    continue;
                }

                // Buscar pedido local respetando propiedad cuando no es SuperAdmin
                $pedido = null;
                $buscarOrden = '';
                if (!empty($numeroOrden)) {
                    $buscarOrden = ltrim($numeroOrden, '#');
                    $cleanNumeric = $buscarOrden;
                    if (preg_match('/^[A-Za-z]+(\d+)$/', $buscarOrden, $mMatch)) {
                        $cleanNumeric = $mMatch[1];
                    }
                    $candOrds = array_values(array_unique(array_filter([$cleanNumeric, $buscarOrden, '#' . $buscarOrden], static fn($v) => $v !== '')));
                    foreach ($candOrds as $candOrd) {
                        $sqlPed = "SELECT p.id FROM pedidos p WHERE p.numero_orden = :ord";
                        $paramsPed = [':ord' => $candOrd];
                        if (!$isAdminMasivo) {
                            $sqlPed .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                            $paramsPed[':uid1'] = $userId;
                            $paramsPed[':uid2'] = $userId;
                        }
                        $sqlPed .= " ORDER BY p.id DESC LIMIT 1";
                        $stPed = $dbMasivo->prepare($sqlPed);
                        $stPed->execute($paramsPed);
                        $pidFound = (int)($stPed->fetchColumn() ?: 0);
                        if ($pidFound > 0) {
                            $pedido = (new PedidosModel())->obtenerPedidoPorId($pidFound);
                            break;
                        }
                    }
                }
                if (!$pedido && !empty($guia)) {
                    $sqlGuia = "SELECT p.id FROM pedidos p WHERE p.numero_traking = :trk";
                    $paramsGuia = [':trk' => $guia];
                    if (!$isAdminMasivo) {
                        $sqlGuia .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                        $paramsGuia[':uid1'] = $userId;
                        $paramsGuia[':uid2'] = $userId;
                    }
                    $sqlGuia .= " ORDER BY p.id DESC LIMIT 1";
                    $stGuia = $dbMasivo->prepare($sqlGuia);
                    $stGuia->execute($paramsGuia);
                    $pidGuia = (int)($stGuia->fetchColumn() ?: 0);
                    if ($pidGuia > 0) {
                        $pedido = (new PedidosModel())->obtenerPedidoPorId($pidGuia);
                    }
                }
                if (!$pedido && !empty($buscarOrden)) {
                    // Buscar en forwarding_log de HL Express
                    try {
                        $sqlF = "
                            SELECT fl.id_pedido
                            FROM forwarding_log fl
                            INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                            INNER JOIN pedidos p ON p.id = fl.id_pedido
                            WHERE fp.slug = 'hlexpress'
                              AND fl.status = 'success'
                              AND (fl.request_payload LIKE :o1 OR fl.response_payload LIKE :o2 OR fl.external_order_id = :o3)
                        ";
                        $paramsF = [':o1' => '%' . $buscarOrden . '%', ':o2' => '%' . $buscarOrden . '%', ':o3' => $buscarOrden];
                        if (!$isAdminMasivo) {
                            $sqlF .= " AND (p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                            $paramsF[':uid1'] = $userId;
                            $paramsF[':uid2'] = $userId;
                        }
                        $sqlF .= " ORDER BY fl.id DESC LIMIT 1";
                        $stmtF = $dbMasivo->prepare($sqlF);
                        $stmtF->execute($paramsF);
                        $flogRow = $stmtF->fetch(PDO::FETCH_ASSOC);
                        if ($flogRow && !empty($flogRow['id_pedido'])) {
                            $pedido = (new PedidosModel())->obtenerPedidoPorId((int)$flogRow['id_pedido']);
                        }
                    } catch (Exception $eSearch) {}
                }

                // Verificar propiedad estricta: usuarios no-admin no pueden resolver pedidos inexistentes o ajenos
                if (!$isAdminMasivo && (!$pedido || !$this->usuarioTieneAccesoPedidoHL($pedido, $userId, false))) {
                    $msgNoPerm = "El pedido no existe o no pertenece a tu cuenta.";
                    $errores[] = "Fila {$rowNum} ({$itemRef}): {$msgNoPerm}";
                    $resultados[] = [
                        'fila'   => $rowNum,
                        'orden'  => $itemRef,
                        'accion' => $accion,
                        'estado' => 'error',
                        'msg'    => $msgNoPerm,
                    ];
                    continue;
                }

                // Bloquear si el pedido local ya está entregado y el usuario no es Administrador
                if ($pedido && !$isAdminMasivo && isDeliveredLockedState((int)($pedido['id_estado'] ?? 0))) {
                    $msgEntregado = getDeliveredStateAdminOnlyMessage();
                    $errores[] = "Fila {$rowNum} ({$itemRef}): {$msgEntregado}";
                    $resultados[] = [
                        'fila'   => $rowNum,
                        'orden'  => $itemRef,
                        'accion' => $accion,
                        'estado' => 'error',
                        'msg'    => $msgEntregado,
                    ];
                    continue;
                }

                // Obtener log exitoso de HL Express y validar que exista para no-admin
                $log = ($pedido && !empty($pedido['id']))
                    ? ForwardingModel::obtenerLogForwardingExitoso((int)$pedido['id'], 'hlexpress')
                    : null;

                if (!$isAdminMasivo && !$log) {
                    $msgSinHL = "El pedido no tiene un envío registrado en HL Express.";
                    $errores[] = "Fila {$rowNum} ({$itemRef}): {$msgSinHL}";
                    $resultados[] = [
                        'fila'   => $rowNum,
                        'orden'  => $itemRef,
                        'accion' => $accion,
                        'estado' => 'error',
                        'msg'    => $msgSinHL,
                    ];
                    continue;
                }

                // Resolver cuenta exacta de HL Express por id_provider (con cache)
                $providerIdRow = (int)($log['id_provider'] ?? 0);
                if ($providerIdRow > 0) {
                    if (!array_key_exists($providerIdRow, $hlProvidersCache)) {
                        $provRowItem = ForwardingModel::obtenerProveedorPorId($providerIdRow);
                        $hlProvidersCache[$providerIdRow] = $provRowItem ? $this->instanciarHLExpressDesdeRow($provRowItem) : null;
                    }
                    $hlExpressRow = $hlProvidersCache[$providerIdRow];
                } elseif ($isAdminMasivo) {
                    if (!array_key_exists(0, $hlProvidersCache)) {
                        $provRowFallback = ForwardingModel::obtenerProveedorPorSlug('hlexpress');
                        $hlProvidersCache[0] = $provRowFallback ? $this->instanciarHLExpressDesdeRow($provRowFallback) : null;
                    }
                    $hlExpressRow = $hlProvidersCache[0];
                } else {
                    $hlExpressRow = null;
                }

                if (!$hlExpressRow) {
                    $msgNoProv = "No se encontró una cuenta de HL Express configurada para este pedido.";
                    $errores[] = "Fila {$rowNum} ({$itemRef}): {$msgNoProv}";
                    $resultados[] = [
                        'fila'   => $rowNum,
                        'orden'  => $itemRef,
                        'accion' => $accion,
                        'estado' => 'error',
                        'msg'    => $msgNoProv,
                    ];
                    continue;
                }

                // Determinar el tracking number REAL de HL Express
                $trackingNumber = null;

                // 1. Si la guía del Excel ya es un tracking válido (no un UUID ni order_number)
                if (!empty($guia) && !preg_match('/^[0-9a-f\-]{36}$/i', $guia) && !str_starts_with($guia, 'WPA24') && strlen($guia) > 5) {
                    $trackingNumber = $guia;
                }

                // 2. Si el pedido local tiene numero_traking válido
                if (empty($trackingNumber) && !empty($pedido['numero_traking']) && !preg_match('/^[0-9a-f\-]{36}$/i', $pedido['numero_traking'])) {
                    $trackingNumber = $pedido['numero_traking'];
                }

                // 3. Extraer tracking de forwarding_log (del response_payload JSON)
                if (empty($trackingNumber) && $log) {
                    $dec = json_decode($log['response_payload'] ?? '{}', true);
                    if (!empty($dec['tracking_number'])) {
                        $trackingNumber = $dec['tracking_number'];
                    } elseif (!empty($dec['external_order_id']) && !preg_match('/^[0-9a-f\-]{36}$/i', $dec['external_order_id'])) {
                        $trackingNumber = $dec['external_order_id'];
                    }
                }

                // 4. Si aún no lo tenemos, consultar dinámicamente a la API de HL Express por número de orden
                if (empty($trackingNumber) && !empty($numeroOrden)) {
                    try {
                        $searchHL = $hlExpressRow->getIncidentsFiltered(['order_number' => $numeroOrden, 'is_solved' => '']);
                        if (!empty($searchHL['data'][0]['shipment']['tracking_number'])) {
                            $trackingNumber = $searchHL['data'][0]['shipment']['tracking_number'];
                        }
                    } catch (Exception $eHLSearch) {}
                }

                // 5. Fallback final si $guia o $numeroOrden vino en el archivo
                if (empty($trackingNumber)) {
                    $trackingNumber = !empty($guia) ? $guia : $numeroOrden;
                }

                if (empty($trackingNumber)) {
                    $errores[] = "Fila {$rowNum} ({$itemRef}): no se pudo obtener el número de guía de HL Express.";
                    $resultados[] = [
                        'fila'   => $rowNum,
                        'orden'  => $itemRef,
                        'accion' => $accion,
                        'estado' => 'warning',
                        'msg'    => 'No se pudo obtener el número de guía de HL Express.',
                    ];
                    continue;
                }

                // Aplicar fallback para devolución
                if ($isReturn) {
                    if (empty($nuevoNombre))    $nuevoNombre    = $pedido['destinatario'] ?? 'Destinatario';
                    if (empty($nuevoTelefono))  $nuevoTelefono  = $pedido['telefono']     ?? '00000000';
                    if (empty($nuevaDireccion)) $nuevaDireccion = $pedido['direccion']    ?? 'Dirección';
                    if (empty($nuevaSolucion))  $nuevaSolucion  = 'Retorno al remitente solicitado por operador (bulk).';
                }

                try {
                    $cityCode = !empty($nuevoCityCode) ? $nuevoCityCode : ($pedido['code_city'] ?? $pedido['codigo_postal'] ?? '');
                    if (!empty($nuevoCityCode) && $pedido && !empty($pedido['id']) && $nuevoCityCode !== ($pedido['code_city'] ?? '')) {
                        try {
                            PedidosModel::actualizarPedido(['id_pedido' => $pedido['id'], 'code_city' => $nuevoCityCode]);
                        } catch (Exception $eUpCity) {}
                    }
                    $payloadAPI = [
                        'tracking_number'                => $trackingNumber,
                        'is_return'                      => $isReturn,
                        'contact_name'                   => $nuevoNombre,
                        'contact_phone'                  => $nuevoTelefono,
                        'contact_address'                => $nuevaDireccion,
                        'solve_description'              => $nuevaSolucion,
                        'customer_destination_city_code' => $cityCode,
                    ];

                    $hlExpressRow->solveReturn($payloadAPI);

                    // Actualizar estado local si existe pedido asociado
                    if ($pedido && !empty($pedido['id'])) {
                        $nuevoEstado = $isReturn ? 'Devuelto' : 'Reprogramado';
                        $obs = "Resolución Masiva HL Express - {$accion}: {$nuevaSolucion}";
                        LogisticaModel::actualizarEstado($pedido['id'], $nuevoEstado, $obs, $userId);
                    }

                    $exitosos++;
                    $resultados[] = [
                        'fila'   => $rowNum,
                        'orden'  => $itemRef,
                        'accion' => $accion,
                        'estado' => 'ok',
                        'msg'    => "Resuelta correctamente como '{$accion}'.",
                    ];
                } catch (Exception $apiError) {
                    $errores[] = "Fila {$rowNum} ({$itemRef}): {$apiError->getMessage()}";
                    $resultados[] = [
                        'fila'   => $rowNum,
                        'orden'  => $itemRef,
                        'accion' => $accion,
                        'estado' => 'error',
                        'msg'    => "Error en HL Express: " . $apiError->getMessage(),
                    ];
                }
            }

            header('Content-Type: application/json');
            echo json_encode([
                'success'      => true,
                'exitosos'     => $exitosos,
                'advertencias' => count($advertencias),
                'errores'      => $errores,
                'resultados'   => $resultados,
                'message'      => "{$exitosos} novedad(es) resuelta(s) correctamente." . (count($errores) ? " " . count($errores) . " con errores." : ""),
            ], JSON_UNESCAPED_UNICODE);
            exit;

        } catch (Exception $e) {
            error_log("LogisticaController::resolverNovedadesMasivo error: " . $e->getMessage());
            header('Content-Type: application/json', true, 500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    /**
     * Consultar incidencias de un pedido enviado por HL Express.
     * GET logistica/consultarIncidenciasHLExpress/<id>
     */
    public function consultarIncidenciasHLExpress($id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
            exit;
        }

        // Capturar cualquier output espurio (warnings/notices de PHP) para que no rompan el JSON
        ob_start();

        require_once "modelo/forwarding.php";
        require_once "modelo/pedido.php";
        require_once __DIR__ . '/../utils/permissions.php';

        $id = (int)$id;
        $pedido = PedidosModel::obtenerPedidoPorId($id);
        if (!$pedido) {
            header('Content-Type: application/json', true, 404);
            echo json_encode(['success' => false, 'message' => 'Pedido no encontrado.']);
            exit;
        }

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdmin = isSuperAdmin();
        $hasAccess = $this->usuarioTieneAccesoPedidoHL($pedido, $userId, $isAdmin);

        if (!$hasAccess) {
            header('Content-Type: application/json', true, 403);
            echo json_encode(['success' => false, 'message' => 'No tienes permisos para ver este pedido.']);
            exit;
        }

        // Obtener el log de forwarding exitoso para hlexpress
        $log = ForwardingModel::obtenerLogForwardingExitoso($id, 'hlexpress');
        if (!$log) {
            header('Content-Type: application/json', true, 404);
            echo json_encode(['success' => false, 'message' => 'El pedido no ha sido enviado por HL Express.']);
            exit;
        }

        $externalId = $log['external_order_id'] ?? null;
        $responseDecoded = json_decode($log['response_payload'] ?? '{}', true) ?: [];
        $shipmentId = $responseDecoded['id'] ?? $externalId ?? ($responseDecoded['external_order_id'] ?? null);
        $trackingNumber = $responseDecoded['tracking_number'] ?? $responseDecoded['order_number'] ?? null;

        try {
            $provIdLog = (int)($log['id_provider'] ?? 0);
            $providerData = $provIdLog > 0
                ? ForwardingModel::obtenerProveedorPorId($provIdLog)
                : ForwardingModel::obtenerProveedorPorSlug('hlexpress');
            if (!$providerData) {
                throw new Exception("Proveedor HL Express no configurado en la plataforma.");
            }

            $hlExpress = $this->instanciarHLExpressDesdeRow($providerData);

            $shipmentData = null;
            $history = [];

            if (!empty($shipmentId)) {
                try {
                    $shipmentData = $hlExpress->getShipmentById($shipmentId);
                    $history = $shipmentData['shipment_status_history'] ?? [];
                } catch (Exception $eShip) {
                    error_log("consultarIncidenciasHLExpress getShipmentById error: " . $eShip->getMessage());
                }
            }

            $incidents = [];
            try {
                $filtRes = $hlExpress->getIncidentsFiltered([
                    'order_number'    => $pedido['numero_orden'],
                    'tracking_number' => $trackingNumber,
                    'limit'           => 10
                ]);
                $incidents = $filtRes['data'] ?? [];
            } catch (Exception $eFilt) {
                error_log("consultarIncidenciasHLExpress getIncidentsFiltered error: " . $eFilt->getMessage());
            }

            if (empty($incidents) && !empty($shipmentData)) {
                $lastH = !empty($history) && is_array($history) ? end($history) : null;
                $reasonObj = $lastH['shipment_return_reason'] ?? $shipmentData['shipment_return_reason'] ?? null;
                $reasonName = $reasonObj['name'] ?? $lastH['observations'] ?? $shipmentData['observations'] ?? '';
                
                $incidents[] = [
                    'id'                     => $shipmentData['id'] ?? null,
                    'created_at'             => $lastH['created_at'] ?? $shipmentData['created_at'] ?? date('Y-m-d H:i:s'),
                    'is_solved'              => 'No',
                    'shipment_return_reason' => [
                        'name' => $reasonName,
                    ],
                    'novedad'                => $reasonName,
                    'ultimo_evento'          => $reasonName,
                    'description'            => $lastH['observations'] ?? $reasonName ?: 'Novedad registrada en HL Express',
                    'incident_type'          => [
                        'name' => $lastH['shipment_status']['name'] ?? 'Novedad'
                    ],
                    'status'                 => $lastH['shipment_status']['name'] ?? 'Pendiente'
                ];
            } else {
                foreach ($incidents as &$inc) {
                    if (empty($inc['shipment_return_reason']['name']) && !empty($history) && is_array($history)) {
                        $lastH = end($history);
                        $rName = $lastH['shipment_return_reason']['name'] ?? $lastH['observations'] ?? '';
                        if (!empty($rName)) {
                            $inc['shipment_return_reason'] = ['name' => $rName];
                        }
                    }
                }
                unset($inc);
            }

            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json');
            echo json_encode([
                'success'  => true,
                'data'     => $incidents,
                'history'  => is_array($history) ? array_values($history) : [],
                'shipment' => $shipmentData,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        } catch (Exception $e) {
            error_log("LogisticaController::consultarIncidenciasHLExpress error: " . $e->getMessage());
            if (ob_get_length()) ob_clean();
            header('Content-Type: application/json', true, 500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    /**
     * Resolver novedad de un pedido enviado por HL Express.
     * POST logistica/resolverNovedad/<id>
     */
    public function resolverNovedad($id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
            exit;
        }

        require_once "modelo/forwarding.php";
        require_once "modelo/pedido.php";
        require_once "modelo/logistica.php";
        require_once __DIR__ . '/../utils/permissions.php';

        $id = (int)$id;
        $pedido = PedidosModel::obtenerPedidoPorId($id);
        if (!$pedido) {
            header('Content-Type: application/json', true, 404);
            echo json_encode(['success' => false, 'message' => 'Pedido no encontrado.']);
            exit;
        }

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdmin = isSuperAdmin();
        $hasAccess = $this->usuarioTieneAccesoPedidoHL($pedido, $userId, $isAdmin);

        if (!$hasAccess) {
            header('Content-Type: application/json', true, 403);
            echo json_encode(['success' => false, 'message' => 'No tienes permisos para acceder a este pedido.']);
            exit;
        }

        if (!$isAdmin && isDeliveredLockedState((int)($pedido['id_estado'] ?? 0))) {
            header('Content-Type: application/json', true, 403);
            echo json_encode(['success' => false, 'message' => getDeliveredStateAdminOnlyMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Obtener el log de forwarding exitoso para hlexpress
        $log = ForwardingModel::obtenerLogForwardingExitoso($id, 'hlexpress');
        if (!$log) {
            header('Content-Type: application/json', true, 404);
            echo json_encode(['success' => false, 'message' => 'El pedido no ha sido enviado por HL Express.']);
            exit;
        }

        // El external_order_id es el UUID interno de HL Express.
        // El guide_number para solve-return es el tracking_number (ej. V4000021620)
        // que viene en el response_payload del forwarding log.
        $responseDecoded = json_decode($log['response_payload'] ?? '{}', true) ?: [];
        $guideNumber = $responseDecoded['tracking_number']
            ?? $responseDecoded['external_order_id']
            ?? $log['external_order_id']
            ?? null;

        if (empty($guideNumber)) {
            header('Content-Type: application/json', true, 400);
            echo json_encode(['success' => false, 'message' => 'No se pudo obtener el número de guía de HL Express.']);
            exit;
        }

        // Validar parámetros del body POST/JSON
        $rawInput = file_get_contents('php://input');
        $inputDecoded = json_decode($rawInput, true) ?: [];

        $isReturn         = isset($_POST['is_return']) ? (filter_var($_POST['is_return'], FILTER_VALIDATE_BOOLEAN)) : (isset($inputDecoded['is_return']) ? filter_var($inputDecoded['is_return'], FILTER_VALIDATE_BOOLEAN) : false);
        $contactName      = trim($_POST['contact_name'] ?? $inputDecoded['contact_name'] ?? '');
        $contactPhone     = trim($_POST['contact_phone'] ?? $inputDecoded['contact_phone'] ?? '');
        $contactAddress   = trim($_POST['contact_address'] ?? $inputDecoded['contact_address'] ?? '');
        $solveDescription = trim($_POST['solve_description'] ?? $inputDecoded['solve_description'] ?? '');
        $inputCityCode    = trim($_POST['customer_destination_city_code'] ?? $_POST['city_code'] ?? $inputDecoded['customer_destination_city_code'] ?? $inputDecoded['city_code'] ?? '');

        // city_code del pedido (usar el enviado por el usuario si se proporcionó, sino el registrado en el pedido)
        $cityCode = !empty($inputCityCode) ? $inputCityCode : ($pedido['code_city'] ?? $pedido['codigo_postal'] ?? '');

        if (!empty($inputCityCode) && $inputCityCode !== ($pedido['code_city'] ?? '')) {
            try {
                PedidosModel::actualizarPedido(['id_pedido' => $pedido['id'], 'code_city' => $inputCityCode]);
            } catch (Exception $eUpdateCity) {
                error_log("Error actualizando code_city en pedido #{$pedido['id']}: " . $eUpdateCity->getMessage());
            }
        }

        // Validaciones
        if (!$isReturn) {
            if (empty($contactName) || empty($contactPhone) || empty($contactAddress) || empty($solveDescription)) {
                header('Content-Type: application/json', true, 400);
                echo json_encode(['success' => false, 'message' => 'Todos los campos del formulario son obligatorios para reprogramar.']);
                exit;
            }
        } else {
            // Si es devolución/retorno, usar valores de fallback si vienen vacíos
            if (empty($contactName)) $contactName = $pedido['destinatario'] ?? 'Destinatario';
            if (empty($contactPhone)) $contactPhone = $pedido['telefono'] ?? '00000000';
            if (empty($contactAddress)) $contactAddress = $pedido['direccion'] ?? 'Dirección';
            if (empty($solveDescription)) $solveDescription = 'Retorno al remitente solicitado por el operador.';
        }

        try {
            $provIdLog = (int)($log['id_provider'] ?? 0);
            $providerData = $provIdLog > 0
                ? ForwardingModel::obtenerProveedorPorId($provIdLog)
                : ForwardingModel::obtenerProveedorPorSlug('hlexpress');
            if (!$providerData) {
                throw new Exception("Proveedor HL Express no configurado en la plataforma.");
            }

            $hlExpress = $this->instanciarHLExpressDesdeRow($providerData);

            // Armar el payload para la API externa con los campos exactos de HL Express
            $payloadAPI = [
                'guide_number'                      => $guideNumber,
                'is_return'                         => $isReturn,
                'contact_name'                      => $contactName,   // alias → mapeado en solveReturn()
                'contact_phone'                     => $contactPhone,
                'contact_address'                   => $contactAddress,
                'solve_description'                 => $solveDescription,
                'customer_destination_city_code'    => $cityCode,
            ];

            // Llamada real solveReturn de la API de HL Express
            $responseAPI = $hlExpress->solveReturn($payloadAPI);

            // Si es exitoso, actualizar el estado del pedido local
            $nuevoEstadoNombre = $isReturn ? 'Devuelto' : 'Reprogramado';
            $observacionesLocal = "Resolución de Novedad HL Express - Nombre: {$contactName}, Tel: {$contactPhone}, Dirección: {$contactAddress}. Instrucción: {$solveDescription}";

            $userId = $_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0;

            // Cambiar el estado del pedido
            $localSuccess = LogisticaModel::actualizarEstado($id, $nuevoEstadoNombre, $observacionesLocal, $userId);

            if (!$localSuccess) {
                throw new Exception("Novedad resuelta en HL Express, pero no se pudo actualizar el estado local del pedido.");
            }

            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message' => 'Novedad resuelta y estado del pedido actualizado correctamente.',
                'api_response' => $responseAPI
            ]);
            exit;
        } catch (Exception $e) {
            error_log("LogisticaController::resolverNovedad error: " . $e->getMessage());
            $errMsg = $e->getMessage();

            // Error específico de HL Express: el envío no tiene novedad activa
            // En este caso ofrecemos al frontend la opción de actualizar solo localmente.
            if (stripos($errMsg, 'novedad') !== false || stripos($errMsg, 'debe de estar') !== false) {
                header('Content-Type: application/json', true, 422);
                echo json_encode([
                    'success'       => false,
                    'hl_no_novedad' => true,
                    'message'       => 'HL Express indica que este envío no tiene una novedad activa actualmente. Puedes actualizar el estado localmente de todas formas.',
                    // Devolvemos los datos del formulario para que el frontend pueda reenviarlos
                    'payload'       => [
                        'is_return'       => $isReturn,
                        'contact_name'    => $contactName    ?? '',
                        'contact_phone'   => $contactPhone   ?? '',
                        'contact_address' => $contactAddress ?? '',
                        'solve_description' => $solveDescription ?? '',
                    ],
                ]);
                exit;
            } elseif (stripos($errMsg, 'already a solution') !== false) {
                header('Content-Type: application/json', true, 422);
                echo json_encode(['success' => false, 'message' => 'Este envío ya cuenta con una solución registrada en HL Express. No es posible resolver la misma novedad dos veces.']);
                exit;
            } else {
                header('Content-Type: application/json', true, 500);
            }

            echo json_encode(['success' => false, 'message' => $errMsg]);
            exit;
        }
    }

    /**
     * Actualizar el estado del pedido localmente SIN llamar a HL Express.
     * Se usa cuando HL Express no tiene novedad activa pero el operador
     * quiere forzar el cambio de estado internamente (con advertencia explícita).
     *
     * POST logistica/resolverNovedadLocal/<id>
     */
    public function resolverNovedadLocal($id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
            exit;
        }

        require_once "modelo/pedido.php";
        require_once "modelo/logistica.php";
        require_once __DIR__ . '/../utils/permissions.php';

        $id     = (int)$id;
        $pedido = PedidosModel::obtenerPedidoPorId($id);
        if (!$pedido) {
            header('Content-Type: application/json', true, 404);
            echo json_encode(['success' => false, 'message' => 'Pedido no encontrado.']);
            exit;
        }

        $userId  = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdmin = isSuperAdmin();
        $hasAccess = $this->usuarioTieneAccesoPedidoHL($pedido, $userId, $isAdmin);

        if (!$hasAccess) {
            header('Content-Type: application/json', true, 403);
            echo json_encode(['success' => false, 'message' => 'No tienes permisos para acceder a este pedido.']);
            exit;
        }

        if (!$isAdmin && isDeliveredLockedState((int)($pedido['id_estado'] ?? 0))) {
            header('Content-Type: application/json', true, 403);
            echo json_encode(['success' => false, 'message' => getDeliveredStateAdminOnlyMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Leer parámetros del body (POST o JSON)
        $rawInput     = file_get_contents('php://input');
        $inputDecoded = json_decode($rawInput, true) ?: [];

        $isReturn         = isset($_POST['is_return'])         ? filter_var($_POST['is_return'],         FILTER_VALIDATE_BOOLEAN) : (isset($inputDecoded['is_return'])         ? filter_var($inputDecoded['is_return'],         FILTER_VALIDATE_BOOLEAN) : false);
        $contactName      = trim($_POST['contact_name']      ?? $inputDecoded['contact_name']      ?? '');
        $contactPhone     = trim($_POST['contact_phone']     ?? $inputDecoded['contact_phone']     ?? '');
        $contactAddress   = trim($_POST['contact_address']   ?? $inputDecoded['contact_address']   ?? '');
        $solveDescription = trim($_POST['solve_description'] ?? $inputDecoded['solve_description'] ?? '');

        $nuevoEstadoNombre  = $isReturn ? 'Devuelto' : 'Reprogramado';
        $observacionesLocal = "[Solo local - HL Express sin novedad activa] "
            . ($isReturn ? "Devolución" : "Reintento")
            . ($contactName      ? " - Nombre: {$contactName}"           : '')
            . ($contactPhone     ? ", Tel: {$contactPhone}"               : '')
            . ($contactAddress   ? ", Dir: {$contactAddress}"             : '')
            . ($solveDescription ? ". Instrucción: {$solveDescription}"   : '');

        try {
            $localSuccess = LogisticaModel::actualizarEstado($id, $nuevoEstadoNombre, $observacionesLocal, $userId);

            if (!$localSuccess) {
                throw new Exception("No se pudo actualizar el estado local del pedido.");
            }

            header('Content-Type: application/json');
            echo json_encode([
                'success' => true,
                'message' => "Estado actualizado localmente a \"{$nuevoEstadoNombre}\". HL Express NO fue notificado.",
            ]);
            exit;
        } catch (Exception $e) {
            error_log("LogisticaController::resolverNovedadLocal error: " . $e->getMessage());
            header('Content-Type: application/json', true, 500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
    }

    // =========================================================================
    // INTEGRACIÓN C807 XPRESS (EXCLUSIVO PROVEEDOR YALL-EGO EL SALVADOR)
    // =========================================================================

    /**
     * Garantiza que el estado "Devolución" exista en estados_pedidos y en el mapeo de C807.
     */
    private function asegurarEstadoDevolucion(PDO $db): void
    {
        try {
            $st = $db->prepare("SELECT id FROM estados_pedidos WHERE LOWER(TRIM(nombre_estado)) IN ('devolución', 'devolucion') LIMIT 1");
            $st->execute();
            $idDev = (int)$st->fetchColumn();

            if ($idDev <= 0) {
                $ins = $db->prepare("INSERT INTO estados_pedidos (nombre_estado, descripcion, created_at, updated_at) VALUES ('Devolución', 'Paquete en proceso de devolución al remitente o sede del cliente', NOW(), NOW())");
                $ins->execute();
            }

            // Limpiar cualquier mención a 'C807 Xpress' en courier_service de pedidos existentes para que nunca aparezca al cliente
            $db->exec("UPDATE pedidos SET courier_service = NULL WHERE LOWER(COALESCE(courier_service, '')) LIKE '%c807%'");
        } catch (Throwable $e) {
            error_log("LogisticaController::asegurarEstadoDevolucion warning: " . $e->getMessage());
        }
    }

    /**
     * Instancia C807Provider leyendo la configuración activa desde forwarding_providers.
     */
    private function instanciarC807Provider(PDO $db): C807Provider
    {
        require_once __DIR__ . '/../services/providers/C807Provider.php';
        require_once __DIR__ . '/../modelo/forwarding.php';

        $provRow = ForwardingModel::obtenerProveedorPorSlug('c807');
        if (!$provRow) {
            $stmt = $db->prepare("SELECT * FROM forwarding_providers WHERE slug = 'c807' ORDER BY activo DESC, id DESC LIMIT 1");
            $stmt->execute();
            $provRow = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        }

        $baseUrl       = !empty($provRow['base_url']) ? $provRow['base_url'] : 'https://app.c807.com';
        $credentials   = json_decode($provRow['credentials'] ?? '{}', true) ?: [];
        $defaultConfig = json_decode($provRow['default_config'] ?? '{}', true) ?: [];
        $config        = array_merge($defaultConfig, [
            'auth_endpoint'  => $provRow['auth_endpoint']  ?? '/admin.php/sesion/get_token',
            'order_endpoint' => $provRow['order_endpoint'] ?? '/guia.php/api/set_registro',
            'auth_method'    => $provRow['auth_method']    ?? 'basic_jwt',
            'id_provider'    => (int)($provRow['id'] ?? 0),
        ]);

        return new C807Provider($baseUrl, $credentials, $config);
    }

    /**
     * GET logistica/listarEstadosC807
     * Lista los envíos con guía C807 del proveedor Yall-Ego El Salvador, consulta sus historias
     * en C807 (/guia.php/api/get_historia/{guia}) y analiza la secuencia de 3 etapas clave:
     *   1) Problemas en la gestión (16) + observaciones
     *   2) Devolución (17) + observaciones
     *   3) En ruta a destino / Llegó a su destino (14 / 15) posterior a Devolución o Incidencia
     */
    public function listarEstadosC807(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../modelo/pedido.php';

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        if (!isYallEgoElSalvadorProvider($userId)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Acceso restringido exclusivamente al perfil del proveedor Yall-Ego El Salvador.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $db = (new Conexion())->conectar();
            $this->asegurarEstadoDevolucion($db);

            // Obtener todos los estados internos disponibles para los selectores manuales/masivos
            $stEstados = $db->query("SELECT id, nombre_estado FROM estados_pedidos ORDER BY id ASC");
            $estadosDisponibles = $stEstados ? $stEstados->fetchAll(PDO::FETCH_ASSOC) : [];

            // Parámetros de filtrado y paginación
            $page            = max(1, (int)($_GET['page'] ?? 1));
            $limit           = max(5, min(50, (int)($_GET['limit'] ?? 20)));
            $etapaFiltro     = trim((string)($_GET['etapa_c807'] ?? 'relevantes')); // 'relevantes' | '16' | '17' | 'post_ruta' | 'todos'
            $idEstadoInterno = (int)($_GET['id_estado_interno'] ?? 0);
            $orderNumber     = trim((string)($_GET['order_number'] ?? ''));
            $trackingNumber  = trim((string)($_GET['tracking_number'] ?? ''));
            $startDate       = trim((string)($_GET['start_date'] ?? ''));
            $endDate         = trim((string)($_GET['end_date'] ?? ''));
            $incluirFinales  = isset($_GET['incluir_finales']) ? (int)$_GET['incluir_finales'] : 0;
            $forceRefresh    = !empty($_GET['refresh']);

            // ID del provider c807
            $stProv = $db->prepare("SELECT id FROM forwarding_providers WHERE slug = 'c807' ORDER BY activo DESC, id DESC LIMIT 1");
            $stProv->execute();
            $idProviderC807 = (int)$stProv->fetchColumn();

            $where  = ["p.id_proveedor = :id_proveedor"];
            $params = [':id_proveedor' => $userId];

            if ($idEstadoInterno > 0) {
                $where[] = "p.id_estado = :id_estado_interno";
                $params[':id_estado_interno'] = $idEstadoInterno;
            } elseif (!$incluirFinales) {
                $where[] = "p.id_estado NOT IN (3, 7, 9, 10, 14, 15, 16, 17)";
            }

            if ($orderNumber !== '') {
                $where[] = "(CAST(p.numero_orden AS CHAR) LIKE :ord OR p.destinatario LIKE :ord2)";
                $params[':ord']  = '%' . $orderNumber . '%';
                $params[':ord2'] = '%' . $orderNumber . '%';
            }

            if ($startDate !== '') {
                $where[] = "DATE(p.fecha_ingreso) >= :start_date";
                $params[':start_date'] = $startDate;
            }

            if ($endDate !== '') {
                $where[] = "DATE(p.fecha_ingreso) <= :end_date";
                $params[':end_date'] = $endDate;
            }

            // Subconsulta para resolver la guía de C807 del pedido
            $condProvFg = $idProviderC807 > 0 ? "AND fg.id_provider = {$idProviderC807}" : "";
            $condProvFl = $idProviderC807 > 0 ? "AND fl.id_provider = {$idProviderC807}" : "";

            $sqlBase = "
                SELECT * FROM (
                    SELECT 
                        p.id,
                        p.numero_orden,
                        p.destinatario,
                        p.telefono,
                        p.direccion,
                        p.comentario,
                        p.fecha_ingreso,
                        p.fecha_entrega,
                        p.fecha_liquidacion,
                        p.id_estado,
                        COALESCE(ep.nombre_estado, 'Sin Estado') AS estado_interno,
                        p.id_cliente,
                        COALESCE(uc.nombre, 'N/A') AS nombre_cliente,
                        COALESCE(d.nombre, '') AS departamento_nombre,
                        COALESCE(m.nombre, '') AS municipio_nombre,
                        COALESCE(
                            (SELECT CONVERT(fg.numero_guia USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM forwarding_guias fg WHERE fg.id_pedido = p.id {$condProvFg} AND fg.numero_guia IS NOT NULL AND TRIM(fg.numero_guia) != '' ORDER BY fg.id DESC LIMIT 1),
                            CASE WHEN p.numero_traking LIKE 'EXLATA-%' THEN CONVERT(TRIM(p.numero_traking) USING utf8mb4) COLLATE utf8mb4_unicode_ci ELSE NULL END,
                            (SELECT CONVERT(fl.external_order_id USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM forwarding_log fl WHERE fl.id_pedido = p.id {$condProvFl} AND fl.status = 'success' AND fl.external_order_id IS NOT NULL AND TRIM(fl.external_order_id) != '' ORDER BY fl.id DESC LIMIT 1),
                            CONVERT(NULLIF(TRIM(p.numero_traking), '') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                        ) AS c807_guia,
                        (SELECT ph.observaciones FROM pedidos_historial_estados ph WHERE ph.id_pedido = p.id ORDER BY ph.created_at DESC, ph.id DESC LIMIT 1) AS ultima_obs_interna
                    FROM pedidos p
                    LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                    LEFT JOIN usuarios uc ON uc.id = p.id_cliente
                    LEFT JOIN departamentos d ON d.id = p.id_departamento
                    LEFT JOIN municipios m ON m.id = p.id_municipio
                    WHERE " . implode(' AND ', $where) . "
                ) AS sub
                WHERE sub.c807_guia IS NOT NULL AND sub.c807_guia != ('' COLLATE utf8mb4_unicode_ci)
            ";

            if ($trackingNumber !== '') {
                $sqlBase .= " AND sub.c807_guia LIKE CONVERT(:trk USING utf8mb4) COLLATE utf8mb4_unicode_ci ";
                $params[':trk'] = '%' . $trackingNumber . '%';
            }

            $sqlBase .= " ORDER BY sub.id DESC LIMIT 80";

            $stmt = $db->prepare($sqlBase);
            $stmt->execute($params);
            $pedidos = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Recolectar guías a consultar en C807 (con caché de sesión corta de 45s para paginación rápida, salvo refresh=1)
            if (!isset($_SESSION['c807_historia_cache']) || $forceRefresh) {
                $_SESSION['c807_historia_cache'] = [];
            }
            $now = time();
            $guiasPorConsultar = [];
            foreach ($pedidos as $ped) {
                $g = trim((string)($ped['c807_guia'] ?? ''));
                if ($g === '') continue;
                $cached = $_SESSION['c807_historia_cache'][$g] ?? null;
                if ($forceRefresh || !$cached || empty($cached['historia']) || ($now - ($cached['ts'] ?? 0)) > 45) {
                    $guiasPorConsultar[$g] = $g;
                }
            }

            $errorApiC807 = null;
            if (!empty($guiasPorConsultar)) {
                try {
                    $c807 = $this->instanciarC807Provider($db);
                    $historiasFrescas = $c807->consultarHistoriasMultiples(array_values($guiasPorConsultar), 15);
                    foreach ($historiasFrescas as $gKey => $evList) {
                        if (!empty($evList)) {
                            $_SESSION['c807_historia_cache'][$gKey] = [
                                'ts'       => $now,
                                'historia' => $evList,
                            ];
                        }
                    }
                } catch (Throwable $apiEx) {
                    $errorApiC807 = $apiEx->getMessage();
                    error_log("LogisticaController::listarEstadosC807 C807 API warning: " . $errorApiC807);
                }
            }

            require_once __DIR__ . '/../services/providers/C807Provider.php';

            $kpis = [
                'todos'        => 0,
                'relevantes'   => 0,
                'problemas_16' => 0,
                'devolucion_17'=> 0,
                'post_ruta'    => 0,
            ];

            $filasFiltradas = [];
            foreach ($pedidos as $ped) {
                $guia = trim((string)($ped['c807_guia'] ?? ''));
                $historiaRaw = $_SESSION['c807_historia_cache'][$guia]['historia'] ?? [];
                $analisis = C807Provider::analizarHistoriaGuia(is_array($historiaRaw) ? $historiaRaw : []);
                $etapaActual = (string)($analisis['etapa_relevante'] ?? 'normal');

                $kpis['todos']++;
                if ($analisis['tiene_hito_relevante']) {
                    $kpis['relevantes']++;
                }
                if ($etapaActual === 'problema_gestion') {
                    $kpis['problemas_16']++;
                } elseif ($etapaActual === 'devolucion') {
                    $kpis['devolucion_17']++;
                } elseif ($etapaActual === 'post_devolucion') {
                    $kpis['post_ruta']++;
                }

                // Aplicar filtro de etapa C807 (por defecto solo muestra las que interesan: 'relevantes')
                $pasaFiltro = true;
                if ($etapaFiltro === 'relevantes') {
                    $pasaFiltro = (bool)$analisis['tiene_hito_relevante'];
                } elseif ($etapaFiltro === '16') {
                    $pasaFiltro = ($etapaActual === 'problema_gestion');
                } elseif ($etapaFiltro === '17') {
                    $pasaFiltro = ($etapaActual === 'devolucion');
                } elseif ($etapaFiltro === 'post_ruta') {
                    $pasaFiltro = ($etapaActual === 'post_devolucion');
                }

                if (!$pasaFiltro) {
                    continue;
                }

                $dirPartes = array_filter([
                    trim((string)$ped['departamento_nombre']),
                    trim((string)$ped['municipio_nombre']),
                    trim((string)$ped['direccion']),
                ]);

                $filasFiltradas[] = [
                    'id_pedido'          => (int)$ped['id'],
                    'numero_orden'       => (string)$ped['numero_orden'],
                    'c807_guia'          => $guia,
                    'destinatario'       => (string)($ped['destinatario'] ?? ''),
                    'telefono'           => (string)($ped['telefono'] ?? ''),
                    'direccion_completa' => implode(', ', $dirPartes),
                    'nombre_cliente'     => (string)($ped['nombre_cliente'] ?? ''),
                    'fecha_ingreso'      => (string)($ped['fecha_ingreso'] ?? ''),
                    'id_estado_interno'  => (int)$ped['id_estado'],
                    'estado_interno'     => (string)$ped['estado_interno'],
                    'ultima_obs_interna' => (string)($ped['ultima_obs_interna'] ?? ''),
                    'analisis_c807'      => $analisis,
                ];
            }

            $totalFiltrados = count($filasFiltradas);
            $lastPage       = max(1, (int)ceil($totalFiltrados / $limit));
            if ($page > $lastPage) {
                $page = $lastPage;
            }
            $offset      = ($page - 1) * $limit;
            $dataPagina  = array_slice($filasFiltradas, $offset, $limit);

            echo json_encode([
                'success'             => true,
                'data'                => $dataPagina,
                'kpis'                => $kpis,
                'estados_disponibles' => $estadosDisponibles,
                'api_warning'         => $errorApiC807,
                'refreshed_at'        => date('Y-m-d H:i:s'),
                'pagination'          => [
                    'total'        => $totalFiltrados,
                    'per_page'     => $limit,
                    'current_page' => $page,
                    'last_page'    => $lastPage,
                ],
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            error_log("LogisticaController::listarEstadosC807 error: " . $e->getMessage());
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => 'Error al consultar estados C807: ' . $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * GET logistica/consultarHistoriaC807/<idPedido>
     * Consulta el historial completo en vivo de una guía en C807 junto con el historial interno de nuestro sistema.
     */
    public function consultarHistoriaC807($idPedido = 0): void
    {
        header('Content-Type: application/json; charset=utf-8');

        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../modelo/pedido.php';

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        if (!isYallEgoElSalvadorProvider($userId)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Acceso restringido al proveedor Yall-Ego El Salvador.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $idPedido = (int)$idPedido;
        $pedido   = PedidosModel::obtenerPedidoPorId($idPedido);
        if (!$pedido || (int)($pedido['id_proveedor'] ?? 0) !== $userId) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'message' => 'Pedido no encontrado o no pertenece a este proveedor.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $db   = (new Conexion())->conectar();
            $c807 = $this->instanciarC807Provider($db);

            $guia = trim((string)($_GET['guia'] ?? ''));
            if ($guia === '') {
                $localInfo = $c807->obtenerGuiaLocal($idPedido, (string)($pedido['numero_orden'] ?? ''));
                $guia = trim((string)($localInfo['numero_guia'] ?? $pedido['numero_traking'] ?? ''));
            }

            if ($guia === '') {
                throw new Exception("Este pedido no tiene número de guía C807 asociado.");
            }

            $historiaRaw = $c807->getHistoria($guia);
            $_SESSION['c807_historia_cache'][$guia] = [
                'ts'       => time(),
                'historia' => $historiaRaw,
            ];

            $analisis = C807Provider::analizarHistoriaGuia($historiaRaw);

            // Limpiar cada evento para mostrarlo amigable en el modal
            $eventosLimpios = [];
            foreach ($historiaRaw as $ev) {
                if (!is_array($ev)) continue;
                $obsLimpia = C807Provider::limpiarObservacionC807($ev['observaciones'] ?? null);
                $eventosLimpios[] = [
                    'codigo'               => (string)($ev['codigo'] ?? ''),
                    'estatus'              => (string)($ev['estatus'] ?? ''),
                    'fecha'                => (string)($ev['fecha'] ?? ''),
                    'observacion_corta'    => $obsLimpia['resumen'],
                    'observacion_completa' => $obsLimpia['completa'],
                    'observacion_html_raw' => (string)($ev['observaciones'] ?? ''),
                ];
            }

            $historialInterno = [];
            try {
                $stHistInt = $db->prepare("
                    SELECT 
                        ph.id,
                        ph.id_estado_anterior,
                        ph.id_estado_nuevo,
                        COALESCE(ep.nombre_estado, CONCAT('Estado #', ph.id_estado_nuevo)) AS nombre_estado,
                        ph.observaciones,
                        ph.created_at,
                        COALESCE(u.nombre, 'Sistema') AS usuario_nombre
                    FROM pedidos_historial_estados ph
                    LEFT JOIN estados_pedidos ep ON ep.id = ph.id_estado_nuevo
                    LEFT JOIN usuarios u ON u.id = ph.id_usuario
                    WHERE ph.id_pedido = :id_pedido
                    ORDER BY ph.created_at DESC, ph.id DESC
                ");
                $stHistInt->execute([':id_pedido' => $idPedido]);
                $historialInterno = $stHistInt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $eHi) {
                $historialInterno = [];
            }

            echo json_encode([
                'success'           => true,
                'id_pedido'         => $idPedido,
                'numero_orden'      => (string)($pedido['numero_orden'] ?? ''),
                'c807_guia'         => $guia,
                'estado_interno'    => (string)($pedido['nombre_estado'] ?? $pedido['estado'] ?? ''),
                'analisis_c807'     => $analisis,
                'historia_c807'     => $eventosLimpios,
                'historial_interno' => $historialInterno,
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            error_log("LogisticaController::consultarHistoriaC807 error: " . $e->getMessage());
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * POST logistica/aplicarEstadosC807
     * Aplica de forma manual (1 a 1) o masiva (múltiples seleccionados) el estado interno
     * y observación elegidos por el usuario e inserta el registro en nuestro tracking interno.
     */
    public function aplicarEstadosC807(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
            exit;
        }

        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../modelo/pedido.php';
        require_once __DIR__ . '/../modelo/logistica.php';

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        if (!isYallEgoElSalvadorProvider($userId)) {
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'message' => 'Acceso restringido al proveedor Yall-Ego El Salvador.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $rawInput = file_get_contents('php://input');
        $payload  = json_decode($rawInput, true) ?: $_POST;
        $items    = $payload['items'] ?? [];

        if (empty($items) || !is_array($items)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'message' => 'No se recibieron pedidos para actualizar.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $db = (new Conexion())->conectar();
            $this->asegurarEstadoDevolucion($db);

            $actualizados = 0;
            $errores      = [];
            $resultados   = [];

            $stmtUpdateTrk = $db->prepare("
                UPDATE pedidos 
                SET numero_traking = CASE WHEN (numero_traking IS NULL OR TRIM(numero_traking) = '') AND :guia != '' THEN :guia2 ELSE numero_traking END,
                    courier_service = CASE WHEN LOWER(TRIM(COALESCE(courier_service, ''))) LIKE '%c807%' THEN NULL ELSE courier_service END
                WHERE id = :id_pedido
            ");

            $stmtResolverEstado = $db->prepare("
                SELECT id, nombre_estado FROM estados_pedidos 
                WHERE id = :id_est OR LOWER(TRIM(nombre_estado)) = LOWER(TRIM(:nom_est))
                LIMIT 1
            ");

            foreach ($items as $idx => $item) {
                $idPedido         = (int)($item['id_pedido'] ?? 0);
                $estadoSeleccion  = trim((string)($item['estado'] ?? ''));
                $observaciones    = trim((string)($item['observaciones'] ?? ''));
                $numeroGuia       = trim((string)($item['numero_guia'] ?? ''));
                $fechaEntrega     = !empty($item['fecha_entrega']) ? trim((string)$item['fecha_entrega']) : null;
                $fechaLiquidacion = !empty($item['fecha_liquidacion']) ? trim((string)$item['fecha_liquidacion']) : null;

                if ($idPedido <= 0 || $estadoSeleccion === '') {
                    $msg = "Fila #" . ($idx + 1) . ": Falta el pedido o el estado a aplicar.";
                    $errores[] = $msg;
                    $resultados[] = ['id_pedido' => $idPedido, 'success' => false, 'message' => $msg];
                    continue;
                }

                $pedido = PedidosModel::obtenerPedidoPorId($idPedido);
                if (!$pedido || (int)($pedido['id_proveedor'] ?? 0) !== $userId) {
                    $msg = "Pedido #{$idPedido}: No encontrado o no pertenece a su cuenta de proveedor.";
                    $errores[] = $msg;
                    $resultados[] = ['id_pedido' => $idPedido, 'success' => false, 'message' => $msg];
                    continue;
                }

                // Resolver nombre e ID del estado seleccionado
                $idBuscado = is_numeric($estadoSeleccion) ? (int)$estadoSeleccion : 0;
                $stmtResolverEstado->execute([
                    ':id_est'  => $idBuscado,
                    ':nom_est' => $estadoSeleccion,
                ]);
                $estadoRow = $stmtResolverEstado->fetch(PDO::FETCH_ASSOC);
                if (!$estadoRow) {
                    $msg = "Orden #{$pedido['numero_orden']}: El estado '{$estadoSeleccion}' no existe en el sistema.";
                    $errores[] = $msg;
                    $resultados[] = ['id_pedido' => $idPedido, 'numero_orden' => $pedido['numero_orden'], 'success' => false, 'message' => $msg];
                    continue;
                }

                $idEstadoNuevo     = (int)$estadoRow['id'];
                $nombreEstadoNuevo = (string)$estadoRow['nombre_estado'];
                $idEstadoAnterior  = (int)($pedido['id_estado'] ?? 0);

                if (!canTransitionFromDeliveredState($idEstadoAnterior, $idEstadoNuevo)) {
                    $msg = "Orden #{$pedido['numero_orden']}: " . getDeliveredStateAdminOnlyMessage();
                    $errores[] = $msg;
                    $resultados[] = ['id_pedido' => $idPedido, 'numero_orden' => $pedido['numero_orden'], 'success' => false, 'message' => $msg];
                    continue;
                }

                // Asegurar que la guía quede en numero_traking si estaba vacío y limpiar cualquier mención a C807 en courier_service
                try {
                    $stmtUpdateTrk->execute([
                        ':guia'      => $numeroGuia,
                        ':guia2'     => $numeroGuia,
                        ':id_pedido' => $idPedido,
                    ]);
                } catch (Throwable $eTrk) {}

                // Limpiar cualquier mención a "C807" o "C807 Xpress" de la observación antes de insertarla al sistema
                $obsLimpia = preg_replace('/\bC807(\s*Xpress)?\b\s*[:\-]?\s*/iu', '', $observaciones);
                $obsLimpia = trim((string)preg_replace('/\s{2,}/', ' ', (string)$obsLimpia));
                $obsFinal  = $obsLimpia !== '' ? $obsLimpia : "Actualización de estado: {$nombreEstadoNuevo}";

                $ok = LogisticaModel::actualizarEstado(
                    $idPedido,
                    $nombreEstadoNuevo,
                    $obsFinal,
                    $userId,
                    $fechaEntrega,
                    $fechaLiquidacion
                );

                if ($ok) {
                    // Si el pedido ya tenía el mismo id_estado, el trigger after_pedido_update_estado
                    // (OLD.id_estado != NEW.id_estado) no inserta fila nueva; insertamos explícitamente
                    // la nueva observación en pedidos_historial_estados con sus columnas reales.
                    if ($idEstadoAnterior === $idEstadoNuevo) {
                        try {
                            $stmtHistDir = $db->prepare("
                                INSERT INTO pedidos_historial_estados 
                                    (id_pedido, id_estado_anterior, id_estado_nuevo, id_usuario, observaciones, created_at)
                                VALUES 
                                    (:id_pedido, :ant, :nuevo, :id_usuario, :observaciones, NOW())
                            ");
                            $stmtHistDir->execute([
                                ':id_pedido'     => $idPedido,
                                ':ant'           => $idEstadoAnterior,
                                ':nuevo'         => $idEstadoNuevo,
                                ':id_usuario'    => $userId,
                                ':observaciones' => $obsFinal,
                            ]);
                        } catch (Throwable $eHist) {}
                    }

                    $actualizados++;
                    $resultados[] = [
                        'id_pedido'         => $idPedido,
                        'numero_orden'      => (string)$pedido['numero_orden'],
                        'id_estado_interno' => $idEstadoNuevo,
                        'estado_interno'    => $nombreEstadoNuevo,
                        'observaciones'     => $obsFinal,
                        'success'           => true,
                        'message'           => "Orden #{$pedido['numero_orden']} actualizada a '{$nombreEstadoNuevo}'.",
                    ];
                } else {
                    $msg = "Orden #{$pedido['numero_orden']}: No fue posible actualizar el estado.";
                    $errores[] = $msg;
                    $resultados[] = [
                        'id_pedido'    => $idPedido,
                        'numero_orden' => (string)$pedido['numero_orden'],
                        'success'      => false,
                        'message'      => $msg,
                    ];
                }
            }

            echo json_encode([
                'success'      => ($actualizados > 0),
                'actualizados' => $actualizados,
                'errores'      => $errores,
                'resultados'   => $resultados,
                'message'      => $actualizados > 0
                    ? "Se actualizaron {$actualizados} pedido(s) en el tracking interno."
                    : "No se pudo actualizar ningún pedido.",
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            error_log("LogisticaController::aplicarEstadosC807 error: " . $e->getMessage());
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => 'Error al aplicar estados: ' . $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    // =========================================================================
    // MÓDULO DE ESTADOS MAILAMERICAS EL SALVADOR (PERFIL PROVEEDOR / REGLA)
    // =========================================================================

    /**
     * Instancia MailAmericasSVProvider leyendo la configuración activa de `forwarding_providers`.
     * @return array{0: MailAmericasSVProvider, 1: array}
     */
    private function instanciarMailAmericasSVProvider(PDO $db): array
    {
        require_once __DIR__ . '/../services/providers/MailAmericasSVProvider.php';
        $st = $db->prepare("SELECT * FROM forwarding_providers WHERE (slug = 'mailamericas_sv' OR slug LIKE '%mailamericas%') ORDER BY activo DESC, (slug = 'mailamericas_sv') DESC, id DESC LIMIT 1");
        $st->execute();
        $provRow = $st->fetch(PDO::FETCH_ASSOC);
        if (!$provRow) {
            throw new Exception('No existe un proveedor MailAmericas El Salvador configurado en Forwarding.');
        }
        return [new MailAmericasSVProvider($provRow), $provRow];
    }

    /**
     * GET logistica/listarEstadosMailAmericasSV
     * Lista los pedidos del proveedor/usuario despachados a MailAmericas El Salvador,
     * consulta sus eventos en vivo en lote (hasta 50 por petición a /api/v2/events),
     * y devuelve KPIs, último evento oficial, POD y estado interno sugerido.
     */
    public function listarEstadosMailAmericasSV(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../modelo/forwarding.php';

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        if (!tieneAccesoMailAmericasSV($userId) && !isSuperAdmin()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'No tienes permisos para acceder a este módulo.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $db = (new Conexion())->conectar();
            [$provider, $provRow] = $this->instanciarMailAmericasSVProvider($db);
            $idProvMla = (int)$provRow['id'];

            // Cargar estados internos y homologación oficial de 44 códigos
            $stEst = $db->query("SELECT id, nombre_estado FROM estados_pedidos ORDER BY id ASC");
            $estadosDisponibles = $stEst ? $stEst->fetchAll(PDO::FETCH_ASSOC) : [];
            $estadosById = [];
            foreach ($estadosDisponibles as $ed) {
                $estadosById[(int)$ed['id']] = $ed['nombre_estado'];
            }

            $mapeosRaw = ForwardingModel::obtenerMapeosEstados('mailamericas_sv');
            if (empty($mapeosRaw)) {
                ForwardingModel::sembrarEstadosMailAmericasSV('mailamericas_sv');
                $mapeosRaw = ForwardingModel::obtenerMapeosEstados('mailamericas_sv');
            }
            $statusMap = [];
            foreach ($mapeosRaw as $mr) {
                if ((int)($mr['activo'] ?? 1) === 1) {
                    $statusMap[strtoupper(trim((string)$mr['codigo_externo']))] = $mr;
                }
            }

            // Filtros
            $etapaFiltro    = trim((string)($_GET['etapa'] ?? 'todos')); // todos|pendientes|en_ruta|entregados|incidencias
            $orderNumber    = trim((string)($_GET['order_number'] ?? ''));
            $trackingFilter = trim((string)($_GET['tracking_number'] ?? ''));
            $incluirFinales = !empty($_GET['incluir_finales']);

            $where  = ["fl.status = 'success'", "(fp.slug = 'mailamericas_sv' OR fp.slug LIKE '%mailamericas%')"];
            $params = [];

            if (!isSuperAdmin()) {
                $where[] = "(p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                $params[':uid1'] = $userId;
                $params[':uid2'] = $userId;
            }
            if (!$incluirFinales) {
                $where[] = "p.id_estado NOT IN (3, 6, 7)";
            }
            if ($orderNumber !== '') {
                $where[] = "(CAST(p.numero_orden AS CHAR) LIKE :ord1 OR p.destinatario LIKE :ord2)";
                $params[':ord1'] = '%' . $orderNumber . '%';
                $params[':ord2'] = '%' . $orderNumber . '%';
            }

            $sql = "
                SELECT
                    p.id,
                    p.numero_orden,
                    p.destinatario,
                    p.telefono,
                    p.direccion,
                    p.fecha_ingreso,
                    p.id_estado,
                    p.numero_traking,
                    COALESCE(ep.nombre_estado, 'Sin Estado') AS estado_interno,
                    COALESCE(uc.nombre, 'N/A') AS nombre_cliente,
                    COALESCE(d.nombre, '') AS departamento_nombre,
                    COALESCE(m.nombre, '') AS municipio_nombre,
                    MAX(fl.id) AS log_id,
                    SUBSTRING_INDEX(GROUP_CONCAT(fl.external_order_id ORDER BY fl.id DESC SEPARATOR '||'), '||', 1) AS external_order_id,
                    SUBSTRING_INDEX(GROUP_CONCAT(fl.response_payload ORDER BY fl.id DESC SEPARATOR '|||SEP|||'), '|||SEP|||', 1) AS response_payload
                FROM forwarding_log fl
                INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                INNER JOIN pedidos p ON p.id = fl.id_pedido
                LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                LEFT JOIN usuarios uc ON uc.id = p.id_cliente
                LEFT JOIN departamentos d ON d.id = p.id_departamento
                LEFT JOIN municipios m ON m.id = p.id_municipio
                WHERE " . implode(' AND ', $where) . "
                  AND (
                      (p.numero_traking IS NOT NULL AND TRIM(p.numero_traking) <> '')
                      OR (fl.external_order_id IS NOT NULL AND TRIM(fl.external_order_id) <> '')
                  )
                GROUP BY p.id
                ORDER BY p.id DESC
                LIMIT 100
            ";
            $stOrd = $db->prepare($sql);
            $stOrd->execute($params);
            $rawRows = $stOrd->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $rows = [];
            foreach ($rawRows as $rr) {
                $trkResolved = trim((string)($rr['numero_traking'] ?? ''));
                if ($trkResolved === '') {
                    $trkResolved = trim((string)($rr['external_order_id'] ?? ''));
                }
                if ($trkResolved === '') {
                    continue;
                }
                $rr['tracking_number'] = $trkResolved;
                $rows[] = $rr;
            }

            if ($trackingFilter !== '') {
                $rows = array_values(array_filter($rows, fn($r) => stripos((string)$r['tracking_number'], $trackingFilter) !== false));
            }

            // Consultar eventos en lote (50 guías por petición HTTP)
            $allTrackings = array_values(array_unique(array_filter(array_map(fn($r) => trim((string)$r['tracking_number']), $rows))));
            $packagesByTracking = [];
            $apiErrors = [];

            foreach (array_chunk($allTrackings, 50) as $chunk) {
                try {
                    $batch = $provider->getEventsBatch($chunk, false);
                    foreach (($batch['packages'] ?? []) as $trk => $pkg) {
                        $packagesByTracking[$trk] = $pkg;
                    }
                } catch (Exception $eApi) {
                    $apiErrors[] = $eApi->getMessage();
                }
            }

            $kpis = [
                'todos'       => 0,
                'pendientes'  => 0,
                'en_ruta'     => 0,
                'entregados'  => 0,
                'incidencias' => 0,
            ];

            $itemsAll = [];
            foreach ($rows as $r) {
                $trk = trim((string)$r['tracking_number']);
                $pkg = $packagesByTracking[$trk] ?? null;
                $latest = $pkg['latest_event'] ?? null;
                $code = $latest ? strtoupper(trim((string)($latest['code'] ?? ''))) : '';
                $mapping = ($code !== '' && isset($statusMap[$code])) ? $statusMap[$code] : null;
                $sugId = $mapping ? (int)$mapping['id_estado_interno'] : null;
                $sugNombre = $sugId ? ($estadosById[$sugId] ?? ($mapping['estado_interno_nombre'] ?? null)) : null;

                $estadoActualId = (int)$r['id_estado'];
                $tieneCambio = ($sugId !== null && $sugId > 0 && $sugId !== $estadoActualId);

                // Detectar si tiene etiqueta descargable en response_payload
                $respDecoded = json_decode((string)($r['response_payload'] ?? '{}'), true) ?: [];
                $metaLbl = is_array($respDecoded['_paquetemaster_meta'] ?? null) ? $respDecoded['_paquetemaster_meta'] : [];
                $hasLabel = !empty($metaLbl['label_file']) || !empty($metaLbl['label_url']);

                // Clasificación KPI
                $kpis['todos']++;
                if ($tieneCambio) {
                    $kpis['pendientes']++;
                }
                if ($code === 'PF-1' || $sugId === 3) {
                    $kpis['entregados']++;
                } elseif (in_array($sugId, [4, 6, 7], true) || in_array($code, ['LM-3','LM-5','LM-6','LM-7','LM-8','LM-9','LM10','PF-2','PF-3','PF-4','PF-5','PF6','PF7','PD-1','AD-2','AD-5','AD-6','WH-4','AV-2'], true)) {
                    $kpis['incidencias']++;
                } elseif ($sugId === 2 || $sugId === 12) {
                    $kpis['en_ruta']++;
                }

                $item = [
                    'id'                      => (int)$r['id'],
                    'log_id'                  => (int)$r['log_id'],
                    'numero_orden'            => (string)$r['numero_orden'],
                    'destinatario'            => (string)$r['destinatario'],
                    'telefono'                => (string)($r['telefono'] ?? ''),
                    'nombre_cliente'          => (string)($r['nombre_cliente'] ?? ''),
                    'ubicacion'               => trim(($r['departamento_nombre'] ?? '') . ($r['municipio_nombre'] ? ' / ' . $r['municipio_nombre'] : '')),
                    'fecha_ingreso'           => (string)($r['fecha_ingreso'] ?? ''),
                    'tracking_number'         => $trk,
                    'has_label'               => $hasLabel,
                    'id_estado_actual'        => $estadoActualId,
                    'estado_actual'           => (string)$r['estado_interno'],
                    'ultimo_evento_codigo'    => $code ?: null,
                    'ultimo_evento_categoria' => $latest['category_es'] ?? $latest['category'] ?? null,
                    'ultimo_evento_desc'      => $latest['description_es'] ?? $latest['description'] ?? null,
                    'ultimo_evento_fecha'     => $latest['date'] ?? null,
                    'ultimo_evento_location'  => $latest['location'] ?? null,
                    'received_by'             => $latest['received_by'] ?? null,
                    'delivery_proof_link'     => $latest['delivery_proof_link'] ?? null,
                    'total_eventos'           => count($pkg['events'] ?? []),
                    'estado_sugerido_id'      => $sugId,
                    'estado_sugerido_nombre'  => $sugNombre,
                    'tiene_cambio_pendiente'  => $tieneCambio,
                ];
                $itemsAll[] = $item;
            }

            // Filtrar por etapa KPI seleccionada
            $itemsFiltered = array_values(array_filter($itemsAll, function ($it) use ($etapaFiltro) {
                switch ($etapaFiltro) {
                    case 'pendientes':
                        return !empty($it['tiene_cambio_pendiente']);
                    case 'entregados':
                        return $it['ultimo_evento_codigo'] === 'PF-1' || (int)$it['estado_sugerido_id'] === 3;
                    case 'incidencias':
                        return in_array((int)$it['estado_sugerido_id'], [4, 6, 7], true);
                    case 'en_ruta':
                        return in_array((int)$it['estado_sugerido_id'], [2, 12], true);
                    default:
                        return true;
                }
            }));

            echo json_encode([
                'success'             => true,
                'id_provider'         => $idProvMla,
                'items'               => $itemsFiltered,
                'kpis'                => $kpis,
                'estados_disponibles' => $estadosDisponibles,
                'api_warnings'        => $apiErrors,
                'last_refresh'        => date('d/m/Y H:i:s'),
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            error_log('LogisticaController::listarEstadosMailAmericasSV error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * GET logistica/consultarEventosMailAmericasSV/{idPedido}
     * Retorna línea de tiempo en vivo de MailAmericas v2 comparada con el historial interno.
     */
    public function consultarEventosMailAmericasSV(int $idPedido): void
    {
        header('Content-Type: application/json; charset=utf-8');
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        if (!tieneAccesoMailAmericasSV($userId) && !isSuperAdmin()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Sin permisos.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $db = (new Conexion())->conectar();
            $stPed = $db->prepare("
                SELECT p.id, p.numero_orden, p.destinatario, p.id_proveedor, p.id_cliente,
                       p.numero_traking, fl.external_order_id
                FROM pedidos p
                LEFT JOIN forwarding_log fl ON fl.id_pedido = p.id AND fl.status = 'success'
                LEFT JOIN forwarding_providers fp ON fp.id = fl.id_provider AND (fp.slug = 'mailamericas_sv' OR fp.slug LIKE '%mailamericas%')
                WHERE p.id = :id
                ORDER BY fl.id DESC
                LIMIT 1
            ");
            $stPed->execute([':id' => $idPedido]);
            $ped = $stPed->fetch(PDO::FETCH_ASSOC);

            if (!$ped || (!isSuperAdmin() && (int)$ped['id_proveedor'] !== $userId && (int)$ped['id_cliente'] !== $userId)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'message' => 'Pedido no encontrado o sin acceso.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $tracking = trim((string)($ped['numero_traking'] ?? ''));
            if ($tracking === '') {
                $tracking = trim((string)($ped['external_order_id'] ?? ''));
            }
            if ($tracking === '') {
                echo json_encode(['success' => false, 'message' => 'Este pedido aún no tiene número de tracking asignado.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            [$provider] = $this->instanciarMailAmericasSVProvider($db);
            $evRes = $provider->getEvents($tracking);

            $stHist = $db->prepare("
                SELECT ph.created_at, ph.observaciones,
                       COALESCE(ep.nombre_estado, 'Estado') AS nombre_estado,
                       u.nombre AS usuario_nombre
                FROM pedidos_historial_estados ph
                LEFT JOIN estados_pedidos ep ON ep.id = ph.id_estado_nuevo
                LEFT JOIN usuarios u ON u.id = ph.id_usuario
                WHERE ph.id_pedido = :id
                ORDER BY ph.created_at DESC, ph.id DESC
                LIMIT 50
            ");
            $stHist->execute([':id' => $idPedido]);
            $histInterno = $stHist->fetchAll(PDO::FETCH_ASSOC) ?: [];

            echo json_encode([
                'success'           => true,
                'numero_orden'      => (string)$ped['numero_orden'],
                'destinatario'      => (string)$ped['destinatario'],
                'tracking_number'   => $tracking,
                'eventos_mla'       => $evRes['events'] ?? [],
                'historial_interno' => $histInterno,
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            error_log('LogisticaController::consultarEventosMailAmericasSV error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * POST logistica/aplicarEstadosMailAmericasSV
     * Aplica en PaqueteMaster los estados seleccionados/homologados de MailAmericas El Salvador,
     * registra historial + auditoría + POD y dispara notificaciones al cliente/proveedor/admins.
     */
    public function aplicarEstadosMailAmericasSV(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../services/MailAmericasSVSyncService.php';
        require_once __DIR__ . '/../utils/LogisticaNotifHelper.php';

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        if (!tieneAccesoMailAmericasSV($userId) && !isSuperAdmin()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Sin permisos para realizar esta acción.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $body = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $cambios = is_array($body['cambios'] ?? null) ? $body['cambios'] : [];
            if (empty($cambios)) {
                echo json_encode(['success' => false, 'message' => 'Selecciona al menos un pedido para sincronizar.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $db = (new Conexion())->conectar();
            [$provider, $provRow] = $this->instanciarMailAmericasSVProvider($db);
            $idProvMla = (int)$provRow['id'];

            $actualizados = 0;
            $notificados  = 0;
            $errores      = [];

            foreach ($cambios as $item) {
                $idPedido = (int)($item['id_pedido'] ?? 0);
                if ($idPedido <= 0) {
                    continue;
                }

                $stPed = $db->prepare("
                    SELECT p.id, p.numero_orden, p.id_estado, p.id_proveedor, p.id_cliente,
                           p.numero_traking, fl.external_order_id
                    FROM pedidos p
                    LEFT JOIN forwarding_log fl ON fl.id_pedido = p.id AND fl.status = 'success' AND fl.id_provider = :id_prov
                    WHERE p.id = :id
                    ORDER BY fl.id DESC
                    LIMIT 1
                ");
                $stPed->execute([':id' => $idPedido, ':id_prov' => $idProvMla]);
                $ped = $stPed->fetch(PDO::FETCH_ASSOC);

                if (!$ped || (!isSuperAdmin() && (int)$ped['id_proveedor'] !== $userId && (int)$ped['id_cliente'] !== $userId)) {
                    $errores[] = "Pedido #{$idPedido}: sin acceso.";
                    continue;
                }

                $tracking = trim((string)($item['tracking_number'] ?? ''));
                if ($tracking === '') {
                    $tracking = trim((string)($ped['numero_traking'] ?? ''));
                }
                if ($tracking === '') {
                    $tracking = trim((string)($ped['external_order_id'] ?? ''));
                }
                $idEstadoOverride = isset($item['id_estado_nuevo']) && (int)$item['id_estado_nuevo'] > 0
                    ? (int)$item['id_estado_nuevo']
                    : 0;
                $obsManual = trim((string)($item['observaciones'] ?? ''));

                if ($idEstadoOverride > 0 && $idEstadoOverride !== (int)$ped['id_estado']) {
                    if (!canTransitionFromDeliveredState((int)$ped['id_estado'], $idEstadoOverride)) {
                        $errores[] = "Pedido #{$ped['numero_orden']}: " . getDeliveredStateAdminOnlyMessage();
                        continue;
                    }
                    $obs = $obsManual !== ''
                        ? "MailAmericasSV [sync] → {$obsManual}"
                        : "MailAmericasSV [sync] → Estado sincronizado desde panel de proveedor (Tracking: {$tracking})";
                    $obsClean = mb_substr($obs, 0, 500, 'UTF-8');

                    // Configurar variables para trigger SQL `after_pedido_update_estado` (evita duplicados)
                    try {
                        $stVars = $db->prepare("SET @current_user_id = :uid, @current_observaciones = :obs");
                        $stVars->execute([':uid' => $userId ?: 1, ':obs' => $obsClean]);
                    } catch (Throwable $eVar) {}

                    // Aplicar el estado seleccionado en la tabla (normalmente el sugerido por MailAmericas)
                    $stUpd = $db->prepare("UPDATE pedidos SET id_estado = :est WHERE id = :id");
                    $stUpd->execute([':est' => $idEstadoOverride, ':id' => $idPedido]);

                    try {
                        $db->exec("SET @current_user_id = NULL, @current_observaciones = NULL");
                    } catch (Throwable $eVar) {}

                    // Verificar si el trigger SQL ya insertó el historial en los últimos 3 segundos; si no, insertar 1 vez
                    try {
                        $stChk = $db->prepare("
                            SELECT id FROM pedidos_historial_estados
                            WHERE id_pedido = :id_pedido AND id_estado_nuevo = :nvo
                              AND created_at >= (NOW() - INTERVAL 3 SECOND)
                            ORDER BY id DESC LIMIT 1
                        ");
                        $stChk->execute([':id_pedido' => $idPedido, ':nvo' => $idEstadoOverride]);
                        $histId = $stChk->fetchColumn();
                        if ($histId) {
                            $db->prepare("UPDATE pedidos_historial_estados SET observaciones = :obs, id_usuario = :usr WHERE id = :id")
                               ->execute([':obs' => $obsClean, ':usr' => $userId ?: 1, ':id' => (int)$histId]);
                        } else {
                            $db->prepare("
                                INSERT INTO pedidos_historial_estados (id_pedido, id_estado_anterior, id_estado_nuevo, id_usuario, observaciones, created_at)
                                VALUES (:id_pedido, :ant, :nvo, :usr, :obs, NOW())
                            ")->execute([
                                ':id_pedido' => $idPedido,
                                ':ant'       => (int)$ped['id_estado'],
                                ':nvo'       => $idEstadoOverride,
                                ':usr'       => $userId ?: 1,
                                ':obs'       => $obsClean,
                            ]);
                        }
                    } catch (Throwable $exH) {}

                    $stNom = $db->prepare("SELECT nombre_estado FROM estados_pedidos WHERE id = :id LIMIT 1");
                    $stNom->execute([':id' => $idEstadoOverride]);
                    $nomEst = (string)($stNom->fetchColumn() ?: 'Actualizado');

                    LogisticaNotifHelper::notificarPedido($idPedido, LogisticaNotifHelper::ACCION_ESTADO_CAMBIADO, $nomEst);
                    $actualizados++;
                    $notificados++;
                } elseif ($tracking !== '') {
                    // Sincronizar automáticamente desde los eventos en vivo de MailAmericas
                    try {
                        $evRes = $provider->getEvents($tracking);
                        if (!empty($evRes['events'])) {
                            $syncRes = MailAmericasSVSyncService::sincronizarPedidoIndividual($db, $idPedido, $idProvMla, $tracking, $evRes['events']);
                            if (!empty($syncRes['status_updated'])) {
                                $actualizados++;
                            }
                            if (!empty($syncRes['notified'])) {
                                $notificados++;
                            }
                        }
                    } catch (Exception $eEv) {
                        $errores[] = "Orden #{$ped['numero_orden']}: " . $eEv->getMessage();
                    }
                }
            }

            echo json_encode([
                'success'      => $actualizados > 0 || empty($errores),
                'actualizados' => $actualizados,
                'notificados'  => $notificados,
                'errores'      => $errores,
                'message'      => $actualizados > 0
                    ? "Se actualizaron {$actualizados} pedido(s) y se enviaron {$notificados} notificación(es)."
                    : (empty($errores) ? 'Los pedidos seleccionados ya tenían el estado al día.' : implode(' | ', $errores)),
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            error_log('LogisticaController::aplicarEstadosMailAmericasSV error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * GET logistica/descargarEtiquetaMailAmericasSV/{idPedido}
     * Permite al proveedor de mensajería / usuario con regla descargar la etiqueta PDF/ZPL de su pedido.
     */
    public function descargarEtiquetaMailAmericasSV(int $idPedido): void
    {
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../services/providers/MailAmericasSVProvider.php';

        $userId = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        if (!tieneAccesoMailAmericasSV($userId) && !isSuperAdmin()) {
            http_response_code(403);
            echo 'Sin permisos para descargar esta etiqueta.';
            exit;
        }

        try {
            $db = (new Conexion())->conectar();
            $st = $db->prepare("
                SELECT p.id_proveedor, p.id_cliente, fl.response_payload
                FROM forwarding_log fl
                INNER JOIN forwarding_providers fp ON fp.id = fl.id_provider
                INNER JOIN pedidos p ON p.id = fl.id_pedido
                WHERE fl.id_pedido = :id AND (fp.slug = 'mailamericas_sv' OR fp.slug LIKE '%mailamericas%') AND fl.status = 'success'
                ORDER BY fl.id DESC
                LIMIT 1
            ");
            $st->execute([':id' => $idPedido]);
            $row = $st->fetch(PDO::FETCH_ASSOC);

            if (!$row || (!isSuperAdmin() && (int)$row['id_proveedor'] !== $userId && (int)$row['id_cliente'] !== $userId)) {
                http_response_code(404);
                echo 'Etiqueta no encontrada o sin acceso.';
                exit;
            }

            $resp = json_decode((string)($row['response_payload'] ?? '{}'), true) ?: [];
            $meta = is_array($resp['_paquetemaster_meta'] ?? null) ? $resp['_paquetemaster_meta'] : [];
            $labelFile = (string)($meta['label_file'] ?? '');
            $labelUrl  = (string)($meta['label_url'] ?? '');

            if ($labelFile !== '') {
                $abs = MailAmericasSVProvider::resolveLabelAbsolutePath($labelFile);
                if ($abs !== null) {
                    $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
                    header('Content-Type: ' . ($ext === 'zpl' ? 'text/plain; charset=utf-8' : 'application/pdf'));
                    header('Content-Disposition: inline; filename="' . basename($abs) . '"');
                    header('Content-Length: ' . filesize($abs));
                    readfile($abs);
                    exit;
                }
            }
            if ($labelUrl !== '' && preg_match('#^https?://#i', $labelUrl)) {
                header('Location: ' . $labelUrl);
                exit;
            }
            http_response_code(404);
            echo 'No hay etiqueta almacenada para este pedido.';
            exit;
        } catch (Throwable $e) {
            http_response_code(500);
            echo 'Error al obtener etiqueta.';
            exit;
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // DovExpress: Alerta de reenvío pendiente, edición individual y masiva Excel
    // ─────────────────────────────────────────────────────────────────────────

    private function requireDovExpressContext(bool $jsonError = true): array
    {
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../services/DovExpressPendingForwardingService.php';

        $userId  = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdmin = isSuperAdmin();

        if ($userId <= 0 || (!$isAdmin && !tieneAccesoDovExpress($userId))) {
            if ($jsonError) {
                if (ob_get_length()) {
                    ob_clean();
                }
                header('Content-Type: application/json; charset=utf-8', true, 403);
                echo json_encode([
                    'ok'    => false,
                    'error' => 'No tienes permiso para acceder a la gestión de reenvío DovExpress.',
                ], JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(403);
                echo 'Sin permiso.';
            }
            exit;
        }

        return [
            'userId'  => $userId,
            'isAdmin' => $isAdmin,
            'db'      => (new Conexion())->conectar(),
        ];
    }

    public function resumenPendientesDovExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);

        $resumen = DovExpressPendingForwardingService::contarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin']);
        ob_clean();
        echo json_encode([
            'ok'      => true,
            'resumen' => $resumen,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function listarPendientesDovExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);

        $filtros = [
            'tipo'        => trim((string)($_GET['tipo'] ?? 'todos')),
            'search'      => trim((string)($_GET['search'] ?? '')),
            'fecha_desde' => trim((string)($_GET['fecha_desde'] ?? '')),
            'fecha_hasta' => trim((string)($_GET['fecha_hasta'] ?? '')),
            'limit'       => isset($_GET['limit']) ? (int)$_GET['limit'] : 500,
        ];

        $data = DovExpressPendingForwardingService::listarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin'], $filtros);
        ob_clean();
        echo json_encode([
            'ok'    => true,
            'kpis'  => $data['kpis'],
            'items' => $data['items'],
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public function buscarCpCostaRicaDovExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);

        $q     = trim((string)($_GET['q'] ?? ''));
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 25;
        $items = DovExpressPendingForwardingService::buscarCpCostaRica($ctx['db'], $q, $limit);

        ob_clean();
        echo json_encode([
            'ok'    => true,
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function exportarPendientesDovExpressExcel(): void
    {
        $ctx = $this->requireDovExpressContext(false);

        $ids = [];
        if (!empty($_GET['ids'])) {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string)$_GET['ids'])), fn($v) => $v > 0));
        }

        $filtros = [
            'tipo'        => trim((string)($_GET['tipo'] ?? 'todos')),
            'search'      => trim((string)($_GET['search'] ?? '')),
            'fecha_desde' => trim((string)($_GET['fecha_desde'] ?? '')),
            'fecha_hasta' => trim((string)($_GET['fecha_hasta'] ?? '')),
            'ids'         => $ids,
        ];

        $spreadsheet = DovExpressPendingForwardingService::generarSpreadsheetPendientes(
            $ctx['db'],
            $ctx['userId'],
            $ctx['isAdmin'],
            $filtros
        );
        $filename = 'pendientes_dovexpress_' . date('Ymd_Hi') . '.xlsx';
        DovExpressPendingForwardingService::outputSpreadsheetDownload($spreadsheet, $filename);
    }

    public function actualizarPedidoDovExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);

        $input    = json_decode(file_get_contents('php://input'), true) ?: [];
        $idPedido = (int)($input['id_pedido'] ?? 0);
        $campos   = is_array($input['campos'] ?? null) ? $input['campos'] : [];
        $reenviar = array_key_exists('reenviar', $input) ? (bool)$input['reenviar'] : true;

        $res = DovExpressPendingForwardingService::actualizarPedidoYReenviar(
            $ctx['db'],
            $idPedido,
            $campos,
            $ctx['userId'],
            $ctx['isAdmin'],
            $reenviar
        );

        $res['resumen'] = DovExpressPendingForwardingService::contarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin']);
        ob_clean();
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public function reenviarPedidosDovExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $ids   = is_array($input['ids'] ?? null) ? $input['ids'] : [];
        if (empty($ids) && !empty($input['id_pedido'])) {
            $ids = [(int)$input['id_pedido']];
        }

        $res = DovExpressPendingForwardingService::reenviarLoteDovExpress(
            $ctx['db'],
            $ids,
            $ctx['userId'],
            $ctx['isAdmin']
        );
        $res['resumen'] = DovExpressPendingForwardingService::contarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin']);

        ob_clean();
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public function bulkDovExpressPreview(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);

        if (empty($_FILES['archivo']) || ($_FILES['archivo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'No se recibió ningún archivo o hubo un error al subirlo.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $res = DovExpressPendingForwardingService::bulkCorreccionPreview(
                $ctx['db'],
                $_FILES['archivo'],
                $ctx['userId'],
                $ctx['isAdmin']
            );
        } catch (Throwable $e) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (empty($res['ok'])) {
            ob_clean();
            echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }

        $jobId = bin2hex(random_bytes(16));
        $_SESSION['bulk_dov_job_' . $jobId] = [
            'rows'    => $res['rows'],
            'user_id' => $ctx['userId'],
            'archivo' => $_FILES['archivo']['name'] ?? 'dovexpress_bulk.xlsx',
            'ts'      => time(),
        ];

        ob_clean();
        echo json_encode([
            'ok'              => true,
            'job_id'          => $jobId,
            'summary'         => $res['summary'],
            'cols_detectadas' => $res['cols_detectadas'],
            'errores'         => $res['errores'],
            'advertencias'    => $res['advertencias'],
            'preview_rows'    => array_slice($res['rows'], 0, 50),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public function bulkDovExpressCommit(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);

        $input              = json_decode(file_get_contents('php://input'), true) ?: [];
        $jobId              = trim((string)($input['job_id'] ?? ''));
        $reenviar           = array_key_exists('reenviar', $input) ? (bool)$input['reenviar'] : true;
        $reenviarSinCambios = !empty($input['reenviar_sin_cambios']);

        if ($jobId === '' || !isset($_SESSION['bulk_dov_job_' . $jobId])) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no encontrado o expirado. Sube el archivo nuevamente.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $job = $_SESSION['bulk_dov_job_' . $jobId];
        if (time() - ($job['ts'] ?? 0) > 1800) {
            unset($_SESSION['bulk_dov_job_' . $jobId]);
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'La sesión expiró. Sube el archivo nuevamente.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ((int)($job['user_id'] ?? 0) !== $ctx['userId']) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no válido para este usuario.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $summary = DovExpressPendingForwardingService::bulkCorreccionCommit(
            $ctx['db'],
            $job,
            $ctx['userId'],
            $ctx['isAdmin'],
            $reenviar,
            $reenviarSinCambios
        );

        unset($_SESSION['bulk_dov_job_' . $jobId]);
        $resumen = DovExpressPendingForwardingService::contarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin']);

        ob_clean();
        echo json_encode([
            'ok'      => true,
            'summary' => $summary,
            'resumen' => $resumen,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HL Express: Pedidos pendientes de reenvío, edición individual y masiva Excel
    // ─────────────────────────────────────────────────────────────────────────

    private function requireHLExpressContext(bool $jsonError = true): array
    {
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/conexion.php';
        require_once __DIR__ . '/../services/HLExpressPendingForwardingService.php';

        $userId  = (int)($_SESSION['idUsuario'] ?? $_SESSION['user_id'] ?? 0);
        $isAdmin = isSuperAdmin();

        if ($userId <= 0 || (!$isAdmin && !tieneAccesoHLExpress($userId))) {
            if ($jsonError) {
                if (ob_get_length()) {
                    ob_clean();
                }
                header('Content-Type: application/json; charset=utf-8', true, 403);
                echo json_encode([
                    'ok'    => false,
                    'error' => 'No tienes permiso para acceder a la gestión de reenvío HL Express.',
                ], JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(403);
                echo 'Sin permiso.';
            }
            exit;
        }

        return [
            'userId'  => $userId,
            'isAdmin' => $isAdmin,
            'db'      => (new Conexion())->conectar(),
        ];
    }

    public function resumenPendientesHLExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireHLExpressContext(true);

        $resumen = HLExpressPendingForwardingService::contarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin']);
        ob_clean();
        echo json_encode([
            'ok'      => true,
            'resumen' => $resumen,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function listarPendientesHLExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireHLExpressContext(true);

        $filtros = [
            'tipo'        => trim((string)($_GET['tipo'] ?? 'todos')),
            'search'      => trim((string)($_GET['search'] ?? '')),
            'fecha_desde' => trim((string)($_GET['fecha_desde'] ?? '')),
            'fecha_hasta' => trim((string)($_GET['fecha_hasta'] ?? '')),
            'limit'       => isset($_GET['limit']) ? (int)$_GET['limit'] : 500,
        ];

        $data = HLExpressPendingForwardingService::listarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin'], $filtros);
        ob_clean();
        echo json_encode([
            'ok'    => true,
            'kpis'  => $data['kpis'],
            'items' => $data['items'],
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public function buscarCodeCityHLExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireHLExpressContext(true);

        $q     = trim((string)($_GET['q'] ?? ''));
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 25;
        $items = HLExpressPendingForwardingService::buscarCodeCityHL($ctx['db'], $q, $limit);

        ob_clean();
        echo json_encode([
            'ok'    => true,
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    public function exportarPendientesHLExpressExcel(): void
    {
        $ctx = $this->requireHLExpressContext(false);

        $ids = [];
        if (!empty($_GET['ids'])) {
            $ids = array_values(array_filter(array_map('intval', explode(',', (string)$_GET['ids'])), fn($v) => $v > 0));
        }

        $filtros = [
            'tipo'        => trim((string)($_GET['tipo'] ?? 'todos')),
            'search'      => trim((string)($_GET['search'] ?? '')),
            'fecha_desde' => trim((string)($_GET['fecha_desde'] ?? '')),
            'fecha_hasta' => trim((string)($_GET['fecha_hasta'] ?? '')),
            'ids'         => $ids,
        ];

        $spreadsheet = HLExpressPendingForwardingService::generarSpreadsheetPendientes(
            $ctx['db'],
            $ctx['userId'],
            $ctx['isAdmin'],
            $filtros
        );
        $filename = 'pendientes_hlexpress_' . date('Ymd_Hi') . '.xlsx';
        HLExpressPendingForwardingService::outputSpreadsheetDownload($spreadsheet, $filename);
    }

    public function actualizarPedidoHLExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireHLExpressContext(true);

        $input    = json_decode(file_get_contents('php://input'), true) ?: [];
        $idPedido = (int)($input['id_pedido'] ?? 0);
        $campos   = is_array($input['campos'] ?? null) ? $input['campos'] : [];
        $reenviar = array_key_exists('reenviar', $input) ? (bool)$input['reenviar'] : true;

        $res = HLExpressPendingForwardingService::actualizarPedidoYReenviar(
            $ctx['db'],
            $idPedido,
            $campos,
            $ctx['userId'],
            $ctx['isAdmin'],
            $reenviar
        );

        $res['resumen'] = HLExpressPendingForwardingService::contarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin']);
        ob_clean();
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public function reenviarPedidosHLExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireHLExpressContext(true);

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $ids   = is_array($input['ids'] ?? null) ? $input['ids'] : [];
        if (empty($ids) && !empty($input['id_pedido'])) {
            $ids = [(int)$input['id_pedido']];
        }

        $res = HLExpressPendingForwardingService::reenviarLoteHLExpress(
            $ctx['db'],
            $ids,
            $ctx['userId'],
            $ctx['isAdmin']
        );
        $res['resumen'] = HLExpressPendingForwardingService::contarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin']);

        ob_clean();
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public function bulkHLExpressReenvioPreview(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireHLExpressContext(true);

        if (empty($_FILES['archivo']) || ($_FILES['archivo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'No se recibió ningún archivo o hubo un error al subirlo.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        try {
            $res = HLExpressPendingForwardingService::bulkCorreccionPreview(
                $ctx['db'],
                $_FILES['archivo'],
                $ctx['userId'],
                $ctx['isAdmin']
            );
        } catch (Throwable $e) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (empty($res['ok'])) {
            ob_clean();
            echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }

        $jobId = bin2hex(random_bytes(16));
        $_SESSION['bulk_hl_reenvio_job_' . $jobId] = [
            'rows'    => $res['rows'],
            'user_id' => $ctx['userId'],
            'archivo' => $_FILES['archivo']['name'] ?? 'hlexpress_bulk.xlsx',
            'ts'      => time(),
        ];

        ob_clean();
        echo json_encode([
            'ok'              => true,
            'job_id'          => $jobId,
            'summary'         => $res['summary'],
            'cols_detectadas' => $res['cols_detectadas'],
            'errores'         => $res['errores'],
            'advertencias'    => $res['advertencias'],
            'preview_rows'    => array_slice($res['rows'], 0, 50),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public function bulkHLExpressReenvioCommit(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireHLExpressContext(true);

        $input              = json_decode(file_get_contents('php://input'), true) ?: [];
        $jobId              = trim((string)($input['job_id'] ?? ''));
        $reenviar           = array_key_exists('reenviar', $input) ? (bool)$input['reenviar'] : true;
        $reenviarSinCambios = !empty($input['reenviar_sin_cambios']);

        if ($jobId === '' || !isset($_SESSION['bulk_hl_reenvio_job_' . $jobId])) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no encontrado o expirado. Sube el archivo nuevamente.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $job = $_SESSION['bulk_hl_reenvio_job_' . $jobId];
        if (time() - ($job['ts'] ?? 0) > 1800) {
            unset($_SESSION['bulk_hl_reenvio_job_' . $jobId]);
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'La sesión expiró. Sube el archivo nuevamente.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ((int)($job['user_id'] ?? 0) !== $ctx['userId']) {
            ob_clean();
            echo json_encode(['ok' => false, 'error' => 'Job no válido para este usuario.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $summary = HLExpressPendingForwardingService::bulkCorreccionCommit(
            $ctx['db'],
            $job,
            $ctx['userId'],
            $ctx['isAdmin'],
            $reenviar,
            $reenviarSinCambios
        );

        unset($_SESSION['bulk_hl_reenvio_job_' . $jobId]);
        $resumen = HLExpressPendingForwardingService::contarPendientes($ctx['db'], $ctx['userId'], $ctx['isAdmin']);

        ob_clean();
        echo json_encode([
            'ok'      => true,
            'summary' => $summary,
            'resumen' => $resumen,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // DovExpress: Control y conciliación de estados + POD (Portal Logística)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Instancia DovExpressProvider leyendo el registro configurado en `forwarding_providers`.
     * @return array{0: DovExpressProvider, 1: array}
     */
    private function instanciarDovExpressProvider(PDO $db): array
    {
        require_once __DIR__ . '/../services/providers/DovExpressProvider.php';
        $st = $db->prepare("
            SELECT * FROM forwarding_providers
            WHERE (slug = 'dovexpress' OR slug LIKE '%dovexpress%')
            ORDER BY activo DESC, (slug = 'dovexpress') DESC, id DESC
            LIMIT 1
        ");
        $st->execute();
        $provRow = $st->fetch(PDO::FETCH_ASSOC);
        if (!$provRow) {
            throw new Exception('No existe un proveedor DovExpress configurado en Forwarding.');
        }
        return [new DovExpressProvider($provRow), $provRow];
    }

    /**
     * Busca una orden en DovExpress probando numero_orden, numero_guia y UUID interno.
     */
    private function buscarOrdenEnDovExpress(
        DovExpressProvider $provider,
        string $numeroOrden,
        string $numeroGuia = '',
        string $codigoPaquete = ''
    ): ?array {
        $numOrden = trim($numeroOrden);
        if ($numOrden !== '') {
            $res = $provider->getOrderByReference($numOrden);
            if (is_array($res)) {
                return $res;
            }
        }

        $guia = trim($numeroGuia);
        if ($guia !== '' && $guia !== $numOrden) {
            $res = $provider->getOrderByReference($guia);
            if (is_array($res)) {
                return $res;
            }
        }

        $uuid = trim($codigoPaquete);
        if ($uuid !== '') {
            $res = $provider->getOrderById($uuid);
            if (is_array($res)) {
                return $res;
            }
        }

        return null;
    }

    /**
     * Carga catálogo de estados internos (`estados_pedidos`).
     * @return array{0: array, 1: array<int, string>}
     */
    private function obtenerEstadosInternosCatalogo(PDO $db): array
    {
        $stEst = $db->query("SELECT id, nombre_estado FROM estados_pedidos ORDER BY id ASC");
        $estadosDisponibles = $stEst ? ($stEst->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        $estadosById = [];
        foreach ($estadosDisponibles as $ed) {
            $estadosById[(int)$ed['id']] = (string)$ed['nombre_estado'];
        }
        return [$estadosDisponibles, $estadosById];
    }

    /**
     * Carga la homologación de estados DovExpress asegurando la siembra de los 45 códigos.
     */
    private function cargarMapaHomologacionDovExpress(PDO $db, string $slug): array
    {
        require_once __DIR__ . '/../modelo/forwarding.php';
        $normSlug = strtolower(trim($slug)) ?: 'dovexpress';
        $mapeosRaw = ForwardingModel::obtenerMapeosEstados($normSlug);
        if (empty($mapeosRaw)) {
            ForwardingModel::sembrarEstadosDovExpress($normSlug);
            $mapeosRaw = ForwardingModel::obtenerMapeosEstados($normSlug);
            if (empty($mapeosRaw) && $normSlug !== 'dovexpress') {
                $mapeosRaw = ForwardingModel::obtenerMapeosEstados('dovexpress');
            }
        }

        $statusMap = [];
        foreach ($mapeosRaw as $mr) {
            if ((int)($mr['activo'] ?? 1) === 1) {
                $codeKey = trim((string)($mr['codigo_externo'] ?? ''));
                if ($codeKey !== '') {
                    $statusMap[$codeKey] = $mr;
                }
            }
        }
        return $statusMap;
    }

    /**
     * Construye subconsulta/JOIN canónica de pedidos despachados a un proveedor DovExpress.
     */
    private function obtenerPedidoDovExpressAutorizado(PDO $db, int $idPedido, int $idProvDov, int $userId, bool $isAdmin): ?array
    {
        $st = $db->prepare("
            SELECT p.id, p.numero_orden, p.destinatario, p.id_estado, p.id_proveedor, p.id_cliente,
                   p.numero_traking,
                   fg_last.numero_guia AS guia_dov,
                   fg_last.codigo_paquete AS uuid_dov,
                   fl_last.id AS log_id,
                   fl_last.external_order_id
            FROM pedidos p
            LEFT JOIN forwarding_guias fg_last
                ON fg_last.id = (
                    SELECT fg2.id FROM forwarding_guias fg2
                    WHERE fg2.id_pedido = p.id AND fg2.id_provider = :id_prov1
                    ORDER BY fg2.id DESC LIMIT 1
                )
            LEFT JOIN forwarding_log fl_last
                ON fl_last.id = (
                    SELECT fl2.id FROM forwarding_log fl2
                    WHERE fl2.id_pedido = p.id AND fl2.id_provider = :id_prov2 AND fl2.status = 'success'
                    ORDER BY fl2.id DESC LIMIT 1
                )
            WHERE p.id = :id
              AND (fg_last.id IS NOT NULL OR fl_last.id IS NOT NULL)
            LIMIT 1
        ");
        $st->execute([
            ':id'       => $idPedido,
            ':id_prov1' => $idProvDov,
            ':id_prov2' => $idProvDov,
        ]);
        $ped = $st->fetch(PDO::FETCH_ASSOC);
        if (!$ped) {
            return null;
        }
        if (!$isAdmin && (int)$ped['id_proveedor'] !== $userId && (int)$ped['id_cliente'] !== $userId) {
            return null;
        }
        return $ped;
    }

    /**
     * GET logistica/dovexpress/estados
     * Lista pedidos despachados a DovExpress con su estado interno, último evento y PODs guardados.
     */
    public function listarEstadosDovExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);
        $db      = $ctx['db'];
        $userId  = $ctx['userId'];
        $isAdmin = $ctx['isAdmin'];

        require_once __DIR__ . '/../modelo/forwarding.php';
        require_once __DIR__ . '/../services/DovExpressWebhookAndSyncService.php';

        try {
            [$provider, $provRow] = $this->instanciarDovExpressProvider($db);
            $idProvDov     = (int)$provRow['id'];
            $slugProv      = strtolower(trim((string)($provRow['slug'] ?? 'dovexpress'))) ?: 'dovexpress';
            $apiConfigured = ($provider->getApiKey() !== '');

            [$estadosDisponibles, $estadosById] = $this->obtenerEstadosInternosCatalogo($db);
            $statusMap = $this->cargarMapaHomologacionDovExpress($db, $slugProv);

            $etapaFiltro    = trim((string)($_GET['etapa'] ?? 'todos'));
            $orderNumber    = trim((string)($_GET['order_number'] ?? ''));
            $trackingFilter = trim((string)($_GET['tracking_number'] ?? ''));
            $incluirFinales = !empty($_GET['incluir_finales']);
            $limit          = isset($_GET['limit']) ? max(1, min(500, (int)$_GET['limit'])) : 200;

            $where  = ["(fg_last.id IS NOT NULL OR fl_last.id IS NOT NULL)"];
            $params = [
                ':id_prov1' => $idProvDov,
                ':id_prov2' => $idProvDov,
            ];

            if (!$isAdmin) {
                $where[] = "(p.id_proveedor = :uid1 OR p.id_cliente = :uid2)";
                $params[':uid1'] = $userId;
                $params[':uid2'] = $userId;
            }
            if (!$incluirFinales) {
                $finalList = implode(',', DovExpressWebhookAndSyncService::FINAL_STATES);
                $where[] = "(p.id_estado IS NULL OR p.id_estado NOT IN ({$finalList}))";
            }
            if ($orderNumber !== '') {
                $where[] = "(CAST(p.numero_orden AS CHAR) LIKE :ord1 OR p.destinatario LIKE :ord2)";
                $params[':ord1'] = '%' . $orderNumber . '%';
                $params[':ord2'] = '%' . $orderNumber . '%';
            }
            if ($trackingFilter !== '') {
                $where[] = "(COALESCE(fg_last.numero_guia, '') LIKE :trk1 OR COALESCE(p.numero_traking, '') LIKE :trk2 OR COALESCE(fl_last.external_order_id, '') LIKE :trk3)";
                $params[':trk1'] = '%' . $trackingFilter . '%';
                $params[':trk2'] = '%' . $trackingFilter . '%';
                $params[':trk3'] = '%' . $trackingFilter . '%';
            }

            $sql = "
                SELECT
                    p.id,
                    p.numero_orden,
                    p.destinatario,
                    p.telefono,
                    p.direccion,
                    p.fecha_ingreso,
                    p.id_estado,
                    p.numero_traking,
                    COALESCE(ep.nombre_estado, 'Sin Estado') AS estado_interno,
                    COALESCE(uc.nombre, 'N/A') AS nombre_cliente,
                    COALESCE(NULLIF(d.nombre, ''), p.departmentName, '') AS departamento_nombre,
                    COALESCE(NULLIF(m.nombre, ''), p.municipalitiesName, '') AS municipio_nombre,
                    fg_last.numero_guia AS guia_dov,
                    fg_last.codigo_paquete AS uuid_dov,
                    fl_last.id AS log_id,
                    fl_last.external_order_id
                FROM pedidos p
                LEFT JOIN forwarding_guias fg_last
                    ON fg_last.id = (
                        SELECT fg2.id FROM forwarding_guias fg2
                        WHERE fg2.id_pedido = p.id AND fg2.id_provider = :id_prov1
                        ORDER BY fg2.id DESC LIMIT 1
                    )
                LEFT JOIN forwarding_log fl_last
                    ON fl_last.id = (
                        SELECT fl2.id FROM forwarding_log fl2
                        WHERE fl2.id_pedido = p.id AND fl2.id_provider = :id_prov2 AND fl2.status = 'success'
                        ORDER BY fl2.id DESC LIMIT 1
                    )
                LEFT JOIN estados_pedidos ep ON ep.id = p.id_estado
                LEFT JOIN usuarios uc ON uc.id = p.id_cliente
                LEFT JOIN departamentos d ON d.id = p.id_departamento
                LEFT JOIN municipios m ON m.id = p.id_municipio
                WHERE " . implode(' AND ', $where) . "
                ORDER BY COALESCE(fl_last.id, 0) DESC, p.id DESC
                LIMIT {$limit}
            ";
            $stOrd = $db->prepare($sql);
            $stOrd->execute($params);
            $rows = $stOrd->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Cargar eventos y PODs almacenados en una sola consulta auxiliar
            $eventosPorPedido = [];
            $conteoEventos    = [];
            $podsPorPedido    = [];
            $pedidoIds        = array_values(array_unique(array_filter(array_map(fn($r) => (int)$r['id'], $rows))));

            if (!empty($pedidoIds)) {
                $phIds  = implode(',', array_fill(0, count($pedidoIds), '?'));
                $stEvs  = $db->prepare("
                    SELECT id, id_pedido, numero_guia, codigo_evento, nombre_estatus, fecha_evento,
                           observaciones, tiene_pod, pod_info, payload_raw, procesado, id_estado_interno
                    FROM forwarding_webhook_events
                    WHERE id_provider = ?
                      AND id_pedido IN ({$phIds})
                    ORDER BY fecha_evento DESC, id DESC
                ");
                $stEvs->execute(array_merge([$idProvDov], $pedidoIds));
                $rutaBase = defined('RUTA_URL') ? RUTA_URL : null;

                foreach ($stEvs->fetchAll(PDO::FETCH_ASSOC) ?: [] as $evRow) {
                    $pidEv = (int)($evRow['id_pedido'] ?? 0);
                    if ($pidEv <= 0) {
                        continue;
                    }
                    $conteoEventos[$pidEv] = ($conteoEventos[$pidEv] ?? 0) + 1;
                    if (!isset($eventosPorPedido[$pidEv])) {
                        $eventosPorPedido[$pidEv] = $evRow;
                    }
                    $normPods = ForwardingModel::normalizarEntradasPod(
                        $evRow['pod_info'] ?? null,
                        $evRow['payload_raw'] ?? null,
                        $rutaBase
                    );
                    if (!empty($normPods)) {
                        if (!isset($podsPorPedido[$pidEv])) {
                            $podsPorPedido[$pidEv] = [];
                        }
                        foreach ($normPods as $np) {
                            $kPod = ($np['url'] ?? '') !== '' ? $np['url'] : (string)($np['local_path'] ?? '');
                            if ($kPod !== '' && !isset($podsPorPedido[$pidEv][$kPod])) {
                                $podsPorPedido[$pidEv][$kPod] = $np;
                            }
                        }
                    }
                }
            }

            $kpis = [
                'todos'       => 0,
                'pendientes'  => 0,
                'en_ruta'     => 0,
                'entregados'  => 0,
                'incidencias' => 0,
            ];

            $itemsAll = [];
            $orderIds = [];

            foreach ($rows as $r) {
                $pid = (int)$r['id'];
                $orderIds[] = $pid;

                $trk = trim((string)($r['guia_dov'] ?? ''));
                if ($trk === '') {
                    $trk = trim((string)($r['numero_traking'] ?? ''));
                }
                if ($trk === '') {
                    $trk = trim((string)($r['external_order_id'] ?? ''));
                }

                $lastEv    = $eventosPorPedido[$pid] ?? null;
                $code      = $lastEv ? trim((string)($lastEv['codigo_evento'] ?? '')) : '';
                $mapping   = ($code !== '' && isset($statusMap[$code])) ? $statusMap[$code] : null;
                $sugId     = $mapping ? (int)$mapping['id_estado_interno'] : null;
                if ($sugId !== null && $sugId <= 0) {
                    $sugId = null;
                }
                $sugNombre = $sugId ? ($estadosById[$sugId] ?? null) : null;

                $estadoActualId     = (int)($r['id_estado'] ?? 0);
                $bloqueadoEntregado = isDeliveredLockedState($estadoActualId) && !$isAdmin;
                $tieneCambio        = ($sugId !== null && $sugId !== $estadoActualId && !$bloqueadoEntregado);
                $podsList           = !empty($podsPorPedido[$pid]) ? array_values($podsPorPedido[$pid]) : [];

                // Clasificación KPI
                $kpis['todos']++;
                if ($tieneCambio) {
                    $kpis['pendientes']++;
                }
                if ($code === '5015' || in_array($sugId, [3, 14], true)) {
                    $kpis['entregados']++;
                } elseif (in_array($sugId, [4, 5, 6, 7, 8, 9, 10, 15, 16], true)) {
                    $kpis['incidencias']++;
                } elseif (in_array($sugId, [2, 11, 12, 13], true)) {
                    $kpis['en_ruta']++;
                }

                $itemsAll[] = [
                    'id'                     => $pid,
                    'log_id'                 => $r['log_id'] ? (int)$r['log_id'] : null,
                    'numero_orden'           => (string)$r['numero_orden'],
                    'destinatario'           => (string)($r['destinatario'] ?? ''),
                    'telefono'               => (string)($r['telefono'] ?? ''),
                    'nombre_cliente'         => (string)($r['nombre_cliente'] ?? ''),
                    'ubicacion'              => trim(($r['departamento_nombre'] ?? '') . (!empty($r['municipio_nombre']) ? ' / ' . $r['municipio_nombre'] : '')),
                    'fecha_ingreso'          => (string)($r['fecha_ingreso'] ?? ''),
                    'tracking_number'        => $trk,
                    'codigo_paquete'         => trim((string)($r['uuid_dov'] ?? '')) ?: null,
                    'id_estado_actual'       => $estadoActualId,
                    'estado_actual'          => (string)$r['estado_interno'],
                    'bloqueado_entregado'    => $bloqueadoEntregado,
                    'ultimo_evento_codigo'   => $code !== '' ? $code : null,
                    'ultimo_evento_desc'     => $lastEv ? (trim((string)($lastEv['nombre_estatus'] ?? '')) ?: null) : null,
                    'ultimo_evento_fecha'    => $lastEv ? ($lastEv['fecha_evento'] ?? null) : null,
                    'pods'                   => $podsList,
                    'total_eventos'          => (int)($conteoEventos[$pid] ?? 0),
                    'estado_sugerido_id'     => $sugId,
                    'estado_sugerido_nombre' => $sugNombre,
                    'tiene_cambio_pendiente' => $tieneCambio,
                ];
            }

            $itemsFiltered = array_values(array_filter($itemsAll, function ($it) use ($etapaFiltro) {
                switch ($etapaFiltro) {
                    case 'pendientes':
                        return !empty($it['tiene_cambio_pendiente']);
                    case 'entregados':
                        return $it['ultimo_evento_codigo'] === '5015' || in_array((int)($it['estado_sugerido_id'] ?? 0), [3, 14], true);
                    case 'incidencias':
                        return in_array((int)($it['estado_sugerido_id'] ?? 0), [4, 5, 6, 7, 8, 9, 10, 15, 16], true);
                    case 'en_ruta':
                        return in_array((int)($it['estado_sugerido_id'] ?? 0), [2, 11, 12, 13], true);
                    default:
                        return true;
                }
            }));

            ob_clean();
            echo json_encode([
                'ok'                  => true,
                'success'             => true,
                'api_configured'      => $apiConfigured,
                'id_provider'         => $idProvDov,
                'items'               => $itemsFiltered,
                'order_ids'           => $orderIds,
                'kpis'                => $kpis,
                'estados_disponibles' => $estadosDisponibles,
                'last_refresh'        => date('d/m/Y H:i:s'),
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        } catch (Throwable $e) {
            error_log('LogisticaController::listarEstadosDovExpress error: ' . $e->getMessage());
            ob_clean();
            http_response_code(500);
            echo json_encode([
                'ok'      => false,
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * POST logistica/dovexpress/consultar-lote
     * Consulta hasta 15 pedidos en vivo contra la API de DovExpress y persiste eventos/POD
     * sin modificar `pedidos.id_estado` hasta que el usuario lo aplique.
     */
    public function consultarEstadosLoteDovExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);
        $db      = $ctx['db'];
        $userId  = $ctx['userId'];
        $isAdmin = $ctx['isAdmin'];

        require_once __DIR__ . '/../services/DovExpressWebhookAndSyncService.php';

        try {
            $body   = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $rawIds = is_array($body['ids'] ?? null) ? $body['ids'] : [];
            $ids    = array_slice(
                array_values(array_unique(array_filter(array_map('intval', $rawIds), fn($v) => $v > 0))),
                0,
                15
            );

            if (empty($ids)) {
                ob_clean();
                echo json_encode([
                    'ok'              => true,
                    'success'         => true,
                    'checked'         => 0,
                    'events_recorded' => 0,
                    'not_found'       => 0,
                    'rate_limited'    => false,
                    'auth_error'      => false,
                    'errors'          => [],
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            [$provider, $provRow] = $this->instanciarDovExpressProvider($db);
            if ($provider->getApiKey() === '') {
                ob_clean();
                echo json_encode([
                    'ok'         => false,
                    'success'    => false,
                    'auth_error' => true,
                    'message'    => 'DovExpress: Falta configurar el api-key en el proveedor (Forwarding → Proveedores).',
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $idProvDov = (int)$provRow['id'];
            $phIds     = implode(',', array_fill(0, count($ids), '?'));
            $sql = "
                SELECT p.id, p.numero_orden, p.numero_traking, p.id_proveedor, p.id_cliente,
                       fg_last.numero_guia AS guia_dov,
                       fg_last.codigo_paquete AS uuid_dov,
                       fl_last.external_order_id
                FROM pedidos p
                LEFT JOIN forwarding_guias fg_last
                    ON fg_last.id = (
                        SELECT fg2.id FROM forwarding_guias fg2
                        WHERE fg2.id_pedido = p.id AND fg2.id_provider = ?
                        ORDER BY fg2.id DESC LIMIT 1
                    )
                LEFT JOIN forwarding_log fl_last
                    ON fl_last.id = (
                        SELECT fl2.id FROM forwarding_log fl2
                        WHERE fl2.id_pedido = p.id AND fl2.id_provider = ? AND fl2.status = 'success'
                        ORDER BY fl2.id DESC LIMIT 1
                    )
                WHERE p.id IN ({$phIds})
                  AND (fg_last.id IS NOT NULL OR fl_last.id IS NOT NULL)
            ";
            $qParams = array_merge([$idProvDov, $idProvDov], $ids);
            if (!$isAdmin) {
                $sql .= " AND (p.id_proveedor = ? OR p.id_cliente = ?)";
                $qParams[] = $userId;
                $qParams[] = $userId;
            }

            $st = $db->prepare($sql);
            $st->execute($qParams);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $checked        = 0;
            $eventsRecorded = 0;
            $notFound       = 0;
            $rateLimited    = false;
            $authError      = false;
            $errors         = [];

            foreach ($rows as $row) {
                $idPedido = (int)$row['id'];
                $numOrden = trim((string)($row['numero_orden'] ?? ''));
                $numGuia  = trim((string)($row['guia_dov'] ?? ''));
                if ($numGuia === '') {
                    $numGuia = trim((string)($row['numero_traking'] ?? ''));
                }
                if ($numGuia === '') {
                    $numGuia = trim((string)($row['external_order_id'] ?? ''));
                }
                $uuid = trim((string)($row['uuid_dov'] ?? ''));

                try {
                    $orderData = $this->buscarOrdenEnDovExpress($provider, $numOrden, $numGuia, $uuid);
                } catch (Exception $eApi) {
                    $eCode = (int)$eApi->getCode();
                    if ($eCode === 429) {
                        $rateLimited = true;
                        $errors[] = 'Límite de peticiones DovExpress (HTTP 429) alcanzado; lote pausado.';
                        break;
                    }
                    if ($eCode === 401) {
                        $authError = true;
                        $errors[] = 'Error de autenticación DovExpress (HTTP 401): verifica el api-key configurado.';
                        break;
                    }
                    $errors[] = "Orden #{$numOrden}: " . $eApi->getMessage();
                    continue;
                }

                if (!is_array($orderData)) {
                    $notFound++;
                    continue;
                }

                $syncRes = DovExpressWebhookAndSyncService::registrarEventosDeOrdenSinCambiarEstado(
                    $db,
                    $provRow,
                    $idPedido,
                    $orderData,
                    'panel_sync'
                );
                $checked++;
                $eventsRecorded += (int)($syncRes['events_recorded'] ?? 0);
            }

            ob_clean();
            echo json_encode([
                'ok'              => true,
                'success'         => true,
                'checked'         => $checked,
                'events_recorded' => $eventsRecorded,
                'not_found'       => $notFound,
                'rate_limited'    => $rateLimited,
                'auth_error'      => $authError,
                'errors'          => $errors,
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            error_log('LogisticaController::consultarEstadosLoteDovExpress error: ' . $e->getMessage());
            ob_clean();
            http_response_code(500);
            echo json_encode([
                'ok'      => false,
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * GET logistica/dovexpress/eventos/{idPedido}
     * Retorna línea de tiempo de DovExpress (en vivo con fallback local) comparada con el historial interno.
     */
    public function consultarEventosDovExpress(int $idPedido): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);
        $db      = $ctx['db'];
        $userId  = $ctx['userId'];
        $isAdmin = $ctx['isAdmin'];

        require_once __DIR__ . '/../modelo/forwarding.php';
        require_once __DIR__ . '/../services/DovExpressWebhookAndSyncService.php';

        try {
            [$provider, $provRow] = $this->instanciarDovExpressProvider($db);
            $idProvDov = (int)$provRow['id'];

            $ped = $this->obtenerPedidoDovExpressAutorizado($db, $idPedido, $idProvDov, $userId, $isAdmin);
            if (!$ped) {
                ob_clean();
                http_response_code(403);
                echo json_encode([
                    'ok'      => false,
                    'success' => false,
                    'message' => 'Pedido no encontrado o sin acceso.',
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $numOrden = trim((string)($ped['numero_orden'] ?? ''));
            $tracking = trim((string)($ped['guia_dov'] ?? ''));
            if ($tracking === '') {
                $tracking = trim((string)($ped['numero_traking'] ?? ''));
            }
            if ($tracking === '') {
                $tracking = trim((string)($ped['external_order_id'] ?? ''));
            }
            $uuid = trim((string)($ped['uuid_dov'] ?? ''));

            $apiWarning = null;
            $orderData  = null;

            if ($provider->getApiKey() === '') {
                $apiWarning = 'API Key de DovExpress no configurada; mostrando eventos guardados localmente.';
            } else {
                try {
                    $orderData = $this->buscarOrdenEnDovExpress($provider, $numOrden, $tracking, $uuid);
                    if (is_array($orderData)) {
                        $syncRes = DovExpressWebhookAndSyncService::registrarEventosDeOrdenSinCambiarEstado(
                            $db,
                            $provRow,
                            $idPedido,
                            $orderData,
                            'panel_sync'
                        );
                        if (!empty($syncRes['dov_code'])) {
                            $tracking = (string)$syncRes['dov_code'];
                        }
                    } else {
                        $apiWarning = 'La orden aún no aparece en DovExpress o no fue localizada por referencia.';
                    }
                } catch (Throwable $eApi) {
                    $apiWarning = 'No se pudo consultar en vivo a DovExpress (' . $eApi->getMessage() . '); mostrando eventos locales.';
                }
            }

            $rutaBase = defined('RUTA_URL') ? RUTA_URL : null;

            // Leer eventos almacenados (incluye PODs ya replicados localmente si aplica)
            $stEvLocal = $db->prepare("
                SELECT codigo_evento, nombre_estatus, fecha_evento, pod_info, payload_raw
                FROM forwarding_webhook_events
                WHERE id_provider = :id_prov AND id_pedido = :id_pedido
                ORDER BY fecha_evento DESC, id DESC
            ");
            $stEvLocal->execute([
                ':id_prov'   => $idProvDov,
                ':id_pedido' => $idPedido,
            ]);
            $localRows = $stEvLocal->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $localPodsBySig = [];
            foreach ($localRows as $lr) {
                $sigL = trim((string)$lr['codigo_evento']) . '|' . trim((string)$lr['fecha_evento']);
                if (!isset($localPodsBySig[$sigL])) {
                    $localPodsBySig[$sigL] = ForwardingModel::normalizarEntradasPod(
                        $lr['pod_info'] ?? null,
                        $lr['payload_raw'] ?? null,
                        $rutaBase
                    );
                }
            }

            $eventosDov = [];
            if (is_array($orderData)) {
                $parsed = DovExpressWebhookAndSyncService::construirListaEventosOrden($orderData);
                $evList = $parsed['events'];
                $currSig = $parsed['currSigForPod'];
                $totalEv = count($evList);

                foreach (array_reverse($evList, true) as $evIdx => $ev) {
                    if (!is_array($ev)) {
                        continue;
                    }
                    $codeStr = isset($ev['code']) && $ev['code'] !== null ? (string)(int)$ev['code'] : '';
                    if ($codeStr === '') {
                        continue;
                    }
                    $fechaCr = DovExpressWebhookAndSyncService::convertirFechaCostaRica($ev['createdAt'] ?? null);
                    $isCurr  = $currSig !== null
                        ? ((($ev['code'] ?? '') . '|' . ($ev['createdAt'] ?? '')) === $currSig)
                        : ($evIdx === $totalEv - 1);
                    $sigKey  = $codeStr . '|' . $fechaCr;
                    $evPods  = $localPodsBySig[$sigKey] ?? [];
                    if (empty($evPods)) {
                        $rawEvPods = DovExpressWebhookAndSyncService::extraerPodEntries($ev, $isCurr ? $orderData : null);
                        if (!empty($rawEvPods)) {
                            $evPods = ForwardingModel::normalizarEntradasPod($rawEvPods, null, $rutaBase);
                        }
                    }

                    $eventosDov[] = [
                        'code'        => $codeStr,
                        'status_name' => trim((string)($ev['statusNameEs'] ?? $ev['statusName'] ?? $codeStr)),
                        'fecha'       => $fechaCr,
                        'es_actual'   => $isCurr,
                        'pods'        => $evPods,
                    ];
                }
            } else {
                foreach ($localRows as $idxL => $lr) {
                    $eventosDov[] = [
                        'code'        => (string)$lr['codigo_evento'],
                        'status_name' => (string)$lr['nombre_estatus'],
                        'fecha'       => (string)$lr['fecha_evento'],
                        'es_actual'   => ($idxL === 0),
                        'pods'        => ForwardingModel::normalizarEntradasPod(
                            $lr['pod_info'] ?? null,
                            $lr['payload_raw'] ?? null,
                            $rutaBase
                        ),
                    ];
                }
            }

            $stHist = $db->prepare("
                SELECT ph.created_at, ph.observaciones,
                       COALESCE(ep.nombre_estado, 'Estado') AS nombre_estado,
                       u.nombre AS usuario_nombre
                FROM pedidos_historial_estados ph
                LEFT JOIN estados_pedidos ep ON ep.id = ph.id_estado_nuevo
                LEFT JOIN usuarios u ON u.id = ph.id_usuario
                WHERE ph.id_pedido = :id
                ORDER BY ph.created_at DESC, ph.id DESC
                LIMIT 50
            ");
            $stHist->execute([':id' => $idPedido]);
            $histInterno = $stHist->fetchAll(PDO::FETCH_ASSOC) ?: [];

            ob_clean();
            echo json_encode([
                'ok'                => true,
                'success'           => true,
                'numero_orden'      => $numOrden,
                'destinatario'      => (string)($ped['destinatario'] ?? ''),
                'tracking_number'   => $tracking,
                'eventos_dov'       => $eventosDov,
                'historial_interno' => $histInterno,
                'api_warning'       => $apiWarning,
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        } catch (Throwable $e) {
            error_log('LogisticaController::consultarEventosDovExpress error: ' . $e->getMessage());
            ob_clean();
            http_response_code(500);
            echo json_encode([
                'ok'      => false,
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    /**
     * POST logistica/dovexpress/aplicar-estados
     * Aplica en PaqueteMaster los estados seleccionados/homologados de DovExpress,
     * protegiendo estados entregados, registrando historial + auditoría + notificaciones y webhooks salientes.
     */
    public function aplicarEstadosDovExpress(): void
    {
        ob_start();
        header('Content-Type: application/json; charset=utf-8');
        $ctx = $this->requireDovExpressContext(true);
        $db      = $ctx['db'];
        $userId  = $ctx['userId'];
        $isAdmin = $ctx['isAdmin'];

        require_once __DIR__ . '/../services/DovExpressWebhookAndSyncService.php';
        require_once __DIR__ . '/../modelo/auditoria.php';
        require_once __DIR__ . '/../modelo/webhook.php';
        require_once __DIR__ . '/../utils/LogisticaNotifHelper.php';

        try {
            $body    = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $cambios = is_array($body['cambios'] ?? null) ? $body['cambios'] : [];
            if (empty($cambios)) {
                ob_clean();
                echo json_encode([
                    'ok'      => false,
                    'success' => false,
                    'message' => 'Selecciona al menos un pedido para aplicar cambios.',
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }

            [$provider, $provRow] = $this->instanciarDovExpressProvider($db);
            $idProvDov = (int)$provRow['id'];
            $slugProv  = strtolower(trim((string)($provRow['slug'] ?? 'dovexpress'))) ?: 'dovexpress';
            [, $estadosById] = $this->obtenerEstadosInternosCatalogo($db);
            $statusMap = $this->cargarMapaHomologacionDovExpress($db, $slugProv);

            $actualizados = 0;
            $notificados  = 0;
            $errores      = [];

            foreach ($cambios as $item) {
                $idPedido = (int)($item['id_pedido'] ?? 0);
                if ($idPedido <= 0) {
                    continue;
                }

                $ped = $this->obtenerPedidoDovExpressAutorizado($db, $idPedido, $idProvDov, $userId, $isAdmin);
                if (!$ped) {
                    $errores[] = "Pedido #{$idPedido}: sin acceso o no vinculado a DovExpress.";
                    continue;
                }

                $tracking = trim((string)($item['tracking_number'] ?? ''));
                if ($tracking === '') {
                    $tracking = trim((string)($ped['guia_dov'] ?? ''));
                }
                if ($tracking === '') {
                    $tracking = trim((string)($ped['numero_traking'] ?? ''));
                }
                if ($tracking === '') {
                    $tracking = trim((string)($ped['external_order_id'] ?? ''));
                }

                $idEstadoOverride = isset($item['id_estado_nuevo']) ? (int)$item['id_estado_nuevo'] : 0;
                $codigoDov        = trim((string)($item['codigo_dov'] ?? ''));
                $obsManual        = trim((string)($item['observaciones'] ?? ''));

                if ($idEstadoOverride > 0) {
                    if (!isset($estadosById[$idEstadoOverride])) {
                        $errores[] = "Orden #{$ped['numero_orden']}: el estado seleccionado no existe.";
                        continue;
                    }
                    if (!canTransitionFromDeliveredState((int)$ped['id_estado'], $idEstadoOverride)) {
                        $errores[] = "Orden #{$ped['numero_orden']}: " . getDeliveredStateAdminOnlyMessage();
                        continue;
                    }

                    if ($idEstadoOverride === (int)$ped['id_estado']) {
                        $db->prepare("UPDATE forwarding_webhook_events SET procesado = 1 WHERE id_pedido = :pid AND id_provider = :prov AND procesado = 0")
                           ->execute([':pid' => $idPedido, ':prov' => $idProvDov]);
                        continue;
                    }

                    $obsCore = $obsManual !== ''
                        ? $obsManual
                        : ($codigoDov !== ''
                            ? "[{$codigoDov}] Estado sincronizado desde panel de proveedor" . ($tracking !== '' ? " ({$tracking})" : '')
                            : "Estado sincronizado desde panel de proveedor" . ($tracking !== '' ? " ({$tracking})" : ''));
                    $obsClean = mb_substr("DovExpress [sync] → {$obsCore}", 0, 500, 'UTF-8');

                    $estadoAnterior = (int)$ped['id_estado'];
                    $changed        = false;

                    $startedTx = false;
                    try {
                        $startedTx = !$db->inTransaction();
                        if ($startedTx) {
                            $db->beginTransaction();
                        }
                        $stLock = $db->prepare("SELECT id, id_estado FROM pedidos WHERE id = :id FOR UPDATE");
                        $stLock->execute([':id' => $idPedido]);
                        $pedLock = $stLock->fetch(PDO::FETCH_ASSOC);

                        if (!$pedLock) {
                            if ($startedTx && $db->inTransaction()) {
                                $db->rollBack();
                            }
                            $errores[] = "Orden #{$ped['numero_orden']}: pedido no encontrado.";
                            continue;
                        }

                        $estadoAnterior = (int)$pedLock['id_estado'];
                        if (!canTransitionFromDeliveredState($estadoAnterior, $idEstadoOverride)) {
                            if ($startedTx && $db->inTransaction()) {
                                $db->rollBack();
                            }
                            $errores[] = "Orden #{$ped['numero_orden']}: " . getDeliveredStateAdminOnlyMessage();
                            continue;
                        }

                        if ($estadoAnterior !== $idEstadoOverride) {
                            try {
                                $stVars = $db->prepare("SET @current_user_id = :uid, @current_observaciones = :obs");
                                $stVars->execute([':uid' => $userId ?: 1, ':obs' => $obsClean]);
                            } catch (Throwable $eVar) {}

                            $db->prepare("UPDATE pedidos SET id_estado = :est WHERE id = :id")
                               ->execute([':est' => $idEstadoOverride, ':id' => $idPedido]);

                            try {
                                $db->exec("SET @current_user_id = NULL, @current_observaciones = NULL");
                            } catch (Throwable $eVar) {}

                            $stChk = $db->prepare("
                                SELECT id FROM pedidos_historial_estados
                                WHERE id_pedido = :id_pedido AND id_estado_nuevo = :nvo
                                  AND created_at >= (NOW() - INTERVAL 3 SECOND)
                                ORDER BY id DESC LIMIT 1
                            ");
                            $stChk->execute([':id_pedido' => $idPedido, ':nvo' => $idEstadoOverride]);
                            $histId = $stChk->fetchColumn();
                            if ($histId) {
                                $db->prepare("UPDATE pedidos_historial_estados SET observaciones = :obs, id_usuario = :usr WHERE id = :id")
                                   ->execute([':obs' => $obsClean, ':usr' => $userId ?: 1, ':id' => (int)$histId]);
                            } else {
                                $db->prepare("
                                    INSERT INTO pedidos_historial_estados (id_pedido, id_estado_anterior, id_estado_nuevo, id_usuario, observaciones, created_at)
                                    VALUES (:id_pedido, :ant, :nvo, :usr, :obs, NOW())
                                ")->execute([
                                    ':id_pedido' => $idPedido,
                                    ':ant'       => $estadoAnterior,
                                    ':nvo'       => $idEstadoOverride,
                                    ':usr'       => $userId ?: 1,
                                    ':obs'       => $obsClean,
                                ]);
                            }
                            $changed = true;
                        }

                        $db->prepare("UPDATE forwarding_webhook_events SET procesado = 1 WHERE id_pedido = :pid AND id_provider = :prov AND procesado = 0")
                           ->execute([':pid' => $idPedido, ':prov' => $idProvDov]);

                        if ($startedTx && $db->inTransaction()) {
                            $db->commit();
                        }
                    } catch (Throwable $txEx) {
                        if ($startedTx && $db->inTransaction()) {
                            $db->rollBack();
                        }
                        $errores[] = "Orden #{$ped['numero_orden']}: " . $txEx->getMessage();
                        continue;
                    }

                    if ($changed) {
                        $nomEst = $estadosById[$idEstadoOverride] ?? 'Actualizado';
                        try {
                            AuditoriaModel::registrar(
                                'pedidos',
                                $idPedido,
                                'actualizar',
                                $userId ?: null,
                                ['id_estado' => $estadoAnterior],
                                ['id_estado' => $idEstadoOverride, 'dov_code' => $codigoDov !== '' ? $codigoDov : null, 'tracking' => $tracking, 'origen' => 'sync']
                            );
                        } catch (Throwable $auditEx) {}

                        try {
                            LogisticaNotifHelper::notificarPedido($idPedido, LogisticaNotifHelper::ACCION_ESTADO_CAMBIADO, $nomEst);
                            $notificados++;
                        } catch (Throwable $notifEx) {}

                        try {
                            if (class_exists('WebhookModel')) {
                                WebhookModel::dispararPorPedidoId($idPedido, $idEstadoOverride, $obsClean);
                            }
                        } catch (Throwable $whEx) {}

                        $actualizados++;
                    }
                } else {
                    if ($provider->getApiKey() === '') {
                        $errores[] = "Orden #{$ped['numero_orden']}: selecciona un estado o configura el api-key para consultar en vivo.";
                        continue;
                    }

                    try {
                        $orderData = $this->buscarOrdenEnDovExpress(
                            $provider,
                            (string)($ped['numero_orden'] ?? ''),
                            $tracking,
                            (string)($ped['uuid_dov'] ?? '')
                        );
                        if (!is_array($orderData)) {
                            $errores[] = "Orden #{$ped['numero_orden']}: no localizada en DovExpress.";
                            continue;
                        }

                        $currSt   = is_array($orderData['currentStatus'] ?? null) ? $orderData['currentStatus'] : null;
                        $currCode = ($currSt && isset($currSt['code']) && $currSt['code'] !== null) ? (string)(int)$currSt['code'] : '';
                        $sugIdApi = ($currCode !== '' && isset($statusMap[$currCode])) ? (int)$statusMap[$currCode]['id_estado_interno'] : 0;

                        if ($sugIdApi > 0 && !canTransitionFromDeliveredState((int)$ped['id_estado'], $sugIdApi)) {
                            $errores[] = "Orden #{$ped['numero_orden']}: " . getDeliveredStateAdminOnlyMessage();
                            continue;
                        }

                        $syncRes = DovExpressWebhookAndSyncService::aplicarOrdenAPedido(
                            $db,
                            $provRow,
                            $orderData,
                            json_encode(['data' => $orderData], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                            'sync'
                        );
                        if (!empty($syncRes['status_updated'])) {
                            $actualizados++;
                        }
                        if (!empty($syncRes['notified'])) {
                            $notificados++;
                        }
                    } catch (Exception $eApi) {
                        $errores[] = "Orden #{$ped['numero_orden']}: " . $eApi->getMessage();
                    }
                }
            }

            ob_clean();
            echo json_encode([
                'ok'           => $actualizados > 0 || empty($errores),
                'success'      => $actualizados > 0 || empty($errores),
                'actualizados' => $actualizados,
                'notificados'  => $notificados,
                'errores'      => $errores,
                'message'      => $actualizados > 0
                    ? "Se actualizaron {$actualizados} pedido(s) y se enviaron {$notificados} notificación(es)."
                    : (empty($errores) ? 'Los pedidos seleccionados ya tenían el estado al día.' : implode(' | ', $errores)),
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
            exit;
        } catch (Throwable $e) {
            error_log('LogisticaController::aplicarEstadosDovExpress error: ' . $e->getMessage());
            ob_clean();
            http_response_code(500);
            echo json_encode([
                'ok'      => false,
                'success' => false,
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}

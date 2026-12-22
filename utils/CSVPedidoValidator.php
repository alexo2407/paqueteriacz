<?php
/**
 * CSVPedidoValidator - Validador robusto para importación de pedidos via CSV
 * 
 * Valida cada fila del CSV antes de insertar, detectando:
 * - Coordenadas geográficas inválidas
 * - Referencias foráneas inexistentes
 * - Duplicados de número de orden
 * - Productos faltantes
 * 
 * @author Sistema Paquetería CZ
 * @version 1.0
 */

require_once __DIR__ . '/../modelo/pedido.php';
require_once __DIR__ . '/../modelo/producto.php';
require_once __DIR__ . '/../services/MailAmericasSVCatalogService.php';

class CSVPedidoValidator
{
    private $pedidosExistentes = [];
    private $pedidosExistentesMap = [];
    private $pedidosVistosEnLote = [];
    private $productosCache = [];
    private $estadosCache = [];
    private $proveedoresCache = [];
    private $monedasCache = [];
    private $vendedoresCache = [];
    private $clientesC807 = [];
    private $usuariosMailAmericasSV = [];
    private ?array $allowedProveedorIds = null;
    private bool $allowEmptyProveedor = false;
    private bool $hideProviderCatalog = false;
    
    /**
     * Constructor - Pre-carga caches para optimizar validaciones
     *
     * @param array $options Opciones de control de proveedores:
     *   - allowedProveedorIds (int[]|null): null = todos permitidos
     *   - allowEmptyProveedor (bool): true = permite omitir id_proveedor en el CSV
     *   - hideProviderCatalog (bool): true = no expone IDs de proveedores en mensajes de error
     */
    public function __construct(array $options = [])
    {
        if (array_key_exists('allowedProveedorIds', $options) && is_array($options['allowedProveedorIds'])) {
            $this->allowedProveedorIds = array_values(array_unique(array_map('intval', $options['allowedProveedorIds'])));
        }
        $this->allowEmptyProveedor = !empty($options['allowEmptyProveedor']);
        $this->hideProviderCatalog = !empty($options['hideProviderCatalog']);
        $this->cargarCaches();
    }
    
    /**
     * Cargar en memoria las listas necesarias para validar
     */
    private function cargarCaches()
    {
        try {
            // Nota de optimización: Ya no traemos toda la tabla pedidos a memoria de golpe.
            // Los números de orden se precargan por lote acotado en precargarOrdenesLote() O(1).
            
            // Cache de productos
            $productos = ProductoModel::listarConInventario();
            foreach ($productos as $p) {
                $this->productosCache[$p['id']] = $p;
                // Index también por nombre normalizado para búsqueda
                $nombreNorm = mb_strtolower(trim($p['nombre']));
                $this->productosCache['nombre:' . $nombreNorm] = $p;
            }
            
            // Cache de estados (indexar por ID y por nombre)
            $estados = PedidosModel::obtenerEstados();
            foreach ($estados as $e) {
                $this->estadosCache[$e['id']] = $e;
                $nombreNorm = mb_strtolower(trim($e['nombre_estado']));
                $this->estadosCache['nombre:' . $nombreNorm] = $e;
            }
            
            // Cache de proveedores (indexar por ID y por nombre)
            $proveedores = PedidosModel::obtenerProveedores();
            foreach ($proveedores as $p) {
                $this->proveedoresCache[$p['id']] = $p;
                $nombreNorm = mb_strtolower(trim($p['nombre']));
                $this->proveedoresCache['nombre:' . $nombreNorm] = $p;
            }
            
            // Cache de monedas (indexar por ID y por código)
            $monedas = PedidosModel::obtenerMonedas();
            foreach ($monedas as $m) {
                $this->monedasCache[$m['id']] = $m;
                $codigoNorm = mb_strtoupper(trim($m['codigo']));
                $this->monedasCache['codigo:' . $codigoNorm] = $m;
            }
            
            // Cache de vendedores (indexar por ID y por nombre)
            $usuarioModel = new UsuarioModel();
            $vendedores = $usuarioModel->mostrarUsuarios();
            foreach ($vendedores as $v) {
                $this->vendedoresCache[$v['id']] = $v;
                $nombreNorm = mb_strtolower(trim($v['nombre']));
                $this->vendedoresCache['nombre:' . $nombreNorm] = $v;
            }
            
            // Cache de clientes con reglas activas de C807 (requieren Depto/Municipio)
            // y usuarios (clientes o proveedores) con regla activa de MailAmericas El Salvador
            try {
                $db = (new Conexion())->conectar();
                $stC807 = $db->query("
                    SELECT DISTINCT fr.id_cliente 
                    FROM forwarding_rules fr
                    INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
                    WHERE fp.slug = 'c807' AND fr.activo = 1 AND fp.activo = 1
                ");
                $this->clientesC807 = array_map('intval', $stC807->fetchAll(PDO::FETCH_COLUMN) ?: []);
                $this->usuariosMailAmericasSV = MailAmericasSVCatalogService::obtenerIdsConReglaActiva($db);
            } catch (Exception $eIgnored) {
                $this->clientesC807 = [];
                $this->usuariosMailAmericasSV = [];
            }
            
        } catch (Exception $e) {
            error_log('Error al cargar caches de validación: ' . $e->getMessage());
        }
    }

    /**
     * Precargar en un hash map O(1) únicamente los números de orden
     * que aparecen en el lote actual para verificar si ya existen en la BD.
     */
    public function precargarOrdenesLote(array $rows): void
    {
        $numeros = [];
        foreach ($rows as $r) {
            $no = trim((string)($r['numero_orden'] ?? ''));
            if ($no !== '' && preg_match('/^\d+$/', $no)) {
                $numeros[] = $no;
            }
        }

        if (empty($numeros)) return;

        try {
            $db = (new Conexion())->conectar();
            $chunks = array_chunk(array_unique($numeros), 1000);
            foreach ($chunks as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $db->prepare("SELECT numero_orden FROM pedidos WHERE numero_orden IN ($ph)");
                $stmt->execute($chunk);
                while ($val = $stmt->fetchColumn()) {
                    $this->pedidosExistentesMap[(string)$val] = true;
                }
            }
        } catch (Exception $e) {
            error_log('Error al precargar números de orden en lote: ' . $e->getMessage());
        }
    }
    
    /**
     * Validar una fila completa del CSV
     * 
     * @param array $row Fila del CSV como array asociativo
     * @param int $lineNumber Número de línea (para mensajes de error)
     * @return array ['errores' => [], 'advertencias' => [], 'valido' => bool]
     */
    public function validarFila($row, $lineNumber)
    {
        $errores = [];
        $advertencias = [];
        
        // 1. Validar número de orden
        $numeroOrden = trim((string)($row['numero_orden'] ?? ''));
        if ($numeroOrden === '') {
            $errores[] = "numero_orden vacío";
        } elseif (!preg_match('/^\d+$/', $numeroOrden)) {
            $errores[] = "numero_orden debe ser numérico entero";
        } elseif (isset($this->pedidosExistentesMap[$numeroOrden]) || in_array($numeroOrden, $this->pedidosExistentes, true)) {
            $errores[] = "numero_orden {$numeroOrden} ya existe en la base de datos";
        } elseif (isset($this->pedidosVistosEnLote[$numeroOrden]) && (int)$this->pedidosVistosEnLote[$numeroOrden] !== (int)$lineNumber) {
            $errores[] = "numero_orden {$numeroOrden} duplicado dentro del mismo archivo (visto antes en línea {$this->pedidosVistosEnLote[$numeroOrden]})";
        } else {
            $this->pedidosVistosEnLote[$numeroOrden] = (int)$lineNumber;
        }
        
        // 2. Validar coordenadas geográficas
        $resultadoCoordenadas = $this->validarCoordenadas($row);
        if (!empty($resultadoCoordenadas['errores'])) {
            $errores = array_merge($errores, $resultadoCoordenadas['errores']);
        }
        if (!empty($resultadoCoordenadas['advertencias'])) {
            $advertencias = array_merge($advertencias, $resultadoCoordenadas['advertencias']);
        }
        
        // 3. Validar producto
        $resultadoProducto = $this->validarProducto($row);
        if (!empty($resultadoProducto['errores'])) {
            $errores = array_merge($errores, $resultadoProducto['errores']);
        }
        if (!empty($resultadoProducto['advertencias'])) {
            $advertencias = array_merge($advertencias, $resultadoProducto['advertencias']);
        }
        
        // 4. Validar cantidad (Opcional, default 1)
        $cantidad = $row['cantidad'] ?? $row['qty'] ?? 1; // Default a 1 si no viene en el CSV
        if ($cantidad !== '' && (!is_numeric($cantidad) || (int)$cantidad < 1)) {
            $errores[] = "cantidad debe ser un número entero mayor a 0";
        }
        
        // 5. Validar referencias foráneas opcionales
        $this->validarReferenciasFKOpcionales($row, $errores, $advertencias);
        
        // 6. Validaciones de campos opcionales pero recomendados
        if (empty(trim($row['destinatario'] ?? ''))) {
            $advertencias[] = "destinatario vacío (recomendado)";
        }
        if (empty(trim($row['telefono'] ?? ''))) {
            $advertencias[] = "telefono vacío (recomendado)";
        }
        if (empty(trim($row['direccion'] ?? ''))) {
            $advertencias[] = "direccion vacía (recomendado)";
        }
        
        // 7. Validar cobertura geográfica según regla activa (MailAmericas SV o C807)
        $idClienteRow = !empty($row['id_cliente'])
            ? (int)$row['id_cliente']
            : (!empty($row['cliente']) ? (int)$row['cliente'] : (int)($_SESSION['user_id'] ?? 0));

        if ($this->tieneReglaMailAmericasFila($row)) {
            $depto = trim((string)($row['departamento'] ?? $row['depto'] ?? $row['departmentName'] ?? ''));
            $muni  = trim((string)($row['municipio'] ?? $row['municipalitiesName'] ?? $row['municipalityName'] ?? ''));
            $cp    = trim((string)($row['codigo_postal'] ?? $row['postalCode'] ?? ''));

            if ($muni === '' && $cp === '') {
                $advertencias[] = "RutaexLatam SV: Falta municipio/ciudad o código postal de cobertura (consulta la pestaña Catálogos).";
            } else {
                $geo = MailAmericasSVCatalogService::resolverDesdeCampos($depto, $muni, $cp);
                if (empty($geo['found'])) {
                    $advertencias[] = "RutaexLatam SV: " . ($geo['message'] ?? "El municipio '{$muni}' / CP '{$cp}' no coincide con la cobertura oficial.");
                } elseif ($cp !== '') {
                    $cpNorm = MailAmericasSVCatalogService::normalizarCodigoPostal($cp);
                    if ($cpNorm !== $geo['codigo_postal']) {
                        $advertencias[] = "RutaexLatam SV: El código postal '{$cp}' no coincide con el oficial para {$geo['ciudad']}, {$geo['departamento']} ({$geo['codigo_postal']}); se corregirá automáticamente.";
                    }
                }
            }
        } elseif (!empty($this->clientesC807) && in_array($idClienteRow, $this->clientesC807, true)) {
            $depto = trim($row['departamento'] ?? $row['depto'] ?? '');
            $muni  = trim($row['municipio'] ?? '');
            if (empty($depto) || empty($muni)) {
                $advertencias[] = "Depto/Municipio no especificado (recomendado/requerido para tu integración de courier El Salvador)";
            }
        }

        // 8. Validar datos de recolección (origen) si se informó alguno
        $camposRecoleccion = [
            'pais_recoleccion', 'id_pais_recoleccion',
            'departamento_recoleccion', 'id_departamento_recoleccion',
            'municipio_recoleccion', 'id_municipio_recoleccion',
            'direccion_recoleccion', 'contacto_recoleccion',
            'telefono_recoleccion', 'referencia_recoleccion'
        ];
        $tieneDatoRecoleccion = false;
        foreach ($camposRecoleccion as $cr) {
            if (isset($row[$cr]) && trim((string)$row[$cr]) !== '') {
                $tieneDatoRecoleccion = true;
                break;
            }
        }

        if ($tieneDatoRecoleccion) {
            require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
            $inputRec = [
                'id_pais'         => $row['id_pais_recoleccion'] ?? null,
                'pais'            => $row['pais_recoleccion'] ?? null,
                'id_departamento' => $row['id_departamento_recoleccion'] ?? null,
                'departamento'    => $row['departamento_recoleccion'] ?? null,
                'id_municipio'    => $row['id_municipio_recoleccion'] ?? null,
                'municipio'       => $row['municipio_recoleccion'] ?? null,
                'direccion'       => $row['direccion_recoleccion'] ?? null,
                'contacto'        => $row['contacto_recoleccion'] ?? null,
                'telefono'        => $row['telefono_recoleccion'] ?? null,
                'referencia'      => $row['referencia_recoleccion'] ?? null,
            ];
            $resRec = PedidoRecoleccionService::validarYNormalizar($inputRec);
            if (!$resRec['success']) {
                foreach ($resRec['errors'] as $key => $msg) {
                    $colName = str_replace('recoleccion.', '', $key) . '_recoleccion';
                    $errores[] = "Columna [{$colName}]: {$msg}";
                }
            }
        }
        
        return [
            'errores' => $errores,
            'advertencias' => $advertencias,
            'valido' => empty($errores)
        ];
    }
    
    /**
     * Validar coordenadas geográficas
     */
    private function validarCoordenadas($row)
    {
        $errores = [];
        $advertencias = [];
        
        $lat = $row['latitud'] ?? null;
        $lng = $row['longitud'] ?? null;
        
        // Normalizar decimales con coma -> punto
        if (is_string($lat)) $lat = str_replace(',', '.', $lat);
        if (is_string($lng)) $lng = str_replace(',', '.', $lng);
        
        if (empty($lat) || empty($lng)) {
            // Coordenadas opcionales ahora
            return ['errores' => [], 'advertencias' => []];
        }
        
        if (!is_numeric($lat) || !is_numeric($lng)) {
            $errores[] = "coordenadas no son numéricas";
            return ['errores' => $errores, 'advertencias' => $advertencias];
        }
        
        $latF = (float)$lat;
        $lngF = (float)$lng;
        
        // Validar rangos geográficos
        if ($latF < -90 || $latF > 90) {
            $errores[] = "latitud fuera de rango válido (-90 a 90): {$latF}";
        }
        
        if ($lngF < -180 || $lngF > 180) {
            $errores[] = "longitud fuera de rango válido (-180 a 180): {$lngF}";
        }
        
        // Advertencia para coordenadas sospechosas
        if ($latF == 0 && $lngF == 0) {
            $advertencias[] = "coordenadas (0,0) probablemente inválidas (Null Island)";
        }
        
        // Detectar posible inversión lat/long
        if (abs($latF) > 90 && abs($lngF) <= 90) {
            $advertencias[] = "posible inversión de latitud/longitud detectada (se corregirá automáticamente)";
        }
        
        return ['errores' => $errores, 'advertencias' => $advertencias];
    }
    
    /**
     * Validar producto(s) de la fila:
     * - Si tiene _productos[] (multi-producto del XLSX) → validar cada uno
     * - Si no, validar por id_producto o producto_nombre (modo estándar)
     */
    private function validarProducto($row)
    {
        $errores = [];
        $advertencias = [];

        // MODO MULTI-PRODUCTO: viene de la normalización del controlador
        if (!empty($row['_productos']) && is_array($row['_productos'])) {
            foreach ($row['_productos'] as $i => $prod) {
                $nombre = trim($prod['nombre'] ?? '');
                if ($nombre === '') continue;

                $nombreNorm = mb_strtolower($nombre);
                if (!isset($this->productosCache['nombre:' . $nombreNorm])) {
                    $n = $i + 1;
                    $errores[] = "Producto {$n} '{$nombre}' no encontrado en el sistema (debe existir previamente)";
                }
            }
            // Si no hay ningún producto con nombre válido → error
            $hayProductos = false;
            foreach ($row['_productos'] as $prod) {
                if (trim($prod['nombre'] ?? '') !== '') { $hayProductos = true; break; }
            }
            if (!$hayProductos) {
                $errores[] = "El pedido multi-producto no tiene ningún producto especificado";
            }
            return ['errores' => $errores, 'advertencias' => $advertencias];
        }

        // MODO ESTÁNDAR: un solo producto por id o nombre
        $productoId     = $row['id_producto'] ?? $row['producto_id'] ?? null;
        $productoNombre = trim($row['producto'] ?? $row['producto_nombre'] ?? '');

        if (!empty($productoId)) {
            if (!is_numeric($productoId)) {
                $errores[] = "id_producto no es numérico: {$productoId}";
            } elseif (!isset($this->productosCache[(int)$productoId])) {
                $errores[] = "id_producto {$productoId} no existe en la base de datos";
            }
        } elseif (!empty($productoNombre)) {
            $nombreNorm = mb_strtolower($productoNombre);
            if (!isset($this->productosCache['nombre:' . $nombreNorm])) {
                $errores[] = "producto '{$productoNombre}' no encontrado en el sistema (los productos deben existir previamente)";
            }
        } else {
            $errores[] = "debe especificar id_producto o producto/producto_nombre";
        }

        return ['errores' => $errores, 'advertencias' => $advertencias];
    }
    
    /**
     * Validar referencias foráneas opcionales (estado, proveedor, moneda, vendedor)
     * Acepta tanto IDs como nombres/códigos
     */
    private function validarReferenciasFKOpcionales($row, &$errores, &$advertencias)
    {
        // Validar id_estado o estado/estado_nombre (el XLSX usa columna 'estado' en texto libre)
        $estadoTexto = $row['estado'] ?? $row['estado_nombre'] ?? '';
        if (!empty($row['id_estado'])) {
            $idEstado = (int)$row['id_estado'];
            if (!isset($this->estadosCache[$idEstado])) {
                $estadosDisponibles = implode(', ', array_filter(array_keys($this->estadosCache), 'is_int'));
                $errores[] = "id_estado {$idEstado} no existe. IDs disponibles: {$estadosDisponibles}";
            }
        } elseif (!empty($estadoTexto)) {
            $nombreBuscado = mb_strtolower(trim($estadoTexto));
            if (!isset($this->estadosCache['nombre:' . $nombreBuscado])) {
                $nombresDisponibles = [];
                foreach ($this->estadosCache as $key => $val) {
                    if (is_int($key)) $nombresDisponibles[] = $val['nombre_estado'];
                }
                $errores[] = "estado '{$estadoTexto}' no encontrado. Disponibles: " . implode(', ', $nombresDisponibles);
            }
        }
        
        // Validar id_proveedor o proveedor_nombre según permisos configurados
        if (!empty($row['id_proveedor'])) {
            $idProveedor = (int)$row['id_proveedor'];
            if (!isset($this->proveedoresCache[$idProveedor])) {
                if ($this->allowedProveedorIds !== null) {
                    $errores[] = "id_proveedor {$idProveedor} no existe o no está autorizado para tu cuenta.";
                } elseif ($this->hideProviderCatalog) {
                    $errores[] = "id_proveedor {$idProveedor} no existe.";
                } else {
                    $proveedoresDisponibles = implode(', ', array_filter(array_keys($this->proveedoresCache), 'is_int'));
                    $errores[] = "id_proveedor {$idProveedor} no existe. IDs disponibles: {$proveedoresDisponibles}";
                }
            } elseif ($this->allowedProveedorIds !== null && !in_array($idProveedor, $this->allowedProveedorIds, true)) {
                $errores[] = "No tienes autorización para asignar el proveedor ID {$idProveedor}.";
            }
        } elseif (!empty($row['proveedor_nombre'])) {
            $nombreBuscado = mb_strtolower(trim($row['proveedor_nombre']));
            if (!isset($this->proveedoresCache['nombre:' . $nombreBuscado])) {
                $errores[] = $this->hideProviderCatalog
                    ? "proveedor_nombre '{$row['proveedor_nombre']}' no encontrado."
                    : "proveedor_nombre '{$row['proveedor_nombre']}' no encontrado. Ver referencia de valores.";
            } else {
                $resolvedId = (int)$this->proveedoresCache['nombre:' . $nombreBuscado]['id'];
                if ($this->allowedProveedorIds !== null && !in_array($resolvedId, $this->allowedProveedorIds, true)) {
                    $errores[] = "No tienes autorización para asignar el proveedor '{$row['proveedor_nombre']}'.";
                }
            }
        } elseif (!$this->allowEmptyProveedor) {
            if ($this->allowedProveedorIds !== null) {
                $errores[] = "id_proveedor es obligatorio. Selecciona un proveedor autorizado en Opciones Avanzadas o indícalo en la columna S.";
            } else {
                $errores[] = "id_proveedor es obligatorio. Especifica el ID del proveedor de mensajería en la columna S (ver 'Ver IDs disponibles').";
            }
        }
        
        // Validar id_moneda o moneda/moneda_codigo (el XLSX usa columna 'moneda' con código de texto)
        // id_moneda=0 se trata como "no especificado"
        $idMonedaRaw  = $row['id_moneda'] ?? '';
        $monedaTexto  = $row['moneda'] ?? $row['moneda_codigo'] ?? '';
        if (!empty($idMonedaRaw) && (int)$idMonedaRaw !== 0) {
            $idMoneda = (int)$idMonedaRaw;
            if (!isset($this->monedasCache[$idMoneda])) {
                $monedasDisponibles = implode(', ', array_filter(array_keys($this->monedasCache), 'is_int'));
                $errores[] = "id_moneda {$idMoneda} no existe. IDs disponibles: {$monedasDisponibles}";
            }
        } elseif (!empty($monedaTexto)) {
            $codigoBuscado = mb_strtoupper(trim($monedaTexto));
            if (!isset($this->monedasCache['codigo:' . $codigoBuscado])) {
                $codigosDisponibles = [];
                foreach ($this->monedasCache as $key => $val) {
                    if (is_int($key)) $codigosDisponibles[] = $val['codigo'];
                }
                $errores[] = "moneda '{$monedaTexto}' no encontrada. Disponibles: " . implode(', ', $codigosDisponibles);
            }
        } else {
            $advertencias[] = "moneda no especificada (se usará valor por defecto si está configurado)";
        }
        
        // Validar id_vendedor o vendedor_nombre  
        if (!empty($row['id_vendedor'])) {
            $idVendedor = (int)$row['id_vendedor'];
            if (!isset($this->vendedoresCache[$idVendedor])) {
                $errores[] = "id_vendedor {$idVendedor} no existe. Ver referencia de valores.";
            }
        } elseif (!empty($row['vendedor_nombre'])) {
            $nombreBuscado = mb_strtolower(trim($row['vendedor_nombre']));
            if (!isset($this->vendedoresCache['nombre:' . $nombreBuscado])) {
                $errores[] = "vendedor_nombre '{$row['vendedor_nombre']}' no encontrado. Ver referencia de valores.";
            }
        }
        
        // Validar precios legacy si vienen
        if (isset($row['precio_local']) && $row['precio_local'] !== '' && !is_numeric($row['precio_local'])) {
            $errores[] = "precio_local no es numérico";
        }
        if (isset($row['precio_usd']) && $row['precio_usd'] !== '' && !is_numeric($row['precio_usd'])) {
            $errores[] = "precio_usd no es numérico";
        }
        
        // Validar campos de combo pricing (nuevos)
        if (isset($row['precio_total_local']) && $row['precio_total_local'] !== '' && !is_numeric($row['precio_total_local'])) {
            $errores[] = "precio_total_local no es numérico";
        }
        if (isset($row['precio_total_usd']) && $row['precio_total_usd'] !== '' && !is_numeric($row['precio_total_usd'])) {
            $errores[] = "precio_total_usd no es numérico";
        }
        if (isset($row['tasa_conversion_usd']) && $row['tasa_conversion_usd'] !== '' && !is_numeric($row['tasa_conversion_usd'])) {
            $errores[] = "tasa_conversion_usd no es numérico";
        }
    }
    
    /**
     * Reiniciar el registro de pedidos vistos en el lote actual
     */
    public function reiniciarVistos(): void
    {
        $this->pedidosVistosEnLote = [];
    }

    /**
     * Validar lote completo y retornar resumen
     * 
     * @param array $rows Array de filas a validar
     * @return array Resumen con estadísticas
     */
    public function validarLote($rows)
    {
        $this->reiniciarVistos();
        $this->precargarOrdenesLote($rows);

        $totalFilas = count($rows);
        $filasValidas = 0;
        $filasConErrores = 0;
        $filasConAdvertencias = 0;
        $todosErrores = [];
        $todasAdvertencias = [];
        
        foreach ($rows as $index => $row) {
            $lineNumber = $index + 2; // +2 porque primera línea es header y arrays empiezan en 0
            $resultado = $this->validarFila($row, $lineNumber);
            
            if ($resultado['valido']) {
                $filasValidas++;
            } else {
                $filasConErrores++;
            }
            
            if (!empty($resultado['advertencias'])) {
                $filasConAdvertencias++;
            }
            
            // Agregar errores con número de línea
            foreach ($resultado['errores'] as $error) {
                $todosErrores[] = "Línea {$lineNumber}: {$error}";
            }
            
            foreach ($resultado['advertencias'] as $adv) {
                $todasAdvertencias[] = "Línea {$lineNumber}: {$adv}";
            }
        }
        
        return [
            'total' => $totalFilas,
            'validas' => $filasValidas,
            'con_errores' => $filasConErrores,
            'con_advertencias' => $filasConAdvertencias,
            'errores' => $todosErrores,
            'advertencias' => $todasAdvertencias,
            'puede_importar' => $filasValidas > 0
        ];
    }

    /**
     * Completar IDs faltantes en la fila basándose en los nombres/códigos validados
     * 
     * @param array $row Fila del CSV (por referencia)
     */
    public function completarIDs(&$row)
    {
        // Producto por nombre → resolver id_producto
        $productoId  = $row['id_producto'] ?? $row['producto_id'] ?? null;
        $productoNom = trim($row['producto'] ?? $row['producto_nombre'] ?? '');
        if (empty($productoId) && !empty($productoNom)) {
            $nombreNorm = mb_strtolower($productoNom);
            if (isset($this->productosCache['nombre:' . $nombreNorm])) {
                $row['id_producto'] = $this->productosCache['nombre:' . $nombreNorm]['id'];
            }
        }

        // Estado (XLSX usa 'estado' con nombre de texto)
        $estadoTexto = $row['estado'] ?? $row['estado_nombre'] ?? '';
        if (empty($row['id_estado']) && !empty($estadoTexto)) {
            $nombre = mb_strtolower(trim($estadoTexto));
            if (isset($this->estadosCache['nombre:' . $nombre])) {
                $row['id_estado'] = $this->estadosCache['nombre:' . $nombre]['id'];
            }
        }
        
        // Proveedor
        if (empty($row['id_proveedor']) && !empty($row['proveedor_nombre'])) {
            $nombre = mb_strtolower(trim($row['proveedor_nombre']));
            if (isset($this->proveedoresCache['nombre:' . $nombre])) {
                $row['id_proveedor'] = $this->proveedoresCache['nombre:' . $nombre]['id'];
            }
        }
        
        // Moneda (XLSX usa 'moneda' con código de texto como 'GTQ')
        $idMonedaRaw = $row['id_moneda'] ?? '';
        $monedaTexto = $row['moneda'] ?? $row['moneda_codigo'] ?? '';
        if ((empty($idMonedaRaw) || (int)$idMonedaRaw === 0) && !empty($monedaTexto)) {
            $codigo = mb_strtoupper(trim($monedaTexto));
            if (isset($this->monedasCache['codigo:' . $codigo])) {
                $row['id_moneda'] = $this->monedasCache['codigo:' . $codigo]['id'];
            }
        }
        
        // Vendedor
        if (empty($row['id_vendedor']) && !empty($row['vendedor_nombre'])) {
            $nombre = mb_strtolower(trim($row['vendedor_nombre']));
            if (isset($this->vendedoresCache['nombre:' . $nombre])) {
                $row['id_vendedor'] = $this->vendedoresCache['nombre:' . $nombre]['id'];
            }
        }

        // Recolección: resolver nombres e IDs hacia _recoleccion
        $camposRecoleccion = [
            'pais_recoleccion', 'id_pais_recoleccion',
            'departamento_recoleccion', 'id_departamento_recoleccion',
            'municipio_recoleccion', 'id_municipio_recoleccion',
            'direccion_recoleccion', 'contacto_recoleccion',
            'telefono_recoleccion', 'referencia_recoleccion'
        ];
        $tieneRec = false;
        foreach ($camposRecoleccion as $cr) {
            if (isset($row[$cr]) && trim((string)$row[$cr]) !== '') {
                $tieneRec = true;
                break;
            }
        }
        if ($tieneRec) {
            require_once __DIR__ . '/../services/PedidoRecoleccionService.php';
            $inputRec = [
                'id_pais'         => $row['id_pais_recoleccion'] ?? null,
                'pais'            => $row['pais_recoleccion'] ?? null,
                'id_departamento' => $row['id_departamento_recoleccion'] ?? null,
                'departamento'    => $row['departamento_recoleccion'] ?? null,
                'id_municipio'    => $row['id_municipio_recoleccion'] ?? null,
                'municipio'       => $row['municipio_recoleccion'] ?? null,
                'direccion'       => $row['direccion_recoleccion'] ?? null,
                'contacto'        => $row['contacto_recoleccion'] ?? null,
                'telefono'        => $row['telefono_recoleccion'] ?? null,
                'referencia'      => $row['referencia_recoleccion'] ?? null,
            ];
            $resRec = PedidoRecoleccionService::validarYNormalizar($inputRec);
            if ($resRec['success']) {
                $row['_recoleccion'] = $resRec['data'];
            }
        }
    }

    /**
     * Determina si una fila pertenece a un cliente o proveedor con regla activa de MailAmericas El Salvador.
     */
    public function tieneReglaMailAmericasFila(array $row): bool
    {
        if (empty($this->usuariosMailAmericasSV)) {
            return false;
        }

        $idClienteRow = !empty($row['id_cliente'])
            ? (int)$row['id_cliente']
            : (!empty($row['cliente']) ? (int)$row['cliente'] : (int)($_SESSION['user_id'] ?? 0));

        if ($idClienteRow > 0 && in_array($idClienteRow, $this->usuariosMailAmericasSV, true)) {
            return true;
        }

        $idProveedorRow = 0;
        if (!empty($row['id_proveedor']) && is_numeric($row['id_proveedor'])) {
            $idProveedorRow = (int)$row['id_proveedor'];
        } elseif (!empty($row['proveedor']) && is_numeric($row['proveedor'])) {
            $idProveedorRow = (int)$row['proveedor'];
        } elseif (!empty($row['proveedor_nombre'])) {
            $nombreBuscado = mb_strtolower(trim((string)$row['proveedor_nombre']));
            if (isset($this->proveedoresCache['nombre:' . $nombreBuscado]['id'])) {
                $idProveedorRow = (int)$this->proveedoresCache['nombre:' . $nombreBuscado]['id'];
            }
        }

        return $idProveedorRow > 0 && in_array($idProveedorRow, $this->usuariosMailAmericasSV, true);
    }

    /**
     * Resuelve y refleja codigo_postal, postalCode, departamento y municipio desde
     * `mailamericas_sv_cobertura` únicamente cuando la fila pertenece a un cliente o proveedor
     * con regla activa de MailAmericas El Salvador.
     */
    public function enriquecerFilaMailAmericasSV(array &$row): void
    {
        if (!$this->tieneReglaMailAmericasFila($row)) {
            return;
        }

        $depto = trim((string)($row['departamento'] ?? $row['depto'] ?? $row['departmentName'] ?? ''));
        $muni  = trim((string)($row['municipio'] ?? $row['municipalitiesName'] ?? $row['municipalityName'] ?? ''));
        $cp    = trim((string)($row['codigo_postal'] ?? $row['postalCode'] ?? ''));

        if ($muni === '' && $cp === '') {
            return;
        }

        $geo = MailAmericasSVCatalogService::resolverDesdeCampos($depto, $muni, $cp);
        if (empty($geo['found'])) {
            return;
        }

        $row['codigo_postal']      = $geo['codigo_postal'];
        $row['postalCode']         = $geo['codigo_postal'];
        $row['departamento']       = $geo['departamento'];
        $row['departmentName']     = $geo['departamento'];
        $row['municipio']          = $geo['ciudad'];
        $row['municipalitiesName'] = $geo['ciudad'];
        if (empty($row['pais'])) {
            $row['pais'] = 'El Salvador';
        }
    }
}

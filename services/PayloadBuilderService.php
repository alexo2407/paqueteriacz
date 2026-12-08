<?php
require_once __DIR__ . '/../modelo/conexion.php';
/**
 * PayloadBuilderService
 *
 * Motor dinámico que construye el payload (JSON/XML/SOAP) de una petición a proveedor
 * externo a partir de un array de reglas de mapeo almacenadas en BD.
 *
 * Soporta:
 *   - Dot-notation para rutas anidadas:  "shipment_destination.address"
 *   - Arreglos de productos con []:      "contains[].name"
 *   - Type casting:                      string, int, float, boolean
 *   - Transform rules:                   to_int, to_float, to_bool, limit:N
 *   - Valores por defecto                si el campo interno está vacío
 *   - SOAP Envelope completo             con namespaces, SOAPAction, auth en body
 */
class PayloadBuilderService
{
    /**
     * Campos internos del sistema disponibles para mapear desde $pedido.
     * Se usa para poblar la UI de configuración de mapeos.
     */
    public static function getCamposInternos(): array
    {
        return [
            // Pedido principal
            ['key' => 'numero_orden',         'label' => 'Número de Orden'],
            ['key' => 'destinatario',         'label' => 'Destinatario (Nombre)'],
            ['key' => 'telefono',             'label' => 'Teléfono del Destinatario'],
            ['key' => 'direccion',            'label' => 'Dirección de Entrega'],
            ['key' => 'comentario',           'label' => 'Comentario / Observaciones'],
            ['key' => 'codigo_postal',        'label' => 'Código Postal'],
            ['key' => 'postalCode',           'label' => 'Postal Code (alt.)'],
            ['key' => 'precio_total_local',   'label' => 'Precio Total (moneda local)'],
            ['key' => 'fecha_entrega',        'label' => 'Fecha de Entrega'],
            ['key' => 'municipalitiesName',   'label' => 'Nombre del Municipio'],
            ['key' => 'departmentName',       'label' => 'Nombre del Departamento'],
            ['key' => 'Location',             'label' => 'Ubicación (texto)'],
            ['key' => 'betweenStreets',       'label' => 'Entre Calles'],
            ['key' => 'correo',               'label' => 'Correo Electrónico del Destinatario'],
            ['key' => 'municipio_nombre',     'label' => 'Municipio (Catálogo Geográfico)'],
            ['key' => 'departamento',         'label' => 'Departamento / Provincia (Catálogo Geográfico)'],
            ['key' => 'barrio_nombre',        'label' => 'Barrio / Distrito (Catálogo Geográfico)'],
            ['key' => 'peso',                 'label' => 'Peso del Pedido'],
            ['key' => 'pais_codigo_iso',      'label' => 'País (Código ISO, ej: CR, GT)'],
            ['key' => 'pais_nombre',          'label' => 'País (Nombre)'],
            ['key' => 'moneda_codigo',        'label' => 'Moneda del Pedido (Código ISO)'],
            ['key' => 'nit',                  'label' => 'NIT del Destinatario'],
            ['key' => 'lat',                  'label' => 'Latitud'],
            ['key' => 'lng',                  'label' => 'Longitud'],
            ['key' => 'code_city',            'label' => 'Código de Ciudad (City DANE Code)'],
            // Fuentes con prioridad alternativa (ShipEdge / HL Express / Dinámico)
            ['key' => 'code_city|codigo_postal|postalCode',                     'label' => 'Código Ciudad / Postal con Prioridad (code_city → codigo_postal → postalCode)'],
            ['key' => 'municipio_nombre|municipalitiesName',                   'label' => 'Municipio con Prioridad (municipio_nombre → municipalitiesName)'],
            ['key' => 'departamento|departmentName',                           'label' => 'Departamento con Prioridad (departamento → departmentName)'],
            ['key' => 'barrio_nombre|Location',                                'label' => 'Distrito / Ubicación con Prioridad (barrio_nombre → Location)'],
            ['key' => 'codigo_postal|postalCode',                              'label' => 'Código Postal con Prioridad (codigo_postal → postalCode)'],
            ['key' => 'pais_codigo_iso|pais_nombre|_config_default_country',   'label' => 'País con Prioridad (ISO → Nombre → País Config)'],
            // Parámetros de configuración de cuenta / regla
            ['key' => '_config_shipping_method',      'label' => 'Configuración → Método de Envío (shipping_method)'],
            ['key' => '_config_service',              'label' => 'Configuración → Código de Servicio (service / SALNDW00)'],
            ['key' => '_config_payer',                'label' => 'Configuración → Pagador del Flete (SENDER / RECIPIENT)'],
            ['key' => '_config_label_format',         'label' => 'Configuración → Formato de Etiqueta (pdf)'],
            ['key' => '_config_returns_allowed',      'label' => 'Configuración → Devoluciones Permitidas (Y/N)'],
            ['key' => '_config_delivery_duties_paid', 'label' => 'Configuración → DDP / Impuestos Pagados (Y/N)'],
            ['key' => '_config_default_hs_code',      'label' => 'Configuración → HS Code Predeterminado'],
            ['key' => '_config_measurement_unit',     'label' => 'Configuración → Unidad de Dimensión (cm)'],
            ['key' => '_config_weight_unit',          'label' => 'Configuración → Unidad de Peso (kg)'],
            ['key' => '_config_default_height',       'label' => 'Configuración → Alto Predeterminado'],
            ['key' => '_config_default_width',        'label' => 'Configuración → Ancho Predeterminado'],
            ['key' => '_config_default_length',       'label' => 'Configuración → Largo Predeterminado'],
            ['key' => '_config_default_weight',       'label' => 'Configuración → Peso Predeterminado (kg)'],
            ['key' => '_config_default_freight',      'label' => 'Configuración → Flete Predeterminado'],
            ['key' => '_config_default_insurance',    'label' => 'Configuración → Seguro Predeterminado'],
            ['key' => '_config_carrier_name',         'label' => 'Configuración → Transportista (carrier_name)'],
            ['key' => '_config_store_channel',        'label' => 'Configuración → Tienda / Canal (store_channel)'],
            ['key' => '_config_default_country',      'label' => 'Configuración → País Predeterminado'],
            // Remitente (Shipper — prioridad pedido_recoleccion -> config proveedor)
            ['key' => '_shipper_name',                'label' => 'Remitente (Shipper) → Nombre'],
            ['key' => '_shipper_phone',               'label' => 'Remitente (Shipper) → Teléfono'],
            ['key' => '_shipper_address1',            'label' => 'Remitente (Shipper) → Dirección'],
            ['key' => '_shipper_city',                'label' => 'Remitente (Shipper) → Ciudad / Municipio'],
            ['key' => '_shipper_state',               'label' => 'Remitente (Shipper) → Departamento ISO-2 (ej: SS)'],
            ['key' => '_shipper_postal_code',         'label' => 'Remitente (Shipper) → Código Postal'],
            ['key' => '_shipper_country',             'label' => 'Remitente (Shipper) → País ISO-2 (SV)'],
            ['key' => '_buyer_state_sv',              'label' => 'Destinatario → Departamento El Salvador ISO-2 (SS, LI, etc.)'],
            ['key' => '_sale_date_iso_sv',            'label' => 'Fecha de Venta ISO-8601 El Salvador (-06:00)'],
            // Productos (arreglo — usar prefijo productos[] o productos.)
            ['key' => 'productos[].producto_nombre',     'label' => 'Productos → Nombre'],
            ['key' => 'productos[].sku',                 'label' => 'Productos → SKU'],
            ['key' => 'productos.sku',                   'label' => 'Productos → SKU (alias productos.sku)'],
            ['key' => 'productos[].cantidad',            'label' => 'Productos → Cantidad (bruta)'],
            ['key' => 'productos.cantidad',              'label' => 'Productos → Cantidad (alias productos.cantidad)'],
            ['key' => 'productos[].cantidad_neta',       'label' => 'Productos → Cantidad (neta, -devueltos)'],
            ['key' => 'productos[].precio_unitario_usd', 'label' => 'Productos → Precio Unitario USD'],
            ['key' => 'productos.precio_unitario',       'label' => 'Productos → Precio Unitario (requiere moneda validada)'],
            ['key' => 'productos[].nombre_con_cantidad', 'label' => 'Productos → Nombre formateado con cantidad (ej: 2x Producto)'],
            // Claves virtuales especiales
            ['key' => '_total_units',          'label' => 'Total de Unidades (suma cantidad_neta) — genera N elementos vacíos repetidos'],
            ['key' => '_now_datetime',         'label' => 'Fecha y Hora Actual (ISO 8601: 2024-01-15T10:30:00)'],
            ['key' => '_today',                'label' => 'Fecha Actual (YYYY-MM-DD)'],
            ['key' => '_caex_poblado',         'label' => 'Código Poblado CAEX (busca por municipalitiesName en catálogo CAEX)'],
            ['key' => '_tipo_servicio',        'label' => 'Tipo de Servicio Dinámico (SER si total=0, CCE si total>0)'],
            ['key' => '_referencia_extendida', 'label' => 'Referencia Extendida (Location + betweenStreets + zona)'],
        ];
    }

    /**
     * Construir el payload final a partir del $pedido y las reglas de mapeo.
     *
     * @param array $pedido  Array completo del pedido (incluye $pedido['productos'])
     * @param array $mapeos  Array de mapeos desde ForwardingModel::obtenerMapeosDeProveedor()
     *                       Cada elemento: [field_path, field_type, is_required,
     *                                       default_value, internal_key, transform_rule]
     * @return array         Array PHP estructurado listo para json_encode / arrayToXml
     * @throws Exception     Si un campo requerido no tiene valor
     */
    public static function build(array $pedido, array $mapeos, array $options = []): array
    {
        $salida = [];
        $omitEmptyOptional = !empty($options['omit_empty_optional']);

        // Inyectar claves virtuales calculadas en tiempo de ejecucion
        $totalUnits = 0;
        foreach ($pedido['productos'] ?? [] as $p) {
            $totalUnits += max(0, (int)($p['cantidad'] ?? 0) - (int)($p['cantidad_devuelta'] ?? 0));
        }
        $pedido['_total_units']  = max(1, $totalUnits);
        $pedido['_now_datetime'] = date('Y-m-d\TH:i:s');
        $pedido['_today']        = date('Y-m-d');
        if (empty($pedido['_sale_date_iso_sv'])) {
            try {
                $tzSv = new DateTimeZone('America/El_Salvador');
                $rawDt = $pedido['fecha_creacion'] ?? $pedido['fecha_ingreso'] ?? $pedido['created_at'] ?? null;
                $dtSv = (!empty($rawDt)) ? new DateTime((string)$rawDt, $tzSv) : new DateTime('now', $tzSv);
                $dtSv->setTimezone($tzSv);
                $pedido['_sale_date_iso_sv'] = $dtSv->format('Y-m-d\TH:i:sP');
            } catch (Exception $eDt) {
                $pedido['_sale_date_iso_sv'] = date('Y-m-d\TH:i:s') . '-06:00';
            }
        }

        // _tipo_servicio: CCE si precio_total_local > 0, sino SER
        $montoTotal = (float)($pedido['precio_total_local'] ?? 0);
        $pedido['_tipo_servicio'] = ($montoTotal > 0) ? 'CCE' : 'SER';

        // _referencia_extendida: Location + betweenStreets + zona
        $refPartes = array_filter([
            trim($pedido['Location'] ?? ''),
            trim($pedido['betweenStreets'] ?? ''),
            trim($pedido['zona'] ?? ''),
        ], fn($s) => $s !== '');
        $pedido['_referencia_extendida'] = implode(' - ', $refPartes);

        // _caex_poblado: buscar codigo en la tabla caex_poblados solo si algún mapeo lo solicita
        $usaCaexPoblado = false;
        foreach ($mapeos as $m) {
            if (strpos((string)($m['internal_key'] ?? ''), '_caex_poblado') !== false) {
                $usaCaexPoblado = true;
                break;
            }
        }
        $pedido['_caex_poblado'] = $usaCaexPoblado
            ? self::buscarCodigoCaexPoblado(
                $pedido['municipalitiesName'] ?? '',
                $pedido['departmentName'] ?? ''
            )
            : '';

        // Separar mapeos simples de mapeos de arreglo
        $simples  = [];
        $arrayMap = [];

        foreach ($mapeos as $m) {
            if (self::esRutaDeArreglo($m['field_path'])) {
                $arrayMap[] = $m;
            } else {
                $simples[] = $m;
            }
        }

        // 1. Resolver campos simples
        $deferRequired = !empty($options['defer_required_validation']);
        foreach ($simples as $m) {
            $valor = self::resolverValorSimple($pedido, $m, $omitEmptyOptional, $deferRequired);
            if ($omitEmptyOptional && !(int)($m['is_required'] ?? 0) && ($valor === null || $valor === '')) {
                continue;
            }
            self::setDotPath($salida, $m['field_path'], $valor);
        }

        // 2. Resolver campos de arreglo (productos o repeticion por cantidad)
        if (!empty($arrayMap)) {
            $salida = self::resolverArreglos($salida, $pedido, $arrayMap, $options);
        }

        return $salida;
    }

    // -------------------------------------------------------------------------
    // SOAP / XML
    // -------------------------------------------------------------------------

    /**
     * Construir un SOAP Envelope completo.
     *
     * El resultado es el string XML listo para enviar, incluyendo:
     *   - Declaración XML
     *   - soap:Envelope con namespaces estándar
     *   - soap:Body con el tag raíz del método
     *   - (Opcional) nodo <Autenticacion> o equivalente con las credenciales dentro del body
     *
     * @param array  $payload         Array PHP con el payload ya mapeado (de build())
     * @param array  $soapConfig      Configuración del envelope:
     *   - 'soap_envelope_tag'   (string)  Tag raíz del método, ej: 'GenerarGuia'
     *   - 'soap_namespace'      (string)  xmlns del tag raíz, ej: 'http://www.caexlogistics.com/ServiceBus'
     *   - 'soap_item_tag'       (string)  Tag para ítems de arrays numéricos, default 'item'
     *   - 'soap_auth_in_body'   (bool)    Si las credenciales van dentro del body
     *   - 'soap_auth_tag'       (string)  Tag del nodo de auth en el body, default 'Autenticacion'
     *   - 'soap_auth_login_tag' (string)  Sub-tag del usuario, default 'Login'
     *   - 'soap_auth_pass_tag'  (string)  Sub-tag del password, default 'Password'
     * @param array  $credentials     ['userName' => ..., 'password' => ...]  (si soap_auth_in_body)
     * @return string                 SOAP Envelope XML completo
     */
    public static function soapEnvelope(array $payload, array $soapConfig, array $credentials = []): string
    {
        $methodTag  = $soapConfig['soap_envelope_tag']   ?? 'Request';
        $xmlns      = $soapConfig['soap_namespace']       ?? '';
        $itemTag    = $soapConfig['soap_item_tag']        ?? 'item';
        $authInBody = !empty($soapConfig['soap_auth_in_body']);
        $authTag    = $soapConfig['soap_auth_tag']        ?? 'Autenticacion';
        $loginTag   = $soapConfig['soap_auth_login_tag']  ?? 'Login';
        $passTag    = $soapConfig['soap_auth_pass_tag']   ?? 'Password';

        // Construir el XML del body usando SimpleXML
        $xmlnsAttr = $xmlns ? ' xmlns="' . $xmlns . '"' : '';
        $bodyXml   = new SimpleXMLElement('<' . $methodTag . $xmlnsAttr . '/>');

        // Inyectar credenciales en el body si esta configurado
        if ($authInBody && !empty($credentials)) {
            $authNode = $bodyXml->addChild($authTag);
            $authNode->addChild($loginTag,  htmlspecialchars($credentials['userName'] ?? '', ENT_XML1));
            $authNode->addChild($passTag,   htmlspecialchars($credentials['password'] ?? '', ENT_XML1));
        }

        // Inyectar el payload mapeado
        self::arrayToXmlRecursivo($payload, $bodyXml, $itemTag);

        // Extraer el XML (sin declaracion XML del body interno, la ponemos en el envelope)
        $dom = dom_import_simplexml($bodyXml)->ownerDocument;
        $dom->formatOutput = true;
        $bodyXmlStr = $dom->saveXML($dom->documentElement);

        // Construir el envelope completo
        $q = '?';
        $envelope  = '<' . $q . 'xml version="1.0" encoding="utf-8"' . $q . '>' . "\n";
        $envelope .= '<soap:Envelope'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"'
            . ' xmlns:xsd="http://www.w3.org/2001/XMLSchema"'
            . ' xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">' . "\n";
        $envelope .= '  <soap:Body>' . "\n";
        $envelope .= '    ' . trim($bodyXmlStr) . "\n";
        $envelope .= '  </soap:Body>' . "\n";
        $envelope .= '</soap:Envelope>';

        return $envelope;
    }

    /**
     * Convertir un array PHP a XML simple.
     * Para SOAP, usar soapEnvelope() que envuelve este resultado correctamente.
     *
     * @param array  $data      Array a convertir
     * @param string $rootTag   Etiqueta raíz del XML
     * @param string $itemTag   Etiqueta para elementos de arrays numéricos (default 'item')
     * @return string XML con declaración
     */
    public static function arrayToXml(array $data, string $rootTag = 'root', string $itemTag = 'item'): string
    {
        $xml = new SimpleXMLElement("<{$rootTag}/>");
        self::arrayToXmlRecursivo($data, $xml, $itemTag);
        $dom = dom_import_simplexml($xml)->ownerDocument;
        $dom->formatOutput = true;
        return $dom->saveXML();
    }

    // -------------------------------------------------------------------------
    // Privados
    // -------------------------------------------------------------------------

    /**
     * Determina si una ruta contiene la notación de arreglo "[].".
     */
    private static function esRutaDeArreglo(string $path): bool
    {
        return strpos($path, '[].') !== false || substr($path, -2) === '[]';
    }

    /**
     * Extraer valor de una clave interna o de una lista de claves con prioridad separadas por '|'.
     */
    private static function obtenerValorConPrioridad(array $fuente, string $internalKey, ?string $rule = null)
    {
        $candidatos = array_map('trim', explode('|', $internalKey));
        if ($rule && strpos($rule, 'fallback:') === 0) {
            $fallbackKey = trim(substr($rule, 9));
            if ($fallbackKey !== '') {
                $candidatos[] = $fallbackKey;
            }
        }

        foreach ($candidatos as $cand) {
            if ($cand === '') continue;
            if (strpos($cand, 'constante:') === 0) {
                return substr($cand, 10);
            }
            if (array_key_exists($cand, $fuente) && $fuente[$cand] !== null && trim((string)$fuente[$cand]) !== '') {
                return $fuente[$cand];
            }
        }
        return null;
    }

    /**
     * Resolver el valor de un campo simple del $pedido.
     */
    private static function resolverValorSimple(array $pedido, array $m, bool $omitEmptyOptional = false, bool $deferRequired = false)
    {
        $internalKey = $m['internal_key'] ?? '';
        $rule        = $m['transform_rule'] ?? null;

        if (strpos($internalKey, 'constante:') === 0) {
            $valor = substr($internalKey, 10);
        } elseif ($rule === 'Location + betweenStreets + zona' || $internalKey === '_referencia_extendida') {
            $valor = $pedido['_referencia_extendida'] ?? '';
        } elseif ($rule === 'SER / CCE' || $internalKey === '_tipo_servicio') {
            $valor = $pedido['_tipo_servicio'] ?? 'SER';
        } elseif (strpos($internalKey, '|') !== false || ($rule && strpos($rule, 'fallback:') === 0)) {
            $valor = self::obtenerValorConPrioridad($pedido, $internalKey, $rule);
            if ($valor === null || $valor === '') {
                $valor = $m['default_value'] ?? null;
            }
        } else {
            $valPedido = $pedido[$internalKey] ?? null;
            $valor = ($valPedido !== null && trim((string)$valPedido) !== '')
                ? $valPedido
                : ($m['default_value'] ?? null);
        }

        if ($valor === null || $valor === '') {
            if ((int)$m['is_required'] && !$deferRequired) {
                throw new Exception(
                    "PayloadBuilder: Campo requerido '{$m['field_path']}' (clave interna: '{$internalKey}') no tiene valor."
                );
            }
            if ($omitEmptyOptional && !(int)$m['is_required'] && ($m['default_value'] === null || $m['default_value'] === '')) {
                return null;
            }
            $valor = $m['default_value'] ?? '';
        }

        return self::castear($valor, $m['field_type'] ?? 'string', $rule);
    }

    /**
     * Procesar mapeos de arreglo iterando sobre $pedido['productos'].
     * Agrupa por prefijo de arreglo (antes del []).
     */
    private static function resolverArreglos(array $salida, array $pedido, array $arrayMap, array $options = []): array
    {
        $omitEmptyOptional = !empty($options['omit_empty_optional']);
        $requireItems      = !empty($options['require_items']);
        $deferRequired     = !empty($options['defer_required_validation']);

        // Agrupar por nombre del arreglo externo (ej "contains" de "contains[].name" o "items" de "items[].sku")
        $grupos = [];
        foreach ($arrayMap as $m) {
            $partes      = explode('[]', $m['field_path'], 2);
            $arrayName   = trim($partes[0], '.');
            $subPath     = ltrim($partes[1] ?? '', '.');
            $grupos[$arrayName][] = ['sub_path' => $subPath, 'mapping' => $m];
        }

        $productos = $pedido['productos'] ?? [];

        foreach ($grupos as $arrayName => $campos) {
            $itemsResultado = [];

            // ── Caso especial: _total_units sin sub_path ──────────────────────
            // Cuando internal_key = '_total_units' y no hay sub_path,
            // genera N elementos VACIOS repetidos (ej: <Pieza/> x cantidad total).
            // Permite el patron CAEX/SOAP de bultos sin contenido.
            $esTotalUnits = count($campos) === 1
                && ($campos[0]['mapping']['internal_key'] ?? '') === '_total_units'
                && ($campos[0]['sub_path'] ?? '') === '';

            if ($esTotalUnits) {
                $n = (int)($pedido['_total_units'] ?? 1);
                for ($i = 0; $i < $n; $i++) {
                    $itemsResultado[] = [];
                }
                self::setDotPath($salida, $arrayName, $itemsResultado);
                continue; // Siguiente grupo, no pasar por la logica de productos
            }
            // ─────────────────────────────────────────────────────────────────

            foreach ($productos as $prod) {
                // Calcular cantidad neta
                $prod['cantidad_neta'] = max(0, (int)($prod['cantidad'] ?? 0) - (int)($prod['cantidad_devuelta'] ?? 0));
                // Alias de precio unitario (nunca derivado de precio_total_local)
                if (!isset($prod['precio_unitario']) && isset($prod['precio_unitario_usd'])) {
                    $prod['precio_unitario'] = $prod['precio_unitario_usd'];
                }
                // Campo virtual formateado (ej. "2x URO UP Forte")
                $prod['nombre_con_cantidad'] = $prod['cantidad_neta'] . 'x ' . ($prod['producto_nombre'] ?? '');

                // Omitir ítems con cantidad neta 0
                if ($prod['cantidad_neta'] <= 0 && in_array('cantidad_neta', array_column($campos, 'sub_path'))) {
                    continue;
                }

                $item = [];
                foreach ($campos as $campo) {
                    $subPath     = $campo['sub_path'];
                    $m           = $campo['mapping'];
                    $internalKey = $m['internal_key'] ?? '';
                    $rule        = $m['transform_rule'] ?? null;

                    // Condición especial para monto_cce: omitir si tipo_servicio no es CCE
                    if ($subPath === 'monto_cce' || str_ends_with($m['field_path'], 'monto_cce')) {
                        $currentTs = $item['tipo_servicio'] ?? $pedido['_tipo_servicio'] ?? 'SER';
                        if ($currentTs !== 'CCE') {
                            continue; // Condición: tipo_servicio == CCE
                        }
                    }

                    // Condición especial para sold_price / validate_currency:
                    // Solo enviar precio unitario del producto si la moneda fue validada y confirmada.
                    // Prohibido transformar precio_total_local en precio unitario.
                    if ($subPath === 'sold_price' || $rule === 'validate_currency') {
                        if ($internalKey === 'precio_total_local') {
                            throw new Exception("PayloadBuilder: Prohibido transformar precio_total_local en precio unitario (sold_price).");
                        }
                        if (empty($pedido['_currency_validated'])) {
                            continue;
                        }
                    }

                    if (strpos($internalKey, 'constante:') === 0) {
                        $valor = substr($internalKey, 10);
                    } elseif ($rule === 'Location + betweenStreets + zona' || $internalKey === '_referencia_extendida') {
                        $valor = $pedido['_referencia_extendida'] ?? '';
                    } elseif ($rule === 'SER / CCE' || $internalKey === '_tipo_servicio') {
                        $valor = $pedido['_tipo_servicio'] ?? 'SER';
                    } else {
                        $prodKey = preg_replace('/^productos(\[\])?\./', '', $internalKey);
                        if (strpos($prodKey, '|') !== false) {
                            $valor = self::obtenerValorConPrioridad($prod, $prodKey, $rule)
                                  ?? self::obtenerValorConPrioridad($pedido, $prodKey, $rule)
                                  ?? $m['default_value']
                                  ?? null;
                        } else {
                            $valProd = $prod[$prodKey] ?? $pedido[$internalKey] ?? null;
                            $valor = ($valProd !== null && trim((string)$valProd) !== '')
                                ? $valProd
                                : ($m['default_value'] ?? null);
                        }
                    }

                    if ($valor === null || $valor === '') {
                        if ((int)($m['is_required'] ?? 0) && !$deferRequired) {
                            throw new Exception(
                                "PayloadBuilder: Campo de producto requerido '{$m['field_path']}' (clave interna: '{$internalKey}') no tiene valor."
                            );
                        }
                        if ($omitEmptyOptional && !(int)($m['is_required'] ?? 0)) {
                            continue;
                        }
                        $valor = $m['default_value'] ?? '';
                    }

                    if (($subPath === 'sold_price' || $rule === 'validate_currency') && (float)$valor <= 0) {
                        continue;
                    }

                    $valor = self::castear($valor, $m['field_type'] ?? 'string', $rule);

                    if ($subPath !== '') {
                        self::setDotPath($item, $subPath, $valor);
                    } else {
                        $item = $valor;
                    }
                }
                $itemsResultado[] = $item;
            }

            // Fallback de seguridad solo para proveedores legacy que no exigen validación estricta de productos
            if (empty($itemsResultado) && !$requireItems) {
                $itemsResultado[] = ['name' => 'Envio', 'quantity' => 1];
            }

            self::setDotPath($salida, $arrayName, $itemsResultado);
        }

        return $salida;
    }

    /**
     * Insertar un valor en un array siguiendo dot-notation.
     * Ejemplo: setDotPath($arr, "shipment_destination.address", "Calle 5") →
     *   $arr['shipment_destination']['address'] = "Calle 5"
     */
    private static function setDotPath(array &$arr, string $path, $valor): void
    {
        $keys = explode('.', $path);
        $ref  = &$arr;
        foreach ($keys as $key) {
            if (!isset($ref[$key]) || !is_array($ref[$key])) {
                $ref[$key] = [];
            }
            $ref = &$ref[$key];
        }
        $ref = $valor;
    }

    /**
     * Castear y transformar un valor según el tipo y la regla de transformación.
     *
     * @param mixed  $valor
     * @param string $type          string | int | float | boolean | array
     * @param string|null $rule     to_int, to_float, to_bool, limit:N, upper, lower, preserve_leading_zeros, SER / CCE
     * @return mixed
     */
    private static function castear($valor, string $type, ?string $rule)
    {
        // Preservar como string exacto (ej. códigos postales con ceros iniciales "010101")
        if ($rule === 'preserve_leading_zeros' || $rule === 'preserve_string' || $rule === 'Texto exacto (sin alterar en reintentos)') {
            return trim((string)($valor ?? ''));
        }

        // Primero aplicar transform_rule si existe
        if ($rule) {
            if ($rule === 'SER / CCE' || $rule === 'ser_cce') return ((float)$valor > 0 || $valor === 'CCE') ? 'CCE' : 'SER';
            if ($rule === 'to_int')   return (int)$valor;
            if ($rule === 'to_float') return (float)$valor;
            if ($rule === 'to_bool')  return filter_var($valor, FILTER_VALIDATE_BOOLEAN);
            if ($rule === 'upper')    return strtoupper((string)$valor);
            if ($rule === 'lower')    return strtolower((string)$valor);
            if (strpos($rule, 'limit:') === 0) {
                $n = (int)substr($rule, 6);
                return substr((string)$valor, 0, $n);
            }
        }

        // Luego aplicar el type del campo
        switch ($type) {
            case 'int':     return (int)$valor;
            case 'float':   return (float)$valor;
            case 'boolean': return filter_var($valor, FILTER_VALIDATE_BOOLEAN);
            case 'array':   return is_array($valor) ? $valor : [];
            default:        return (string)($valor ?? '');
        }
    }

    /**
     * Recursivo: poblar un SimpleXMLElement desde un array PHP.
     * Cuando la clave es numérica (array secuencial), usa $itemTag como nombre del nodo.
     *
     * @param array            $data
     * @param SimpleXMLElement $xml
     * @param string           $itemTag  Etiqueta para elementos de arrays numéricos
     */
    private static function arrayToXmlRecursivo(array $data, SimpleXMLElement &$xml, string $itemTag = 'item'): void
    {
        foreach ($data as $key => $val) {
            // Llave numérica → usar $itemTag en lugar de 'item' genérico
            $tag = is_numeric($key)
                ? $itemTag
                : preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string)$key);

            if (is_array($val)) {
                $child = $xml->addChild($tag);
                self::arrayToXmlRecursivo($val, $child, $itemTag);
            } else {
                $xml->addChild($tag, htmlspecialchars((string)$val, ENT_XML1));
            }
        }
    }

    /**
     * Buscar el código de poblado CAEX a partir del nombre del municipio del pedido.
     * Usa búsqueda normalizada (sin acentos, minúsculas) contra la tabla caex_poblados.
     * Si hay varios resultados, intenta afinar con el departamento.
     *
     * @param string $municipio  p.ej. "Guatemala" o "Mixco"
     * @param string $depto      p.ej. "Guatemala"
     * @return string            Código CAEX (ej. "1065") o vacío si no se encuentra
     */
    private static function buscarCodigoCaexPoblado(string $municipio, string $depto): string
    {
        if (empty($municipio)) return '';

        try {
            // Normalizar el término de búsqueda
            $normalizado = mb_strtolower(trim($municipio), 'UTF-8');
            $normalizado = strtr($normalizado, [
                'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u',
                'ä'=>'a','ë'=>'e','ï'=>'i','ö'=>'o','ü'=>'u',
                'ñ'=>'n','ç'=>'c',
            ]);

            $db = (new Conexion())->conectar();

            // Búsqueda exacta primero
            $stmt = $db->prepare(
                "SELECT codigo, nombre, nombre_normalizado FROM caex_poblados WHERE nombre_normalizado = :q LIMIT 5"
            );
            $stmt->execute([':q' => $normalizado]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Si no hay exacto, intentar LIKE (municipio contenido en nombre_normalizado)
            if (empty($rows)) {
                $stmt = $db->prepare(
                    "SELECT codigo, nombre, nombre_normalizado FROM caex_poblados WHERE nombre_normalizado LIKE :q LIMIT 5"
                );
                $stmt->execute([':q' => '%' . $normalizado . '%']);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            if (empty($rows)) return '';

            // Si hay un solo resultado, usarlo directamente
            if (count($rows) === 1) return $rows[0]['codigo'];

            // Si hay varios, intentar afinar con el departamento
            if (!empty($depto)) {
                $deptoNorm = mb_strtolower(trim($depto), 'UTF-8');
                $deptoNorm = strtr($deptoNorm, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n']);
                foreach ($rows as $r) {
                    if (strpos($r['nombre_normalizado'], $deptoNorm) !== false) {
                        return $r['codigo'];
                    }
                }
            }

            // Usar el primer resultado
            return $rows[0]['codigo'];

        } catch (Exception $e) {
            error_log('PayloadBuilderService::buscarCodigoCaexPoblado error: ' . $e->getMessage());
            return '';
        }
    }
}

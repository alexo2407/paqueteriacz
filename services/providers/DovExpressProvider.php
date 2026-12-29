<?php
/**
 * DovExpressProvider — Driver de integración para DovExpress Costa Rica (API REST Pública v1)
 *
 * Documentación / Spec OpenAPI 3.1: https://docs.dovexpresscr.com/openapi.yaml
 * Base URL de Producción:           https://api.dovexpresscr.com
 *
 * Características principales:
 *  - Autenticación mediante header HTTP `api-key: <API_KEY>` (nunca expuesto en logs ni errores).
 *  - Prueba de conexión real no destructiva mediante `GET /api/statuses`.
 *  - Modalidad por defecto: Legacy (`use_pricing_matrix = false`), la menos restrictiva:
 *      solo requiere `contactDetails.contactName`, `addressDetails.address` y `addressDetails.postalCode`.
 *      Si no hay productos, serializa `packageDetails` como `{}` (`stdClass`), nunca `[]`.
 *  - Modalidad opcional: Tarifa por Matriz (`use_pricing_matrix = true`), enviando
 *      `weightKg`, `lengthCm`, `widthCm`, `heightCm`, `payer`, `districtId` y `expected_pickup_date`.
 *  - Creación de guía vía `POST /api/orders/create` aceptando HTTP `200 OK` (no 201),
 *      extrayendo `data.code` (`DOV_######`), `data.id` (UUID) y `data.pricing` (si aplica).
 *  - Idempotencia ante `409 Conflict` (`ORDER_ALREADY_EXISTS`) y fallos ambiguos (`HTTP >= 500`, `http_status === 0` o error de red/timeout) consultando `GET /api/orders/reference/{reference}`.
 *  - Consulta de órdenes, catálogo de estados y gestión self-service de webhook (`GET/PUT/DELETE /api/webhook`).
 */

require_once __DIR__ . '/BaseProvider.php';
require_once __DIR__ . '/../PayloadBuilderService.php';
require_once __DIR__ . '/../../modelo/forwarding.php';
require_once __DIR__ . '/../../modelo/conexion.php';

class DovExpressProvider extends BaseProvider
{
    public const DEFAULT_BASE_URL           = 'https://api.dovexpresscr.com';
    public const DEFAULT_ORDER_ENDPOINT     = '/api/orders/create';
    public const DEFAULT_STATUSES_ENDPOINT  = '/api/statuses';
    public const DEFAULT_WEBHOOK_ENDPOINT   = '/api/webhook';
    public const DEFAULT_ORDER_REF_ENDPOINT = '/api/orders/reference';
    public const DEFAULT_ORDER_ID_ENDPOINT  = '/api/orders';
    public const TIMEZONE_CR                = 'America/Costa_Rica';

    /** @var int|null ID del proveedor en forwarding_providers */
    private $providerId = null;

    /** @var callable|null Cliente HTTP inyectable para pruebas unitarias */
    private $customHttpClient = null;

    /**
     * Constructor flexible: acepta ($baseUrl, $credentials, $config) o ($providerRow, $configOverride).
     */
    public function __construct($baseUrlOrRow, array $credentials = [], array $config = [])
    {
        if (is_array($baseUrlOrRow)) {
            $providerRow = $baseUrlOrRow;
            $baseUrl = (string)($providerRow['base_url'] ?? self::DEFAULT_BASE_URL);
            $creds = is_string($providerRow['credentials'] ?? null)
                ? (json_decode($providerRow['credentials'], true) ?: [])
                : (is_array($providerRow['credentials'] ?? null) ? $providerRow['credentials'] : []);
            $cfg = array_merge(
                is_string($providerRow['default_config'] ?? null) ? (json_decode($providerRow['default_config'], true) ?: []) : [],
                $credentials
            );
            parent::__construct($baseUrl, $creds, $cfg);
            $this->providerId = isset($providerRow['id'])
                ? (int)$providerRow['id']
                : (isset($cfg['id_provider']) ? (int)$cfg['id_provider'] : null);
        } else {
            parent::__construct((string)$baseUrlOrRow, $credentials, $config);
            $this->providerId = isset($config['id_provider']) ? (int)$config['id_provider'] : null;
        }

        $this->baseUrl = self::normalizeBaseUrl($this->baseUrl);
    }

    /**
     * Inyectar cliente HTTP mock/stub para pruebas unitarias sin tráfico real.
     * Firma: function(string $method, string $url, array $headers, ?string $rawBody, int $timeout): array
     */
    public function setHttpClient(?callable $httpClient): void
    {
        $this->customHttpClient = $httpClient;
    }

    /**
     * Normalizar URL base de DovExpress eliminando query strings, trailing slash y rutas de endpoint.
     */
    public static function normalizeBaseUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if ($url === '') {
            return self::DEFAULT_BASE_URL;
        }

        $qPos = strpos($url, '?');
        if ($qPos !== false) {
            $url = substr($url, 0, $qPos);
        }

        $url = rtrim($url, '/');
        $url = preg_replace('#/api(/orders(/create|/reference/[^/]+|/[^/]+)?|/statuses|/webhook)?$#i', '', $url);
        $url = rtrim((string)$url, '/');

        return $url !== '' ? $url : self::DEFAULT_BASE_URL;
    }

    /**
     * Construir URL completa a un endpoint de DovExpress sin duplicar /api.
     */
    public function buildEndpointUrl(string $endpoint): string
    {
        $trimmed = trim($endpoint);
        if (preg_match('#^https?://#i', $trimmed)) {
            return $trimmed;
        }
        $base = self::normalizeBaseUrl($this->baseUrl);
        $cleanEp = '/' . ltrim($trimmed, '/');
        return $base . $cleanEp;
    }

    /**
     * Obtener la API Key de DovExpress desde credentials o config.
     */
    public function getApiKey(): string
    {
        return trim((string)(
            $this->credentials['api_key']
            ?? $this->credentials['apiKey']
            ?? $this->credentials['password']
            ?? $this->config['api_key']
            ?? $this->config['apiKey']
            ?? ''
        ));
    }

    /**
     * Configuración efectiva combinando credenciales, default_config y overrides de regla.
     */
    public function getEffectiveConfig(): array
    {
        $merged = array_merge(
            is_array($this->credentials) ? $this->credentials : [],
            is_array($this->config) ? $this->config : []
        );

        $enableCod = array_key_exists('enable_cod', $merged)
            ? filter_var($merged['enable_cod'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $usePricingMatrix = filter_var($merged['use_pricing_matrix'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $payer = strtoupper(trim((string)($merged['payer'] ?? 'SENDER')));
        if (!in_array($payer, ['SENDER', 'RECIPIENT'], true)) {
            $payer = 'SENDER';
        }

        $replicatePod = array_key_exists('replicate_pod_locally', $merged)
            ? filter_var($merged['replicate_pod_locally'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $orderEp = trim((string)($merged['order_endpoint'] ?? self::DEFAULT_ORDER_ENDPOINT));
        if ($orderEp === '' || $orderEp === '/api/Orders/OrderAndOrderDetail' || $orderEp === '/orders') {
            $orderEp = self::DEFAULT_ORDER_ENDPOINT;
        }

        $statusesEp = trim((string)($merged['statuses_endpoint'] ?? $merged['auth_endpoint'] ?? self::DEFAULT_STATUSES_ENDPOINT));
        if ($statusesEp === '' || $statusesEp === '/api/AccountApi' || $statusesEp === '/ping') {
            $statusesEp = self::DEFAULT_STATUSES_ENDPOINT;
        }

        return [
            'order_endpoint'            => $orderEp,
            'statuses_endpoint'         => $statusesEp,
            'webhook_endpoint'          => trim((string)($merged['webhook_endpoint'] ?? self::DEFAULT_WEBHOOK_ENDPOINT)) ?: self::DEFAULT_WEBHOOK_ENDPOINT,
            'enable_cod'                => $enableCod,
            'use_pricing_matrix'        => $usePricingMatrix,
            'payer'                     => $payer,
            'default_country'           => strtoupper(trim((string)($merged['default_country'] ?? 'CR'))) ?: 'CR',
            'default_postal_code'       => trim((string)($merged['default_postal_code'] ?? '')),
            'district_id'               => trim((string)($merged['district_id'] ?? '')),
            'default_weight_kg'         => is_numeric($merged['default_weight_kg'] ?? null) && (float)$merged['default_weight_kg'] > 0 ? (float)$merged['default_weight_kg'] : 0.5,
            'default_length_cm'         => is_numeric($merged['default_length_cm'] ?? null) && (float)$merged['default_length_cm'] > 0 ? (float)$merged['default_length_cm'] : 20.0,
            'default_width_cm'          => is_numeric($merged['default_width_cm'] ?? null) && (float)$merged['default_width_cm'] > 0 ? (float)$merged['default_width_cm'] : 15.0,
            'default_height_cm'         => is_numeric($merged['default_height_cm'] ?? null) && (float)$merged['default_height_cm'] > 0 ? (float)$merged['default_height_cm'] : 10.0,
            'send_expected_pickup_date' => filter_var($merged['send_expected_pickup_date'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'replicate_pod_locally'     => $replicatePod,
        ];
    }

    /**
     * Oculta api-key y datos sensibles antes de guardar en logs o excepciones.
     *
     * @param mixed $data
     * @return mixed
     */
    public static function sanitizeSensitiveData($data)
    {
        $sensitiveKeys = [
            'api-key', 'api_key', 'apikey', 'password', 'secret',
            'webhook_secret', 'authorization', 'token', 'access_token',
        ];

        if (is_array($data)) {
            $clean = [];
            foreach ($data as $k => $v) {
                if (in_array(strtolower((string)$k), $sensitiveKeys, true)) {
                    $clean[$k] = '***REDACTED***';
                } else {
                    $clean[$k] = self::sanitizeSensitiveData($v);
                }
            }
            return $clean;
        }

        if (is_string($data)) {
            $decoded = json_decode($data, true);
            if (is_array($decoded)) {
                return json_encode(self::sanitizeSensitiveData($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            return (string)preg_replace(
                '/\b(api[-_]?key|authorization|x-api-key)\s*[:=]\s*([^\s"\',;]+)/i',
                '$1: ***REDACTED***',
                $data
            );
        }

        return $data;
    }

    /**
     * Convierte peso a kilogramos según la unidad recibida (KG, LB, G, OZ).
     */
    public static function convertWeightToKg(float $weight, string $unit = 'kg'): float
    {
        if ($weight <= 0) {
            return 0.0;
        }
        switch (strtolower(trim($unit))) {
            case 'lb':
            case 'lbs':
            case 'libra':
            case 'libras':
                return round($weight * 0.45359237, 3);
            case 'g':
            case 'gr':
            case 'gramo':
            case 'gramos':
                return round($weight / 1000, 3);
            case 'oz':
            case 'onza':
            case 'onzas':
                return round($weight * 0.0283495, 3);
            default:
                return round($weight, 3);
        }
    }

    /**
     * Normalizar país a código ISO-2 (por defecto CR para Costa Rica).
     */
    public static function resolveCountryIso2(string $rawCountry, string $fallback = 'CR'): string
    {
        $raw = trim($rawCountry);
        if ($raw === '') {
            return strtoupper($fallback);
        }
        $upper = strtoupper($raw);
        if (preg_match('/^[A-Z]{2}$/', $upper)) {
            return $upper;
        }
        $norm = mb_strtolower($raw, 'UTF-8');
        $norm = strtr($norm, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
        $norm = trim((string)preg_replace('/\s+/', ' ', $norm));

        $map = [
            'costa rica' => 'CR',
            'cri'        => 'CR',
            'el salvador'=> 'SV',
            'guatemala'  => 'GT',
            'panama'     => 'PA',
            'mexico'     => 'MX',
            'honduras'   => 'HN',
            'nicaragua'  => 'NI',
        ];

        return $map[$norm] ?? strtoupper($fallback);
    }

    /**
     * Autenticación local (validación de api-key antes de hacer peticiones).
     */
    public function authenticate()
    {
        $apiKey = $this->getApiKey();
        if ($apiKey === '') {
            throw new Exception('DovExpress: Falta configurar el api-key en el proveedor.', 401);
        }

        return [
            'token'       => $apiKey,
            'auth_method' => 'api_key',
            'base_url'    => $this->baseUrl,
        ];
    }

    /**
     * Prueba de conexión real no destructiva contra GET /api/statuses.
     * No crea ninguna guía y valida conectividad + api-key.
     */
    public function testConnection(): array
    {
        $auth = $this->authenticate();
        $cfg  = $this->getEffectiveConfig();
        $url  = $this->buildEndpointUrl($cfg['statuses_endpoint']);

        $res = $this->executeRequest('GET', $url, [
            'Accept: application/json',
            'api-key: ' . $auth['token'],
        ], null, 15);

        if (!empty($res['error'])) {
            throw new Exception('DovExpress: Error de red al conectar con ' . $this->baseUrl . ': ' . self::sanitizeSensitiveData($res['error']));
        }

        $status = (int)($res['http_status'] ?? 0);
        $data   = is_array($res['decoded']) ? $res['decoded'] : [];
        $detail = $this->extractErrorMessage($data, (string)($res['body'] ?? ''), $status);

        if ($status === 401) {
            throw new Exception("DovExpress (HTTP 401): api-key inválida ({$detail}).", 401);
        }
        if ($status === 400) {
            throw new Exception("DovExpress (HTTP 400): Header api-key requerido o inválido ({$detail}).", 400);
        }
        if ($status === 429) {
            throw new Exception("DovExpress (HTTP 429): Límite de peticiones excedido ({$detail}).", 429);
        }
        if ($status === 200 && !empty($data['success']) && is_array($data['data'] ?? null)) {
            $count = count($data['data']);
            return [
                'success'        => true,
                'message'        => "Conexión con DovExpress verificada correctamente (GET {$cfg['statuses_endpoint']}: {$count} estados disponibles).",
                'statuses_count' => $count,
                'http_status'    => 200,
                'endpoint'       => $url,
                'token_preview'  => substr($auth['token'], 0, 6) . '...',
            ];
        }

        throw new Exception("DovExpress: Respuesta inesperada HTTP {$status} al validar conexión. Detalle: {$detail}", $status ?: 500);
    }

    /**
     * Construye el payload JSON exacto requerido por POST /api/orders/create.
     *
     * Respeta primero mapeos dinámicos guardados en BD (si existen para el proveedor)
     * y completa/valida con los campos estándar habituales de PaqueteMaster.
     */
    public function mapearCampos(array $pedido, array $productos, array $authData)
    {
        $cfg = $this->getEffectiveConfig();
        $productosActual = !empty($productos) ? $productos : ($pedido['productos'] ?? []);
        if (!is_array($productosActual)) {
            $productosActual = [];
        }

        // 1. Enriquecer pedido con campos geográficos de texto libre (_raw_id_* / alias)
        //    y claves de configuración para PayloadBuilderService.
        $pedidoEnriquecido = $this->enriquecerPedidoParaMapeo($pedido, $productosActual, $cfg);

        // 2. Aplicar mapeos personalizados configurados en BD si existen
        $mapped = [];
        if ($this->providerId && $this->providerId > 0) {
            $mapeos = ForwardingModel::obtenerMapeosDeProveedor($this->providerId);
            if (!empty($mapeos)) {
                try {
                    $mapped = PayloadBuilderService::build($pedidoEnriquecido, $mapeos, [
                        'omit_empty_optional'       => true,
                        'require_items'             => true,
                        'defer_required_validation' => true,
                    ]);
                } catch (Exception $e) {
                    error_log('DovExpressProvider: aviso al aplicar mapeos dinámicos: ' . $e->getMessage());
                    $mapped = [];
                }
            }
        }

        // 3. reference_id (opcional pero clave para consulta/idempotencia)
        $referenceId = trim((string)($mapped['reference_id'] ?? $pedidoEnriquecido['numero_orden'] ?? ''));

        // 4. contactDetails (contactName requerido)
        $mappedContact = is_array($mapped['contactDetails'] ?? null) ? $mapped['contactDetails'] : [];
        $contactName = $this->firstNonEmpty([
            $mappedContact['contactName'] ?? '',
            $pedidoEnriquecido['destinatario'] ?? '',
        ]);
        if ($contactName === '') {
            throw new Exception(
                "DovExpress: El pedido #{$referenceId} no tiene nombre del destinatario (destinatario / contactDetails.contactName).",
                422
            );
        }

        $contactPhone = $this->firstNonEmpty([
            $mappedContact['contactPhone'] ?? '',
            $pedidoEnriquecido['telefono'] ?? '',
        ]);
        $contactPhone2 = $this->firstNonEmpty([
            $mappedContact['contactPhone2'] ?? '',
            $pedidoEnriquecido['telefono2'] ?? '',
            $pedidoEnriquecido['telefono_alterno'] ?? '',
        ]);

        $contactDetails = ['contactName' => $contactName];
        if ($contactPhone !== '') {
            $contactDetails['contactPhone'] = $contactPhone;
        }
        if ($contactPhone2 !== '') {
            $contactDetails['contactPhone2'] = $contactPhone2;
        }

        // 5. addressDetails (address + postalCode requeridos)
        $mappedAddr = is_array($mapped['addressDetails'] ?? null) ? $mapped['addressDetails'] : [];
        $address = $this->firstNonEmpty([
            $mappedAddr['address'] ?? '',
            $pedidoEnriquecido['direccion'] ?? '',
            $pedidoEnriquecido['Location'] ?? '',
            $pedidoEnriquecido['betweenStreets'] ?? '',
        ]);
        if ($address === '') {
            throw new Exception(
                "DovExpress: El pedido #{$referenceId} no tiene dirección de entrega (direccion / addressDetails.address).",
                422
            );
        }
        if (mb_strlen($address, 'UTF-8') > 2000) {
            $address = mb_substr($address, 0, 2000, 'UTF-8');
        }

        $postalCode = $this->firstNonEmpty([
            $mappedAddr['postalCode'] ?? '',
            $pedidoEnriquecido['codigo_postal'] ?? '',
            $pedidoEnriquecido['postalCode'] ?? '',
            $cfg['default_postal_code'],
        ]);
        if ($postalCode === '') {
            throw new Exception(
                "DovExpress: El pedido #{$referenceId} no tiene código postal de Costa Rica (codigo_postal / postalCode).",
                422
            );
        }

        $addressDetails = [
            'address'    => $address,
            'postalCode' => (string)$postalCode,
        ];

        $state = $this->firstNonEmpty([
            $mappedAddr['state'] ?? '',
            $pedidoEnriquecido['departamento'] ?? '',
            $pedidoEnriquecido['departmentName'] ?? '',
        ]);
        if ($state !== '') {
            $addressDetails['state'] = $state;
        }

        $region = $this->firstNonEmpty([
            $mappedAddr['region'] ?? '',
            $pedidoEnriquecido['municipio_nombre'] ?? '',
            $pedidoEnriquecido['municipalitiesName'] ?? '',
        ]);
        if ($region !== '') {
            $addressDetails['region'] = $region;
        }

        $city = $this->firstNonEmpty([
            $mappedAddr['city'] ?? '',
            $pedidoEnriquecido['barrio_nombre'] ?? '',
            $pedidoEnriquecido['Location'] ?? '',
        ]);
        if ($city !== '') {
            $addressDetails['city'] = $city;
        }

        $countryRaw = $this->firstNonEmpty([
            $mappedAddr['country'] ?? '',
            $pedidoEnriquecido['pais_codigo_iso'] ?? '',
            $pedidoEnriquecido['pais_nombre'] ?? '',
            $cfg['default_country'],
            'CR',
        ]);
        $addressDetails['country'] = self::resolveCountryIso2($countryRaw, $cfg['default_country'] ?: 'CR');

        // Coordenadas GPS opcionales (omitir si son 0 o inválidas)
        [$latVal, $lngVal] = $this->resolveCoordinates($mappedAddr, $pedidoEnriquecido);
        if ($latVal !== null && $lngVal !== null) {
            $addressDetails['lat'] = $latVal;
            $addressDetails['lng'] = $lngVal;
        }

        // Notas de entrega (evitar duplicar texto ya presente en address)
        $addrNotes = $this->resolveDeliveryNotes($mappedAddr, $pedidoEnriquecido, $address);
        if ($addrNotes !== '') {
            $addressDetails['notes'] = $addrNotes;
        }

        // 6. packageDetails
        //    IMPORTANTE: DovExpress exige packageDetails como objeto JSON (`{}` cuando está vacío)
        //    y concatena `product` + `products[]` si se envían juntos; nunca duplicarlos.
        $mappedPkg = is_array($mapped['packageDetails'] ?? null) ? $mapped['packageDetails'] : [];
        $pkgDetails = [];

        $productsOut = $this->buildProductsArray($mappedPkg, $productosActual);
        if (!empty($productsOut)) {
            $pkgDetails['products'] = $productsOut;
        } else {
            // Solo usar packageDetails.product si el mapeo personalizado lo indicó explícitamente sin products[]
            $legacyProduct = trim((string)($mappedPkg['product'] ?? ''));
            if ($legacyProduct !== '') {
                $pkgDetails['product'] = $legacyProduct;
                if (isset($mappedPkg['quantity']) && is_numeric($mappedPkg['quantity']) && (int)$mappedPkg['quantity'] > 0) {
                    $pkgDetails['quantity'] = (int)$mappedPkg['quantity'];
                }
            }
        }

        // Tarifa por Matriz (solo cuando use_pricing_matrix = true)
        if (!empty($cfg['use_pricing_matrix'])) {
            $rawPeso = isset($mappedPkg['weightKg']) && is_numeric($mappedPkg['weightKg'])
                ? (float)$mappedPkg['weightKg']
                : (isset($pedidoEnriquecido['peso']) && is_numeric($pedidoEnriquecido['peso'])
                    ? self::convertWeightToKg((float)$pedidoEnriquecido['peso'], (string)($pedidoEnriquecido['unidad_peso'] ?? 'kg'))
                    : (float)$cfg['default_weight_kg']);
            if ($rawPeso <= 0) {
                $rawPeso = (float)$cfg['default_weight_kg'];
            }

            $lengthCm = $this->positiveFloat($mappedPkg['lengthCm'] ?? $pedidoEnriquecido['largo'] ?? $cfg['default_length_cm']);
            $widthCm  = $this->positiveFloat($mappedPkg['widthCm'] ?? $pedidoEnriquecido['ancho'] ?? $cfg['default_width_cm']);
            $heightCm = $this->positiveFloat($mappedPkg['heightCm'] ?? $pedidoEnriquecido['alto'] ?? $cfg['default_height_cm']);

            if ($rawPeso <= 0 || $lengthCm <= 0 || $widthCm <= 0 || $heightCm <= 0) {
                throw new Exception(
                    "DovExpress (Tarifa por Matriz): El pedido #{$referenceId} requiere weightKg, lengthCm, widthCm y heightCm mayores a 0.",
                    422
                );
            }

            $pkgDetails['weightKg'] = round($rawPeso, 3);
            $pkgDetails['lengthCm'] = round($lengthCm, 2);
            $pkgDetails['widthCm']  = round($widthCm, 2);
            $pkgDetails['heightCm'] = round($heightCm, 2);
        }

        // Garantizar objeto JSON `{}` cuando no hay campos en packageDetails
        $packageDetailsPayload = empty($pkgDetails) ? new stdClass() : $pkgDetails;

        // 7. Ensamblar payload final
        $payload = [];
        if ($referenceId !== '') {
            $payload['reference_id'] = $referenceId;
        }
        $payload['contactDetails'] = $contactDetails;
        $payload['addressDetails'] = $addressDetails;
        $payload['packageDetails'] = $packageDetailsPayload;

        // COD contra entrega
        if (!empty($cfg['enable_cod'])) {
            $codRaw = $mapped['cod'] ?? $pedidoEnriquecido['precio_total_local'] ?? null;
            if (is_numeric($codRaw) && (float)$codRaw > 0) {
                $payload['cod'] = round((float)$codRaw, 2);
            }
        }

        // Campos opcionales de Tarifa por Matriz / cuenta
        $explicitPayer = strtoupper(trim((string)($mapped['payer'] ?? $pedidoEnriquecido['payer'] ?? '')));
        if (!empty($cfg['use_pricing_matrix'])) {
            $payerFinal = in_array($explicitPayer, ['SENDER', 'RECIPIENT'], true) ? $explicitPayer : $cfg['payer'];
            $payload['payer'] = $payerFinal;
        } elseif (in_array($explicitPayer, ['SENDER', 'RECIPIENT'], true)) {
            $payload['payer'] = $explicitPayer;
        } elseif ($cfg['payer'] === 'RECIPIENT') {
            $payload['payer'] = 'RECIPIENT';
        }

        $districtId = $this->firstNonEmpty([
            $mapped['districtId'] ?? '',
            $pedidoEnriquecido['districtId'] ?? '',
            $cfg['district_id'],
        ]);
        if ($districtId !== '') {
            $payload['districtId'] = $districtId;
        }

        $pickupDate = $this->resolveExpectedPickupDate(
            $mapped['expected_pickup_date'] ?? ($cfg['send_expected_pickup_date'] ? ($pedidoEnriquecido['fecha_entrega'] ?? null) : null)
        );
        if ($pickupDate !== null) {
            $payload['expected_pickup_date'] = $pickupDate;
        }

        // notes raíz solo si addressDetails.notes está vacío y hay un valor explícito
        if (empty($addressDetails['notes'])) {
            $rootNotes = $this->firstNonEmpty([
                $mapped['notes'] ?? '',
                $pedidoEnriquecido['_referencia_extendida'] ?? '',
            ]);
            if ($rootNotes !== '') {
                $payload['notes'] = $rootNotes;
            }
        }

        return $payload;
    }

    /**
     * Crear la orden/guía en DovExpress (POST /api/orders/create).
     *
     * Maneja HTTP 200 OK (no 201), extracción de `data.code` (`DOV_######`),
     * idempotencia automática ante 409 ORDER_ALREADY_EXISTS y fallos ambiguos
     * (HTTP >= 500, http_status === 0 o error de red/timeout) y persistencia en `forwarding_guias`.
     */
    public function createOrder(array $pedido, array $productos, array $authData)
    {
        $auth   = !empty($authData['token']) ? $authData : $this->authenticate();
        $cfg    = $this->getEffectiveConfig();
        $apiKey = (string)$auth['token'];

        $payload = $this->mapearCampos($pedido, $productos, $auth);
        $url     = $this->buildEndpointUrl($cfg['order_endpoint']);

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'api-key: ' . $apiKey,
        ];

        $response             = $this->executeRequest('POST', $url, $headers, $payload, 30);
        $originalLastResponse = $this->lastResponse;
        $httpStatus           = (int)($response['http_status'] ?? 0);
        $networkError         = !empty($response['error']) ? (string)$response['error'] : null;
        $decoded              = is_array($response['decoded']) ? $response['decoded'] : [];
        $reconciled           = false;

        // Idempotencia ante 409 Conflict (ORDER_ALREADY_EXISTS) o fallos ambiguos (HTTP >= 500 / red / timeout)
        $errorCode          = strtoupper(trim((string)($decoded['errorCode'] ?? '')));
        $isConflict         = ($httpStatus === 409 || $errorCode === 'ORDER_ALREADY_EXISTS');
        $isAmbiguousFailure = ($networkError !== null || $httpStatus === 0 || $httpStatus >= 500);

        if ($isConflict || $isAmbiguousFailure) {
            $refToLookup = trim((string)($payload['reference_id'] ?? $decoded['data']['reference_id'] ?? ''));
            if ($refToLookup !== '') {
                try {
                    $existingOrder = $this->getOrderByReference($refToLookup, $auth);
                    $foundCode     = is_array($existingOrder) ? trim((string)($existingOrder['code'] ?? '')) : '';
                    $foundRef      = is_array($existingOrder) ? trim((string)($existingOrder['reference_id'] ?? '')) : '';

                    if ($foundCode !== '' && ($foundRef === '' || $foundRef === $refToLookup)) {
                        if ($isConflict) {
                            $recoveryMessage = 'Order Recovered (409 Idempotent)';
                        } elseif ($networkError !== null || $httpStatus === 0) {
                            $recoveryMessage = 'Order Recovered (Network/Timeout Idempotent)';
                        } else {
                            $recoveryMessage = "Order Recovered (HTTP {$httpStatus} Idempotent)";
                        }

                        $originalErrSummary = $networkError !== null
                            ? (string)self::sanitizeSensitiveData($networkError)
                            : $this->extractErrorMessage($decoded, (string)($response['body'] ?? ''), $httpStatus);

                        $decoded = [
                            'success' => true,
                            'message' => $recoveryMessage,
                            'data'    => [
                                'code'        => $foundCode,
                                'referenceId' => $foundRef !== '' ? $foundRef : $refToLookup,
                                'id'          => $existingOrder['id'] ?? null,
                            ],
                            'recovered_from' => [
                                'original_http_status' => $httpStatus,
                                'original_error'       => $originalErrSummary,
                            ],
                        ];
                        $httpStatus   = 200;
                        $networkError = null;
                        $reconciled   = true;
                    }
                } catch (Exception $eLookup) {
                    error_log('DovExpress createOrder lookup idempotente aviso: ' . $eLookup->getMessage());
                }

                // Restaurar respuesta original del POST si no se pudo conciliar, para no contaminar
                // forwarding_log ni reclasificar errores 5xx/timeout como 401 "Orden no encontrada".
                if (!$reconciled) {
                    $this->lastResponse = $originalLastResponse;
                }
            }
        }

        if ($networkError !== null) {
            throw new Exception('DovExpress createOrder error de red: ' . self::sanitizeSensitiveData($networkError));
        }

        if ($httpStatus === 401) {
            $msg = $this->extractErrorMessage($decoded, (string)($response['body'] ?? ''), 401);
            throw new Exception("DovExpress createOrder (HTTP 401): {$msg}", 401);
        }

        $isSuccess = ($httpStatus === 200 || $httpStatus === 201) && !empty($decoded['success']);
        if (!$isSuccess) {
            $errMsg = $this->extractErrorMessage($decoded, (string)($response['body'] ?? ''), $httpStatus);
            $prefix = $errorCode !== '' ? "[{$errorCode}] " : '';
            throw new Exception("DovExpress createOrder falló (HTTP {$httpStatus}): {$prefix}{$errMsg}", $httpStatus ?: 400);
        }

        $dataNode   = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $dovCode    = trim((string)($dataNode['code'] ?? ''));
        $internalId = trim((string)($dataNode['id'] ?? ''));
        $refIdOut   = $dataNode['referenceId'] ?? ($payload['reference_id'] ?? null);
        $pricing    = is_array($dataNode['pricing'] ?? null) ? $dataNode['pricing'] : null;

        $externalId = $dovCode !== '' ? $dovCode : ($internalId !== '' ? $internalId : (string)$refIdOut);

        $idPedido = (int)($pedido['id'] ?? 0);
        $numOrden = trim((string)($pedido['numero_orden'] ?? $refIdOut ?? ''));
        if ($idPedido > 0 && $this->providerId && $externalId !== '') {
            $this->registrarGuiaLocal($idPedido, $numOrden, $externalId, $internalId);
        }

        $sanitizedResp = self::sanitizeSensitiveData($decoded);

        return [
            'success'            => true,
            'external_order_id'  => $externalId,
            'numero_guia'        => $dovCode !== '' ? $dovCode : $externalId,
            'tracking_number'    => $dovCode !== '' ? $dovCode : $externalId,
            'dov_internal_id'    => $internalId !== '' ? $internalId : null,
            'reference_id'       => $refIdOut,
            'pricing'            => $pricing,
            'order_created'      => true,
            'guide_generated'    => ($dovCode !== ''),
            'tracking_generated' => ($dovCode !== ''),
            'reconciled'         => $reconciled,
            'response'           => $sanitizedResp,
            'http_status'        => $httpStatus,
        ];
    }

    /**
     * Consultar una guía por su reference_id o código DOV (GET /api/orders/reference/:reference).
     *
     * Nota del contrato OpenAPI: DovExpress devuelve 401 con message "Orden no encontrada"
     * cuando la referencia no existe o pertenece a otro cliente (NO 404).
     * Ese caso devuelve null sin lanzarse como error de autenticación.
     */
    public function getOrderByReference(string $reference, array $authData = []): ?array
    {
        $cleanRef = trim($reference);
        if ($cleanRef === '') {
            throw new InvalidArgumentException('DovExpress getOrderByReference: referencia vacía.');
        }

        $auth = !empty($authData['token']) ? $authData : $this->authenticate();
        $url  = $this->buildEndpointUrl(self::DEFAULT_ORDER_REF_ENDPOINT . '/' . rawurlencode($cleanRef));

        return $this->fetchSingleOrder($url, (string)$auth['token'], 'getOrderByReference');
    }

    /**
     * Consultar una guía por su UUID interno (GET /api/orders/:id).
     */
    public function getOrderById(string $orderUuid, array $authData = []): ?array
    {
        $cleanId = trim($orderUuid);
        if ($cleanId === '') {
            throw new InvalidArgumentException('DovExpress getOrderById: id vacío.');
        }

        $auth = !empty($authData['token']) ? $authData : $this->authenticate();
        $url  = $this->buildEndpointUrl(self::DEFAULT_ORDER_ID_ENDPOINT . '/' . rawurlencode($cleanId));

        return $this->fetchSingleOrder($url, (string)$auth['token'], 'getOrderById');
    }

    /**
     * Listar catálogo oficial de estados (GET /api/statuses).
     */
    public function getStatuses(array $authData = []): array
    {
        $auth = !empty($authData['token']) ? $authData : $this->authenticate();
        $cfg  = $this->getEffectiveConfig();
        $url  = $this->buildEndpointUrl($cfg['statuses_endpoint']);

        $res = $this->executeRequest('GET', $url, [
            'Accept: application/json',
            'api-key: ' . $auth['token'],
        ], null, 20);

        if (!empty($res['error'])) {
            throw new Exception('DovExpress getStatuses error de red: ' . self::sanitizeSensitiveData($res['error']));
        }

        $status  = (int)($res['http_status'] ?? 0);
        $decoded = is_array($res['decoded']) ? $res['decoded'] : [];
        if ($status !== 200 || empty($decoded['success'])) {
            $detail = $this->extractErrorMessage($decoded, (string)($res['body'] ?? ''), $status);
            throw new Exception("DovExpress getStatuses falló (HTTP {$status}): {$detail}", $status ?: 500);
        }

        return is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    }

    /**
     * Consultar webhook registrado para este cliente (GET /api/webhook).
     */
    public function getWebhook(array $authData = []): ?array
    {
        $auth = !empty($authData['token']) ? $authData : $this->authenticate();
        $cfg  = $this->getEffectiveConfig();
        $url  = $this->buildEndpointUrl($cfg['webhook_endpoint']);

        $res = $this->executeRequest('GET', $url, [
            'Accept: application/json',
            'api-key: ' . $auth['token'],
        ], null, 15);

        if (!empty($res['error'])) {
            throw new Exception('DovExpress getWebhook error de red: ' . self::sanitizeSensitiveData($res['error']));
        }

        $status  = (int)($res['http_status'] ?? 0);
        $decoded = is_array($res['decoded']) ? $res['decoded'] : [];
        if ($status !== 200 || empty($decoded['success'])) {
            $detail = $this->extractErrorMessage($decoded, (string)($res['body'] ?? ''), $status);
            throw new Exception("DovExpress getWebhook falló (HTTP {$status}): {$detail}", $status ?: 500);
        }

        return is_array($decoded['data'] ?? null) ? $decoded['data'] : null;
    }

    /**
     * Registrar o actualizar la URL de webhook (PUT /api/webhook — upsert).
     */
    public function setWebhook(string $webhookUrl, array $authData = []): array
    {
        $cleanUrl = trim($webhookUrl);
        if ($cleanUrl === '' || !filter_var($cleanUrl, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('DovExpress setWebhook: La URL del webhook debe ser absoluta y válida.');
        }

        $auth = !empty($authData['token']) ? $authData : $this->authenticate();
        $cfg  = $this->getEffectiveConfig();
        $url  = $this->buildEndpointUrl($cfg['webhook_endpoint']);

        $res = $this->executeRequest('PUT', $url, [
            'Content-Type: application/json',
            'Accept: application/json',
            'api-key: ' . $auth['token'],
        ], ['url' => $cleanUrl], 15);

        if (!empty($res['error'])) {
            throw new Exception('DovExpress setWebhook error de red: ' . self::sanitizeSensitiveData($res['error']));
        }

        $status  = (int)($res['http_status'] ?? 0);
        $decoded = is_array($res['decoded']) ? $res['decoded'] : [];
        if ($status !== 200 || empty($decoded['success'])) {
            $detail = $this->extractErrorMessage($decoded, (string)($res['body'] ?? ''), $status);
            throw new Exception("DovExpress setWebhook falló (HTTP {$status}): {$detail}", $status ?: 400);
        }

        return $decoded;
    }

    /**
     * Eliminar el webhook registrado (DELETE /api/webhook).
     * Nota: es el único endpoint cuya respuesta no incluye la clave `data`.
     */
    public function deleteWebhook(array $authData = []): array
    {
        $auth = !empty($authData['token']) ? $authData : $this->authenticate();
        $cfg  = $this->getEffectiveConfig();
        $url  = $this->buildEndpointUrl($cfg['webhook_endpoint']);

        $res = $this->executeRequest('DELETE', $url, [
            'Accept: application/json',
            'api-key: ' . $auth['token'],
        ], null, 15);

        if (!empty($res['error'])) {
            throw new Exception('DovExpress deleteWebhook error de red: ' . self::sanitizeSensitiveData($res['error']));
        }

        $status  = (int)($res['http_status'] ?? 0);
        $decoded = is_array($res['decoded']) ? $res['decoded'] : [];
        if ($status !== 200 || empty($decoded['success'])) {
            $detail = $this->extractErrorMessage($decoded, (string)($res['body'] ?? ''), $status);
            throw new Exception("DovExpress deleteWebhook falló (HTTP {$status}): {$detail}", $status ?: 500);
        }

        return $decoded;
    }

    // =========================================================================
    // MÉTODOS PRIVADOS
    // =========================================================================

    private function fetchSingleOrder(string $url, string $apiKey, string $opName): ?array
    {
        $res = $this->executeRequest('GET', $url, [
            'Accept: application/json',
            'api-key: ' . $apiKey,
        ], null, 25);

        if (!empty($res['error'])) {
            throw new Exception("DovExpress {$opName} error de red: " . self::sanitizeSensitiveData($res['error']));
        }

        $status  = (int)($res['http_status'] ?? 0);
        $decoded = is_array($res['decoded']) ? $res['decoded'] : [];
        $rawBody = (string)($res['body'] ?? '');
        $detail  = $this->extractErrorMessage($decoded, $rawBody, $status);

        // En GET /api/orders/*, 401 con "Orden no encontrada" significa que no existe o es de otro cliente (no es API key inválida)
        if ($status === 401) {
            if (stripos($detail, 'orden no encontrada') !== false) {
                return null;
            }
            throw new Exception("DovExpress {$opName} (HTTP 401): {$detail}", 401);
        }

        if ($status === 404) {
            return null;
        }

        if ($status === 429) {
            throw new Exception("DovExpress {$opName} (HTTP 429): {$detail}", 429);
        }

        if ($status !== 200 || empty($decoded['success'])) {
            throw new Exception("DovExpress {$opName} falló (HTTP {$status}): {$detail}", $status ?: 500);
        }

        return is_array($decoded['data'] ?? null) ? $decoded['data'] : null;
    }

    private function enriquecerPedidoParaMapeo(array $pedido, array $productos, array $cfg): array
    {
        $out = $pedido;
        $out['productos'] = $productos;

        // Resolver campos geográficos cuando vienen como texto en _raw_id_* o alias (carga masiva Excel / API)
        $rawDepto = $out['_raw_id_departamento'] ?? null;
        $deptoTxt = $this->firstNonEmpty([
            $out['departamento'] ?? '',
            $out['departmentName'] ?? '',
            (!empty($rawDepto) && !is_numeric($rawDepto)) ? (string)$rawDepto : '',
        ]);
        if ($deptoTxt !== '') {
            $out['departamento']   = $deptoTxt;
            $out['departmentName'] = $deptoTxt;
        }

        $rawMuni = $out['_raw_id_municipio'] ?? null;
        $muniTxt = $this->firstNonEmpty([
            $out['municipio_nombre'] ?? '',
            $out['municipalitiesName'] ?? '',
            (!empty($out['municipio']) && !is_numeric($out['municipio'])) ? (string)$out['municipio'] : '',
            (!empty($rawMuni) && !is_numeric($rawMuni)) ? (string)$rawMuni : '',
        ]);
        if ($muniTxt !== '') {
            $out['municipio_nombre']   = $muniTxt;
            $out['municipalitiesName'] = $muniTxt;
        }

        $rawBarrio = $out['_raw_id_barrio'] ?? null;
        $barrioTxt = $this->firstNonEmpty([
            $out['barrio_nombre'] ?? '',
            $out['Location'] ?? '',
            (!empty($out['barrio']) && !is_numeric($out['barrio'])) ? (string)$out['barrio'] : '',
            (!empty($rawBarrio) && !is_numeric($rawBarrio)) ? (string)$rawBarrio : '',
        ]);
        if ($barrioTxt !== '') {
            $out['barrio_nombre'] = $barrioTxt;
            if (empty($out['Location'])) {
                $out['Location'] = $barrioTxt;
            }
        }

        $out['_config_default_country'] = $cfg['default_country'];
        $out['_config_payer']           = $cfg['payer'];
        $out['_config_default_weight']  = $cfg['default_weight_kg'];
        $out['_config_default_length']  = $cfg['default_length_cm'];
        $out['_config_default_width']   = $cfg['default_width_cm'];
        $out['_config_default_height']  = $cfg['default_height_cm'];

        return $out;
    }

    private function buildProductsArray(array $mappedPkg, array $productosActual): array
    {
        $productsOut = [];

        if (!empty($mappedPkg['products']) && is_array($mappedPkg['products'])) {
            foreach ($mappedPkg['products'] as $mp) {
                if (!is_array($mp)) {
                    continue;
                }
                $qty = (int)($mp['quantity'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }
                $prodStr = trim((string)($mp['product'] ?? ''));
                $nameStr = trim((string)($mp['name'] ?? ''));
                $label   = $prodStr !== '' ? $prodStr : ($nameStr !== '' ? $nameStr : 'Producto');
                $productsOut[] = [
                    'product'  => $label,
                    'name'     => $nameStr !== '' ? $nameStr : $label,
                    'quantity' => $qty,
                ];
            }
            if (!empty($productsOut)) {
                return $productsOut;
            }
        }

        foreach ($productosActual as $p) {
            if (!is_array($p)) {
                continue;
            }
            $qty = max(0, (int)($p['cantidad'] ?? 0) - (int)($p['cantidad_devuelta'] ?? 0));
            if ($qty <= 0) {
                continue;
            }
            $label = $this->firstNonEmpty([
                $p['producto_nombre'] ?? '',
                $p['nombre'] ?? '',
                $p['product'] ?? '',
                $p['name'] ?? '',
                $p['sku'] ?? '',
            ]);
            if ($label === '') {
                $label = 'Producto';
            }
            $productsOut[] = [
                'product'  => $label,
                'name'     => $label,
                'quantity' => $qty,
            ];
        }

        return $productsOut;
    }

    private function resolveCoordinates(array $mappedAddr, array $pedido): array
    {
        $latRaw = $mappedAddr['lat'] ?? $pedido['lat'] ?? null;
        $lngRaw = $mappedAddr['lng'] ?? $pedido['lng'] ?? null;

        if ((!is_numeric($latRaw) || !is_numeric($lngRaw)) && !empty($pedido['coordenadas'])) {
            $rawCoord = trim((string)$pedido['coordenadas']);
            if (preg_match('/POINT\(([^ ]+)\s+([^)]+)\)/i', $rawCoord, $m)) {
                // En MySQL ST_X / POINT(lng lat) o POINT(lat lng) según convención
                $c1 = (float)$m[1];
                $c2 = (float)$m[2];
                // Para Costa Rica lat ~ [8, 11.5], lng ~ [-86, -82]
                if ($c1 < 0 && $c2 > 0) {
                    $lngRaw = $c1;
                    $latRaw = $c2;
                } else {
                    $latRaw = $c1;
                    $lngRaw = $c2;
                }
            } elseif (preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/', $rawCoord, $m)) {
                $latRaw = (float)$m[1];
                $lngRaw = (float)$m[2];
            }
        }

        if (!is_numeric($latRaw) || !is_numeric($lngRaw)) {
            return [null, null];
        }

        $lat = (float)$latRaw;
        $lng = (float)$lngRaw;

        if ($lat == 0.0 || $lng == 0.0 || abs($lat) > 90 || abs($lng) > 180) {
            return [null, null];
        }

        return [round($lat, 6), round($lng, 6)];
    }

    private function resolveDeliveryNotes(array $mappedAddr, array $pedido, string $address): string
    {
        if (!empty($mappedAddr['notes']) && is_string($mappedAddr['notes'])) {
            return trim($mappedAddr['notes']);
        }

        $candidates = [
            trim((string)($pedido['comentario'] ?? '')),
            trim((string)($pedido['betweenStreets'] ?? '')),
            trim((string)($pedido['zona'] ?? '')),
        ];

        $parts = [];
        foreach ($candidates as $c) {
            if ($c === '') {
                continue;
            }
            if (stripos($address, $c) !== false) {
                continue;
            }
            if (!in_array($c, $parts, true)) {
                $parts[] = $c;
            }
        }

        return implode(' - ', $parts);
    }

    private function resolveExpectedPickupDate(?string $rawDate): ?string
    {
        $clean = trim((string)($rawDate ?? ''));
        if ($clean === '') {
            return null;
        }
        try {
            $tz = new DateTimeZone(self::TIMEZONE_CR);
            $dt = new DateTime($clean, $tz);
            $ymd = $dt->format('Y-m-d');
            $todayCr = (new DateTime('now', $tz))->format('Y-m-d');
            if ($ymd < $todayCr) {
                // Evitar 400 INVALID_PICKUP_DATE: omitir fechas pasadas para que DovExpress use hoy
                return null;
            }
            return $ymd;
        } catch (Exception $e) {
            return null;
        }
    }

    private function positiveFloat($val): float
    {
        return is_numeric($val) ? max(0.0, (float)$val) : 0.0;
    }

    private function firstNonEmpty(array $candidates): string
    {
        foreach ($candidates as $c) {
            $v = trim((string)($c ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    /**
     * Registra la guía generada en `forwarding_guias` usando el esquema oficial de migración 021.
     */
    private function registrarGuiaLocal(int $idPedido, string $numeroOrden, string $numeroGuia, string $uuidInterno): void
    {
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("
                INSERT INTO forwarding_guias
                    (id_pedido, id_provider, numero_orden, numero_guia, codigo_paquete, seguimiento_url)
                VALUES
                    (:id_pedido, :id_provider, :numero_orden, :numero_guia, :codigo_paquete, NULL)
                ON DUPLICATE KEY UPDATE
                    numero_orden   = VALUES(numero_orden),
                    codigo_paquete = COALESCE(VALUES(codigo_paquete), codigo_paquete),
                    updated_at     = CURRENT_TIMESTAMP
            ");
            $stmt->execute([
                ':id_pedido'      => $idPedido,
                ':id_provider'    => $this->providerId,
                ':numero_orden'   => $numeroOrden !== '' ? $numeroOrden : (string)$idPedido,
                ':numero_guia'    => mb_substr($numeroGuia, 0, 100, 'UTF-8'),
                ':codigo_paquete' => $uuidInterno !== '' ? mb_substr($uuidInterno, 0, 50, 'UTF-8') : null,
            ]);
        } catch (Throwable $e) {
            error_log('DovExpressProvider::registrarGuiaLocal aviso: ' . $e->getMessage());
        }
    }

    /**
     * Ejecutar petición HTTP (soportando cliente inyectado para tests unitarios).
     */
    protected function executeRequest(string $method, string $url, array $headers = [], ?array $body = null, int $timeout = 30): array
    {
        $rawBody = $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

        if ($this->customHttpClient !== null) {
            $res = call_user_func($this->customHttpClient, $method, $url, $headers, $rawBody, $timeout);
            $httpCode = (int)($res['http_status'] ?? $res['http_code'] ?? 0);
            $respBody = (string)($res['body'] ?? '');
            $decoded  = isset($res['decoded']) && is_array($res['decoded'])
                ? $res['decoded']
                : ($respBody !== '' ? json_decode($respBody, true) : null);
            $result = [
                'http_status' => $httpCode,
                'body'        => $respBody,
                'decoded'     => is_array($decoded) ? $decoded : null,
                'error'       => $res['error'] ?? null,
            ];
            $this->lastResponse = $result;
            return $result;
        }

        return $this->httpRequest($method, $url, $headers, $rawBody, $timeout);
    }

    private function extractErrorMessage(array $decoded, string $rawBody, int $httpStatus): string
    {
        $parts = [];
        if (!empty($decoded['message']) && is_string($decoded['message'])) {
            $parts[] = trim($decoded['message']);
        }

        if ((empty($decoded['errorCode']) || $httpStatus >= 500) && isset($decoded['code']) && (is_string($decoded['code']) || is_int($decoded['code']) || is_float($decoded['code']))) {
            $rawCode = trim((string)$decoded['code']);
            if ($rawCode !== '' && $rawCode !== '00' && $rawCode !== (string)$httpStatus) {
                $parts[] = "(code: {$rawCode})";
            }
        }

        if (!empty($decoded['data']) && is_array($decoded['data'])) {
            // Errores de validación de esquema (arreglo de incidencias con path y message)
            if (array_is_list($decoded['data'])) {
                $issues = [];
                foreach ($decoded['data'] as $issue) {
                    if (!is_array($issue)) {
                        continue;
                    }
                    $path = !empty($issue['path']) && is_array($issue['path']) ? implode('.', $issue['path']) : '';
                    $msg  = trim((string)($issue['message'] ?? ''));
                    if ($path !== '' && $msg !== '') {
                        $issues[] = "{$path}: {$msg}";
                    } elseif ($msg !== '') {
                        $issues[] = $msg;
                    }
                }
                if (!empty($issues)) {
                    $parts[] = implode('; ', $issues);
                }
            } elseif (!empty($decoded['data']['reference_id'])) {
                $parts[] = 'reference_id=' . $decoded['data']['reference_id'];
            }
        }

        $msg = trim(implode(' — ', array_unique($parts)));
        if ($msg !== '') {
            return (string)self::sanitizeSensitiveData($msg);
        }

        if (trim($rawBody) !== '') {
            return (string)self::sanitizeSensitiveData(mb_substr(trim($rawBody), 0, 300, 'UTF-8'));
        }

        return "HTTP {$httpStatus}";
    }
}

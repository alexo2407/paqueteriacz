<?php
/**
 * MailAmericasSVProvider — Driver de integración para MailAmericas El Salvador (API v1)
 *
 * Características principales:
 *  - Endpoints configurables para QA y Producción:
 *      QA:         https://qa.shipping.mlasalvador.com
 *      Producción: https://shipping.mlasalvador.com
 *  - Autenticación mediante query parameter `access_token` (nunca expuesto en logs ni errores).
 *  - Creación de orden y generación de etiqueta mediante POST /api/v1/admission?access_token=...
 *  - Service code configurable (por defecto: SALNDW00).
 *  - Homologación automática de los 14 departamentos de El Salvador a código ISO-2 (SS, LI, SA, etc.).
 *  - Resolución inteligente de `shipper`: prioridad a `pedido_recoleccion` si el pedido lo tiene,
 *    con respaldo en los parámetros por defecto configurados en el proveedor/regla.
 *  - Conversión automática de peso a kg (desde LB/G/KG), cálculo de CIF = declared_value + freight + insurance,
 *    y distribución proporcional de peso neto y valor declarado por ítem cuando faltan datos unitarios.
 *  - Persistencia local segura de etiquetas PDF/PNG/ZPL retornadas en base64 en `cache/labels/mailamericas_sv/`
 *    para evitar desbordar `forwarding_log.response_payload` (TEXT).
 *  - Consulta de eventos de rastreo por tracking number mediante `getEvents()` con endpoint configurable.
 */

require_once __DIR__ . '/BaseProvider.php';
require_once __DIR__ . '/../PayloadBuilderService.php';
require_once __DIR__ . '/../MailAmericasSVCatalogService.php';
require_once __DIR__ . '/../../modelo/forwarding.php';
require_once __DIR__ . '/../../modelo/conexion.php';

class MailAmericasSVProvider extends BaseProvider
{
    public const DEFAULT_QA_BASE_URL       = 'https://qa.shipping.mlasalvador.com';
    public const DEFAULT_PROD_BASE_URL     = 'https://shipping.mlasalvador.com';
    public const DEFAULT_ORDER_ENDPOINT    = '/api/v1/admission';
    public const DEFAULT_EVENTS_ENDPOINT   = 'https://tracking.mlasalvador.com/api/v2/events';
    public const DEFAULT_CANCEL_PROD_URL   = 'https://tracking.mlasalvador.com/api/v1/package/cancel';
    public const DEFAULT_CANCEL_QA_URL     = 'https://qa.tracking.mlasalvador.com/api/v1/package/cancel';
    public const DEFAULT_SERVICE_CODE      = 'SALNDW00';
    public const LABELS_RELATIVE_DIR       = 'cache/labels/mailamericas_sv';

    /**
     * Catálogo ISO 3166-2:SV de los 14 departamentos de El Salvador.
     */
    public const SV_DEPARTMENTS = [
        'AH' => 'Ahuachapán',
        'CA' => 'Cabañas',
        'CH' => 'Chalatenango',
        'CU' => 'Cuscatlán',
        'LI' => 'La Libertad',
        'MO' => 'Morazán',
        'PA' => 'La Paz',
        'SA' => 'Santa Ana',
        'SM' => 'San Miguel',
        'SO' => 'Sonsonate',
        'SS' => 'San Salvador',
        'SV' => 'San Vicente',
        'UN' => 'La Unión',
        'US' => 'Usulután',
    ];

    /** @var int|null ID del proveedor en forwarding_providers */
    private $providerId = null;

    /** @var callable|null Cliente HTTP inyectable para pruebas unitarias */
    private $customHttpClient = null;

    public function __construct($baseUrlOrRow, array $credentials = [], array $config = [])
    {
        if (is_array($baseUrlOrRow)) {
            $providerRow = $baseUrlOrRow;
            $baseUrl = (string)($providerRow['base_url'] ?? self::DEFAULT_QA_BASE_URL);
            $creds = is_string($providerRow['credentials'] ?? null)
                ? (json_decode($providerRow['credentials'], true) ?: [])
                : (is_array($providerRow['credentials'] ?? null) ? $providerRow['credentials'] : []);
            $cfg = array_merge(
                is_string($providerRow['default_config'] ?? null) ? (json_decode($providerRow['default_config'], true) ?: []) : [],
                $credentials
            );
            parent::__construct($baseUrl, $creds, $cfg);
            $this->providerId = isset($providerRow['id']) ? (int)$providerRow['id'] : (isset($cfg['id_provider']) ? (int)$cfg['id_provider'] : null);
        } else {
            parent::__construct((string)$baseUrlOrRow, $credentials, $config);
            $this->providerId = isset($config['id_provider']) ? (int)$config['id_provider'] : null;
        }

        // Si alguien pegó la URL completa con ?access_token=..., extraer el token si no vino en credenciales
        $extractedToken = self::extractAccessTokenFromUrl($this->baseUrl);
        if ($extractedToken !== '' && $this->getAccessToken() === '') {
            $this->credentials['access_token'] = $extractedToken;
        }

        $this->baseUrl = self::normalizeBaseUrl($this->baseUrl);
    }

    /**
     * Inyectar cliente HTTP mock/stub para pruebas unitarias.
     * Firma: function(string $method, string $url, array $headers, ?string $rawBody, int $timeout): array
     */
    public function setHttpClient(?callable $httpClient): void
    {
        $this->customHttpClient = $httpClient;
    }

    /**
     * Extraer access_token de una URL si el usuario la pegó completa desde el correo/Postman.
     */
    public static function extractAccessTokenFromUrl(string $rawUrl): string
    {
        $query = (string)parse_url(trim($rawUrl), PHP_URL_QUERY);
        if ($query === '') {
            return '';
        }
        parse_str($query, $params);
        return trim((string)($params['access_token'] ?? ''));
    }

    /**
     * Normalizar la URL base eliminando query string y sufijos /api/v1/admission o /api/v1/events.
     */
    public static function normalizeBaseUrl(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if ($url === '') {
            return self::DEFAULT_QA_BASE_URL;
        }

        // Quitar query string si venía pegado
        $qPos = strpos($url, '?');
        if ($qPos !== false) {
            $url = substr($url, 0, $qPos);
        }

        $url = rtrim($url, '/');

        // Remover sufijos de endpoint si el usuario pegó la URL completa del endpoint
        $url = preg_replace('#/api/v1/(admission|events|tracking)(/.*)?$#i', '', $url);
        $url = rtrim((string)$url, '/');

        return $url !== '' ? $url : self::DEFAULT_QA_BASE_URL;
    }

    /**
     * Construye URL completa del endpoint adjuntando access_token y parámetros query sin duplicarlos.
     */
    public function buildEndpointUrl(string $endpoint, array $queryParams = [], ?string $accessToken = null): string
    {
        $base = self::normalizeBaseUrl($this->baseUrl);

        // Permitir endpoint absoluto si el usuario configuró una URL completa en events_endpoint
        if (preg_match('#^https?://#i', trim($endpoint))) {
            $fullUrl = trim($endpoint);
        } else {
            $cleanEp = '/' . ltrim(trim($endpoint), '/');
            $fullUrl = $base . $cleanEp;
        }

        // Parsear query params existentes en el endpoint
        $existingQuery = [];
        $qPos = strpos($fullUrl, '?');
        if ($qPos !== false) {
            parse_str(substr($fullUrl, $qPos + 1), $existingQuery);
            $fullUrl = substr($fullUrl, 0, $qPos);
        }

        $mergedQuery = array_merge($existingQuery, $queryParams);
        $token = $accessToken !== null ? trim($accessToken) : $this->getAccessToken();
        if ($token !== '' && empty($mergedQuery['access_token'])) {
            $mergedQuery['access_token'] = $token;
        }

        if (!empty($mergedQuery)) {
            $fullUrl .= '?' . http_build_query($mergedQuery);
        }

        return $fullUrl;
    }

    /**
     * Obtener access_token desde credenciales o config.
     */
    public function getAccessToken(): string
    {
        return trim((string)(
            $this->credentials['access_token']
            ?? $this->credentials['api_key']
            ?? $this->credentials['apiKey']
            ?? $this->credentials['password']
            ?? $this->config['access_token']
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

        $returnsAllowed = strtoupper(trim((string)($merged['returns_allowed'] ?? 'N')));
        if (!in_array($returnsAllowed, ['Y', 'N'], true)) {
            $returnsAllowed = 'N';
        }

        $ddp = strtoupper(trim((string)($merged['delivery_duties_paid'] ?? 'Y')));
        if (!in_array($ddp, ['Y', 'N'], true)) {
            $ddp = 'Y';
        }

        $labelFormat = strtolower(trim((string)($merged['label_format'] ?? 'pdf')));
        if ($labelFormat === '') {
            $labelFormat = 'pdf';
        }

        $service = trim((string)($merged['service'] ?? $merged['shipping_method'] ?? self::DEFAULT_SERVICE_CODE));
        if ($service === '') {
            $service = self::DEFAULT_SERVICE_CODE;
        }

        $eventsEpRaw = trim((string)($merged['events_endpoint'] ?? $merged['auth_endpoint'] ?? ''));
        if ($eventsEpRaw === '' || $eventsEpRaw === '/api/v1/events') {
            $eventsEpRaw = self::DEFAULT_EVENTS_ENDPOINT;
        }

        $defaultCancelUrl = (stripos($this->baseUrl, 'qa.') !== false)
            ? self::DEFAULT_CANCEL_QA_URL
            : self::DEFAULT_CANCEL_PROD_URL;
        $cancelEpRaw = trim((string)($merged['cancel_endpoint'] ?? '')) ?: $defaultCancelUrl;

        return [
            'order_endpoint'       => trim((string)($merged['order_endpoint'] ?? self::DEFAULT_ORDER_ENDPOINT)) ?: self::DEFAULT_ORDER_ENDPOINT,
            'events_endpoint'      => $eventsEpRaw,
            'cancel_endpoint'      => $cancelEpRaw,
            'service'              => $service,
            'label_format'         => $labelFormat,
            'returns_allowed'      => $returnsAllowed,
            'delivery_duties_paid' => $ddp,
            'enable_cod'           => filter_var($merged['enable_cod'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'cod_currency'         => strtoupper(trim((string)($merged['cod_currency'] ?? 'USD'))) ?: 'USD',
            // Shipper defaults (respaldo cuando el pedido no tiene pedido_recoleccion)
            'shipper_name'         => trim((string)(($merged['shipper_name'] ?? '') !== '' ? $merged['shipper_name'] : ($merged['store_channel'] ?? ''))),
            'shipper_contact_name' => trim((string)($merged['shipper_contact_name'] ?? '')),
            'shipper_email'        => trim((string)($merged['shipper_email'] ?? '')),
            'shipper_phone'        => trim((string)($merged['shipper_phone'] ?? '')),
            'shipper_address1'     => trim((string)($merged['shipper_address1'] ?? '')),
            'shipper_city'         => trim((string)($merged['shipper_city'] ?? 'SAN SALVADOR')) ?: 'SAN SALVADOR',
            'shipper_state'        => self::resolveSvStateCode((string)($merged['shipper_state'] ?? 'SS'), 'SS'),
            'shipper_postal_code'  => trim((string)($merged['shipper_postal_code'] ?? '1101')) ?: '1101',
            'shipper_country'      => strtoupper(trim((string)($merged['shipper_country'] ?? 'SV'))) ?: 'SV',
            // Buyer defaults
            'default_buyer_id'     => trim((string)($merged['default_buyer_id'] ?? '')),
            'default_buyer_email'  => trim((string)($merged['default_buyer_email'] ?? 'notificaciones@rutaex.com')) ?: 'notificaciones@rutaex.com',
            'default_city'         => trim((string)($merged['default_city'] ?? 'SAN SALVADOR')) ?: 'SAN SALVADOR',
            'default_state'        => self::resolveSvStateCode((string)($merged['default_state'] ?? 'SS'), 'SS'),
            'default_postal_code'  => trim((string)($merged['default_postal_code'] ?? '1101')) ?: '1101',
            'default_country'      => strtoupper(trim((string)($merged['default_country'] ?? 'SV'))) ?: 'SV',
            // Package & Items defaults
            'measurement_unit'     => strtolower(trim((string)($merged['measurement_unit'] ?? 'cm'))) ?: 'cm',
            'weight_unit'          => strtolower(trim((string)($merged['weight_unit'] ?? 'kg'))) ?: 'kg',
            'default_height'       => is_numeric($merged['default_height'] ?? null) ? (float)$merged['default_height'] : 10.0,
            'default_width'        => is_numeric($merged['default_width'] ?? null) ? (float)$merged['default_width'] : 10.0,
            'default_length'       => is_numeric($merged['default_length'] ?? null) ? (float)$merged['default_length'] : 10.0,
            'default_weight'       => is_numeric($merged['default_weight'] ?? null) && (float)$merged['default_weight'] > 0 ? (float)$merged['default_weight'] : 0.5,
            'default_declared_value' => is_numeric($merged['default_declared_value'] ?? null) && (float)$merged['default_declared_value'] > 0 ? (float)$merged['default_declared_value'] : 10.0,
            'default_freight'      => is_numeric($merged['default_freight'] ?? null) ? (float)$merged['default_freight'] : 0.0,
            'default_insurance'    => is_numeric($merged['default_insurance'] ?? null) ? (float)$merged['default_insurance'] : 0.0,
            'default_hs_code'      => trim((string)($merged['default_hs_code'] ?? '999999')) ?: '999999',
        ];
    }

    /**
     * Oculta access_token y datos sensibles de arreglos o URLs antes de registrar en logs/errores.
     *
     * @param mixed $data
     * @return mixed
     */
    public static function sanitizeSensitiveData($data)
    {
        $sensitiveKeys = ['access_token', 'token', 'api_key', 'apikey', 'password', 'secret', 'webhook_secret', 'authorization'];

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
            return preg_replace('/(access_token=)[^&\s"\']+/i', '$1***REDACTED***', $data);
        }

        return $data;
    }

    /**
     * Normalizar texto sin acentos para comparación geográfica.
     */
    private static function normalizeGeoText(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $map = [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        ];
        $text = strtr($text, $map);
        $text = preg_replace('/[^a-z0-9\s]/', ' ', $text);
        return trim((string)preg_replace('/\s+/', ' ', (string)$text));
    }

    /**
     * Convertir un departamento de El Salvador (nombre o código) a código ISO-2 (ej: "San Salvador" -> "SS").
     */
    public static function resolveSvStateCode(string $rawState, string $fallback = 'SS'): string
    {
        $raw = trim($rawState);
        if ($raw === '') {
            return strtoupper($fallback);
        }

        $upper = strtoupper($raw);
        // Quitar prefijo SV- si viene en formato ISO completo (ej: SV-SS)
        if (strpos($upper, 'SV-') === 0 && strlen($upper) === 5) {
            $upper = substr($upper, 3);
        }

        if (isset(self::SV_DEPARTMENTS[$upper])) {
            return $upper;
        }

        $norm = self::normalizeGeoText($raw);
        // Mapa normalizado con alias frecuentes
        $lookup = [
            'ahuachapan'   => 'AH',
            'cabanas'      => 'CA',
            'chalatenango' => 'CH',
            'cuscatlan'    => 'CU',
            'la libertad'  => 'LI',
            'libertad'     => 'LI',
            'morazan'      => 'MO',
            'la paz'       => 'PA',
            'paz'          => 'PA',
            'santa ana'    => 'SA',
            'san miguel'   => 'SM',
            'sonsonate'    => 'SO',
            'san salvador' => 'SS',
            'san vicente'  => 'SV',
            'la union'     => 'UN',
            'union'        => 'UN',
            'usulutan'     => 'US',
        ];

        if (isset($lookup[$norm])) {
            return $lookup[$norm];
        }

        // Búsqueda parcial (ej: "Depto. de San Salvador")
        foreach ($lookup as $name => $code) {
            if (strpos($norm, $name) !== false) {
                return $code;
            }
        }

        // Si es un código de 2 letras ya proporcionado, devolverlo en mayúsculas
        if (preg_match('/^[A-Z]{2}$/', $upper)) {
            return $upper;
        }

        return strtoupper($fallback);
    }

    /**
     * Convertir nombre o código de país a ISO-2 (por defecto SV para El Salvador).
     */
    public static function resolveCountryIso2(string $rawCountry, string $fallback = 'SV'): string
    {
        $raw = trim($rawCountry);
        if ($raw === '') {
            return strtoupper($fallback);
        }
        $upper = strtoupper($raw);
        if (preg_match('/^[A-Z]{2}$/', $upper)) {
            return $upper;
        }
        $norm = self::normalizeGeoText($raw);
        $map = [
            'el salvador' => 'SV',
            'salvador'    => 'SV',
            'slv'         => 'SV',
            'guatemala'   => 'GT',
            'honduras'    => 'HN',
            'nicaragua'   => 'NI',
            'costa rica'  => 'CR',
            'panama'      => 'PA',
            'mexico'      => 'MX',
            'estados unidos' => 'US',
            'united states'  => 'US',
            'usa'         => 'US',
        ];
        return $map[$norm] ?? strtoupper($fallback);
    }

    /**
     * Convierte peso a kilogramos según la unidad recibida (KG, LB, G, OZ).
     */
    public static function convertWeightToKg(float $weight, string $unit = 'kg'): float
    {
        if ($weight <= 0) {
            return 0.0;
        }
        $u = strtolower(trim($unit));
        switch ($u) {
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
     * Formatear sale_date en ISO 8601 con zona horaria de El Salvador (-06:00).
     */
    public static function formatSaleDate(?string $rawDate = null): string
    {
        try {
            $tz = new DateTimeZone('America/El_Salvador');
            $dt = ($rawDate !== null && trim($rawDate) !== '')
                ? new DateTime($rawDate, $tz)
                : new DateTime('now', $tz);
            $dt->setTimezone($tz);
            return $dt->format('Y-m-d\TH:i:sP');
        } catch (Exception $e) {
            return date('Y-m-d\TH:i:s') . '-06:00';
        }
    }

    /**
     * Autenticación (validación local de access_token).
     * MailAmericas El Salvador autentica cada llamada con ?access_token=... sin endpoint de login previo.
     */
    public function authenticate()
    {
        $token = $this->getAccessToken();
        if ($token === '') {
            throw new Exception(
                'MailAmericas El Salvador: Falta configurar el access_token en el proveedor.',
                401
            );
        }

        return [
            'token'       => $token,
            'auth_method' => 'query_access_token',
            'base_url'    => $this->baseUrl,
        ];
    }

    /**
     * Prueba de conexión no destructiva contra el endpoint confirmado POST /api/v1/admission.
     * Envía un JSON vacío `{}`: si el access_token es válido, la API responde con error de validación
     * (HTTP 400/422 o JSON con error de campos requeridos) sin generar ninguna orden ni etiqueta.
     */
    public function testConnection(): array
    {
        $auth = $this->authenticate();
        $cfg  = $this->getEffectiveConfig();

        $orderEp  = $cfg['order_endpoint'] ?: self::DEFAULT_ORDER_ENDPOINT;
        $probeUrl = $this->buildEndpointUrl($orderEp, [], $auth['token']);
        $safeUrl  = self::sanitizeSensitiveData($probeUrl);

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        // Enviar objeto JSON vacío '{}' para validar conectividad + access_token sin crear etiqueta
        if ($this->customHttpClient !== null) {
            $res = call_user_func($this->customHttpClient, 'POST', $probeUrl, $headers, '{}', 15);
            $httpCode = (int)($res['http_status'] ?? $res['http_code'] ?? 0);
            $respBody = (string)($res['body'] ?? '');
            $decoded  = isset($res['decoded']) && is_array($res['decoded'])
                ? $res['decoded']
                : ($respBody !== '' ? json_decode($respBody, true) : null);
            $response = [
                'http_status' => $httpCode,
                'body'        => $respBody,
                'decoded'     => is_array($decoded) ? $decoded : null,
                'error'       => $res['error'] ?? null,
            ];
            $this->lastResponse = $response;
        } else {
            $response = $this->httpRequest('POST', $probeUrl, $headers, '{}', 15);
        }

        if (!empty($response['error'])) {
            throw new Exception("MailAmericas El Salvador: Error de red al conectar con {$this->baseUrl}: " . self::sanitizeSensitiveData($response['error']));
        }

        $status  = (int)$response['http_status'];
        $data    = is_array($response['decoded']) ? $response['decoded'] : [];
        $rawBody = (string)($response['body'] ?? '');
        $detail  = $this->extractErrorMessage($data, $rawBody, $status);

        if ($status === 401) {
            throw new Exception("MailAmericas El Salvador (HTTP 401): access_token inválido o no autorizado. {$detail}", 401);
        }

        if ($status === 403) {
            $hint = 'El servidor (posiblemente AWS ELB/WAF) rechazó la conexión con HTTP 403. Verifica si la IP de este servidor debe estar autorizada (whitelist) en MailAmericas El Salvador o si el access_token/entorno es correcto.';
            throw new Exception("MailAmericas El Salvador (HTTP 403): {$hint}", 403);
        }

        // Detectar error explícito de token inválido incluso si la API responde HTTP 200/400/422
        $lowerDetail = strtolower($detail);
        $isTokenError = (
            strpos($lowerDetail, 'invalid token') !== false
            || strpos($lowerDetail, 'token invalido') !== false
            || strpos($lowerDetail, 'token inválido') !== false
            || strpos($lowerDetail, 'unauthorized') !== false
            || strpos($lowerDetail, 'unauthenticated') !== false
            || strpos($lowerDetail, 'invalid access_token') !== false
            || strpos($lowerDetail, 'access_token is invalid') !== false
        );
        if ($isTokenError) {
            throw new Exception("MailAmericas El Salvador: access_token rechazado por la API ({$detail}).", 401);
        }

        // HTTP 400 o 422 (o 200 con error de validación de campos vacíos) confirma que el endpoint
        // /api/v1/admission está accesible y aceptó la autenticación sin generar etiqueta.
        if (in_array($status, [400, 422], true) || ($status === 200 && !empty($data))) {
            $envLabel = stripos($this->baseUrl, 'qa.') !== false ? 'QA' : 'Producción';
            return [
                'success'       => true,
                'message'       => "Conexión con MailAmericas El Salvador ({$envLabel}) verificada correctamente en {$orderEp} (HTTP {$status} de validación sin generar etiqueta). Service code: {$cfg['service']}.",
                'environment'   => $envLabel,
                'service'       => $cfg['service'],
                'http_status'   => $status,
                'endpoint'      => $safeUrl,
                'token_preview' => substr($auth['token'], 0, 6) . '...',
            ];
        }

        throw new Exception("MailAmericas El Salvador: Respuesta inesperada HTTP {$status} en {$safeUrl}. Detalle: {$detail}", $status);
    }

    /**
     * Construye el payload JSON exacto requerido por POST /api/v1/admission.
     */
    public function mapearCampos(array $pedido, array $productos, array $authData)
    {
        $cfg = $this->getEffectiveConfig();

        // 0. Resolver ubicación oficial de MailAmericas El Salvador desde catálogo antes de aplicar defaults (1101 / SAN SALVADOR)
        $rawBuyerCity = $this->firstNonEmpty([
            $pedido['municipio_nombre'] ?? '',
            $pedido['municipalitiesName'] ?? '',
            (!empty($pedido['municipio']) && !is_numeric($pedido['municipio'])) ? $pedido['municipio'] : '',
        ]);
        $rawBuyerState = $this->firstNonEmpty([
            $pedido['departamento'] ?? '',
            $pedido['departmentName'] ?? '',
        ]);
        $rawBuyerPostal = $this->firstNonEmpty([
            $pedido['codigo_postal'] ?? '',
            $pedido['postalCode'] ?? '',
        ]);
        $geoCatalog = MailAmericasSVCatalogService::resolverDesdeCampos($rawBuyerState, $rawBuyerCity, $rawBuyerPostal);

        $pedidoParaMapeo = $pedido;
        if (!empty($geoCatalog['found'])) {
            $pedidoParaMapeo['municipio_nombre']   = $geoCatalog['ciudad'];
            $pedidoParaMapeo['municipalitiesName'] = $geoCatalog['ciudad'];
            $pedidoParaMapeo['departamento']       = $geoCatalog['departamento'];
            $pedidoParaMapeo['departmentName']     = $geoCatalog['departamento'];
            $pedidoParaMapeo['codigo_postal']      = $geoCatalog['codigo_postal'];
            $pedidoParaMapeo['postalCode']         = $geoCatalog['codigo_postal'];
            $pedidoParaMapeo['_buyer_state_sv']    = $geoCatalog['departamento_iso'];
        }

        // 1. Si existen mapeos personalizados en BD para este proveedor, pre-construir valores base con PayloadBuilderService
        $mapped = [];
        if ($this->providerId && $this->providerId > 0) {
            $mapeos = ForwardingModel::obtenerMapeosDeProveedor($this->providerId);
            if (!empty($mapeos)) {
                $pedidoEnriquecido = $this->enriquecerPedidoParaMapeo($pedidoParaMapeo, $cfg);
                try {
                    $mapped = PayloadBuilderService::build($pedidoEnriquecido, $mapeos, [
                        'omit_empty_optional'       => true,
                        'defer_required_validation' => true,
                    ]);
                } catch (Exception $e) {
                    error_log('MailAmericasSVProvider: aviso al aplicar mapeos dinámicos: ' . $e->getMessage());
                    $mapped = [];
                }
            }
        }

        // 2. Identificadores y cabecera de la orden
        $orderId = trim((string)($mapped['order_id'] ?? $pedido['numero_orden'] ?? ''));
        if ($orderId === '') {
            throw new Exception('MailAmericas El Salvador: El pedido no tiene numero_orden para enviar como order_id.');
        }

        $saleDate = trim((string)($mapped['sale_date'] ?? ''));
        if ($saleDate === '') {
            $saleDate = self::formatSaleDate($pedido['fecha_creacion'] ?? $pedido['fecha_ingreso'] ?? $pedido['created_at'] ?? null);
        }

        $service = trim((string)($mapped['service'] ?? $cfg['service'] ?? self::DEFAULT_SERVICE_CODE)) ?: self::DEFAULT_SERVICE_CODE;
        $labelFormat = strtolower(trim((string)($mapped['label_format'] ?? $cfg['label_format'] ?? 'pdf'))) ?: 'pdf';
        $returnsAllowed = strtoupper(trim((string)($mapped['returns_allowed'] ?? $cfg['returns_allowed'] ?? 'N')));
        $returnsAllowed = in_array($returnsAllowed, ['Y', 'N'], true) ? $returnsAllowed : 'N';
        $ddp = strtoupper(trim((string)($mapped['delivery_duties_paid'] ?? $cfg['delivery_duties_paid'] ?? 'Y')));
        $ddp = in_array($ddp, ['Y', 'N'], true) ? $ddp : 'Y';

        // 3. Shipper (remitente): prioridad pedido_recoleccion -> mapeos -> configuración del proveedor
        $recoleccion = is_array($pedido['recoleccion'] ?? null) ? $pedido['recoleccion'] : [];
        $mappedShipper = is_array($mapped['shipper'] ?? null) ? $mapped['shipper'] : [];

        $shipperAddress = trim((string)($recoleccion['direccion'] ?? ''));
        $recRef = trim((string)($recoleccion['referencia'] ?? ''));
        if ($shipperAddress !== '' && $recRef !== '' && stripos($shipperAddress, $recRef) === false) {
            $shipperAddress .= ', ' . $recRef;
        }

        $shipper = [
            'name'        => $this->firstNonEmpty([$recoleccion['contacto'] ?? '', $mappedShipper['name'] ?? '', $cfg['shipper_name']]),
            'phone'       => $this->firstNonEmpty([$recoleccion['telefono'] ?? '', $mappedShipper['phone'] ?? '', $cfg['shipper_phone']]),
            'address1'    => $this->firstNonEmpty([$shipperAddress, $mappedShipper['address1'] ?? '', $cfg['shipper_address1']]),
            'city'        => strtoupper($this->firstNonEmpty([$recoleccion['municipio_nombre'] ?? '', $mappedShipper['city'] ?? '', $cfg['shipper_city'], 'SAN SALVADOR'])),
            'state'       => self::resolveSvStateCode(
                $this->firstNonEmpty([$recoleccion['departamento_nombre'] ?? '', $mappedShipper['state'] ?? '', $cfg['shipper_state']]),
                $cfg['shipper_state'] ?: 'SS'
            ),
            'postal_code' => $this->firstNonEmpty([$mappedShipper['postal_code'] ?? '', $cfg['shipper_postal_code'], '1101']),
            'country'     => self::resolveCountryIso2(
                $this->firstNonEmpty([$recoleccion['pais_nombre'] ?? '', $mappedShipper['country'] ?? '', $cfg['shipper_country']]),
                $cfg['shipper_country'] ?: 'SV'
            ),
        ];
        if ($cfg['shipper_contact_name'] !== '') {
            $shipper['contact_name'] = $cfg['shipper_contact_name'];
        }
        if ($cfg['shipper_email'] !== '' && filter_var($cfg['shipper_email'], FILTER_VALIDATE_EMAIL)) {
            $shipper['email'] = mb_substr($cfg['shipper_email'], 0, 100, 'UTF-8');
        }

        $missingShipper = [];
        foreach (['name', 'address1'] as $reqField) {
            if ($shipper[$reqField] === '') {
                $missingShipper[] = "shipper.{$reqField}";
            }
        }
        if ($shipper['phone'] === '') {
            unset($shipper['phone']);
        }
        if (!empty($missingShipper)) {
            throw new Exception(
                'MailAmericas El Salvador: Faltan datos obligatorios del remitente (' . implode(', ', $missingShipper) . '). ' .
                'Configura el Remitente por defecto en Forwarding → Proveedores o agrega datos de recolección al pedido.'
            );
        }

        // 4. Buyer (destinatario)
        $mappedBuyer = is_array($mapped['buyer'] ?? null) ? $mapped['buyer'] : [];

        $buyerAddress = $this->firstNonEmpty([
            $mappedBuyer['address1'] ?? '',
            $pedido['direccion'] ?? '',
            $pedido['Location'] ?? '',
            $pedido['betweenStreets'] ?? '',
        ]);
        $extraAddr = trim((string)($pedido['betweenStreets'] ?? ''));
        if ($buyerAddress !== '' && $extraAddr !== '' && stripos($buyerAddress, $extraAddr) === false) {
            $buyerAddress .= ', ' . $extraAddr;
        }

        $buyerPhone = $this->firstNonEmpty([$mappedBuyer['phone'] ?? '', $pedido['telefono'] ?? '']);
        $buyerEmail = $this->firstNonEmpty([$mappedBuyer['email'] ?? '', $pedido['correo'] ?? '']);
        if ($buyerEmail === '' || !filter_var($buyerEmail, FILTER_VALIDATE_EMAIL)) {
            $buyerEmail = $cfg['default_buyer_email'];
        }

        $buyerId = $this->firstNonEmpty([
            $mappedBuyer['buyer_id'] ?? '',
            $pedido['buyer_id'] ?? '',
            $pedido['dui'] ?? '',
            $pedido['nit'] ?? '',
            $cfg['default_buyer_id'],
        ]);
        if ($buyerId === '') {
            $digitsPhone = preg_replace('/\D+/', '', $buyerPhone);
            $buyerId = $digitsPhone !== '' ? $digitsPhone : '000000000';
        }

        $geoCity   = !empty($geoCatalog['found']) ? (string)$geoCatalog['ciudad'] : '';
        $geoState  = !empty($geoCatalog['found']) ? (string)$geoCatalog['departamento_iso'] : '';
        $geoPostal = !empty($geoCatalog['found']) ? (string)$geoCatalog['codigo_postal'] : '';

        $buyerCity = $this->firstNonEmpty([
            $geoCity,
            $mappedBuyer['city'] ?? '',
            $pedido['municipio_nombre'] ?? '',
            $pedido['municipalitiesName'] ?? '',
            $cfg['default_city'],
            'SAN SALVADOR',
        ]);

        $buyerStateRaw = $this->firstNonEmpty([
            $geoState,
            $mappedBuyer['state'] ?? '',
            $pedido['departamento'] ?? '',
            $pedido['departmentName'] ?? '',
            $cfg['default_state'],
        ]);

        $buyerPostal = $this->firstNonEmpty([
            $geoPostal,
            $mappedBuyer['postal_code'] ?? '',
            $pedido['codigo_postal'] ?? '',
            $pedido['postalCode'] ?? '',
            $cfg['default_postal_code'],
            '1101',
        ]);

        $buyerCountryRaw = $this->firstNonEmpty([
            $mappedBuyer['country'] ?? '',
            $pedido['pais_codigo_iso'] ?? '',
            $pedido['pais_nombre'] ?? '',
            $cfg['default_country'],
            'SV',
        ]);
        $buyerCountryIso = self::resolveCountryIso2($buyerCountryRaw, 'SV');
        // Si pais_nombre dice El Salvador pero pais_codigo_iso en BD era 'ES' u otro valor, forzar 'SV'.
        // Además, los servicios domésticos SAL* (ej. SALNDW00) de MailAmericas SV exigen estrictamente country='SV' (Error 012).
        $paisNombreNorm = self::normalizeGeoText((string)($pedido['pais_nombre'] ?? ''));
        if (str_contains($paisNombreNorm, 'salvador') || str_starts_with(strtoupper($service), 'SAL')) {
            $buyerCountryIso = 'SV';
        }

        $buyer = [
            'name'        => $this->firstNonEmpty([$mappedBuyer['name'] ?? '', $pedido['destinatario'] ?? '']),
            'buyer_id'    => (string)$buyerId,
            'address1'    => $buyerAddress,
            'city'        => mb_strtoupper($buyerCity, 'UTF-8'),
            'state'       => self::resolveSvStateCode($buyerStateRaw, $cfg['default_state'] ?: 'SS'),
            'postal_code' => (string)$buyerPostal,
            'country'     => $buyerCountryIso,
            'email'       => mb_substr($buyerEmail, 0, 100, 'UTF-8'),
        ];
        if ($buyerPhone !== '') {
            $buyer['phone'] = $buyerPhone;
        }

        $buyerAddr2 = $this->firstNonEmpty([$mappedBuyer['address2'] ?? '', $pedido['Location'] ?? '', $pedido['barrio_nombre'] ?? '']);
        $buyerComentario = trim((string)($pedido['comentario'] ?? ''));
        if ($buyerAddr2 === '' && $buyerComentario !== '') {
            $buyerAddr2 = mb_substr($buyerComentario, 0, 200, 'UTF-8');
        }
        if ($buyerAddr2 !== '' && stripos($buyerAddress, $buyerAddr2) === false) {
            $buyer['address2'] = $buyerAddr2;
        }
        $buyerAddr3 = $this->firstNonEmpty([$mappedBuyer['address3'] ?? '', $buyerComentario]);
        if ($buyerAddr3 !== '' && stripos($buyerAddress, $buyerAddr3) === false && ($buyer['address2'] ?? '') !== $buyerAddr3) {
            $buyer['address3'] = mb_substr($buyerAddr3, 0, 200, 'UTF-8');
        }

        // Coordenadas GPS opcionales (docs oficiales: buyer.gcs.latitude / longitude, máx 11 chars)
        $latVal = isset($pedido['lat']) && is_numeric($pedido['lat']) ? (float)$pedido['lat'] : 0.0;
        $lngVal = isset($pedido['lng']) && is_numeric($pedido['lng']) ? (float)$pedido['lng'] : 0.0;
        if ($latVal != 0.0 && $lngVal != 0.0 && abs($latVal) <= 90 && abs($lngVal) <= 180) {
            $buyer['gcs'] = [
                'latitude'  => substr(sprintf('%.6f', $latVal), 0, 11),
                'longitude' => substr(sprintf('%.6f', $lngVal), 0, 11),
            ];
        }

        $missingBuyer = [];
        foreach (['name', 'address1'] as $reqField) {
            if ($buyer[$reqField] === '') {
                $missingBuyer[] = "buyer.{$reqField}";
            }
        }
        if (!empty($missingBuyer)) {
            throw new Exception(
                "MailAmericas El Salvador: Pedido #{$orderId} sin campos obligatorios del destinatario (" . implode(', ', $missingBuyer) . '). Edita el pedido y completa el nombre y dirección de entrega.'
            );
        }

        // 5. Package & Items (peso, dimensiones, declared_value, freight, insurance, CIF)
        $mappedPkg = is_array($mapped['package'] ?? null) ? $mapped['package'] : [];

        $rawPeso = isset($pedido['peso']) && is_numeric($pedido['peso']) ? (float)$pedido['peso'] : 0.0;
        $unidadPeso = (string)($pedido['unidad_peso'] ?? $cfg['weight_unit']);
        $weightKg = $rawPeso > 0
            ? self::convertWeightToKg($rawPeso, $unidadPeso)
            : (is_numeric($mappedPkg['weight'] ?? null) && (float)$mappedPkg['weight'] > 0
                ? round((float)$mappedPkg['weight'], 3)
                : round((float)$cfg['default_weight'], 3));
        if ($weightKg <= 0) {
            $weightKg = 0.5;
        }

        $declaredValue = 0.0;
        if (isset($mappedPkg['declared_value']) && is_numeric($mappedPkg['declared_value']) && (float)$mappedPkg['declared_value'] > 0) {
            $declaredValue = (float)$mappedPkg['declared_value'];
        } elseif (isset($pedido['precio_total_usd']) && is_numeric($pedido['precio_total_usd']) && (float)$pedido['precio_total_usd'] > 0) {
            $declaredValue = (float)$pedido['precio_total_usd'];
        } elseif (isset($pedido['precio_total_local']) && is_numeric($pedido['precio_total_local']) && (float)$pedido['precio_total_local'] > 0) {
            $declaredValue = (float)$pedido['precio_total_local'];
        }

        // Preparar lista de ítems válidos
        $validProducts = [];
        foreach ($productos as $p) {
            $qty = max(0, (int)($p['cantidad'] ?? 0) - (int)($p['cantidad_devuelta'] ?? 0));
            if ($qty <= 0) {
                continue;
            }
            $validProducts[] = [
                'sku'         => trim((string)($p['sku'] ?? '')),
                'description' => trim((string)($p['producto_nombre'] ?? $p['nombre'] ?? 'Producto')) ?: 'Producto',
                'quantity'    => $qty,
                'unit_price'  => isset($p['precio_unitario_usd']) && is_numeric($p['precio_unitario_usd']) && (float)$p['precio_unitario_usd'] > 0
                    ? (float)$p['precio_unitario_usd']
                    : (isset($p['precio_unitario']) && is_numeric($p['precio_unitario']) && (float)$p['precio_unitario'] > 0
                        ? (float)$p['precio_unitario']
                        : 0.0),
                'hs_code'     => trim((string)($p['hs_code'] ?? $cfg['default_hs_code'])) ?: $cfg['default_hs_code'],
            ];
        }

        if (empty($validProducts)) {
            $fallbackDesc = trim((string)($pedido['comentario'] ?? '')) ?: 'Mercaderia general';
            $validProducts[] = [
                'sku'         => '',
                'description' => mb_substr($fallbackDesc, 0, 120, 'UTF-8'),
                'quantity'    => 1,
                'unit_price'  => $declaredValue > 0 ? $declaredValue : (float)$cfg['default_declared_value'],
                'hs_code'     => $cfg['default_hs_code'],
            ];
        }

        // Si declared_value del paquete era 0, intentar sumarlo desde los productos o usar default
        if ($declaredValue <= 0) {
            $sumItems = 0.0;
            foreach ($validProducts as $vp) {
                $sumItems += ($vp['unit_price'] * $vp['quantity']);
            }
            $declaredValue = $sumItems > 0 ? $sumItems : (float)$cfg['default_declared_value'];
        }
        $declaredValue = round($declaredValue, 2);

        $freight   = round(is_numeric($mappedPkg['freight'] ?? null) ? (float)$mappedPkg['freight'] : (float)$cfg['default_freight'], 2);
        $insurance = round(is_numeric($mappedPkg['insurance'] ?? null) ? (float)$mappedPkg['insurance'] : (float)$cfg['default_insurance'], 2);
        $cif       = round($declaredValue + $freight + $insurance, 2);

        // Construir arreglo `items` con peso neto y valor declarado consistentes
        $totalQty = 0;
        foreach ($validProducts as $vp) {
            $totalQty += $vp['quantity'];
        }
        $totalQty = max(1, $totalQty);

        $items = [];
        $remainingWeight = $weightKg;
        $numProducts = count($validProducts);

        foreach ($validProducts as $idx => $vp) {
            $isLast = ($idx === $numProducts - 1);
            $itemDeclared = $vp['unit_price'] > 0
                ? round($vp['unit_price'], 2)
                : max(0.01, round($declaredValue / $totalQty, 2));

            if ($isLast) {
                $itemWeight = max(0.001, round($remainingWeight, 3));
            } else {
                $share = round(($weightKg * $vp['quantity']) / $totalQty, 3);
                $itemWeight = max(0.001, $share);
                $remainingWeight = max(0.001, $remainingWeight - $itemWeight);
            }

            $itemEntry = [
                'description'    => $vp['description'],
                'quantity'       => (int)$vp['quantity'],
                'declared_value' => $itemDeclared,
                'net_weight'     => $itemWeight,
                'hs_code'        => (string)$vp['hs_code'],
            ];
            if (!empty($vp['sku'])) {
                $itemEntry['sku'] = mb_substr($vp['sku'], 0, 255, 'UTF-8');
            }
            $items[] = $itemEntry;
        }

        $pkgHeight = round(is_numeric($mappedPkg['height'] ?? null) && (float)$mappedPkg['height'] > 0 ? (float)$mappedPkg['height'] : (float)$cfg['default_height'], 2);
        $pkgWidth  = round(is_numeric($mappedPkg['width'] ?? null) && (float)$mappedPkg['width'] > 0 ? (float)$mappedPkg['width'] : (float)$cfg['default_width'], 2);
        $pkgLength = round(is_numeric($mappedPkg['length'] ?? null) && (float)$mappedPkg['length'] > 0 ? (float)$mappedPkg['length'] : (float)$cfg['default_length'], 2);

        $package = [
            'measurement_unit' => $cfg['measurement_unit'],
            'weight'           => $weightKg,
            'net_weight'       => $weightKg,
            'weight_unit'      => $cfg['weight_unit'],
            'declared_value'   => $declaredValue,
            'CIF'              => $cif,
        ];
        if ($pkgHeight >= 0.001) {
            $package['height'] = $pkgHeight;
        }
        if ($pkgWidth >= 0.001) {
            $package['width'] = $pkgWidth;
        }
        if ($pkgLength >= 0.001) {
            $package['length'] = $pkgLength;
        }
        // MailAmericas exige >= 0.001 si freight o insurance se incluyen; omitir cuando son 0 (opcionales en API)
        if ($freight >= 0.001) {
            $package['freight'] = $freight;
        }
        if ($insurance >= 0.001) {
            $package['insurance'] = $insurance;
        }

        $resultPayload = [
            'order_id'             => $orderId,
            'sale_date'            => $saleDate,
            'service'              => $service,
            'label_format'         => $labelFormat,
            'returns_allowed'      => $returnsAllowed,
            'delivery_duties_paid' => $ddp,
            'shipper'              => $shipper,
            'buyer'                => $buyer,
            'package'              => $package,
            'items'                => $items,
        ];

        // Bloque COD opcional (según guía oficial: solo enviar si está habilitado para el servicio)
        if (!empty($cfg['enable_cod'])) {
            $codAmount = 0.0;
            if (isset($pedido['precio_total_local']) && is_numeric($pedido['precio_total_local']) && (float)$pedido['precio_total_local'] > 0) {
                $codAmount = round((float)$pedido['precio_total_local'], 2);
            } elseif (isset($pedido['precio_total_usd']) && is_numeric($pedido['precio_total_usd']) && (float)$pedido['precio_total_usd'] > 0) {
                $codAmount = round((float)$pedido['precio_total_usd'], 2);
            }
            if ($codAmount > 0) {
                $resultPayload['cod'] = [
                    'amount'   => $codAmount,
                    'currency' => $cfg['cod_currency'],
                    'isCod'    => true,
                ];
            }
        }

        return $resultPayload;
    }

    /**
     * Crear la orden y generar la etiqueta en MailAmericas El Salvador (POST /api/v1/admission).
     */
    public function createOrder(array $pedido, array $productos, array $authData)
    {
        $cfg     = $this->getEffectiveConfig();
        $token   = trim((string)($authData['token'] ?? $this->getAccessToken()));
        if ($token === '') {
            throw new Exception('MailAmericas El Salvador createOrder: access_token no configurado.', 401);
        }

        $payload = $this->mapearCampos($pedido, $productos, $authData);
        $url     = $this->buildEndpointUrl($cfg['order_endpoint'], [], $token);

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        $response   = $this->executeRequest('POST', $url, $headers, $payload, 35);
        $httpStatus = (int)$response['http_status'];

        if (!empty($response['error'])) {
            throw new Exception('MailAmericas El Salvador createOrder error de red: ' . self::sanitizeSensitiveData($response['error']));
        }

        $data = is_array($response['decoded']) ? $response['decoded'] : [];

        if ($httpStatus === 401) {
            throw new Exception('MailAmericas El Salvador (HTTP 401): access_token inválido o expirado.', 401);
        }

        if ($httpStatus === 403) {
            throw new Exception(
                'MailAmericas El Salvador (HTTP 403): Acceso denegado por el servidor/firewall (AWS ELB/WAF). Verifica whitelist de IP y access_token.',
                403
            );
        }

        // Verificar si la API devolvió error lógico aunque HTTP fuera 200 o error HTTP != 200/201
        $hasApiError = ($httpStatus < 200 || $httpStatus >= 300)
            || (isset($data['error']) && $data['error'] !== false && $data['error'] !== null && $data['error'] !== '')
            || (isset($data['status']) && is_string($data['status']) && in_array(strtolower($data['status']), ['error', 'failed', 'fail'], true));

        if ($hasApiError) {
            $errMsg = $this->extractErrorMessage($data, $response['body'], $httpStatus);
            throw new Exception("MailAmericas El Salvador createOrder falló (HTTP {$httpStatus}): {$errMsg}", $httpStatus ?: 400);
        }

        // Extraer tracking_number, order_id externo y etiqueta (base64 o URL)
        $extracted = $this->parseAdmissionResponse($data, $payload['order_id'], $payload['label_format']);

        return [
            'success'            => true,
            'external_order_id'  => $extracted['tracking_number'] ?: $extracted['external_id'] ?: $payload['order_id'],
            'tracking_number'    => $extracted['tracking_number'],
            'numero_guia'        => $extracted['tracking_number'],
            'label_file'         => $extracted['label_file'],
            'label_url'          => $extracted['label_url'],
            'label_format'       => $payload['label_format'],
            'order_created'      => true,
            'guide_generated'    => ($extracted['label_file'] !== null || $extracted['label_url'] !== null),
            'tracking_generated' => ($extracted['tracking_number'] !== null && $extracted['tracking_number'] !== ''),
            'response'           => $extracted['compact_response'],
            'http_status'        => $httpStatus,
        ];
    }

    /**
     * Consultar los eventos de rastreo de un tracking number en MailAmericas El Salvador.
     *
     * @param string $trackingNumber Tracking retornado por /api/v1/admission
     * @param array  $authData       Opcional
     * @return array ['success' => bool, 'tracking' => string, 'events' => array, 'latest_event' => ?array, 'raw' => array, 'http_status' => int]
     * @throws Exception
     */
    public function getEvents(string $trackingNumber, array $authData = []): array
    {
        $tracking = trim($trackingNumber);
        if ($tracking === '') {
            throw new Exception('MailAmericas El Salvador: Número de tracking requerido para consultar eventos.');
        }

        $token = trim((string)($authData['token'] ?? $this->getAccessToken()));
        if ($token === '') {
            throw new Exception('MailAmericas El Salvador: access_token no configurado para consultar eventos.', 401);
        }

        $url = $this->buildEventsUrl($tracking, $token);
        $response = $this->executeRequest('GET', $url, [
            'Accept: application/json',
        ], null, 25);

        if (!empty($response['error'])) {
            throw new Exception('MailAmericas El Salvador getEvents error de red: ' . self::sanitizeSensitiveData($response['error']));
        }

        $httpStatus = (int)$response['http_status'];
        $data = is_array($response['decoded']) ? $response['decoded'] : [];

        if ($httpStatus === 401) {
            throw new Exception('MailAmericas El Salvador (HTTP 401): access_token inválido.', 401);
        }
        if ($httpStatus === 403) {
            throw new Exception('MailAmericas El Salvador (HTTP 403): Acceso bloqueado por firewall/WAF del servidor.', 403);
        }
        if ($httpStatus === 404) {
            return [
                'success'      => true,
                'found'        => false,
                'tracking'     => $tracking,
                'events'       => [],
                'latest_event' => null,
                'message'      => 'Sin eventos encontrados para este tracking (HTTP 404).',
                'raw'          => $data,
                'http_status'  => 404,
            ];
        }
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $errMsg = $this->extractErrorMessage($data, $response['body'], $httpStatus);
            throw new Exception("MailAmericas El Salvador getEvents falló (HTTP {$httpStatus}): {$errMsg}", $httpStatus);
        }

        $events = $this->normalizeEvents($data, $tracking);
        $latest = !empty($events) ? $events[0] : null;
        $pkgMeta = $this->extractPackageMetaFromEventsResponse($data, $tracking);

        return [
            'success'      => true,
            'found'        => !empty($events) || !empty($pkgMeta),
            'tracking'     => $pkgMeta['tracking'] ?? $tracking,
            'origin'       => $pkgMeta['origin'] ?? null,
            'destination'  => $pkgMeta['destination'] ?? null,
            'state'        => $pkgMeta['state'] ?? null,
            'events'       => $events,
            'latest_event' => $latest,
            'raw'          => $data,
            'http_status'  => $httpStatus,
        ];
    }

    /**
     * Consultar eventos en lote para múltiples números de tracking (o sales_order_number)
     * separados por coma, en una única petición HTTP según guía oficial v2.
     *
     * @param array  $identifiers   Lista de tracking numbers o sales_order_numbers (hasta 50 por lote)
     * @param bool   $bySalesOrder  Si true usa ?sales_order_number=... en lugar de ?tracking=...
     * @param array  $authData
     * @return array ['success' => bool, 'packages' => array<string, array>, 'http_status' => int, 'raw' => array]
     * @throws Exception
     */
    public function getEventsBatch(array $identifiers, bool $bySalesOrder = false, array $authData = []): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map(fn($v) => trim((string)$v), $identifiers), fn($v) => $v !== '')));
        if (empty($cleanIds)) {
            return ['success' => true, 'packages' => [], 'http_status' => 200, 'raw' => []];
        }

        $token = trim((string)($authData['token'] ?? $this->getAccessToken()));
        if ($token === '') {
            throw new Exception('MailAmericas El Salvador: access_token no configurado para consulta masiva de eventos.', 401);
        }

        $cfg = $this->getEffectiveConfig();
        $ep  = $cfg['events_endpoint'] ?: self::DEFAULT_EVENTS_ENDPOINT;
        // Limpiar placeholders si el endpoint venía con plantilla
        $epBase = preg_replace('/\?.*$/', '', $ep);
        $paramName = $bySalesOrder ? 'sales_order_number' : 'tracking';
        $url = $this->buildEndpointUrl($epBase, [$paramName => implode(',', $cleanIds)], $token);

        $response = $this->executeRequest('GET', $url, ['Accept: application/json'], null, 30);
        if (!empty($response['error'])) {
            throw new Exception('MailAmericas El Salvador getEventsBatch error de red: ' . self::sanitizeSensitiveData($response['error']));
        }

        $httpStatus = (int)$response['http_status'];
        $data = is_array($response['decoded']) ? $response['decoded'] : [];

        if ($httpStatus === 401) {
            throw new Exception('MailAmericas El Salvador (HTTP 401): access_token inválido.', 401);
        }
        if ($httpStatus === 403) {
            throw new Exception('MailAmericas El Salvador (HTTP 403): Acceso bloqueado por firewall/WAF del servidor.', 403);
        }
        if ($httpStatus === 404) {
            return ['success' => true, 'packages' => [], 'http_status' => 404, 'raw' => $data];
        }
        if ($httpStatus < 200 || $httpStatus >= 300) {
            $errMsg = $this->extractErrorMessage($data, $response['body'], $httpStatus);
            throw new Exception("MailAmericas El Salvador getEventsBatch falló (HTTP {$httpStatus}): {$errMsg}", $httpStatus);
        }

        $packages = [];
        $dataList = (isset($data['data']) && is_array($data['data']) && array_is_list($data['data']))
            ? $data['data']
            : [];

        foreach ($dataList as $pkg) {
            if (!is_array($pkg) || empty($pkg['tracking'])) {
                continue;
            }
            $trk = trim((string)$pkg['tracking']);
            $evs = $this->normalizeRawEventsList(is_array($pkg['events'] ?? null) ? $pkg['events'] : []);
            $packages[$trk] = [
                'tracking'     => $trk,
                'origin'       => $pkg['origin'] ?? null,
                'destination'  => $pkg['destination'] ?? null,
                'state'        => $pkg['state'] ?? null,
                'events'       => $evs,
                'latest_event' => !empty($evs) ? $evs[0] : null,
            ];
        }

        return [
            'success'     => true,
            'packages'    => $packages,
            'http_status' => $httpStatus,
            'raw'         => $data,
        ];
    }

    /**
     * Anular una etiqueta generada en MailAmericas (Sección 4 de la guía oficial).
     * PUT https://tracking.mlasalvador.com/api/v1/package/cancel
     * Header: Authorization: <ACCESS_TOKEN> (SIN prefijo Bearer).
     *
     * @param string $code     Tracking number o order_id a cancelar
     * @param string $details  Motivo opcional de cancelación
     * @param array  $authData
     * @return array ['success' => bool, 'message' => string, 'http_status' => int, 'response' => array]
     * @throws Exception
     */
    public function cancelLabel(string $code, string $details = '', array $authData = []): array
    {
        $cleanCode = trim($code);
        if ($cleanCode === '') {
            throw new Exception('MailAmericas El Salvador cancelLabel: El tracking number o order_id es obligatorio.');
        }

        $token = trim((string)($authData['token'] ?? $this->getAccessToken()));
        if ($token === '') {
            throw new Exception('MailAmericas El Salvador cancelLabel: access_token no configurado.', 401);
        }

        $cfg = $this->getEffectiveConfig();
        $cancelUrl = $cfg['cancel_endpoint'];

        // Según guía oficial (sección 4): Authorization sin prefijo Bearer
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: ' . $token,
        ];

        $payload = ['code' => $cleanCode];
        if (trim($details) !== '') {
            $payload['details'] = trim($details);
        }

        $response = $this->executeRequest('PUT', $cancelUrl, $headers, $payload, 25);
        if (!empty($response['error'])) {
            throw new Exception('MailAmericas El Salvador cancelLabel error de red: ' . self::sanitizeSensitiveData($response['error']));
        }

        $httpStatus = (int)$response['http_status'];
        $data = is_array($response['decoded']) ? $response['decoded'] : [];

        if ($httpStatus === 401) {
            throw new Exception('MailAmericas El Salvador cancelLabel (HTTP 401): access_token inválido.', 401);
        }
        if ($httpStatus === 403) {
            throw new Exception('MailAmericas El Salvador cancelLabel (HTTP 403): Acceso bloqueado por firewall/WAF.', 403);
        }

        $hasError = ($httpStatus < 200 || $httpStatus >= 300)
            || (isset($data['error']) && $data['error'] !== false && $data['error'] !== null && $data['error'] !== '');

        if ($hasError) {
            $errMsg = $this->extractErrorMessage($data, $response['body'], $httpStatus);
            throw new Exception("MailAmericas El Salvador cancelLabel falló (HTTP {$httpStatus}): {$errMsg}", $httpStatus ?: 400);
        }

        return [
            'success'     => true,
            'message'     => is_string($data['data'] ?? null) ? $data['data'] : 'Etiqueta anulada correctamente en MailAmericas.',
            'http_status' => $httpStatus,
            'response'    => $data,
        ];
    }

    /**
     * Construye la URL de consulta de eventos soportando distintos formatos de endpoint:
     *  - Con placeholder: `/api/v1/tracking/{tracking}` o `/api/v1/events/{tracking_number}`
     *  - Con query param configurado: `/api/v1/events?tracking=`
     *  - Default: `/api/v1/events?tracking={tracking}&access_token={token}`
     */
    public function buildEventsUrl(string $trackingNumber, ?string $token = null): string
    {
        $cfg = $this->getEffectiveConfig();
        $ep  = $cfg['events_endpoint'] ?: self::DEFAULT_EVENTS_ENDPOINT;
        $enc = rawurlencode($trackingNumber);

        // Si el usuario pegó placeholders tipo <TRACKING_NUMBER> o <ACCESS_TOKEN>, limpiarlos/reemplazarlos
        if (strpos($ep, '<ACCESS_TOKEN>') !== false) {
            $ep = str_replace('<ACCESS_TOKEN>', rawurlencode($token ?? $this->getAccessToken()), $ep);
        }
        if (strpos($ep, '<TRACKING_NUMBER>') !== false || strpos($ep, '{tracking_number}') !== false || strpos($ep, '{tracking}') !== false) {
            $resolved = str_replace(['<TRACKING_NUMBER>', '{tracking_number}', '{tracking}'], $enc, $ep);
            return $this->buildEndpointUrl($resolved, [], $token);
        }

        // Si el endpoint termina en '=' (ej. /api/v2/events?tracking=), pegar directamente
        if (substr($ep, -1) === '=') {
            return $this->buildEndpointUrl($ep . $enc, [], $token);
        }

        return $this->buildEndpointUrl($ep, ['tracking' => $trackingNumber], $token);
    }

    /**
     * Resolver la ruta absoluta segura de una etiqueta guardada localmente (protección contra path traversal).
     */
    public static function resolveLabelAbsolutePath(string $relativePath): ?string
    {
        $clean = str_replace('\\', '/', trim($relativePath));
        $clean = ltrim($clean, '/');
        if ($clean === '' || strpos($clean, '..') !== false) {
            return null;
        }
        if (strpos($clean, self::LABELS_RELATIVE_DIR . '/') !== 0) {
            return null;
        }

        $rootDir = realpath(__DIR__ . '/../..');
        if ($rootDir === false) {
            return null;
        }

        $baseDir = realpath($rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::LABELS_RELATIVE_DIR));
        if ($baseDir === false) {
            return null;
        }

        $fullPath = realpath($rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean));
        if ($fullPath === false || strpos($fullPath, $baseDir . DIRECTORY_SEPARATOR) !== 0 || !is_file($fullPath)) {
            return null;
        }

        return $fullPath;
    }

    // =========================================================================
    // MÉTODOS PRIVADOS DE SOPORTE
    // =========================================================================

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

    /**
     * Parsear la respuesta de /api/v1/admission, extraer tracking y persistir etiqueta PDF/PNG/ZPL si viene en base64.
     */
    private function parseAdmissionResponse(array $data, string $orderId, string $labelFormat): array
    {
        $node = (isset($data['data']) && is_array($data['data'])) ? $data['data'] : $data;

        $trackingNumber = $this->firstNonEmpty([
            $node['tracking'] ?? '',
            $node['tracking_number'] ?? '',
            $node['trackingNumber'] ?? '',
            $node['label_tracking'] ?? '',
            $node['guide_number'] ?? '',
            $node['guia'] ?? '',
            $data['tracking'] ?? '',
            $data['tracking_number'] ?? '',
            $data['trackingNumber'] ?? '',
        ]);

        $externalId = $this->firstNonEmpty([
            $node['id'] ?? '',
            $node['admission_id'] ?? '',
            $node['order_id'] ?? '',
            $data['id'] ?? '',
            $data['order_id'] ?? '',
        ]);

        // Buscar etiqueta en claves comunes (URL o base64)
        $labelKeys = ['label', 'label_pdf', 'pdf', 'label_base64', 'label_url', 'url_label', 'document', 'file'];
        $labelRaw = '';
        $foundLabelKey = null;
        $foundInNode = false;

        foreach ($labelKeys as $lk) {
            if (!empty($node[$lk]) && is_string($node[$lk])) {
                $labelRaw = trim($node[$lk]);
                $foundLabelKey = $lk;
                $foundInNode = true;
                break;
            }
            if (!empty($data[$lk]) && is_string($data[$lk])) {
                $labelRaw = trim($data[$lk]);
                $foundLabelKey = $lk;
                $foundInNode = false;
                break;
            }
        }

        // También soportar estructura anidada tipo label: { format: "pdf", encoded: "..." } o { url: "..." }
        if ($labelRaw === '') {
            $labelObj = is_array($node['label'] ?? null) ? $node['label'] : (is_array($data['label'] ?? null) ? $data['label'] : null);
            if ($labelObj !== null) {
                $labelRaw = $this->firstNonEmpty([
                    $labelObj['url'] ?? '',
                    $labelObj['encoded'] ?? '',
                    $labelObj['base64'] ?? '',
                    $labelObj['content'] ?? '',
                    $labelObj['data'] ?? '',
                    $labelObj['pdf'] ?? '',
                ]);
                $foundLabelKey = 'label';
                $foundInNode = isset($node['label']);
            }
        }

        $labelUrl  = null;
        $labelFile = null;
        $compactResponse = $data;

        if ($labelRaw !== '') {
            if (preg_match('#^https?://#i', $labelRaw)) {
                $labelUrl = $labelRaw;
            } else {
                // Intentar decodificar base64 y guardar archivo localmente
                $saved = $this->saveBase64Label($labelRaw, $orderId, $trackingNumber ?: $externalId, $labelFormat);
                if ($saved !== null) {
                    $labelFile = $saved['relative_path'];
                    $placeholder = "[Etiqueta {$labelFormat} guardada en {$labelFile} ({$saved['bytes']} bytes)]";
                    if ($foundLabelKey !== null) {
                        if ($foundInNode && isset($compactResponse['data']) && is_array($compactResponse['data'])) {
                            $compactResponse['data'][$foundLabelKey] = $placeholder;
                        } else {
                            $compactResponse[$foundLabelKey] = $placeholder;
                        }
                    }
                }
            }
        }

        // Guardar metadatos normalizados en la respuesta compacta para fácil acceso desde Logs UI
        $compactResponse['_paquetemaster_meta'] = [
            'provider'        => 'mailamericas_sv',
            'tracking_number' => $trackingNumber ?: null,
            'label_file'      => $labelFile,
            'label_url'       => $labelUrl,
            'label_format'    => $labelFormat,
        ];

        return [
            'tracking_number'  => $trackingNumber ?: null,
            'external_id'      => $externalId ?: null,
            'label_file'       => $labelFile,
            'label_url'        => $labelUrl,
            'compact_response' => $compactResponse,
        ];
    }

    /**
     * Decodifica una etiqueta base64 (con o sin prefijo data URI) y la guarda en cache/labels/mailamericas_sv/.
     */
    private function saveBase64Label(string $rawBase64, string $orderId, string $tracking, string $labelFormat): ?array
    {
        $cleanB64 = preg_replace('#^data:[^;]+;base64,#i', '', trim($rawBase64));
        $binary = base64_decode((string)$cleanB64, true);

        // Si no era base64 válido pero empieza por %PDF-, guardarlo directo
        if ($binary === false) {
            if (strpos($rawBase64, '%PDF-') === 0) {
                $binary = $rawBase64;
            } else {
                return null;
            }
        }

        if (strlen($binary) < 16) {
            return null;
        }

        $ext = preg_replace('/[^a-z0-9]/', '', strtolower($labelFormat)) ?: 'pdf';
        if (strpos($binary, '%PDF-') === 0) {
            $ext = 'pdf';
        } elseif (substr($binary, 0, 8) === "\x89PNG\r\n\x1a\n") {
            $ext = 'png';
        }

        $safeOrder    = preg_replace('/[^A-Za-z0-9_-]/', '', $orderId) ?: 'order';
        $safeTracking = preg_replace('/[^A-Za-z0-9_-]/', '', $tracking) ?: date('YmdHis');
        $fileName     = "mla_sv_{$safeOrder}_{$safeTracking}.{$ext}";

        $rootDir = realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2);
        $targetDir = $rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, self::LABELS_RELATIVE_DIR);

        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }
        if (!is_dir($targetDir)) {
            error_log("MailAmericasSVProvider: No se pudo crear directorio de etiquetas en {$targetDir}");
            return null;
        }

        $absPath = $targetDir . DIRECTORY_SEPARATOR . $fileName;
        if (@file_put_contents($absPath, $binary) === false) {
            error_log("MailAmericasSVProvider: No se pudo escribir etiqueta en {$absPath}");
            return null;
        }

        return [
            'relative_path' => self::LABELS_RELATIVE_DIR . '/' . $fileName,
            'absolute_path' => $absPath,
            'bytes'         => strlen($binary),
        ];
    }

    /**
     * Extrae metadata de paquete (tracking, origin, destination, state) del formato oficial v2:
     * { "data": [ { "tracking": "...", "origin": "...", "destination": "...", "state": "...", "events": [...] } ] }
     */
    private function extractPackageMetaFromEventsResponse(array $data, ?string $targetTracking = null): array
    {
        if (isset($data['data']) && is_array($data['data']) && array_is_list($data['data'])) {
            foreach ($data['data'] as $pkg) {
                if (!is_array($pkg) || !isset($pkg['events'])) {
                    continue;
                }
                if ($targetTracking === null || strcasecmp((string)($pkg['tracking'] ?? ''), $targetTracking) === 0) {
                    return [
                        'tracking'    => (string)($pkg['tracking'] ?? ''),
                        'origin'      => $pkg['origin'] ?? null,
                        'destination' => $pkg['destination'] ?? null,
                        'state'       => $pkg['state'] ?? null,
                    ];
                }
            }
            if (!empty($data['data'][0]) && is_array($data['data'][0]) && isset($data['data'][0]['events'])) {
                $pkg = $data['data'][0];
                return [
                    'tracking'    => (string)($pkg['tracking'] ?? ''),
                    'origin'      => $pkg['origin'] ?? null,
                    'destination' => $pkg['destination'] ?? null,
                    'state'       => $pkg['state'] ?? null,
                ];
            }
        }
        return [];
    }

    /**
     * Normalizar lista de eventos devuelta por la API v2 de MailAmericas.
     * Soporta el formato oficial:
     *   { "data": [ { "tracking": "...", "events": [ { "code": "PF-1", "description_es": "Entregado", ... } ] } ] }
     * y también formatos planos alternativos.
     */
    private function normalizeEvents(array $data, ?string $targetTracking = null): array
    {
        $rawList = [];

        // 1. Formato oficial API v2: data es una lista de paquetes y cada paquete trae 'events'
        if (isset($data['data']) && is_array($data['data']) && array_is_list($data['data'])) {
            $matchedPkg = null;
            foreach ($data['data'] as $entry) {
                if (is_array($entry) && isset($entry['events']) && is_array($entry['events'])) {
                    if ($targetTracking === null || strcasecmp((string)($entry['tracking'] ?? ''), $targetTracking) === 0) {
                        $matchedPkg = $entry;
                        break;
                    }
                    if ($matchedPkg === null) {
                        $matchedPkg = $entry;
                    }
                }
            }
            if ($matchedPkg !== null) {
                $rawList = $matchedPkg['events'];
            } elseif (!empty($data['data'][0]) && is_array($data['data'][0]) && isset($data['data'][0]['code'])) {
                $rawList = $data['data'];
            }
        } elseif (isset($data['events']) && is_array($data['events'])) {
            $rawList = $data['events'];
        } elseif (isset($data['data']['events']) && is_array($data['data']['events'])) {
            $rawList = $data['data']['events'];
        } elseif (isset($data['tracking_events']) && is_array($data['tracking_events'])) {
            $rawList = $data['tracking_events'];
        } elseif (array_is_list($data)) {
            $rawList = $data;
        }

        return $this->normalizeRawEventsList($rawList);
    }

    /**
     * Normaliza un arreglo crudo de eventos oficiales de MailAmericas.
     */
    private function normalizeRawEventsList(array $rawList): array
    {
        $normalized = [];
        foreach ($rawList as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $office = trim((string)($ev['office'] ?? ''));
            $city   = trim((string)($ev['city'] ?? ''));
            $locParts = array_filter([$office, $city], fn($s) => $s !== '');
            $location = !empty($locParts) ? implode(' — ', $locParts) : trim((string)($ev['location'] ?? ''));

            $podObj  = is_array($ev['delivery_proof'] ?? null) ? $ev['delivery_proof'] : null;
            $podLink = $podObj ? trim((string)($podObj['link'] ?? '')) : '';
            $podDet  = $podObj ? ($podObj['details'] ?? null) : null;

            $descEs  = trim((string)($ev['description_es'] ?? ''));
            $descEn  = trim((string)($ev['description'] ?? ''));
            $descAlt = trim((string)($ev['description_alt'] ?? ''));
            $catEs   = trim((string)($ev['category_es'] ?? ''));
            $catEn   = trim((string)($ev['category'] ?? ''));

            $normalized[] = [
                'code'                   => trim((string)($ev['code'] ?? $ev['event_code'] ?? $ev['status_code'] ?? $ev['status'] ?? '')),
                'category_es'            => $catEs,
                'category'               => $catEn,
                'description'            => $descEs !== '' ? $descEs : ($descEn !== '' ? $descEn : ($descAlt !== '' ? $descAlt : (string)($ev['event'] ?? $ev['message'] ?? ''))),
                'description_es'         => $descEs,
                'description_en'         => $descEn,
                'description_alt'        => $descAlt,
                'date'                   => trim((string)($ev['date'] ?? $ev['event_date'] ?? $ev['created_at'] ?? $ev['timestamp'] ?? '')),
                'received_by'            => trim((string)($ev['received_by'] ?? '')),
                'office'                 => $office,
                'city'                   => $city,
                'location'               => $location,
                'delivery_proof_link'    => $podLink !== '' ? $podLink : null,
                'delivery_proof_details' => $podDet,
                'raw'                    => $ev,
            ];
        }

        // Ordenar del más reciente al más antiguo
        usort($normalized, function ($a, $b) {
            $ta = $a['date'] !== '' ? strtotime($a['date']) : 0;
            $tb = $b['date'] !== '' ? strtotime($b['date']) : 0;
            return ($tb ?: 0) <=> ($ta ?: 0);
        });

        return $normalized;
    }

    /**
     * Enriquecer el array $pedido con claves virtuales para PayloadBuilderService.
     */
    private function enriquecerPedidoParaMapeo(array $pedido, array $cfg): array
    {
        $rec = is_array($pedido['recoleccion'] ?? null) ? $pedido['recoleccion'] : [];

        $pedido['_sale_date_iso_sv']            = self::formatSaleDate($pedido['fecha_creacion'] ?? $pedido['fecha_ingreso'] ?? $pedido['created_at'] ?? null);
        $pedido['_config_service']              = $cfg['service'];
        $pedido['_config_label_format']         = $cfg['label_format'];
        $pedido['_config_returns_allowed']      = $cfg['returns_allowed'];
        $pedido['_config_delivery_duties_paid'] = $cfg['delivery_duties_paid'];
        $pedido['_config_default_country']      = $cfg['default_country'];
        $pedido['_config_default_hs_code']      = $cfg['default_hs_code'];
        $pedido['_config_measurement_unit']     = $cfg['measurement_unit'];
        $pedido['_config_weight_unit']          = $cfg['weight_unit'];
        $pedido['_config_default_height']       = $cfg['default_height'];
        $pedido['_config_default_width']        = $cfg['default_width'];
        $pedido['_config_default_length']       = $cfg['default_length'];
        $pedido['_config_default_weight']       = $cfg['default_weight'];
        $pedido['_config_default_freight']      = $cfg['default_freight'];
        $pedido['_config_default_insurance']    = $cfg['default_insurance'];

        $pedido['_shipper_name']        = $this->firstNonEmpty([$rec['contacto'] ?? '', $cfg['shipper_name']]);
        $pedido['_shipper_phone']       = $this->firstNonEmpty([$rec['telefono'] ?? '', $cfg['shipper_phone']]);
        $pedido['_shipper_address1']    = $this->firstNonEmpty([$rec['direccion'] ?? '', $cfg['shipper_address1']]);
        $pedido['_shipper_city']        = $this->firstNonEmpty([$rec['municipio_nombre'] ?? '', $cfg['shipper_city']]);
        $pedido['_shipper_state']       = self::resolveSvStateCode($this->firstNonEmpty([$rec['departamento_nombre'] ?? '', $cfg['shipper_state']]), 'SS');
        $pedido['_shipper_postal_code'] = $cfg['shipper_postal_code'];
        $pedido['_shipper_country']     = $cfg['shipper_country'];

        if (empty($pedido['_buyer_state_sv'])) {
            $pedido['_buyer_state_sv'] = self::resolveSvStateCode(
                $this->firstNonEmpty([$pedido['departamento'] ?? '', $pedido['departmentName'] ?? '', $cfg['default_state']]),
                'SS'
            );
        }

        return $pedido;
    }

    /**
     * Extraer mensaje legible de error desde la respuesta HTTP.
     */
    private function extractErrorMessage(array $data, string $rawBody, int $httpStatus): string
    {
        if (!empty($data['message'])) {
            $msg = is_array($data['message']) ? json_encode($data['message'], JSON_UNESCAPED_UNICODE) : (string)$data['message'];
            if (!empty($data['errors']) && is_array($data['errors'])) {
                $msg .= ' — ' . json_encode($data['errors'], JSON_UNESCAPED_UNICODE);
            }
            return self::sanitizeSensitiveData($msg);
        }
        if (!empty($data['error'])) {
            $err = is_array($data['error']) ? json_encode($data['error'], JSON_UNESCAPED_UNICODE) : (string)$data['error'];
            return self::sanitizeSensitiveData($err);
        }
        if (!empty($data['errors']) && is_array($data['errors'])) {
            return self::sanitizeSensitiveData(json_encode($data['errors'], JSON_UNESCAPED_UNICODE));
        }
        if (trim($rawBody) !== '') {
            return self::sanitizeSensitiveData(mb_substr(trim($rawBody), 0, 400, 'UTF-8'));
        }
        return "HTTP {$httpStatus}";
    }

    /**
     * Devuelve el primer valor string no vacío de la lista.
     */
    private function firstNonEmpty(array $candidates): string
    {
        foreach ($candidates as $c) {
            if ($c === null || is_array($c) || is_object($c)) {
                continue;
            }
            $s = trim((string)$c);
            if ($s !== '') {
                return $s;
            }
        }
        return '';
    }
}

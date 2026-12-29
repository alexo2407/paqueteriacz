<?php
/**
 * Helpers reutilizables para resolución consistente de:
 *  - Zona logística (Costa Rica: GAM / Rural / Revisar (GAM/Rural))
 *  - Ubicación geográfica (Departamento, Municipio y Barrio)
 *  - Badges/estilos consistentes entre vista HTML y exportación Excel (.xlsx)
 *
 * Equivalencia territorial en Costa Rica (id_pais = 2):
 *  - Departamento = Provincia
 *  - Municipio    = Cantón
 *  - Barrio       = Distrito
 *  - Zona         = Clasificación logística operativa ('GAM', 'Rural', 'Revisar (GAM/Rural)').
 *                   NUNCA se sobrescribe con provincia/departamento.
 */

if (!defined('ORDER_ZONA_GAM')) {
    define('ORDER_ZONA_GAM', 'GAM');
}
if (!defined('ORDER_ZONA_RURAL')) {
    define('ORDER_ZONA_RURAL', 'Rural');
}
if (!defined('ORDER_ZONA_CONFLICT')) {
    define('ORDER_ZONA_CONFLICT', 'Revisar (GAM/Rural)');
}
if (!defined('ORDER_PAIS_COSTA_RICA_ID')) {
    define('ORDER_PAIS_COSTA_RICA_ID', 2);
}

if (!function_exists('orderZonaNormalizeText')) {
    /**
     * Normaliza texto para comparaciones case-insensitive y sin acentos.
     */
    function orderZonaNormalizeText(string $text): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }
        $lower = mb_strtolower($clean, 'UTF-8');
        $ascii = strtr($lower, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ñ' => 'n',
        ]);
        return trim((string)preg_replace('/\s+/', ' ', $ascii));
    }
}

if (!function_exists('normalizeOrderZonaValue')) {
    /**
     * Normaliza valores conocidos de zona (GAM / Rural / Revisar (GAM/Rural))
     * preservando otros valores estructurados guardados en BD (ej. "Zona 3", "Norte").
     */
    function normalizeOrderZonaValue(?string $raw): string
    {
        $trimmed = trim((string)($raw ?? ''));
        if ($trimmed === '' || in_array($trimmed, ['-', '--', '—', '–'], true)) {
            return '';
        }

        $norm = orderZonaNormalizeText($trimmed);
        if ($norm === 'gam' || $norm === 'zona gam') {
            return ORDER_ZONA_GAM;
        }
        if ($norm === 'rural' || $norm === 'zona rural') {
            return ORDER_ZONA_RURAL;
        }
        if ($norm === 'revisar (gam/rural)' || $norm === 'revisar gam/rural') {
            return ORDER_ZONA_CONFLICT;
        }

        return $trimmed;
    }
}

if (!function_exists('normalizeOrderZonaCatalog')) {
    /**
     * Normaliza claves (`CRxxxxx`) y valores de un catálogo postal de zonas.
     *
     * @param array<string, string> $rawCatalog
     * @return array<string, string>
     */
    function normalizeOrderZonaCatalog(array $rawCatalog): array
    {
        $normalized = [];
        foreach ($rawCatalog as $cp => $zona) {
            $key = strtoupper((string)preg_replace('/[\s.\-]+/', '', trim((string)$cp)));
            if ($key === '') {
                continue;
            }
            $val = normalizeOrderZonaValue(is_string($zona) ? $zona : '');
            if ($val !== '') {
                $normalized[$key] = $val;
            }
        }
        return $normalized;
    }
}

if (!function_exists('getCostaRicaPostalZoneCatalog')) {
    /**
     * Carga y cachea el catálogo preparado de códigos postales de Costa Rica (`helpers/cr_postal_zones.php`).
     *
     * @return array<string, string>
     */
    function getCostaRicaPostalZoneCatalog(): array
    {
        static $catalog = null;
        if ($catalog !== null) {
            return $catalog;
        }

        $path = __DIR__ . '/cr_postal_zones.php';
        $raw = is_file($path) ? require $path : [];
        $catalog = is_array($raw) ? normalizeOrderZonaCatalog($raw) : [];
        return $catalog;
    }
}

if (!function_exists('isCostaRicaOrder')) {
    /**
     * Determina si un pedido pertenece a Costa Rica según país, código postal o formato de texto.
     */
    function isCostaRicaOrder(array $order): bool
    {
        if ((int)($order['id_pais'] ?? 0) === ORDER_PAIS_COSTA_RICA_ID) {
            return true;
        }

        $paisRaw = (string)($order['pais_nombre'] ?? $order['pais'] ?? '');
        $paisNorm = orderZonaNormalizeText($paisRaw);
        if (in_array($paisNorm, ['costa rica', 'cr', 'crc', 'cri'], true)) {
            return true;
        }

        foreach (['codigo_postal', 'postalCode'] as $cpField) {
            $cpClean = strtoupper((string)preg_replace('/[\s.\-]+/', '', trim((string)($order[$cpField] ?? ''))));
            if ($cpClean !== '' && preg_match('/^CR\d{5}$/', $cpClean)) {
                return true;
            }
        }

        $comentario = (string)($order['comentario'] ?? '');
        $direccion = (string)($order['direccion'] ?? '');
        $combined = $comentario . ' ' . $direccion;

        if ($combined !== '' && (
            preg_match('/\bCR\s*-?\s*\d{5}\b/i', $combined)
            || strpos($combined, '₡') !== false
            || preg_match('/\bzona\s+(?:gam|rural)\b/iu', $combined)
        )) {
            return true;
        }

        return false;
    }
}

if (!function_exists('isExplicitlyNonCostaRicaOrder')) {
    /**
     * True únicamente cuando el pedido declara explícitamente otro país distinto de Costa Rica
     * y no contiene un código postal `CRxxxxx` ni una frase explícita "Zona GAM" / "Zona rural".
     * Si `id_pais` y `pais_nombre`/`pais` están ausentes, devuelve false para permitir fallback.
     */
    function isExplicitlyNonCostaRicaOrder(array $order): bool
    {
        $idPais = isset($order['id_pais']) && is_numeric($order['id_pais']) ? (int)$order['id_pais'] : 0;
        $paisRaw = trim((string)($order['pais_nombre'] ?? $order['pais'] ?? ''));
        $paisNorm = orderZonaNormalizeText($paisRaw);

        $explicitNonCr = false;
        if ($idPais > 0 && $idPais !== ORDER_PAIS_COSTA_RICA_ID) {
            $explicitNonCr = true;
        } elseif ($paisNorm !== '' && !in_array($paisNorm, ['costa rica', 'cr', 'crc', 'cri'], true)) {
            $explicitNonCr = true;
        }

        if (!$explicitNonCr) {
            return false;
        }

        foreach (['codigo_postal', 'postalCode'] as $cpField) {
            $cpClean = strtoupper((string)preg_replace('/[\s.\-]+/', '', trim((string)($order[$cpField] ?? ''))));
            if ($cpClean !== '' && preg_match('/^CR\d{5}$/', $cpClean)) {
                return false;
            }
        }

        $combined = (string)($order['comentario'] ?? '') . ' ' . (string)($order['direccion'] ?? '');
        if ($combined !== '' && (
            preg_match('/\bCR\s*-?\s*\d{5}\b/i', $combined)
            || preg_match('/\bzona\s+(?:gam|rural)\b/iu', $combined)
        )) {
            return false;
        }

        return true;
    }
}

if (!function_exists('extractCostaRicaPostalCode')) {
    /**
     * Extrae un código postal de Costa Rica normalizado (`CRxxxxx`) desde los campos
     * estructurados o, como fallback, desde `comentario` / `direccion`.
     */
    function extractCostaRicaPostalCode(array $order): ?string
    {
        $isCr = isCostaRicaOrder($order);

        foreach (['codigo_postal', 'postalCode'] as $field) {
            $raw = trim((string)($order[$field] ?? ''));
            if ($raw === '') {
                continue;
            }
            $clean = strtoupper((string)preg_replace('/[\s.\-]+/', '', $raw));
            if (preg_match('/^CR(\d{5})$/', $clean, $m)) {
                return 'CR' . $m[1];
            }
            if ($isCr && preg_match('/^(\d{5})$/', $clean, $m)) {
                return 'CR' . $m[1];
            }
        }

        foreach (['comentario', 'direccion'] as $field) {
            $text = (string)($order[$field] ?? '');
            if ($text !== '' && preg_match('/\bCR\s*-?\s*(\d{5})\b/i', $text, $m)) {
                return 'CR' . $m[1];
            }
        }

        return null;
    }
}

if (!function_exists('isTestOrderForZona')) {
    /**
     * Detecta pedidos de prueba internos ("PRUEBA", "NO ENTREGAR", "NO DESPACHAR"),
     * evitando falsos positivos en pedidos reales de clientes como:
     *  - "1 frasco de prueba" / "compra de prueba"
     *  - "Sabados No Entregar" / "no entregar domingos"
     */
    function isTestOrderForZona(array $order): bool
    {
        $destinatario = trim((string)($order['destinatario'] ?? ''));
        if ($destinatario !== '') {
            if (
                preg_match('/^(?:prueba|test)\b/iu', $destinatario)
                || preg_match('/\b(?:pedido|orden)\s+de\s+pruebas?\b/iu', $destinatario)
                || preg_match('/\bno\s+(?:entregar|despachar)\b/iu', $destinatario)
            ) {
                return true;
            }
        }

        $text = trim((string)($order['comentario'] ?? '') . ' ' . (string)($order['direccion'] ?? ''));
        if ($text === '') {
            return false;
        }

        // Marcadores inequívocos de prueba / anulación
        if (
            preg_match('/\b(?:pedido|orden)\s+de\s+pruebas?\b/iu', $text)
            || preg_match('/\bprueba\s+del\s+sistema\b/iu', $text)
            || preg_match('/\bprueba\s+de\s+(?:integraci[oó]n|creaci[oó]n|env[ií]o|notas|sistema)\b/iu', $text)
            || preg_match('/\bsolo\s+(?:es\s+)?(?:una\s+)?prueba\b/iu', $text)
            || preg_match('/\bno\s+despachar\b/iu', $text)
        ) {
            return true;
        }

        // "NO ENTREGAR": excluir restricciones de día/horario (ej. "Sabados No Entregar")
        $textNoEntregar = (string)preg_replace(
            '/\b(?:lunes|martes|mi[eé]rcoles|miercoles|jueves|viernes|s[aá]bados?|sabados?|domingos?|fines?\s+de\s+semana)\s+no\s+entregar\b/iu',
            ' ',
            $text
        );
        $textNoEntregar = (string)preg_replace(
            '/\bno\s+entregar\s+(?:los\s+|en\s+)?(?:lunes|martes|mi[eé]rcoles|miercoles|jueves|viernes|s[aá]bados?|sabados?|domingos?|fines?\s+de\s+semana|antes|despu[eé]s)\b/iu',
            ' ',
            $textNoEntregar
        );
        if (preg_match('/\bno\s+entregar\b/iu', $textNoEntregar)) {
            return true;
        }

        // "PRUEBA": excluir frases reales de compra de producto (ej. "1 frasco de prueba")
        $textPrueba = (string)preg_replace(
            '/\b(?:frascos?|unidades?|productos?|botellas?|cajas?|muestras?|gotas?|tarros?|sobres?|paquetes?|envases?|compra(?:r)?|lleva(?:r)?|pedir|pidi[oó])\s+(?:para\s+\w+\s+)?de\s+prueba\b/iu',
            ' ',
            $text
        );
        if (preg_match('/\bpruebas?\b/iu', $textPrueba)) {
            return true;
        }

        return false;
    }
}

if (!function_exists('resolveOrderZonaDetailed')) {
    /**
     * Resuelve la zona logística del pedido y devuelve metadatos para UI, Excel y auditoría.
     *
     * Prioridad:
     *  1. Valor estructurado guardado en `zona` (DB), ignorando vacío o guiones placeholder.
     *  2. Pedido de prueba ("NO ENTREGAR" / "PRUEBA") -> "" en Excel / "—" en UI.
     *  3. Guard de país: si es explícitamente distinto de Costa Rica sin `CRxxxxx` ni "zona gam/rural" -> "".
     *  4. Catálogo postal `CRxxxxx` (cuando esté poblado) + fallback en `comentario`/`direccion`:
     *     - Ambos (GAM y Rural) -> "Revisar (GAM/Rural)" (UI badge: "Revisar")
     *     - Solo GAM            -> "GAM"
     *     - Solo Rural          -> "Rural"
     *     - Ninguno             -> "" (UI: "—")
     *
     * @param array $order
     * @param array<string, string>|null $postalZoneCatalog Catálogo opcional para tests o override.
     * @return array{zona:string,ui_label:string,source:string,requires_review:bool,is_test_order:bool,postal_code:?string}
     */
    function resolveOrderZonaDetailed(array $order, ?array $postalZoneCatalog = null): array
    {
        $crPostalCode = extractCostaRicaPostalCode($order);

        // 1. Prioridad: valor estructurado en BD (`zona`)
        $dbZona = normalizeOrderZonaValue(isset($order['zona']) ? (string)$order['zona'] : null);
        if ($dbZona !== '') {
            $isConflict = ($dbZona === ORDER_ZONA_CONFLICT);
            return [
                'zona'            => $dbZona,
                'ui_label'        => $isConflict ? 'Revisar' : $dbZona,
                'source'          => 'db',
                'requires_review' => $isConflict,
                'is_test_order'   => false,
                'postal_code'     => $crPostalCode,
            ];
        }

        // 2. Pedidos de prueba
        if (isTestOrderForZona($order)) {
            return [
                'zona'            => '',
                'ui_label'        => '—',
                'source'          => 'test_order',
                'requires_review' => false,
                'is_test_order'   => true,
                'postal_code'     => $crPostalCode,
            ];
        }

        // 3. No aplicar reglas GAM/Rural a países explícitamente distintos de Costa Rica
        if (isExplicitlyNonCostaRicaOrder($order)) {
            return [
                'zona'            => '',
                'ui_label'        => '—',
                'source'          => 'none',
                'requires_review' => false,
                'is_test_order'   => false,
                'postal_code'     => $crPostalCode,
            ];
        }

        // 4. Catálogo postal determinista (preparado) + fallback en texto libre
        $catalog = $postalZoneCatalog !== null
            ? normalizeOrderZonaCatalog($postalZoneCatalog)
            : getCostaRicaPostalZoneCatalog();

        $catalogZona = ($crPostalCode !== null && isset($catalog[$crPostalCode]))
            ? $catalog[$crPostalCode]
            : null;

        $text = trim((string)($order['comentario'] ?? '') . ' ' . (string)($order['direccion'] ?? ''));
        $textHasGam = $text !== '' && (bool)preg_match('/\b(?:zona\s+)?gam\b/iu', $text);
        $textHasRural = $text !== '' && (bool)preg_match('/\b(?:zonas?\s+)?rural(?:es)?\b/iu', $text);

        $hasGam = $textHasGam || ($catalogZona === ORDER_ZONA_GAM);
        $hasRural = $textHasRural || ($catalogZona === ORDER_ZONA_RURAL);

        if ($catalogZona === ORDER_ZONA_CONFLICT || ($hasGam && $hasRural)) {
            return [
                'zona'            => ORDER_ZONA_CONFLICT,
                'ui_label'        => 'Revisar',
                'source'          => 'conflict',
                'requires_review' => true,
                'is_test_order'   => false,
                'postal_code'     => $crPostalCode,
            ];
        }

        if ($hasGam) {
            return [
                'zona'            => ORDER_ZONA_GAM,
                'ui_label'        => ORDER_ZONA_GAM,
                'source'          => (!$textHasGam && $catalogZona === ORDER_ZONA_GAM) ? 'postal_catalog' : 'text_fallback',
                'requires_review' => false,
                'is_test_order'   => false,
                'postal_code'     => $crPostalCode,
            ];
        }

        if ($hasRural) {
            return [
                'zona'            => ORDER_ZONA_RURAL,
                'ui_label'        => ORDER_ZONA_RURAL,
                'source'          => (!$textHasRural && $catalogZona === ORDER_ZONA_RURAL) ? 'postal_catalog' : 'text_fallback',
                'requires_review' => false,
                'is_test_order'   => false,
                'postal_code'     => $crPostalCode,
            ];
        }

        return [
            'zona'            => '',
            'ui_label'        => '—',
            'source'          => 'none',
            'requires_review' => false,
            'is_test_order'   => false,
            'postal_code'     => $crPostalCode,
        ];
    }
}

if (!function_exists('resolveOrderZona')) {
    /**
     * Firma principal reutilizable por tabla, detalle y exportador Excel.
     *
     * @param array $order
     * @param array<string, string>|null $postalZoneCatalog
     * @return string 'GAM' | 'Rural' | 'Revisar (GAM/Rural)' | valor DB | ''
     */
    function resolveOrderZona(array $order, ?array $postalZoneCatalog = null): string
    {
        return resolveOrderZonaDetailed($order, $postalZoneCatalog)['zona'];
    }
}

if (!function_exists('getCostaRicaGeoReference')) {
    /**
     * Catálogo canónico de las 7 provincias y 84 cantones de Costa Rica (con alias oficiales/DB)
     * para extracción/fallback determinista desde direcciones de texto libre.
     *
     * @return array{provinces:array<string,string>,cantons_by_province:array<string,array<string,string>>,all_cantons:array<string,string>}
     */
    function getCostaRicaGeoReference(): array
    {
        static $ref = null;
        if ($ref !== null) {
            return $ref;
        }

        $rawByProvince = [
            'San José' => [
                'Acosta' => ['Acosta'],
                'Alajuelita' => ['Alajuelita'],
                'Aserrí' => ['Aserrí', 'Aserri'],
                'Curridabat' => ['Curridabat'],
                'Desamparados' => ['Desamparados'],
                'Dota' => ['Dota'],
                'Escazú' => ['Escazú', 'Escazu'],
                'Goicoechea' => ['Goicoechea'],
                'León Cortés' => ['León Cortés', 'Leon Cortes', 'León Cortés Castro', 'Leon Cortes Castro'],
                'Montes de Oca' => ['Montes de Oca'],
                'Mora' => ['Mora'],
                'Moravia' => ['Moravia'],
                'Pérez Zeledón' => ['Pérez Zeledón', 'Perez Zeledon'],
                'Puriscal' => ['Puriscal'],
                'San José' => ['San José', 'San Jose'],
                'Santa Ana' => ['Santa Ana'],
                'Tarrazú' => ['Tarrazú', 'Tarrazu'],
                'Tibás' => ['Tibás', 'Tibas'],
                'Turrubares' => ['Turrubares'],
                'Vázquez de Coronado' => ['Vázquez de Coronado', 'Vazquez de Coronado', 'Coronado'],
            ],
            'Alajuela' => [
                'Alajuela' => ['Alajuela'],
                'Atenas' => ['Atenas'],
                'Grecia' => ['Grecia'],
                'Guatuso' => ['Guatuso'],
                'Los Chiles' => ['Los Chiles'],
                'Naranjo' => ['Naranjo'],
                'Orotina' => ['Orotina'],
                'Palmares' => ['Palmares'],
                'Poás' => ['Poás', 'Poas'],
                'Río Cuarto' => ['Río Cuarto', 'Rio Cuarto'],
                'San Carlos' => ['San Carlos'],
                'San Mateo' => ['San Mateo'],
                'San Ramón' => ['San Ramón', 'San Ramon'],
                'Sarchí' => ['Sarchí', 'Sarchi', 'Valverde Vega'],
                'Upala' => ['Upala'],
                'Zarcero' => ['Zarcero', 'Alfaro Ruiz'],
            ],
            'Cartago' => [
                'Alvarado' => ['Alvarado'],
                'Cartago' => ['Cartago'],
                'El Guarco' => ['El Guarco'],
                'Jiménez' => ['Jiménez', 'Jimenez'],
                'La Unión' => ['La Unión', 'La Union'],
                'Oreamuno' => ['Oreamuno'],
                'Paraíso' => ['Paraíso', 'Paraiso'],
                'Turrialba' => ['Turrialba'],
            ],
            'Heredia' => [
                'Barva' => ['Barva'],
                'Belén' => ['Belén', 'Belen'],
                'Flores' => ['Flores', 'San Joaquín de Flores', 'San Joaquin de Flores'],
                'Heredia' => ['Heredia'],
                'San Isidro' => ['San Isidro'],
                'San Pablo' => ['San Pablo'],
                'San Rafael' => ['San Rafael'],
                'Santa Bárbara' => ['Santa Bárbara', 'Santa Barbara'],
                'Santo Domingo' => ['Santo Domingo'],
                'Sarapiquí' => ['Sarapiquí', 'Sarapiqui'],
            ],
            'Guanacaste' => [
                'Abangares' => ['Abangares'],
                'Bagaces' => ['Bagaces'],
                'Cañas' => ['Cañas', 'Canas'],
                'Carrillo' => ['Carrillo'],
                'Hojancha' => ['Hojancha'],
                'La Cruz' => ['La Cruz'],
                'Liberia' => ['Liberia'],
                'Nandayure' => ['Nandayure'],
                'Nicoya' => ['Nicoya'],
                'Santa Cruz' => ['Santa Cruz'],
                'Tilarán' => ['Tilarán', 'Tilaran'],
            ],
            'Puntarenas' => [
                'Buenos Aires' => ['Buenos Aires'],
                'Corredores' => ['Corredores'],
                'Coto Brus' => ['Coto Brus'],
                'Esparza' => ['Esparza'],
                'Garabito' => ['Garabito'],
                'Golfito' => ['Golfito'],
                'Montes de Oro' => ['Montes de Oro'],
                'Monteverde' => ['Monteverde'],
                'Osa' => ['Osa'],
                'Parrita' => ['Parrita'],
                'Puerto Jiménez' => ['Puerto Jiménez', 'Puerto Jimenez'],
                'Puntarenas' => ['Puntarenas'],
                'Quepos' => ['Quepos', 'Aguirre'],
            ],
            'Limón' => [
                'Guácimo' => ['Guácimo', 'Guacimo'],
                'Limón' => ['Limón', 'Limon'],
                'Matina' => ['Matina'],
                'Pococí' => ['Pococí', 'Pococi'],
                'Siquirres' => ['Siquirres'],
                'Talamanca' => ['Talamanca'],
            ],
        ];

        $provinces = [];
        $cantonsByProvince = [];
        $allCantons = [];

        foreach ($rawByProvince as $provinceName => $cantons) {
            $provKey = orderZonaNormalizeText($provinceName);
            $provinces[$provKey] = $provinceName;
            $cantonsByProvince[$provKey] = [];
            foreach ($cantons as $canonicalCanton => $aliases) {
                foreach ($aliases as $alias) {
                    $cKey = orderZonaNormalizeText($alias);
                    $cantonsByProvince[$provKey][$cKey] = $canonicalCanton;
                    if (!isset($allCantons[$cKey])) {
                        $allCantons[$cKey] = $canonicalCanton;
                    }
                }
            }
        }

        $ref = [
            'provinces'           => $provinces,
            'cantons_by_province' => $cantonsByProvince,
            'all_cantons'         => $allCantons,
        ];
        return $ref;
    }
}

if (!function_exists('cleanOrderGeoValue')) {
    /**
     * Limpia un valor geográfico y descarta placeholders ("sn", "s/n", "n/a", "por confirmar", etc.).
     * Con `$forAddressFallback = true`, aplica reglas más estrictas para descartar URLs,
     * notas de entrega, coordenadas GPS o frases largas de señas.
     */
    function cleanOrderGeoValue(?string $raw, bool $forAddressFallback = false): string
    {
        $val = trim((string)($raw ?? ''));
        if ($val === '') {
            return '';
        }
        $val = trim((string)preg_replace('/\s+/', ' ', $val));

        $norm = orderZonaNormalizeText($val);
        $placeholders = [
            '', '-', '--', '---', '—', '–', '.', 'sn', 's/n', 's.n', 's.n.', 'n/a', 'na',
            'null', 'none', 'sin asignar', 'por confirmar', 'canton por confirmar',
            'distrito por confirmar', 'sin especificar', 'desconocido', 'no aplica', 'pendiente',
        ];
        if (in_array($norm, $placeholders, true)) {
            return '';
        }
        if (strpos($norm, 'por confirmar') !== false) {
            return '';
        }

        if ($forAddressFallback) {
            $addressPlaceholders = ['anular', 'cancelar', 'omitir', 'test', 'prueba', 'pruebas'];
            if (in_array($norm, $addressPlaceholders, true)) {
                return '';
            }
            // Eliminar ruido de prefijos/marcadores y descartar frases que no son nombres de lugar
            if (mb_strlen($val, 'UTF-8') > 60) {
                return '';
            }
            if (count(preg_split('/\s+/u', $val, -1, PREG_SPLIT_NO_EMPTY) ?: []) > 6) {
                return '';
            }
            if (preg_match('/https?:\/\/|maps\.google|whatsapp|notas?\s*:|referencia|ubicaci[oó]n|se[nñ]as\s*:|cobrar|prueba|no\s+entregar|no\s+despachar|llam(ar|e)|port[oó]n|color\b|techo\b/iu', $val)) {
                return '';
            }
            if (preg_match('/\d/', $val)) {
                return '';
            }
            if (preg_match('/\b(?:avenida|av\.?|calle|casa|metros?|mts\.?|frente|contiguo|costado|diagonal|esquina|atras|detr[aá]s|del\s|de\s+la\s|delante|mano\s+(?:derecha|izquierda)|condominio|urbanizaci[oó]n|residencial|edificio|local|almac[eé]n|super|tienda|iglesia|escuela|colegio|parque|plaza|delegaci[oó]n|banco)\b/iu', $val)) {
                return '';
            }
            // No dejar paréntesis abiertos o texto con barras/pipes
            if (preg_match('/[|\/;:]/', $val)) {
                return '';
            }
        }

        return $val;
    }
}

if (!function_exists('splitAddressOutsideParentheses')) {
    /**
     * Divide una cadena por comas ignorando las comas dentro de paréntesis.
     *
     * @return string[]
     */
    function splitAddressOutsideParentheses(string $address): array
    {
        $parts = [];
        $buf = '';
        $depth = 0;
        $len = mb_strlen($address, 'UTF-8');
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($address, $i, 1, 'UTF-8');
            if ($ch === '(') {
                $depth++;
                $buf .= $ch;
            } elseif ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                $buf .= $ch;
            } elseif ($ch === ',' && $depth === 0) {
                $trimmed = trim($buf);
                if ($trimmed !== '') {
                    $parts[] = $trimmed;
                }
                $buf = '';
            } else {
                $buf .= $ch;
            }
        }
        $trimmed = trim($buf);
        if ($trimmed !== '') {
            $parts[] = $trimmed;
        }
        return $parts;
    }
}

if (!function_exists('buildPostalCodeLookupCandidates')) {
    /**
     * Construye candidatos normalizados de código postal para búsqueda en `codigos_postales`.
     *
     * @return string[]
     */
    function buildPostalCodeLookupCandidates(array $order): array
    {
        $candidates = [];
        $prefijoPais = strtoupper(trim((string)($order['pais_prefijo_postal'] ?? '')));
        $isCr = isCostaRicaOrder($order);

        $rawSources = [];
        foreach (['codigo_postal', 'postalCode'] as $field) {
            $val = trim((string)($order[$field] ?? ''));
            if ($val !== '') {
                $rawSources[] = $val;
            }
        }

        $crExtracted = extractCostaRicaPostalCode($order);
        if ($crExtracted !== null) {
            $candidates[] = $crExtracted;
            $rawSources[] = $crExtracted;
        }

        foreach ($rawSources as $raw) {
            $upper = strtoupper(trim($raw));
            $compact = strtoupper((string)preg_replace('/[\s.]+/', '', $upper));
            $noHyphen = strtoupper((string)preg_replace('/[\s.\-]+/', '', $upper));

            foreach ([$upper, $compact, $noHyphen] as $c) {
                if ($c !== '') {
                    $candidates[] = $c;
                }
            }

            if ($prefijoPais !== '' && $noHyphen !== '' && !str_starts_with($noHyphen, $prefijoPais)) {
                $candidates[] = $prefijoPais . $noHyphen;
                if (ctype_digit($noHyphen) && strlen($noHyphen) < 4) {
                    $candidates[] = $prefijoPais . str_pad($noHyphen, 4, '0', STR_PAD_LEFT);
                }
            }

            if ($isCr && ctype_digit($noHyphen) && strlen($noHyphen) === 5) {
                $candidates[] = 'CR' . $noHyphen;
            }

            if (ctype_digit($noHyphen) && strlen($noHyphen) < 4) {
                $candidates[] = str_pad($noHyphen, 4, '0', STR_PAD_LEFT);
            }

            if (preg_match('/^CR(\d{5})$/', $noHyphen, $m)) {
                $candidates[] = 'CR' . $m[1];
                $candidates[] = $m[1];
            }
        }

        return array_values(array_unique(array_filter($candidates, fn($c) => $c !== '')));
    }
}

if (!function_exists('lookupPostalGeoEntry')) {
    /**
     * Busca la mejor entrada de catálogo geográfico postal para un pedido.
     * Prioriza clave calificada por país (`"{id_pais}|{cp}"`) y luego clave global no ambigua (`"{cp}"`).
     *
     * @param array $order
     * @param array<string, array{departamento?:string,municipio?:string,barrio?:string}> $postalGeoCatalog
     * @return array{departamento:string,municipio:string,barrio:string}|null
     */
    function lookupPostalGeoEntry(array $order, array $postalGeoCatalog): ?array
    {
        if (empty($postalGeoCatalog)) {
            return null;
        }

        $candidates = buildPostalCodeLookupCandidates($order);
        if (empty($candidates)) {
            return null;
        }

        $idPais = isset($order['id_pais']) && is_numeric($order['id_pais']) ? (int)$order['id_pais'] : 0;

        foreach ($candidates as $cp) {
            if ($idPais > 0 && isset($postalGeoCatalog["{$idPais}|{$cp}"])) {
                $row = $postalGeoCatalog["{$idPais}|{$cp}"];
                return [
                    'departamento' => cleanOrderGeoValue($row['departamento'] ?? ''),
                    'municipio'    => cleanOrderGeoValue($row['municipio'] ?? ''),
                    'barrio'       => cleanOrderGeoValue($row['barrio'] ?? ''),
                ];
            }
        }

        foreach ($candidates as $cp) {
            if (isset($postalGeoCatalog[$cp])) {
                $row = $postalGeoCatalog[$cp];
                return [
                    'departamento' => cleanOrderGeoValue($row['departamento'] ?? ''),
                    'municipio'    => cleanOrderGeoValue($row['municipio'] ?? ''),
                    'barrio'       => cleanOrderGeoValue($row['barrio'] ?? ''),
                ];
            }
        }

        return null;
    }
}

if (!function_exists('extractCostaRicaUbicacionFromText')) {
    /**
     * Extrae Provincia (departamento), Cantón (municipio) y Distrito (barrio) desde `direccion`
     * y opcionalmente el distrito desde `comentario` ("Código postal: CRxxxxx (Distrito...)").
     *
     * @return array{departamento:string,municipio:string,barrio:string}
     */
    function extractCostaRicaUbicacionFromText(array $order): array
    {
        $dep = '';
        $mun = '';
        $bar = '';

        $direccion = trim((string)($order['direccion'] ?? ''));
        $comentario = trim((string)($order['comentario'] ?? ''));

        // 1. Etiquetas explícitas en dirección (ej. "Provincia: San José", "Cantón: Escazú", "Distrito: San Rafael")
        if ($direccion !== '') {
            if (preg_match('/\b(?:departamento|provincia)\s*:\s*([^,;|\n]+)/iu', $direccion, $m)) {
                $dep = cleanOrderGeoValue($m[1], true);
            }
            if (preg_match('/\b(?:municipio|cant[oó]n)\s*:\s*([^,;|\n]+)/iu', $direccion, $m)) {
                $mun = cleanOrderGeoValue($m[1], true);
            }
            if (preg_match('/\b(?:barrio|distrito|colonia)\s*:\s*([^,;|\n]+)/iu', $direccion, $m)) {
                $bar = cleanOrderGeoValue($m[1], true);
            }
        }

        // 2. Parser de cola separada por comas para formatos reales de Costa Rica
        if ($direccion !== '' && ($dep === '' || $mun === '' || $bar === '')) {
            $ref = getCostaRicaGeoReference();
            $segments = splitAddressOutsideParentheses($direccion);

            // Ignorar "Costa Rica" / "CR" al final si viene presente
            while (!empty($segments)) {
                $tailNorm = orderZonaNormalizeText(end($segments));
                if (in_array($tailNorm, ['costa rica', 'cr', 'crc'], true)) {
                    array_pop($segments);
                } else {
                    break;
                }
            }

            $count = count($segments);
            if ($count >= 1) {
                $lastRaw = $segments[$count - 1];
                $lastNorm = orderZonaNormalizeText($lastRaw);

                if (isset($ref['provinces'][$lastNorm])) {
                    $provKey = $lastNorm;
                    $provCanonical = $ref['provinces'][$provKey];
                    $provCantons = $ref['cantons_by_province'][$provKey] ?? [];

                    if ($dep === '') {
                        $dep = $provCanonical;
                    }

                    $prev1 = $count >= 2 ? trim($segments[$count - 2]) : '';
                    $prev2 = $count >= 3 ? trim($segments[$count - 3]) : '';

                    // Caso: "<parte1> (<parte2>), <Provincia>"
                    if ($prev1 !== '' && preg_match('/^([^()]+?)\s*\(([^()]+)\)\s*$/u', $prev1, $pm)) {
                        $outerRaw = trim($pm[1]);
                        $innerRaw = trim($pm[2]);
                        $outerNorm = orderZonaNormalizeText($outerRaw);
                        $innerNorm = orderZonaNormalizeText($innerRaw);

                        if (preg_match('/^distrito\s+(.+)$/iu', $innerRaw, $dm)) {
                            // Ej. "Barva (distrito Santa Lucía), Heredia"
                            if ($mun === '') {
                                $mun = $provCantons[$outerNorm] ?? cleanOrderGeoValue($outerRaw, true);
                            }
                            if ($bar === '') {
                                $bar = cleanOrderGeoValue($dm[1], true);
                            }
                        } elseif (preg_match('/^cant[oó]n(?:\s+por\s+confirmar)?$/iu', $innerRaw)) {
                            // Ej. "San José (cantón por confirmar), San José" o "San José (cantón), San José"
                            if ($mun === '' && isset($provCantons[$outerNorm])) {
                                $mun = $provCantons[$outerNorm];
                            }
                        } elseif (preg_match('/^cant[oó]n\s+(.+)$/iu', $innerRaw, $cm)) {
                            // Ej. "San Rafael (cantón Oreamuno), Cartago"
                            $cNorm = orderZonaNormalizeText($cm[1]);
                            if ($mun === '') {
                                $mun = $provCantons[$cNorm] ?? cleanOrderGeoValue($cm[1], true);
                            }
                            if ($bar === '') {
                                $bar = cleanOrderGeoValue($outerRaw, true);
                            }
                        } else {
                            $outerIsCanton = isset($provCantons[$outerNorm]);
                            $innerIsCanton = isset($provCantons[$innerNorm]);

                            if ($innerIsCanton && !$outerIsCanton) {
                                // Ej. "San Rafael (Oreamuno), Cartago"
                                if ($mun === '') {
                                    $mun = $provCantons[$innerNorm];
                                }
                                if ($bar === '') {
                                    $bar = cleanOrderGeoValue($outerRaw, true);
                                }
                            } elseif ($outerIsCanton && !$innerIsCanton) {
                                // Ej. "Corredores (Paso Canoas), Puntarenas" o "Pococí (Roxana, Guápiles), Limón"
                                if ($mun === '') {
                                    $mun = $provCantons[$outerNorm];
                                }
                                if ($bar === '') {
                                    $innerFirst = strpos($innerRaw, ',') !== false
                                        ? trim(explode(',', $innerRaw, 2)[0])
                                        : $innerRaw;
                                    $bar = cleanOrderGeoValue($innerFirst, true);
                                }
                            } elseif ($outerIsCanton && $innerIsCanton) {
                                if ($mun === '') {
                                    $mun = $provCantons[$outerNorm];
                                }
                            }
                        }
                    } elseif ($prev1 !== '') {
                        $prev1Norm = orderZonaNormalizeText($prev1);
                        $prev2Norm = orderZonaNormalizeText($prev2);

                        // Caso: "<Cantón>, <Distrito>, <Provincia>" (ej. "Pérez Zeledón, Rivas, San José")
                        if ($prev2 !== '' && isset($provCantons[$prev2Norm]) && !isset($provCantons[$prev1Norm])) {
                            if ($mun === '') {
                                $mun = $provCantons[$prev2Norm];
                            }
                            if ($bar === '') {
                                $bar = cleanOrderGeoValue($prev1, true);
                            }
                        } elseif (isset($provCantons[$prev1Norm])) {
                            // Caso: "..., <Cantón>, <Provincia>" (ej. "PRUEBA ..., Escazú, San José")
                            if ($mun === '') {
                                $mun = $provCantons[$prev1Norm];
                            }
                            if ($bar === '' && $prev2 !== '') {
                                $bar = cleanOrderGeoValue($prev2, true);
                            }
                        } elseif ($prev2 !== '' && isset($provCantons[$prev2Norm]) && isset($provCantons[$prev1Norm])) {
                            // Ambos coinciden con cantones (ej. "Cartago, Guadalupe, Cartago" — mantener cantón)
                            if ($mun === '') {
                                $mun = $provCantons[$prev2Norm];
                            }
                            if ($bar === '') {
                                $bar = cleanOrderGeoValue($prev1, true);
                            }
                        } else {
                            // Caso: "<Distrito>, <Provincia>"
                            if ($bar === '') {
                                $bar = cleanOrderGeoValue($prev1, true);
                            }
                        }
                    }
                }
            }
        }

        // 3. Distrito desde nota estándar de código postal en comentario:
        //    "Código postal: CR40205 (Santa Lucia)" o "Código postal: CR10101 (Carmen, cabecera del cantón...)"
        if ($bar === '' && $comentario !== '') {
            if (preg_match('/c[oó]digo\s+postal\s*:\s*CR\s*-?\s*\d{5}\s*\(([^,:\)]+)/iu', $comentario, $m)) {
                $bar = cleanOrderGeoValue($m[1], true);
            }
        }

        return [
            'departamento' => $dep,
            'municipio'    => $mun,
            'barrio'       => $bar,
        ];
    }
}

if (!function_exists('resolveOrderUbicacion')) {
    /**
     * Resuelve Departamento, Municipio y Barrio de un pedido con fallback determinista:
     *  1. FKs/joins estructurados de BD (`departamento_db`, `nombre_departamento`, `departamento`, etc.)
     *  2. Campos estructurados de texto en `pedidos` (`departmentName`, `municipalitiesName`, `Location`)
     *  3. Catálogo `codigos_postales` (FK `cp_*_db` y mapa `$postalGeoCatalog` por código postal)
     *  4. Extracción controlada desde `direccion` / `comentario` (Costa Rica)
     *  5. Cadena vacía `''` cuando no se puede determinar (UI muestra "—", Excel "").
     *
     * Nunca sobrescribe `zona`.
     *
     * @param array $order
     * @param array<string, array{departamento?:string,municipio?:string,barrio?:string}> $postalGeoCatalog
     * @return array{departamento:string,municipio:string,barrio:string}
     */
    function resolveOrderUbicacion(array $order, array $postalGeoCatalog = []): array
    {
        $firstClean = static function (array $keys) use ($order): string {
            foreach ($keys as $key) {
                if (array_key_exists($key, $order)) {
                    $cleaned = cleanOrderGeoValue(is_string($order[$key]) || is_numeric($order[$key]) ? (string)$order[$key] : null);
                    if ($cleaned !== '') {
                        return $cleaned;
                    }
                }
            }
            return '';
        };

        // 1. Campos estructurados por FK / JOIN en BD
        $dep = $firstClean(['departamento_db', 'nombre_departamento', 'departamento']);
        $mun = $firstClean(['municipio_db', 'nombre_municipio', 'municipio']);
        $bar = $firstClean(['barrio_db', 'nombre_barrio', 'barrio']);
        $barFromDbFk = ($bar !== '');

        // 2. Campos de texto estructurados en `pedidos`
        if ($dep === '') {
            $dep = $firstClean(['departmentName']);
        }
        if ($mun === '') {
            $mun = $firstClean(['municipalitiesName']);
        }
        if ($bar === '') {
            $bar = $firstClean(['Location']);
        }

        // 3. Catálogo de códigos postales (`id_codigo_postal` JOIN y luego mapa batched)
        $cpDep = $firstClean(['cp_departamento_db']);
        $cpMun = $firstClean(['cp_municipio_db']);
        $cpBar = $firstClean(['cp_barrio_db', 'cp_localidad_db']);

        $catalogEntry = lookupPostalGeoEntry($order, $postalGeoCatalog);
        if ($catalogEntry !== null) {
            if ($cpDep === '') {
                $cpDep = $catalogEntry['departamento'];
            }
            if ($cpMun === '') {
                $cpMun = $catalogEntry['municipio'];
            }
            if ($cpBar === '') {
                $cpBar = $catalogEntry['barrio'];
            }
        }

        if ($dep === '' && $cpDep !== '') {
            $dep = $cpDep;
        }
        if ($mun === '' && $cpMun !== '') {
            $mun = $cpMun;
        }
        // Si `Location` duplica al departamento/provincia y el catálogo postal aporta un barrio más específico, preferirlo
        $barDuplicatesDep = (!$barFromDbFk && $bar !== '' && $dep !== '' && orderZonaNormalizeText($bar) === orderZonaNormalizeText($dep));
        if ($bar === '' && $cpBar !== '') {
            $bar = $cpBar;
        } elseif ($barDuplicatesDep && $cpBar !== '' && orderZonaNormalizeText($cpBar) !== orderZonaNormalizeText($dep)) {
            $bar = $cpBar;
        }

        // 4. Fallback desde `direccion` y `comentario` (Costa Rica)
        if ($dep === '' || $mun === '' || $bar === '') {
            $parsed = extractCostaRicaUbicacionFromText($order);
            if ($dep === '' && $parsed['departamento'] !== '') {
                $dep = $parsed['departamento'];
            }
            if ($mun === '' && $parsed['municipio'] !== '') {
                $mun = $parsed['municipio'];
            }
            if ($bar === '' && $parsed['barrio'] !== '') {
                $bar = $parsed['barrio'];
            }
        }

        return [
            'departamento' => $dep,
            'municipio'    => $mun,
            'barrio'       => $bar,
        ];
    }
}

if (!function_exists('loadPostalGeoCatalogForOrders')) {
    /**
     * Precarga en una sola consulta por lotes (sin N+1) la homologación de `codigos_postales`
     * únicamente para los pedidos que todavía carecen de departamento, municipio o barrio
     * (o cuyo `Location` duplica al departamento).
     *
     * @param PDO $db
     * @param array<int, array> $orders
     * @return array<string, array{departamento:string,municipio:string,barrio:string}>
     */
    function loadPostalGeoCatalogForOrders(PDO $db, array $orders): array
    {
        if (empty($orders)) {
            return [];
        }

        $codesNeeded = [];
        foreach ($orders as $order) {
            if (!is_array($order)) {
                continue;
            }
            $dep = cleanOrderGeoValue($order['departamento_db'] ?? $order['nombre_departamento'] ?? $order['departamento'] ?? $order['departmentName'] ?? $order['cp_departamento_db'] ?? '');
            $mun = cleanOrderGeoValue($order['municipio_db'] ?? $order['nombre_municipio'] ?? $order['municipio'] ?? $order['municipalitiesName'] ?? $order['cp_municipio_db'] ?? '');
            $barFk = cleanOrderGeoValue($order['barrio_db'] ?? $order['nombre_barrio'] ?? $order['barrio'] ?? '');
            $bar = $barFk !== '' ? $barFk : cleanOrderGeoValue($order['Location'] ?? $order['cp_barrio_db'] ?? $order['cp_localidad_db'] ?? '');

            $barDuplicatesDep = ($barFk === '' && $bar !== '' && $dep !== '' && orderZonaNormalizeText($bar) === orderZonaNormalizeText($dep));
            if ($dep !== '' && $mun !== '' && $bar !== '' && !$barDuplicatesDep) {
                continue;
            }

            foreach (buildPostalCodeLookupCandidates($order) as $cp) {
                $codesNeeded[$cp] = true;
            }
        }

        if (empty($codesNeeded)) {
            return [];
        }

        $allCodes = array_keys($codesNeeded);
        $catalog = [];
        $bareCountries = [];

        try {
            foreach (array_chunk($allCodes, 500) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $sql = "
                    SELECT
                        cp.id_pais,
                        UPPER(TRIM(cp.codigo_postal)) AS codigo_postal,
                        d.nombre AS departamento,
                        m.nombre AS municipio,
                        COALESCE(b.nombre, NULLIF(TRIM(cp.nombre_localidad), '')) AS barrio
                    FROM codigos_postales cp
                    LEFT JOIN departamentos d ON d.id = cp.id_departamento
                    LEFT JOIN municipios m    ON m.id = cp.id_municipio
                    LEFT JOIN barrios b       ON b.id = cp.id_barrio
                    WHERE cp.codigo_postal IN ({$placeholders})
                      AND (cp.activo IS NULL OR cp.activo = 1)
                ";
                $stmt = $db->prepare($sql);
                $stmt->execute($chunk);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

                foreach ($rows as $row) {
                    $cpKey = strtoupper(trim((string)($row['codigo_postal'] ?? '')));
                    if ($cpKey === '') {
                        continue;
                    }
                    $idPais = (int)($row['id_pais'] ?? 0);
                    $entry = [
                        'departamento' => (string)($row['departamento'] ?? ''),
                        'municipio'    => (string)($row['municipio'] ?? ''),
                        'barrio'       => (string)($row['barrio'] ?? ''),
                    ];

                    $qualifiedKey = "{$idPais}|{$cpKey}";
                    if (!isset($catalog[$qualifiedKey]) || (
                        $catalog[$qualifiedKey]['barrio'] === '' && $entry['barrio'] !== ''
                    )) {
                        $catalog[$qualifiedKey] = $entry;
                    }

                    // Clave bare (sin país): solo exponer si es no ambigua entre países
                    if (!array_key_exists($cpKey, $bareCountries)) {
                        $bareCountries[$cpKey] = $idPais;
                        $catalog[$cpKey] = $entry;
                    } elseif ($bareCountries[$cpKey] === $idPais) {
                        if ($catalog[$cpKey]['barrio'] === '' && $entry['barrio'] !== '') {
                            $catalog[$cpKey] = $entry;
                        }
                    } else {
                        $bareCountries[$cpKey] = -1; // ambiguo entre países
                        unset($catalog[$cpKey]);
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('loadPostalGeoCatalogForOrders aviso: ' . $e->getMessage());
            return [];
        }

        return $catalog;
    }
}

if (!function_exists('renderOrderZonaBadge')) {
    /**
     * Renderiza el badge/texto limpio para la columna `Zona` en la UI.
     */
    function renderOrderZonaBadge(array $zonaInfo): string
    {
        $zona = (string)($zonaInfo['zona'] ?? '');
        if ($zona === ORDER_ZONA_GAM) {
            return '<span class="badge-zona badge-zona-gam" title="Zona GAM">GAM</span>';
        }
        if ($zona === ORDER_ZONA_RURAL) {
            return '<span class="badge-zona badge-zona-rural" title="Zona Rural">Rural</span>';
        }
        if ($zona === ORDER_ZONA_CONFLICT) {
            return '<span class="badge-zona badge-zona-revisar" title="Revisar (GAM/Rural) — Conflicto detectado entre GAM y Rural">'
                . '<i class="bi bi-exclamation-triangle-fill me-1"></i>Revisar</span>';
        }
        if ($zona !== '') {
            return htmlspecialchars($zona, ENT_QUOTES, 'UTF-8');
        }
        return '<span class="text-muted">—</span>';
    }
}

if (!function_exists('formatOrderFieldUi')) {
    /**
     * Formatea un campo de texto opcional en UI ("—" si está vacío).
     */
    function formatOrderFieldUi(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '<span class="text-muted">—</span>';
        }
        return htmlspecialchars($trimmed, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('orderZonaExcelStyle')) {
    /**
     * Estilo PhpSpreadsheet consistente con los badges de la tabla HTML.
     *
     * @return array<string, array>|null
     */
    function orderZonaExcelStyle(string $zona): ?array
    {
        if ($zona === ORDER_ZONA_GAM) {
            return [
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'E0E7FF']],
                'font' => ['color' => ['rgb' => '1E3A8A'], 'bold' => true],
            ];
        }
        if ($zona === ORDER_ZONA_RURAL) {
            return [
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'CCFBF1']],
                'font' => ['color' => ['rgb' => '115E59'], 'bold' => true],
            ];
        }
        if ($zona === ORDER_ZONA_CONFLICT) {
            return [
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'FEF3C7']],
                'font' => ['color' => ['rgb' => '92400E'], 'bold' => true],
            ];
        }
        return null;
    }
}

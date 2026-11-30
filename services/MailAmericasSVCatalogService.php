<?php
/**
 * MailAmericasSVCatalogService
 *
 * Servicio central del catálogo oficial de cobertura de MailAmericas El Salvador
 * (tabla `mailamericas_sv_cobertura`, 263 ciudades en 14 departamentos).
 *
 * Regla de alcance estricto:
 *  - Solo aplica a clientes/proveedores con una regla activa en `forwarding_rules`
 *    asociada a un proveedor activo con slug 'mailamericas_sv' o LIKE '%mailamericas%'.
 *  - No altera clientes/proveedores de C807 ni otros países o couriers.
 */

require_once __DIR__ . '/../modelo/conexion.php';

class MailAmericasSVCatalogService
{
    /**
     * Mapa ISO 3166-2:SV de los 14 departamentos de El Salvador.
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

    /**
     * Alias frecuentes de municipios/distritos/colonias de El Salvador hacia el nombre oficial
     * del catálogo de MailAmericas El Salvador.
     * Clave = texto normalizado con `normalizarTexto()`.
     */
    private const SV_CITY_ALIASES = [
        'ciudad delgado'            => ['ciudad' => 'Delgado', 'departamento_iso' => 'SS'],
        'puerto de la libertad'     => ['ciudad' => 'Puerto La Libertad', 'departamento_iso' => 'LI'],
        'pto la libertad'           => ['ciudad' => 'Puerto La Libertad', 'departamento_iso' => 'LI'],
        'pto de la libertad'        => ['ciudad' => 'Puerto La Libertad', 'departamento_iso' => 'LI'],
        'san ildefonso'             => ['ciudad' => 'San Idelfonso', 'departamento_iso' => 'SV'],
        'santa ana centro'          => ['ciudad' => 'Santa Ana', 'departamento_iso' => 'SA'],
        'san vicente centro'        => ['ciudad' => 'San Vicente', 'departamento_iso' => 'SV'],
        'sonsonate centro'          => ['ciudad' => 'Sonsonate', 'departamento_iso' => 'SO'],
        'usulutan centro'           => ['ciudad' => 'Usulután', 'departamento_iso' => 'US'],
        'san salvador centro'       => ['ciudad' => 'San Salvador', 'departamento_iso' => 'SS'],
        'san salvador sur'          => ['ciudad' => 'San Salvador', 'departamento_iso' => 'SS'],
        'san salvador este'         => ['ciudad' => 'Soyapango', 'departamento_iso' => 'SS'],
        'san salvador oeste'        => ['ciudad' => 'Apopa', 'departamento_iso' => 'SS'],
        'san salvador norte'        => ['ciudad' => 'Aguilares', 'departamento_iso' => 'SS'],
        'la libertad centro'        => ['ciudad' => 'Santa Tecla', 'departamento_iso' => 'LI'],
        'la libertad sur'           => ['ciudad' => 'Santa Tecla', 'departamento_iso' => 'LI'],
        'la libertad norte'         => ['ciudad' => 'Quezaltepeque', 'departamento_iso' => 'LI'],
        'la libertad oeste'         => ['ciudad' => 'Colón', 'departamento_iso' => 'LI'],
        'la libertad costa'         => ['ciudad' => 'La Libertad', 'departamento_iso' => 'LI'],
        'la libertad este'          => ['ciudad' => 'Antiguo Cuscatlán', 'departamento_iso' => 'LI'],
        'perkin'                    => ['ciudad' => 'Perquín', 'departamento_iso' => 'MO'],
        'san pedro mazahuat'        => ['ciudad' => 'San Pedro Masahuat', 'departamento_iso' => 'PA'],
        'san sebastian salitrillos' => ['ciudad' => 'San Sebastián Salitrillo', 'departamento_iso' => 'SA'],
        'villa dolores'             => ['ciudad' => 'Dolores', 'departamento_iso' => 'CA'],
        'dolores villa dolores'     => ['ciudad' => 'Dolores', 'departamento_iso' => 'CA'],
        'paraiso de oratorio'       => ['ciudad' => 'Paraíso de Osorio', 'departamento_iso' => 'PA'],
        'san esteban'               => ['ciudad' => 'San Esteban Catarina', 'departamento_iso' => 'SV'],
        'rosario de la paz'         => ['ciudad' => 'El Rosario', 'departamento_iso' => 'PA'],
        'el rosario de la paz'      => ['ciudad' => 'El Rosario', 'departamento_iso' => 'PA'],
        'colonia escalon'           => ['ciudad' => 'San Salvador', 'departamento_iso' => 'SS'],
        'col escalon'               => ['ciudad' => 'San Salvador', 'departamento_iso' => 'SS'],
        'escalon'                   => ['ciudad' => 'San Salvador', 'departamento_iso' => 'SS'],
        'el delirio'                => ['ciudad' => 'San Miguel', 'departamento_iso' => 'SM'],
        'delirio'                   => ['ciudad' => 'San Miguel', 'departamento_iso' => 'SM'],
        'mercedes de la ceiba'      => ['ciudad' => 'Mercedes La Ceiba', 'departamento_iso' => 'PA'],
        'san rafael de oriente'     => ['ciudad' => 'San Rafael Oriente', 'departamento_iso' => 'SM'],
        'san miguel centro'         => ['ciudad' => 'San Miguel', 'departamento_iso' => 'SM'],
        'ahuachapan centro'         => ['ciudad' => 'Ahuachapán', 'departamento_iso' => 'AH'],
        'la union sur'              => ['ciudad' => 'La Unión', 'departamento_iso' => 'UN'],
        'la paz este'               => ['ciudad' => 'Zacatecoluca', 'departamento_iso' => 'PA'],
        'chalatenango sur'          => ['ciudad' => 'Chalatenango', 'departamento_iso' => 'CH'],
        'cabanas este'              => ['ciudad' => 'Sensuntepeque', 'departamento_iso' => 'CA'],
        'cabanas oeste'             => ['ciudad' => 'Ilobasco', 'departamento_iso' => 'CA'],
        'cuscatlan sur'             => ['ciudad' => 'Cojutepeque', 'departamento_iso' => 'CU'],
        'morazan sur'               => ['ciudad' => 'San Francisco Gotera', 'departamento_iso' => 'MO'],
        'gotera'                    => ['ciudad' => 'San Francisco Gotera', 'departamento_iso' => 'MO'],
    ];

    /** @var array|null Cache en memoria de las filas activas del catálogo */
    private static $catalogCache = null;

    /** @var array<int,bool> Cache por ID de usuario (cliente/proveedor) para regla activa */
    private static $ruleCache = [];

    /** @var int|null Cache del ID interno del país El Salvador en `paises` */
    private static $paisElSalvadorIdCache = null;

    /**
     * Limpiar caches estáticos en memoria (útil para pruebas automatizadas).
     */
    public static function limpiarCache(): void
    {
        self::$catalogCache = null;
        self::$ruleCache = [];
        self::$paisElSalvadorIdCache = null;
    }

    /**
     * Normalizar texto para comparación geográfica: minúsculas UTF-8, sin acentos ni símbolos.
     */
    public static function normalizarTexto(string $texto): string
    {
        $texto = mb_strtolower(trim($texto), 'UTF-8');
        if ($texto === '') {
            return '';
        }
        $map = [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        ];
        $texto = strtr($texto, $map);
        $texto = preg_replace('/[^a-z0-9\s]/', ' ', $texto);
        return trim((string)preg_replace('/\s+/', ' ', (string)$texto));
    }

    /**
     * Normalizar texto eliminando todos los espacios para comparación tolerante.
     */
    public static function normalizarClaveCompacta(string $texto): string
    {
        return str_replace(' ', '', self::normalizarTexto($texto));
    }

    /**
     * Normalizar un código postal de El Salvador (quita espacios, puntos, guiones y prefijo SV).
     */
    public static function normalizarCodigoPostal(string $cp): string
    {
        $cp = strtoupper(trim($cp));
        $cp = str_replace([' ', '.', '-'], '', $cp);
        if (preg_match('/^SV(\d+)$/', $cp, $m)) {
            return $m[1];
        }
        return $cp;
    }

    /**
     * Resolver un departamento de El Salvador (nombre, alias o código) a código ISO-2 (ej: "LI").
     */
    public static function resolverDepartamentoIso(string $departamento): ?string
    {
        $raw = trim($departamento);
        if ($raw === '') {
            return null;
        }

        $upper = strtoupper($raw);
        if (strpos($upper, 'SV-') === 0 && strlen($upper) === 5) {
            $upper = substr($upper, 3);
        }
        if (isset(self::SV_DEPARTMENTS[$upper])) {
            return $upper;
        }

        $norm = self::normalizarTexto($raw);
        if ($norm === '') {
            return null;
        }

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

        // Soportar frases como "Depto. de La Libertad" o "Departamento de San Salvador"
        foreach ($lookup as $nombreNorm => $iso) {
            if (strpos($norm, $nombreNorm) !== false) {
                return $iso;
            }
        }

        return null;
    }

    /**
     * Determina si un cliente y/o proveedor tiene una regla activa en `forwarding_rules`
     * asociada a MailAmericas El Salvador (`fp.slug = 'mailamericas_sv' OR fp.slug LIKE '%mailamericas%'`).
     */
    public static function tieneReglaActiva(?int $idCliente = null, ?int $idProveedor = null, ?PDO $db = null): bool
    {
        $ids = [];
        if ($idCliente !== null && $idCliente > 0) {
            $ids[] = (int)$idCliente;
        }
        if ($idProveedor !== null && $idProveedor > 0) {
            $ids[] = (int)$idProveedor;
        }
        $ids = array_values(array_unique($ids));
        if (empty($ids)) {
            return false;
        }

        $uncached = [];
        foreach ($ids as $id) {
            if (isset(self::$ruleCache[$id])) {
                if (self::$ruleCache[$id] === true) {
                    return true;
                }
            } else {
                $uncached[] = $id;
            }
        }

        if (empty($uncached)) {
            return false;
        }

        try {
            $conn = $db ?: (new Conexion())->conectar();
            $ph = implode(',', array_fill(0, count($uncached), '?'));
            $sql = "
                SELECT DISTINCT fr.id_cliente
                FROM forwarding_rules fr
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
                WHERE fr.id_cliente IN ({$ph})
                  AND (fp.slug = 'mailamericas_sv' OR fp.slug LIKE '%mailamericas%')
                  AND fr.activo = 1
                  AND fp.activo = 1
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($uncached);
            $found = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

            foreach ($uncached as $id) {
                self::$ruleCache[$id] = in_array($id, $found, true);
            }

            return !empty($found);
        } catch (Throwable $e) {
            error_log('MailAmericasSVCatalogService::tieneReglaActiva error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Retorna todos los IDs de usuario (`fr.id_cliente`) con regla activa de MailAmericas El Salvador.
     *
     * @return int[]
     */
    public static function obtenerIdsConReglaActiva(?PDO $db = null): array
    {
        try {
            $conn = $db ?: (new Conexion())->conectar();
            $stmt = $conn->query("
                SELECT DISTINCT fr.id_cliente
                FROM forwarding_rules fr
                INNER JOIN forwarding_providers fp ON fp.id = fr.id_provider
                WHERE (fp.slug = 'mailamericas_sv' OR fp.slug LIKE '%mailamericas%')
                  AND fr.activo = 1
                  AND fp.activo = 1
            ");
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
            foreach ($ids as $id) {
                if ($id > 0) {
                    self::$ruleCache[$id] = true;
                }
            }
            return $ids;
        } catch (Throwable $e) {
            error_log('MailAmericasSVCatalogService::obtenerIdsConReglaActiva error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Obtiene el `id` interno de El Salvador en la tabla `paises` (fallback 7).
     */
    public static function obtenerIdPaisElSalvador(?PDO $db = null): ?int
    {
        if (self::$paisElSalvadorIdCache !== null) {
            return self::$paisElSalvadorIdCache;
        }

        try {
            $conn = $db ?: (new Conexion())->conectar();
            $stmt = $conn->query("
                SELECT id
                FROM paises
                WHERE UPPER(codigo_iso) IN ('SV', 'SLV')
                   OR LOWER(nombre) LIKE '%salvador%'
                ORDER BY (UPPER(codigo_iso) IN ('SV', 'SLV')) DESC, id ASC
                LIMIT 1
            ");
            $id = (int)($stmt->fetchColumn() ?: 0);
            self::$paisElSalvadorIdCache = $id > 0 ? $id : 7;
            return self::$paisElSalvadorIdCache;
        } catch (Throwable $e) {
            return 7;
        }
    }

    /**
     * Cargar todas las filas activas de `mailamericas_sv_cobertura` en memoria.
     */
    private static function cargarCatalogo(?PDO $db = null): array
    {
        if (self::$catalogCache !== null) {
            return self::$catalogCache;
        }

        try {
            $conn = $db ?: (new Conexion())->conectar();
            $stmt = $conn->query("
                SELECT id, departamento, departamento_iso, departamento_normalizado,
                       id_ciudad_externo, ciudad, ciudad_normalizada,
                       codigo_postal, cobertura, tiempo_entrega
                FROM mailamericas_sv_cobertura
                WHERE cobertura = 1
                ORDER BY departamento ASC, ciudad ASC
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            self::$catalogCache = $rows;
            return $rows;
        } catch (Throwable $e) {
            error_log('MailAmericasSVCatalogService::cargarCatalogo error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Formatear una fila del catálogo al contrato estándar de respuesta.
     */
    private static function formatearResultado(array $row, string $matchedBy = 'exact', array $extra = []): array
    {
        return array_merge([
            'found'             => true,
            'ambiguous'         => false,
            'id'                => (int)$row['id'],
            'departamento'      => (string)$row['departamento'],
            'departamento_iso'  => (string)$row['departamento_iso'],
            'id_ciudad_externo' => (string)$row['id_ciudad_externo'],
            'ciudad'            => (string)$row['ciudad'],
            'codigo_postal'     => (string)$row['codigo_postal'],
            'cobertura'         => (int)$row['cobertura'] === 1,
            'tiempo_entrega'    => (string)$row['tiempo_entrega'],
            'matched_by'        => $matchedBy,
            'message'           => "Cobertura MailAmericas SV: {$row['ciudad']}, {$row['departamento']} ({$row['departamento_iso']}) — CP {$row['codigo_postal']}",
        ], $extra);
    }

    /**
     * Aplicar alias de El Salvador sobre el nombre de ciudad/municipio.
     *
     * @return array{city_norm: string, compact_norm: string, alias_dep_iso: ?string, used_alias: bool}
     */
    private static function aplicarAliasCiudad(string $rawCity): array
    {
        $cityNorm = self::normalizarTexto($rawCity);
        if ($cityNorm === '') {
            return [
                'city_norm'     => '',
                'compact_norm'  => '',
                'alias_dep_iso' => null,
                'used_alias'    => false,
            ];
        }

        // Búsqueda directa en mapa de alias
        if (isset(self::SV_CITY_ALIASES[$cityNorm])) {
            $alias = self::SV_CITY_ALIASES[$cityNorm];
            $targetNorm = self::normalizarTexto($alias['ciudad']);
            return [
                'city_norm'     => $targetNorm,
                'compact_norm'  => str_replace(' ', '', $targetNorm),
                'alias_dep_iso' => $alias['departamento_iso'] ?? null,
                'used_alias'    => true,
            ];
        }

        // Búsqueda por clave compacta (por si faltan espacios, ej. "CiudadDelgado")
        $compact = str_replace(' ', '', $cityNorm);
        foreach (self::SV_CITY_ALIASES as $aliasKey => $alias) {
            if (str_replace(' ', '', $aliasKey) === $compact) {
                $targetNorm = self::normalizarTexto($alias['ciudad']);
                return [
                    'city_norm'     => $targetNorm,
                    'compact_norm'  => str_replace(' ', '', $targetNorm),
                    'alias_dep_iso' => $alias['departamento_iso'] ?? null,
                    'used_alias'    => true,
                ];
            }
        }

        return [
            'city_norm'     => $cityNorm,
            'compact_norm'  => $compact,
            'alias_dep_iso' => null,
            'used_alias'    => false,
        ];
    }

    /**
     * Resolver ubicación oficial MailAmericas SV por (departamento, municipio/ciudad).
     */
    public static function resolverUbicacion(string $departamento = '', string $ciudad = '', ?PDO $db = null): array
    {
        $rawCity = trim($ciudad);
        if ($rawCity === '') {
            return [
                'found'     => false,
                'ambiguous' => false,
                'message'   => 'Municipio/ciudad vacío para resolver en cobertura MailAmericas SV.',
            ];
        }

        $catalog = self::cargarCatalogo($db);
        if (empty($catalog)) {
            return [
                'found'     => false,
                'ambiguous' => false,
                'message'   => 'El catálogo mailamericas_sv_cobertura está vacío o no disponible.',
            ];
        }

        $depIso = self::resolverDepartamentoIso($departamento);
        $aliasRes = self::aplicarAliasCiudad($rawCity);

        // Si no se encontró directo y venía "Ciudad, Departamento" o "Ciudad / Departamento", intentar extraer la ciudad
        if (!$aliasRes['used_alias'] && (strpos($rawCity, ',') !== false || strpos($rawCity, '/') !== false)) {
            $parts = preg_split('/[,\/]/', $rawCity);
            $firstPart = trim((string)($parts[0] ?? ''));
            if ($firstPart !== '' && $firstPart !== $rawCity) {
                $depHint = $depIso ?: self::resolverDepartamentoIso(trim((string)($parts[1] ?? '')));
                $subRes = self::resolverUbicacion($depHint ?: $departamento, $firstPart, $db);
                if (!empty($subRes['found'])) {
                    return $subRes;
                }
            }
        }

        $targetNorm    = $aliasRes['city_norm'];
        $targetCompact = $aliasRes['compact_norm'];
        $effectiveIso  = $depIso ?? $aliasRes['alias_dep_iso'];
        $matchedType   = $aliasRes['used_alias'] ? 'alias' : 'exact';

        // 1. Coincidencia exacta filtrada por departamento ISO (si se conoce o lo aportó el alias)
        if ($effectiveIso !== null) {
            $matches = [];
            foreach ($catalog as $row) {
                if ($row['departamento_iso'] !== $effectiveIso) {
                    continue;
                }
                if (
                    $row['ciudad_normalizada'] === $targetNorm
                    || str_replace(' ', '', (string)$row['ciudad_normalizada']) === $targetCompact
                ) {
                    $matches[] = $row;
                }
            }
            if (count($matches) === 1) {
                return self::formatearResultado($matches[0], $matchedType);
            }
        }

        // 2. Coincidencia exacta en todo El Salvador (útil si el departamento venía vacío o equivocado,
        //    por ejemplo "San Salvador" para "Santa Tecla")
        $globalMatches = [];
        foreach ($catalog as $row) {
            if (
                $row['ciudad_normalizada'] === $targetNorm
                || str_replace(' ', '', (string)$row['ciudad_normalizada']) === $targetCompact
            ) {
                $globalMatches[] = $row;
            }
        }
        if (count($globalMatches) === 1) {
            return self::formatearResultado($globalMatches[0], $matchedType . '_global');
        }
        if (count($globalMatches) > 1) {
            $deptos = array_map(fn($r) => "{$r['ciudad']} ({$r['departamento']})", $globalMatches);
            return [
                'found'      => false,
                'ambiguous'  => true,
                'candidates' => $globalMatches,
                'message'    => "Municipio '{$rawCity}' coincide con múltiples departamentos en MailAmericas SV: " . implode(', ', $deptos) . '. Especifica el departamento.',
            ];
        }

        // 3. Coincidencia parcial conservadora dentro del departamento especificado (si longitud >= 4)
        $searchIso = $depIso ?? $aliasRes['alias_dep_iso'];
        if ($searchIso !== null && strlen($targetNorm) >= 4) {
            $partialMatches = [];
            foreach ($catalog as $row) {
                if ($row['departamento_iso'] !== $searchIso) {
                    continue;
                }
                $rowNorm = (string)$row['ciudad_normalizada'];
                if (strpos($rowNorm, $targetNorm) !== false || strpos($targetNorm, $rowNorm) !== false) {
                    $partialMatches[] = $row;
                }
            }
            if (count($partialMatches) === 1) {
                return self::formatearResultado($partialMatches[0], 'partial_depto');
            }
        }

        return [
            'found'     => false,
            'ambiguous' => false,
            'message'   => "No se encontró '{$rawCity}'" . ($departamento !== '' ? " (Depto: '{$departamento}')" : '') . " en la cobertura oficial de MailAmericas El Salvador.",
        ];
    }

    /**
     * Resolver ubicación inversa por código postal de El Salvador (4 dígitos).
     * Si el código postal está compartido por 2 municipios (ej. 1511 o 1621), desambigua
     * usando ciudad/departamento o selecciona un resultado determinístico marcando `multiple => true`.
     */
    public static function resolverPorCodigoPostal(string $codigoPostal, string $departamento = '', string $ciudad = '', ?PDO $db = null): array
    {
        $cpNorm = self::normalizarCodigoPostal($codigoPostal);
        if ($cpNorm === '') {
            return [
                'found'     => false,
                'ambiguous' => false,
                'message'   => 'Código postal vacío para resolver en MailAmericas SV.',
            ];
        }

        $catalog = self::cargarCatalogo($db);
        if (empty($catalog)) {
            return [
                'found'     => false,
                'ambiguous' => false,
                'message'   => 'El catálogo mailamericas_sv_cobertura está vacío o no disponible.',
            ];
        }

        $matches = [];
        foreach ($catalog as $row) {
            if ((string)$row['codigo_postal'] === $cpNorm) {
                $matches[] = $row;
            }
        }

        if (empty($matches)) {
            return [
                'found'     => false,
                'ambiguous' => false,
                'message'   => "El código postal '{$codigoPostal}' no pertenece a la cobertura oficial de MailAmericas El Salvador.",
            ];
        }

        if (count($matches) === 1) {
            return self::formatearResultado($matches[0], 'postal_code');
        }

        // Múltiples ciudades comparten este CP (ej: 1511 -> La Libertad / Puerto La Libertad; 1621 -> Santiago Nonualco / San Juan Nonualco)
        $aliasRes = self::aplicarAliasCiudad($ciudad);
        $depIso   = self::resolverDepartamentoIso($departamento);

        if ($aliasRes['city_norm'] !== '') {
            foreach ($matches as $row) {
                if (
                    $row['ciudad_normalizada'] === $aliasRes['city_norm']
                    || str_replace(' ', '', (string)$row['ciudad_normalizada']) === $aliasRes['compact_norm']
                ) {
                    return self::formatearResultado($row, 'postal_code_city');
                }
            }
        }

        if ($depIso !== null) {
            $byDepto = array_values(array_filter($matches, fn($r) => $r['departamento_iso'] === $depIso));
            if (count($byDepto) === 1) {
                return self::formatearResultado($byDepto[0], 'postal_code_depto');
            }
            if (!empty($byDepto)) {
                $matches = $byDepto;
            }
        }

        // Selección determinística cuando no hay ciudad que desambigüe:
        // preferir cabecera/ciudad homónima al departamento, luego Next day, luego menor id
        $ordered = $matches;
        usort($ordered, function ($a, $b) {
            $aHom = ($a['ciudad_normalizada'] === $a['departamento_normalizado']) ? 0 : 1;
            $bHom = ($b['ciudad_normalizada'] === $b['departamento_normalizado']) ? 0 : 1;
            if ($aHom !== $bHom) {
                return $aHom <=> $bHom;
            }
            $aFast = (stripos((string)$a['tiempo_entrega'], 'next') !== false) ? 0 : 1;
            $bFast = (stripos((string)$b['tiempo_entrega'], 'next') !== false) ? 0 : 1;
            if ($aFast !== $bFast) {
                return $aFast <=> $bFast;
            }
            return ((int)$a['id']) <=> ((int)$b['id']);
        });

        return self::formatearResultado($ordered[0], 'postal_code_shared', [
            'multiple' => true,
            'matches'  => array_map(fn($r) => [
                'departamento'  => $r['departamento'],
                'ciudad'        => $r['ciudad'],
                'codigo_postal' => $r['codigo_postal'],
            ], $matches),
        ]);
    }

    /**
     * Resolver ubicación intentando primero por (departamento, ciudad) y si no encuentra,
     * haciendo fallback inverso por código postal.
     */
    public static function resolverDesdeCampos(string $departamento = '', string $ciudad = '', string $codigoPostal = '', ?PDO $db = null): array
    {
        $ciudad = trim($ciudad);
        $departamento = trim($departamento);
        $codigoPostal = trim($codigoPostal);

        $cityResult = null;
        if ($ciudad !== '') {
            $cityResult = self::resolverUbicacion($departamento, $ciudad, $db);
            if (!empty($cityResult['found'])) {
                return $cityResult;
            }
        }

        if ($codigoPostal !== '') {
            $cpResult = self::resolverPorCodigoPostal($codigoPostal, $departamento, $ciudad, $db);
            if (!empty($cpResult['found'])) {
                return $cpResult;
            }
            if ($cityResult === null) {
                return $cpResult;
            }
        }

        if ($cityResult !== null) {
            return $cityResult;
        }

        return [
            'found'     => false,
            'ambiguous' => false,
            'message'   => 'No se proporcionó municipio/ciudad ni código postal para resolver en MailAmericas SV.',
        ];
    }

    /**
     * Listar los 14 departamentos de cobertura MailAmericas El Salvador.
     *
     * @return array<int, array{id: int, nombre: string, departamento: string, departamento_iso: string, total_ciudades: int}>
     */
    public static function listarDepartamentos(?PDO $db = null): array
    {
        $catalog = self::cargarCatalogo($db);
        $grouped = [];
        foreach ($catalog as $row) {
            $iso = $row['departamento_iso'];
            if (!isset($grouped[$iso])) {
                $grouped[$iso] = [
                    'id'               => count($grouped) + 1,
                    'nombre'           => $row['departamento'],
                    'departamento'     => $row['departamento'],
                    'departamento_iso' => $iso,
                    'total_ciudades'   => 0,
                ];
            }
            $grouped[$iso]['total_ciudades']++;
        }

        $list = array_values($grouped);
        usort($list, fn($a, $b) => strcmp($a['nombre'], $b['nombre']));
        return $list;
    }

    /**
     * Listar municipios/ciudades de cobertura MailAmericas SV (opcionalmente filtrados por departamento).
     */
    public static function listarMunicipios(?string $departamento = null, ?PDO $db = null): array
    {
        $catalog = self::cargarCatalogo($db);
        $depIsoFilter = ($departamento !== null && trim($departamento) !== '')
            ? self::resolverDepartamentoIso($departamento)
            : null;

        $out = [];
        foreach ($catalog as $row) {
            if ($depIsoFilter !== null && $row['departamento_iso'] !== $depIsoFilter) {
                continue;
            }
            $out[] = [
                'id'                => (int)$row['id'],
                'nombre'            => $row['ciudad'],
                'ciudad'            => $row['ciudad'],
                'departamento'      => $row['departamento'],
                'dep_nombre'        => $row['departamento'],
                'departamento_iso'  => $row['departamento_iso'],
                'id_ciudad_externo' => $row['id_ciudad_externo'],
                'codigo_postal'     => $row['codigo_postal'],
                'tiempo_entrega'    => $row['tiempo_entrega'],
                'cobertura'         => (int)$row['cobertura'] === 1,
                'pais'              => 'El Salvador',
            ];
        }
        return $out;
    }

    /**
     * Listar códigos postales de cobertura MailAmericas SV (opcionalmente filtrados por departamento).
     */
    public static function listarCodigosPostales(?string $departamento = null, ?PDO $db = null): array
    {
        return self::listarMunicipios($departamento, $db);
    }
}

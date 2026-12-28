<?php
require_once __DIR__ . '/../modelo/codigos_postales.php';

class AddressService {

    /**
     * Obtiene el prefijo postal de un país desde la BD.
     * Retorna null si el país no tiene prefijo (ej. Guatemala).
     */
    private static function obtenerPrefijoPais($id_pais) {
        if (empty($id_pais)) return null;
        try {
            $db = (new Conexion())->conectar();
            $stmt = $db->prepare("SELECT prefijo_postal FROM paises WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => (int)$id_pais]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? ($row['prefijo_postal'] ?: null) : null;
        } catch (Exception $e) {
            error_log("AddressService::obtenerPrefijoPais error: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Normaliza un código postal (trim, upper, quita espacios/puntos).
     * Si se pasa id_pais y el CP no tiene el prefijo del país, lo agrega automáticamente.
     *
     * Ejemplo: normalizarCP('10101', 2) → 'CR10101' (Costa Rica)
     *          normalizarCP('CR10101', 2) → 'CR10101' (ya tiene prefijo, no duplica)
     *          normalizarCP('04011', 6) → '04011'   (Guatemala sin prefijo, se deja igual)
     */
    public static function normalizarCP($cp, $id_pais = null) {
        if (empty($cp)) return null;

        $cp = strtoupper(trim((string)$cp));
        $cp = str_replace([' ', '.'], '', $cp);

        if ($id_pais) {
            $prefijo = self::obtenerPrefijoPais($id_pais);
            if ($prefijo && !str_starts_with($cp, $prefijo)) {
                $cp = $prefijo . $cp;
            }
        }

        return $cp;
    }

    /**
     * Busca o registra un código postal y retorna su información.
     * Normaliza el CP usando el prefijo_postal del país automáticamente.
     */
    public static function resolverHomologacion($id_pais, $codigo_postal, $data_adicional = []) {
        if (empty($id_pais) || empty($codigo_postal)) return null;

        $cp_norm = self::normalizarCP($codigo_postal, $id_pais);

        // 1. Buscar si ya existe
        $id_barrio_buscar = $data_adicional['id_barrio'] ?? null;
        $db = (new Conexion())->conectar();
        if ($id_barrio_buscar) {
            $stmt = $db->prepare("SELECT * FROM codigos_postales WHERE id_pais = :id_pais AND codigo_postal = :cp AND id_barrio = :id_barrio");
            $stmt->execute([':id_pais' => $id_pais, ':cp' => $cp_norm, ':id_barrio' => $id_barrio_buscar]);
        } else {
            $stmt = $db->prepare("SELECT * FROM codigos_postales WHERE id_pais = :id_pais AND codigo_postal = :cp AND id_barrio IS NULL");
            $stmt->execute([':id_pais' => $id_pais, ':cp' => $cp_norm]);
        }
        $homologacion = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($homologacion) {
            return $homologacion;
        }

        // 2. Si no existe, crear un registro "parcial"
        try {
            $nuevo_id = CodigosPostalesModel::crear([
                'id_pais'         => $id_pais,
                'codigo_postal'   => $cp_norm,
                'id_departamento' => $data_adicional['id_departamento'] ?? null,
                'id_municipio'    => $data_adicional['id_municipio']    ?? null,
                'id_barrio'       => $data_adicional['id_barrio']       ?? null,
                'nombre_localidad'=> $data_adicional['nombre_localidad']?? null,
            ]);

            if ($nuevo_id) {
                return CodigosPostalesModel::obtenerPorId($nuevo_id);
            }
        } catch (Exception $e) {
            // Race condition: duplicado → re-consultar
            if (strpos($e->getMessage(), '23000') !== false) {
                $stmt->execute([':id_pais' => $id_pais, ':cp' => $cp_norm]);
                return $stmt->fetch(PDO::FETCH_ASSOC);
            }
            error_log("Error in resolverHomologacion: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Infiere el id_pais más confiable cuando no se especificó explícitamente,
     * evitando asignar El Salvador (id=7) por defecto cuando la moneda es USD.
     *
     * Prioridad:
     *  1. id_municipio -> departamentos.id_pais
     *  2. id_departamento -> departamentos.id_pais
     *  3. Prefijo postal explícito en codigo_postal (ej. PA7088 -> Panamá)
     *  4. usuarios.id_pais del proveedor y luego del cliente
     *  5. Búsqueda global única en codigos_postales
     *  6. id_moneda solo como último recurso y nunca para USD / monedas compartidas
     *
     * @param array $context
     * @return int|null
     */
    public static function inferirIdPais(array $context): ?int {
        try {
            $db = (new Conexion())->conectar();

            // 1. Desde id_municipio
            $idMunicipio = !empty($context['id_municipio']) && is_numeric($context['id_municipio'])
                ? (int)$context['id_municipio']
                : 0;
            if ($idMunicipio > 0) {
                $st = $db->prepare("
                    SELECT d.id_pais
                    FROM municipios m
                    INNER JOIN departamentos d ON d.id = m.id_departamento
                    WHERE m.id = :mid
                      AND d.id_pais IS NOT NULL
                    LIMIT 1
                ");
                $st->execute([':mid' => $idMunicipio]);
                $paisMuni = (int)($st->fetchColumn() ?: 0);
                if ($paisMuni > 0) {
                    return $paisMuni;
                }
            }

            // 2. Desde id_departamento
            $idDepartamento = !empty($context['id_departamento']) && is_numeric($context['id_departamento'])
                ? (int)$context['id_departamento']
                : 0;
            if ($idDepartamento > 0) {
                $st = $db->prepare("
                    SELECT id_pais
                    FROM departamentos
                    WHERE id = :did
                      AND id_pais IS NOT NULL
                    LIMIT 1
                ");
                $st->execute([':did' => $idDepartamento]);
                $paisDepto = (int)($st->fetchColumn() ?: 0);
                if ($paisDepto > 0) {
                    return $paisDepto;
                }
            }

            // 3. Prefijo postal explícito en codigo_postal (ej. PA7088, CR10101, UYU11000)
            $cpRaw = (string)($context['codigo_postal'] ?? '');
            $cpClean = strtoupper(str_replace([' ', '.'], '', trim($cpRaw)));
            if ($cpClean !== '') {
                $stPref = $db->query("
                    SELECT id, prefijo_postal
                    FROM paises
                    WHERE prefijo_postal IS NOT NULL
                      AND TRIM(prefijo_postal) <> ''
                    ORDER BY LENGTH(TRIM(prefijo_postal)) DESC
                ");
                foreach ($stPref->fetchAll(PDO::FETCH_ASSOC) ?: [] as $rowPref) {
                    $pref = strtoupper(trim((string)$rowPref['prefijo_postal']));
                    $prefLen = strlen($pref);
                    if (
                        $pref !== '' &&
                        strlen($cpClean) > $prefLen &&
                        str_starts_with($cpClean, $pref) &&
                        ctype_digit(substr($cpClean, $prefLen, 1))
                    ) {
                        return (int)$rowPref['id'];
                    }
                }
            }

            // 4. usuarios.id_pais del proveedor y luego del cliente
            $userIds = [];
            if (!empty($context['id_proveedor']) && is_numeric($context['id_proveedor'])) {
                $userIds[] = (int)$context['id_proveedor'];
            }
            if (!empty($context['id_cliente']) && is_numeric($context['id_cliente'])) {
                $userIds[] = (int)$context['id_cliente'];
            }
            if (!empty($userIds)) {
                $stU = $db->prepare("
                    SELECT id_pais
                    FROM usuarios
                    WHERE id = :uid
                      AND id_pais IS NOT NULL
                      AND id_pais > 0
                    LIMIT 1
                ");
                foreach (array_unique($userIds) as $uid) {
                    $stU->execute([':uid' => $uid]);
                    $paisUsr = (int)($stU->fetchColumn() ?: 0);
                    if ($paisUsr > 0) {
                        return $paisUsr;
                    }
                }
            }

            // 5. Búsqueda global única en codigos_postales
            if ($cpClean !== '') {
                $stCp = $db->prepare("
                    SELECT DISTINCT id_pais
                    FROM codigos_postales
                    WHERE codigo_postal = :cp
                      AND activo = 1
                      AND id_pais IS NOT NULL
                    LIMIT 2
                ");
                $stCp->execute([':cp' => $cpClean]);
                $paisesCp = $stCp->fetchAll(PDO::FETCH_COLUMN) ?: [];
                if (count($paisesCp) === 1 && (int)$paisesCp[0] > 0) {
                    return (int)$paisesCp[0];
                }
            }

            // 6. id_moneda solo como último recurso y NUNCA para USD / monedas compartidas
            $idMoneda = !empty($context['id_moneda']) && is_numeric($context['id_moneda'])
                ? (int)$context['id_moneda']
                : 0;
            if ($idMoneda > 0 && $idMoneda !== 1) {
                $stMon = $db->prepare("SELECT codigo FROM monedas WHERE id = :m LIMIT 1");
                $stMon->execute([':m' => $idMoneda]);
                $codMon = strtoupper(trim((string)($stMon->fetchColumn() ?: '')));
                if ($codMon !== 'USD') {
                    $stPM = $db->prepare("SELECT id FROM paises WHERE id_moneda_local = :m LIMIT 2");
                    $stPM->execute([':m' => $idMoneda]);
                    $paisesMon = $stPM->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    if (count($paisesMon) === 1 && (int)$paisesMon[0] > 0) {
                        return (int)$paisesMon[0];
                    }
                }
            }
        } catch (Exception $e) {
            error_log("AddressService::inferirIdPais error: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Determina si la información de un código postal está incompleta
     */
    public static function isPartial($row) {
        if (!$row) return true;
        return empty($row['id_departamento']) || empty($row['id_municipio']);
    }
}

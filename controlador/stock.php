<?php

require_once __DIR__ . '/../modelo/stock.php';
require_once __DIR__ . '/../utils/session.php';
require_once __DIR__ . '/../modelo/usuario.php';

/**
 * Class StockController
 *
 * Controlador para operaciones CRUD sobre la entidad "stock".
 * Valida entradas y delega la persistencia en modelo/stock.php (StockModel).
 *
 * Notas importantes:
 * - La gestión de inventario (movimientos/ajustes) se realiza preferentemente
 *   por triggers en la base de datos; evitar duplicar lógica en PHP que
 *   pueda entrar en conflicto con dichos triggers.
 */
class StockController
{
    /**
     * Obtener todos los registros de stock.
     *
     * @return array Lista de registros (cada registro es un array asociativo con
     *               keys: id, id_vendedor, producto, cantidad). Devuelve [] si hay error.
     */
    public function listar()
    {
        return StockModel::listar();
    }

    /**
     * Obtener el inventario actual (stock total) de todos los productos.
     *
     * @return array Lista de productos con su stock actual.
     */
    public function inventarioActual()
    {
        require_once __DIR__ . '/../modelo/producto.php';
        return ProductoModel::listarConInventario();
    }

    /**
     * Obtener un registro de stock por su identificador.
     *
     * @param int|string $id Identificador del registro.
     * @return array|null Registro asociado o null si no existe.
     */
    public function ver($id)
    {
        return StockModel::obtenerPorId($id);
    }

    /**
     * Crear un nuevo registro de stock tras validar los datos.
     *
    * @param array $data Datos del stock:
    *                    - int    id_usuario (obligatorio, >0)
    *                    - int    id_producto (obligatorio, >0)
    *                    - int    cantidad     (obligatorio, >=0)
     * @return array Respuesta estructurada:
     *               - Si validación falla: ['success'=>false,'message'=>...,'errors'=>[]]
     *               - Si inserción falla: ['success'=>false,'message'=>...]
     *               - Si éxito: ['success'=>true,'message'=>...,'id'=> <nuevoId>]
     */
    public function crear(array $data)
    {
        // Normalizar claves para StockModel (id_usuario, id_producto)
        if (isset($data['id_vendedor']) && !isset($data['id_usuario'])) {
            $data['id_usuario'] = (int)$data['id_vendedor'];
        }
        // Si no se proporcionó id_usuario, intentar usar el usuario en sesión
        if ((!isset($data['id_usuario']) || (int)$data['id_usuario'] <= 0) && isset($_SESSION['user_id'])) {
            $data['id_usuario'] = (int) $_SESSION['user_id'];
        }
        if (isset($data['producto']) && !isset($data['id_producto'])) {
            // intentar resolver producto si vino como nombre (no intentamos crear aquí)
            if (is_numeric($data['producto'])) {
                $data['id_producto'] = (int)$data['producto'];
            }
        }

        $validacion = $this->validarDatos($data);
        if (!$validacion['success']) {
            return $validacion;
        }

        $nuevoId = StockModel::crear($data);
        if ($nuevoId === false) {
            return [
                'success' => false,
                'message' => 'No fue posible registrar el stock.'
            ];
        }

        return [
            'success' => true,
            'message' => 'Stock registrado correctamente.',
            'id' => $nuevoId
        ];
    }

    /**
     * Actualizar un registro de stock existente.
     *
     * @param int $id Identificador del registro a actualizar.
     * @param array $data Mismos campos que en crear().
     * @return array Respuesta estructurada indicando éxito o fallo.
     */
    public function actualizar($id, array $data)
    {
        // Normalizar claves para StockModel
        if (isset($data['id_vendedor']) && !isset($data['id_usuario'])) {
            $data['id_usuario'] = (int)$data['id_vendedor'];
        }
        if (isset($data['producto']) && !isset($data['id_producto'])) {
            if (is_numeric($data['producto'])) {
                $data['id_producto'] = (int)$data['producto'];
            }
        }

        $validacion = $this->validarDatos($data);
        if (!$validacion['success']) {
            return $validacion;
        }

        $ok = StockModel::actualizar($id, $data);
        if (!$ok) {
            return [
                'success' => false,
                'message' => 'No se pudo actualizar el registro.'
            ];
        }

        return [
            'success' => true,
            'message' => 'Stock actualizado correctamente.'
        ];
    }

    /**
     * Eliminar un registro de stock por id.
     *
     * @param int $id Identificador del registro.
     * @return array Respuesta estructurada indicando éxito o fallo.
     */
    public function eliminar($id)
    {
        $ok = StockModel::eliminar($id);
        if (!$ok) {
            return [
                'success' => false,
                'message' => 'No se pudo eliminar el registro.'
            ];
        }

        return [
            'success' => true,
            'message' => 'Registro eliminado.'
        ];
    }

    /**
     * Ejecutar Compensación / Traspaso entre SKUs (Homologación) validando sesión,
     * permisos, propiedad de ambos productos y delegando la transacción a StockModel.
     *
     * @param array $input
     * @return array
     */
    public function compensarSku(array $input): array
    {
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/producto.php';

        $userId = getCurrentUserId();
        if (!$userId || (empty($_SESSION['registrado']) && !isset($GLOBALS['API_USER_ID']))) {
            return [
                'success'     => false,
                'http_status' => 401,
                'code'        => 'UNAUTHENTICATED',
                'message'     => 'Sesión expirada o no autenticada. Inicia sesión nuevamente.',
            ];
        }

        $esAdmin = isSuperAdmin();
        if (!$esAdmin && !isProveedor() && !isCliente() && !canCreateCatalogData()) {
            return [
                'success'     => false,
                'http_status' => 403,
                'code'        => 'FORBIDDEN',
                'message'     => 'No tienes permisos para registrar compensaciones entre SKUs.',
            ];
        }

        $idOrigen  = (int)($input['id_producto_origen'] ?? 0);
        $idDestino = (int)($input['id_producto_destino'] ?? 0);

        if ($idOrigen <= 0 || $idDestino <= 0) {
            return [
                'success'     => false,
                'http_status' => 422,
                'code'        => 'PRODUCTOS_REQUERIDOS',
                'message'     => 'Debes seleccionar tanto el Producto Origen como el Producto Destino.',
            ];
        }

        if ($idOrigen === $idDestino) {
            return [
                'success'     => false,
                'http_status' => 422,
                'code'        => 'MISMO_PRODUCTO',
                'message'     => 'El Producto Origen y el Producto Destino no pueden ser el mismo SKU.',
            ];
        }

        $prodOrigen  = ProductoModel::obtenerPorId($idOrigen);
        $prodDestino = ProductoModel::obtenerPorId($idDestino);

        if (!$prodOrigen || !$prodDestino) {
            return [
                'success'     => false,
                'http_status' => 404,
                'code'        => 'PRODUCTO_NO_ENCONTRADO',
                'message'     => 'Uno o ambos productos seleccionados no existen.',
            ];
        }

        if (!$esAdmin && (!canEditProduct($prodOrigen) || !canEditProduct($prodDestino))) {
            return [
                'success'     => false,
                'http_status' => 403,
                'code'        => 'OWNERSHIP_FORBIDDEN',
                'message'     => 'No tienes permiso para modificar el inventario de uno o ambos productos.',
            ];
        }

        $ownerOrigen  = isset($prodOrigen['id_usuario_creador']) && $prodOrigen['id_usuario_creador'] !== null ? (int)$prodOrigen['id_usuario_creador'] : 0;
        $ownerDestino = isset($prodDestino['id_usuario_creador']) && $prodDestino['id_usuario_creador'] !== null ? (int)$prodDestino['id_usuario_creador'] : 0;

        // Cruce entre operaciones/clientes distintos (ej. Costa Rica -> Panamá): exclusivo de Administrador
        if ($ownerOrigen !== $ownerDestino && !$esAdmin) {
            return [
                'success'     => false,
                'http_status' => 403,
                'code'        => 'CROSS_OWNER_FORBIDDEN',
                'message'     => 'Las compensaciones entre SKUs de distintos clientes/operaciones requieren rol Administrador.',
            ];
        }

        $ubicacion = trim((string)($input['ubicacion'] ?? $input['ubicacion_origen'] ?? 'Principal'));
        if ($ubicacion === '') {
            $ubicacion = 'Principal';
        }

        $docRef = trim((string)($input['referencia_documento'] ?? ''));
        if ($docRef === '' && isset($input['referencia_id'])) {
            $docRef = trim((string)$input['referencia_id']);
        }

        $payload = [
            'id_producto_origen'           => $idOrigen,
            'id_producto_destino'          => $idDestino,
            'cantidad'                     => isset($input['cantidad']) ? (int)$input['cantidad'] : 0,
            'costo_unitario'               => $input['costo_unitario'] ?? null,
            'ubicacion'                    => $ubicacion,
            'motivo'                       => (string)($input['motivo'] ?? ''),
            'alcance'                      => trim((string)($input['alcance'] ?? 'stock_directo')),
            'reasignar_reservas_cruzadas'  => !empty($input['reasignar_reservas_cruzadas']),
            'referencia_tipo'              => trim((string)($input['referencia_tipo'] ?? '')) ?: 'compensacion_sku',
            'referencia_documento'         => $docRef,
            'transfer_group_uuid'          => trim((string)($input['transfer_group_uuid'] ?? '')),
            'permitir_stock_negativo'      => !empty($input['permitir_stock_negativo']),
            'autorizacion_negativo_motivo' => (string)($input['autorizacion_negativo_motivo'] ?? ''),
            'id_usuario'                   => (int)$userId,
            'es_admin'                     => $esAdmin,
        ];

        return StockModel::registrarCompensacionSku($payload);
    }

    /**
     * Obtener diagnóstico de inventario de un producto (y cruce opcional con contraparte).
     *
     * @param int      $idProducto
     * @param int|null $idContraparte
     * @return array
     */
    public function diagnosticoProducto(int $idProducto, ?int $idContraparte = null): array
    {
        require_once __DIR__ . '/../utils/permissions.php';
        require_once __DIR__ . '/../modelo/producto.php';

        if ($idProducto <= 0) {
            return [
                'success'     => false,
                'http_status' => 422,
                'code'        => 'PRODUCTO_INVALIDO',
                'message'     => 'ID de producto inválido.',
            ];
        }

        $diag = ProductoModel::obtenerDiagnosticoStock($idProducto, ($idContraparte && $idContraparte > 0) ? $idContraparte : null);
        if (!$diag) {
            return [
                'success'     => false,
                'http_status' => 404,
                'code'        => 'PRODUCTO_NO_ENCONTRADO',
                'message'     => 'Producto no encontrado.',
            ];
        }

        if (!canViewProduct($diag)) {
            return [
                'success'     => false,
                'http_status' => 403,
                'code'        => 'FORBIDDEN',
                'message'     => 'No tienes permiso para consultar este producto.',
            ];
        }

        return [
            'success'     => true,
            'http_status' => 200,
            'data'        => $diag,
        ];
    }

    /**
     * Validar datos mínimos para crear/actualizar stock.
     *
     * @param array $data Datos recibidos.
     * @return array Si falla: ['success'=>false,'message'=>...,'errors'=>[]]; si OK: ['success'=>true]
     */
    private function validarDatos(array $data)
    {
        $errores = [];

    $idUsuario = isset($data['id_usuario']) ? (int) $data['id_usuario'] : 0;
    // Aceptamos id_producto o producto (nombre) — preferimos id_producto
    $idProducto = isset($data['id_producto']) ? (int) $data['id_producto'] : null;
    $productoNombre = isset($data['producto']) ? trim($data['producto']) : '';
    $cantidad = isset($data['cantidad']) ? (int) $data['cantidad'] : null;
        $cantidad = isset($data['cantidad']) ? (int) $data['cantidad'] : null;

        if ($idUsuario <= 0) {
            $errores[] = 'El usuario (id_usuario) es obligatorio.';
        }

        // Verificar que el usuario exista en la tabla usuarios
        if ($idUsuario > 0) {
            $um = new UsuarioModel();
            $usuario = $um->obtenerPorId($idUsuario);
            if (!$usuario) {
                $errores[] = 'El usuario indicado no existe.';
            }
        }

        if ($idProducto === null || $idProducto <= 0) {
            // permitir que se envíe nombre de producto y resolver fuera del validador
            if ($productoNombre === '') {
                $errores[] = 'El producto es obligatorio (id_producto o nombre).';
            }
        }

        if ($cantidad === null || $cantidad < 0) {
            $errores[] = 'La cantidad debe ser un número igual o mayor a cero.';
        }

        if (!empty($errores)) {
            return [
                'success' => false,
                'message' => 'Revisa los datos ingresados.',
                'errors' => $errores
            ];
        }

        return [
            'success' => true
        ];
    }
}

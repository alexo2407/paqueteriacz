<?php

/**
 * UsuariosController
 *
 * Controlador que expone operaciones relacionadas con usuarios: listado,
 * visualización, actualización y procesos de login para el frontend.
 * Todas las operaciones de persistencia se delegan a `UsuarioModel`.
 */
class UsuariosController
{
    /******************************** */
    // MOSTRAR TODOS LOS USUARIOS
    /********************************* */
    /**
     * Retornar todos los usuarios registrados.
     * Delegado al modelo UsuarioModel::mostrarUsuarios.
     *
     * @return array Lista de usuarios o estructura vacía en caso de error.
     */
    public static function mostrarUsuariosController()
    {
        require_once __DIR__ . '/../modelo/usuario.php';
        $model = new UsuarioModel();
        $repuesta = $model->mostrarUsuarios();

        return $repuesta;
    }

    /**
     * Obtener el mapa/lista de roles disponibles en el sistema.
     *
     * @return array Mapa id => nombre de rol
     */
    public static function obtenerRolesDisponibles()
    {
        require_once __DIR__ . '/../modelo/usuario.php';
        $model = new UsuarioModel();
        return $model->listarRoles();
    }

    /**
     * Obtener la información de un usuario por id.
     *
     * @param int $id
     * @return array|null
     */
    public function verUsuario($id)
    {
        require_once __DIR__ . '/../modelo/usuario.php';
        $model = new UsuarioModel();
        return $model->obtenerPorId($id);
    }

    /**
     * Actualiza un usuario y sus roles.
     *
     * - Actualiza campos de usuario mediante UsuarioModel::actualizarUsuario
     * - Si se envían roles, actualiza asignaciones con setRolesForUser
     *
     * @param int $id
     * @param array $data Campos del usuario y opcionalmente 'roles' => []
     * @return array Envelope con success y changed
     */
    public function actualizarUsuario($id, array $data)
    {
        require_once __DIR__ . '/../modelo/usuario.php';
        $model = new UsuarioModel();

        // Separar campos de usuario de roles y proveedores permitidos
        $roles = isset($data['roles']) && is_array($data['roles']) ? $data['roles'] : [];
        $hasProvPerm = array_key_exists('proveedores_permitidos', $data);
        $proveedoresPermitidos = ($hasProvPerm && is_array($data['proveedores_permitidos'])) ? $data['proveedores_permitidos'] : [];

        $userFields = $data;
        unset($userFields['roles'], $userFields['proveedores_permitidos']);

        $resUser = $model->actualizarUsuario($id, $userFields);
        if (empty($resUser['success'])) {
            return $resUser;
        }

        $changed = !empty($resUser['changed']);

        if (!empty($roles)) {
            $resRoles = $model->setRolesForUser($id, $roles);
            if (empty($resRoles['success'])) {
                return $resRoles; // devolver error de roles si falló
            }
            $changed = true;
        }

        if ($hasProvPerm) {
            $resProv = $model->setProveedoresPermitidosForUser((int)$id, $proveedoresPermitidos);
            if (empty($resProv['success'])) {
                return $resProv;
            }
            if (!empty($resProv['changed'])) {
                $changed = true;
            }
        }

        return [
            'success' => true,
            'changed' => $changed
        ];
    }

    /**
     * Procesar la creación de un nuevo usuario desde el formulario.
     */
    public function crearUsuarioController()
    {
        if (isset($_POST['nombre']) && isset($_POST['email']) && isset($_POST['password'])) {
            
            // Validaciones básicas
            if (empty($_POST['nombre']) || empty($_POST['email']) || empty($_POST['password'])) {
                echo '<script>
                    if (window.history.replaceState) {
                        window.history.replaceState(null, null, window.location.href);
                    }
                    Swal.fire({
                        icon: "error",
                        title: "Error",
                        text: "Todos los campos obligatorios deben ser completados.",
                        showConfirmButton: true,
                        confirmButtonText: "Cerrar"
                    });
                </script>';
                return;
            }

            require_once __DIR__ . '/../modelo/pedido.php';
            $proveedoresValidos = PedidosModel::obtenerProveedores();
            $validProvIds = array_map('intval', array_column($proveedoresValidos, 'id'));

            $puedeSelProv = isset($_POST['puede_seleccionar_proveedor']) ? 1 : 0;
            $rawProvPermitidos = isset($_POST['proveedores_permitidos']) && is_array($_POST['proveedores_permitidos'])
                ? $_POST['proveedores_permitidos']
                : [];
            $provPermitidos = array_values(array_unique(array_filter(array_map('intval', $rawProvPermitidos), static function ($v) use ($validProvIds) {
                return $v > 0 && in_array($v, $validProvIds, true);
            })));
            $idProvFijo = ($puedeSelProv === 0 && !empty($_POST['id_proveedor_fijo']) && is_numeric($_POST['id_proveedor_fijo']))
                ? (int)$_POST['id_proveedor_fijo']
                : null;

            if ($puedeSelProv === 1 && empty($provPermitidos)) {
                echo '<script>
                    if (window.history.replaceState) {
                        window.history.replaceState(null, null, window.location.href);
                    }
                    Swal.fire({
                        icon: "error",
                        title: "Proveedores requeridos",
                        text: "Debes seleccionar al menos un proveedor autorizado cuando activas la selección de proveedor.",
                        showConfirmButton: true,
                        confirmButtonText: "Cerrar"
                    });
                </script>';
                return;
            }

            if ($idProvFijo !== null && !in_array($idProvFijo, $validProvIds, true)) {
                echo '<script>
                    if (window.history.replaceState) {
                        window.history.replaceState(null, null, window.location.href);
                    }
                    Swal.fire({
                        icon: "error",
                        title: "Proveedor fijo inválido",
                        text: "El proveedor fijo seleccionado no es válido.",
                        showConfirmButton: true,
                        confirmButtonText: "Cerrar"
                    });
                </script>';
                return;
            }

            $data = [
                'nombre' => $_POST['nombre'],
                'email' => $_POST['email'],
                'password' => $_POST['password'],
                'telefono' => $_POST['telefono'] ?? null,
                'id_pais' => $_POST['id_pais'] ?? null,
                'activo' => isset($_POST['activo']) ? 1 : 0,
                'id_estado' => $_POST['id_estado'] ?? null,
                'mostrar_courier' => isset($_POST['mostrar_courier']) ? 1 : 0,
                'alias_courier' => !empty($_POST['alias_courier']) ? trim($_POST['alias_courier']) : null,
                'mostrar_tracking' => isset($_POST['mostrar_tracking']) ? 1 : 0,
                'puede_editar_pedidos' => isset($_POST['puede_editar_pedidos']) ? 1 : 0,
                'mostrar_informes' => isset($_POST['mostrar_informes']) ? 1 : 0,
                'puede_seleccionar_proveedor' => $puedeSelProv,
                'id_proveedor_fijo' => $idProvFijo
            ];

            require_once __DIR__ . '/../modelo/usuario.php';
            $model = new UsuarioModel();
            
            $newId = $model->crearUsuario($data);

            if ($newId) {
                // Asignar roles si se seleccionaron
                if (!empty($_POST['roles']) && is_array($_POST['roles'])) {
                    // Convertir a enteros
                    $rolesIds = array_map('intval', $_POST['roles']);
                    $model->setRolesForUser($newId, $rolesIds);
                } elseif (!empty($_POST['rol'])) {
                    // Fallback para compatibilidad si viniera como 'rol' simple
                    $model->setRolesForUser($newId, [(int)$_POST['rol']]);
                }

                // Guardar proveedores autorizados si el selector está activado
                if ($puedeSelProv === 1) {
                    $model->setProveedoresPermitidosForUser($newId, $provPermitidos);
                }

                echo '<script>
                    if (window.history.replaceState) {
                        window.history.replaceState(null, null, window.location.href);
                    }
                    Swal.fire({
                        icon: "success",
                        title: "¡Usuario creado!",
                        text: "El usuario ha sido registrado correctamente.",
                        showConfirmButton: true,
                        confirmButtonText: "Cerrar"
                    }).then(function(result){
                        if(result.value){
                            window.location = "'.RUTA_URL.'usuarios/listar";
                        }
                    });
                </script>';
            } else {
                echo '<script>
                    if (window.history.replaceState) {
                        window.history.replaceState(null, null, window.location.href);
                    }
                    Swal.fire({
                        icon: "error",
                        title: "Error",
                        text: "No se pudo crear el usuario. Verifique si el email ya existe.",
                        showConfirmButton: true,
                        confirmButtonText: "Cerrar"
                    });
                </script>';
            }
        }
    }

    /**
     * Procesa el login desde un formulario POST
     */
    /**
     * GET /usuarios/exportar — Descarga un XLSX con todos los usuarios del sistema.
     * Solo accesible para Administradores.
     *
     * @return void (streamed download)
     */
    public function exportar()
    {
        if (empty($_SESSION['idUsuario'])) {
            http_response_code(403);
            echo 'Debes iniciar sesión.';
            exit;
        }

        require_once __DIR__ . '/../utils/authorization.php';
        require_role(['Administrador']);

        require_once __DIR__ . '/../modelo/usuario.php';
        $model = new UsuarioModel();
        $usuarios = $model->mostrarUsuarios();

        // Enriquecer cada usuario con sus roles
        foreach ($usuarios as &$u) {
            $rolesData = $model->obtenerRolesDeUsuario((int)$u['id']);
            $u['roles'] = implode(', ', $rolesData['nombres'] ?? []);
        }
        unset($u);

        $nombreArchivo = 'usuarios_export_' . date('Ymd_His') . '.xlsx';

        require_once __DIR__ . '/../vendor/autoload.php';
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Usuarios');

        // --- Cabeceras ---
        $headers = ['ID', 'Nombre', 'Email', 'Teléfono', 'País', 'Roles', 'Estado', 'Fecha Creación'];
        $cols    = ['A',  'B',     'C',     'D',         'E',    'F',     'G',      'H'];
        foreach ($headers as $i => $h) {
            $sheet->setCellValue($cols[$i] . '1', $h);
            $sheet->getColumnDimension($cols[$i])->setAutoSize(true);
        }

        $headerStyle = [
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => [
                'fillType'   => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => '0B4EA2'],   // Azul corporativo PaqueteriaCZ
            ],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER],
        ];
        $sheet->getStyle('A1:H1')->applyFromArray($headerStyle);
        $sheet->freezePane('A2');

        // --- Datos ---
        $row = 2;
        foreach ($usuarios as $u) {
            $activo        = isset($u['activo']) ? ($u['activo'] ? 'Activo' : 'Inactivo') : 'Activo';
            $fechaCreacion = !empty($u['created_at']) ? date('d/m/Y', strtotime($u['created_at'])) : '—';
            $paisNombre    = $u['pais_nombre'] ?? '—';

            $sheet->setCellValue('A' . $row, $u['id']);
            $sheet->setCellValue('B' . $row, $u['nombre'] ?? '');
            $sheet->setCellValue('C' . $row, $u['email'] ?? '');
            $sheet->setCellValue('D' . $row, $u['telefono'] ?? '');
            $sheet->setCellValue('E' . $row, $paisNombre);
            $sheet->setCellValue('F' . $row, $u['roles'] ?? '');
            $sheet->setCellValue('G' . $row, $activo);
            $sheet->setCellValue('H' . $row, $fechaCreacion);
            $row++;
        }

        // Bordes para toda la tabla
        if ($row > 2) {
            $sheet->getStyle('A1:H' . ($row - 1))->getBorders()->getAllBorders()
                ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        }

        // --- Stream ---
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
        header('Cache-Control: max-age=0');
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    /**
     * Procesar el login desde el formulario del frontend.
     *
     * - Valida parámetros POST (email, password), verifica credenciales con
     *   UsuarioModel::verificarCredenciales y establece la sesión.
     * - Redirige a dashboard en caso de éxito o vuelve a login con flash en fallo.
     *
     * @return void
     */
    public function login()
    {
        // Iniciar sesión si no está iniciada
        require_once __DIR__ . '/../utils/session.php';
        start_secure_session();

        // CSRF Protection
        require_once __DIR__ . '/../utils/csrf.php';
        require_csrf_token($_POST['csrf_token'] ?? null);

        $email = isset($_POST['email']) ? trim($_POST['email']) : null;
        $password = isset($_POST['password']) ? $_POST['password'] : null;

        if (!$email || !$password) {
            set_flash('error', 'Faltan parámetros');
            $loginUrl = defined('RUTA_URL') ? RUTA_URL . 'login' : 'index.php?enlace=login';
            header('Location: ' . $loginUrl);
            exit;
        }

        // Usar el modelo de Usuario para verificar credenciales
        require_once __DIR__ . '/../modelo/usuario.php';
        $model = new UsuarioModel();
        $user = $model->verificarCredenciales($email, $password);

        if ($user) {
            // Guardar datos en sesión
            $_SESSION['registrado'] = true;
            $_SESSION['nombre'] = $user['Usuario'];
            // id numérico principal (primer rol si existe)
            $_SESSION['rol'] = is_array($user['Roles']) && !empty($user['Roles']) ? (int)$user['Roles'][0] : ($user['Rol'] ?? null);
            $_SESSION['user_id'] = $user['ID_Usuario'];
            $_SESSION['idUsuario'] = $user['ID_Usuario']; // Compatibilidad con el resto del sistema
            $_SESSION['mostrar_courier'] = (int)($user['mostrar_courier'] ?? 0);
            $_SESSION['alias_courier'] = $user['alias_courier'] ?? null;
            $_SESSION['mostrar_tracking'] = (int)($user['mostrar_tracking'] ?? 0);
            $_SESSION['puede_editar_pedidos'] = (int)($user['puede_editar_pedidos'] ?? 0);
            $_SESSION['mostrar_informes'] = (int)($user['mostrar_informes'] ?? 0);
            $_SESSION['puede_seleccionar_proveedor'] = (int)($user['puede_seleccionar_proveedor'] ?? 0);
            $_SESSION['id_proveedor_fijo'] = !empty($user['id_proveedor_fijo']) ? (int)$user['id_proveedor_fijo'] : null;

            // Guardar también el nombre del rol para facilitar comprobaciones por vista
            try {
                $rolesMap = $model->listarRoles(); // [id => nombre]
                $roleId = $_SESSION['rol'] ?? null;
                if ($roleId !== null && isset($rolesMap[$roleId])) {
                    $_SESSION['rol_nombre'] = $rolesMap[$roleId];
                }
                // Soporte multi-rol: guardar arrays con ids y nombres
                $roles = $user['Roles'] ?? null;
                $rolesNombres = $user['RolesNombres'] ?? null;
                if (is_array($roles)) {
                    $_SESSION['roles'] = array_values(array_unique(array_map('intval', $roles)));
                }
                if (is_array($rolesNombres)) {
                    $_SESSION['roles_nombres'] = array_values(array_unique(array_filter($rolesNombres)));
                    // Si rol_nombre no está definido, tomar el primero de nombres
                    if (empty($_SESSION['rol_nombre']) && !empty($_SESSION['roles_nombres'])) {
                        $_SESSION['rol_nombre'] = $_SESSION['roles_nombres'][0];
                    }
                }
            } catch (Exception $e) {
                // Silencioso: si falla, simplemente no seteamos rol_nombre
            }

            // Limpiar posibles errores de login previos
            unset($_SESSION['login_error']);

            // Registrar acceso en el historial (IP + país)
            try {
                require_once __DIR__ . '/../modelo/historial_accesos.php';
                HistorialAccesosModel::registrar((int)$user['ID_Usuario'], 'gui');
            } catch (\Throwable $e) {
                error_log('HistorialAccesos GUI error: ' . $e->getMessage(), 3, __DIR__ . '/../logs/errors.log');
            }

            // Determinar la URL de redirección según el rol del usuario
            $rolesNombres = $_SESSION['roles_nombres'] ?? [];
            $isRepartidor = in_array(ROL_NOMBRE_REPARTIDOR, $rolesNombres, true);
            $isAdmin = in_array(ROL_NOMBRE_ADMIN, $rolesNombres, true);
            $isClienteCRM = in_array(ROL_NOMBRE_CLIENTE_CRM, $rolesNombres, true);  // CRM
            $isProveedorCRM = in_array(ROL_NOMBRE_PROVEEDOR_CRM, $rolesNombres, true);  // CRM
            
            // NutraTrade (ID 4, name "Cliente") -> ROL_NOMBRE_PROVEEDOR maps to "Cliente" string
            $isNutraTradeClient = in_array(ROL_NOMBRE_PROVEEDOR, $rolesNombres, true) || ($_SESSION['rol'] == (defined('ROL_PROVEEDOR') ? ROL_PROVEEDOR : 4));
            // RutaEX (ID 5, name "Proveedor") -> ROL_NOMBRE_CLIENTE maps to "Proveedor" string
            $isMensajero = in_array(ROL_NOMBRE_CLIENTE, $rolesNombres, true) || ($_SESSION['rol'] == (defined('ROL_CLIENTE') ? ROL_CLIENTE : 5));

            // Dependiendo del rol, lo redirigimos a donde corresponde
            if ($isRepartidor && !$isAdmin) {
                set_flash('success', 'Bienvenido ' . ($user['Usuario'] ?? '')); 
                $redirectUrl = defined('RUTA_URL') ? RUTA_URL . 'seguimiento/listar' : 'index.php?enlace=seguimiento/listar';
                header('Location: ' . $redirectUrl);
                exit;
            }
            
            if (($isClienteCRM || $isProveedorCRM) && !$isAdmin) {
                set_flash('success', 'Bienvenido ' . ($user['Usuario'] ?? '')); 
                $redirectUrl = defined('RUTA_URL') ? RUTA_URL . 'crm/notificaciones' : 'index.php?enlace=crm/notificaciones';
                header('Location: ' . $redirectUrl);
                exit;
            }

            // Clientes Logísticos (ej. NutraTrade) van directo a su Tracking
            if ($isNutraTradeClient && !$isAdmin) {
                set_flash('success', 'Bienvenido ' . ($user['Usuario'] ?? '')); 
                $redirectUrl = defined('RUTA_URL') ? RUTA_URL . 'seguimiento/admin_tracking' : 'index.php?enlace=seguimiento/admin_tracking';
                header('Location: ' . $redirectUrl);
                exit;
            }
            
            // Proveedores Logísticos / Mensajeros (ej. RutaEX) van a logística
            if ($isMensajero && !$isAdmin) {
                set_flash('success', 'Bienvenido ' . ($user['Usuario'] ?? '')); 
                $redirectUrl = defined('RUTA_URL') ? RUTA_URL . 'logistica/dashboard' : 'index.php?enlace=logistica/dashboard';
                header('Location: ' . $redirectUrl);
                exit;
            }

            // Usuarios exclusivamente Soporte van a la Mesa de Ayuda
            $rolSoporteNombre = defined('ROL_NOMBRE_SOPORTE') ? ROL_NOMBRE_SOPORTE : 'Soporte';
            $isSoporteOnly = in_array($rolSoporteNombre, $rolesNombres, true)
                && !$isAdmin
                && !$isRepartidor
                && !$isClienteCRM
                && !$isProveedorCRM
                && !$isNutraTradeClient
                && !$isMensajero
                && !in_array(ROL_NOMBRE_VENDEDOR, $rolesNombres, true);
            if ($isSoporteOnly) {
                set_flash('success', 'Bienvenido ' . ($user['Usuario'] ?? ''));
                $redirectUrl = defined('RUTA_URL') ? RUTA_URL . 'helpdesk' : 'index.php?enlace=helpdesk';
                header('Location: ' . $redirectUrl);
                exit;
            }

            // Para otros roles (Admin), redirigir a dashboard principal
            set_flash('success', 'Bienvenido ' . ($user['Usuario'] ?? '')); 
            $dashboardUrl = defined('RUTA_URL') ? RUTA_URL . 'dashboard' : 'index.php?enlace=dashboard';
            header('Location: ' . $dashboardUrl);
            exit;
        } else {
            set_flash('error', 'Credenciales inválidas');
            // También colocar el error clásico para la vista de inicio de sesión
            $_SESSION['login_error'] = 'Credenciales inválidas';
            $loginUrl = defined('RUTA_URL') ? RUTA_URL . 'login' : 'index.php?enlace=login';
            header('Location: ' . $loginUrl);
            exit;
        }
    }

}

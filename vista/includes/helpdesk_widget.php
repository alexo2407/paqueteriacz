<?php
/**
 * helpdesk_widget.php
 *
 * Widget flotante contextual global de Mesa de Ayuda / Helpdesk.
 * - Aislado con prefijos CSS/ID (.rx-hd-* / #rxHd*) para funcionar tanto en
 *   Bootstrap 5 (footer.php) como en Materialize (footer_materialize.php).
 * - Se oculta en impresión (@media print) y en el detalle de ticket (/helpdesk/ver/*).
 * - Envuelto en degradación segura para jamás romper vistas existentes.
 */
if (empty($_SESSION['registrado'])) {
    return;
}

try {
    require_once __DIR__ . '/../../utils/csrf.php';
    require_once __DIR__ . '/../../utils/permissions.php';
    require_once __DIR__ . '/../../modelo/helpdesk.php';

    if (!HelpdeskModel::isInstalled()) {
        return;
    }

    $rxHdEnlaceRaw = isset($_GET['enlace']) ? trim((string)$_GET['enlace'], '/') : '';
    $rxHdParts = array_values(array_filter(explode('/', $rxHdEnlaceRaw), fn($v) => $v !== ''));
    $rxHdModulo = strtolower($rxHdParts[0] ?? 'general');
    $rxHdAccion = strtolower($rxHdParts[1] ?? '');

    // Omitir únicamente en pantallas públicas de autenticación
    if (in_array($rxHdModulo, ['login', 'inicio', 'salir', 'recuperar-password', 'reset-password'], true)) {
        return;
    }

    $rxHdEsHelpdeskPage = ($rxHdModulo === 'helpdesk');
    $rxHdOcultarFab = ($rxHdModulo === 'helpdesk' && $rxHdAccion === 'ver');
    $rxHdCatalogo = HelpdeskModel::obtenerCatalogoInterfaces();
    $rxHdCatalogoPorGrupo = [];
    $rxHdCatalogoMap = [];
    foreach ($rxHdCatalogo as $it) {
        $rxHdCatalogoPorGrupo[$it['grupo']][] = $it;
        $rxHdCatalogoMap[strtolower($it['interfaz'])] = [
            'modulo'   => $it['modulo'],
            'interfaz' => $it['interfaz'],
            'nombre'   => $it['nombre'],
        ];
    }
    // Asegurar que la ruta actual siempre exista en el mapa si no es estándar
    $rxHdInterfazKeyTmp = HelpdeskModel::normalizarInterfazKey($rxHdEnlaceRaw);
    if (!isset($rxHdCatalogoMap[strtolower($rxHdInterfazKeyTmp)])) {
        $rxHdCatalogoMap[strtolower($rxHdInterfazKeyTmp)] = [
            'modulo'   => $rxHdModulo,
            'interfaz' => $rxHdInterfazKeyTmp,
            'nombre'   => HelpdeskModel::resolverNombreInterfaz($rxHdEnlaceRaw !== '' ? $rxHdEnlaceRaw : 'general'),
        ];
    }

    $rxHdInterfazKey = HelpdeskModel::normalizarInterfazKey($rxHdEnlaceRaw);
    $rxHdInterfazNombre = HelpdeskModel::resolverNombreInterfaz($rxHdEnlaceRaw !== '' ? $rxHdEnlaceRaw : 'general');
    $rxHdModuloNombre = HelpdeskModel::resolverNombreModulo($rxHdModulo);

    // Detectar entidad actual si estamos viendo/editando un pedido o lead
    $rxHdEntidadTipo = '';
    $rxHdEntidadId = '';
    if (isset($rxHdParts[2]) && ctype_digit($rxHdParts[2])) {
        if (in_array($rxHdModulo, ['pedidos', 'logistica', 'seguimiento'], true)) {
            $rxHdEntidadTipo = 'pedido';
            $rxHdEntidadId = $rxHdParts[2];
        } elseif ($rxHdModulo === 'crm') {
            $rxHdEntidadTipo = 'lead';
            $rxHdEntidadId = $rxHdParts[2];
        }
    }

    $rxHdCategorias = HelpdeskModel::obtenerCategorias($rxHdModulo);
    $rxHdCsrf = csrf_token();
    $rxHdBaseUrl = defined('RUTA_URL') ? RUTA_URL : '/';

    // Atajos rápidos (1 clic) según la pantalla actual
    $rxHdQuickChips = [];
    if ($rxHdModulo === 'pedidos' && $rxHdAccion === 'etiquetas') {
        $rxHdQuickChips = [
            ['label' => 'No genera etiqueta PDF',     'tipo' => 'bug_interfaz',        'slug' => 'pedidos_etiquetas',    'prio' => 'alta'],
            ['label' => 'QR o datos mal impresos',     'tipo' => 'error_datos',         'slug' => 'pedidos_etiquetas',    'prio' => 'alta'],
            ['label' => 'Error al imprimir en térmica','tipo' => 'bug_interfaz',        'slug' => 'pedidos_etiquetas',    'prio' => 'normal'],
            ['label' => 'Otra consulta',               'tipo' => 'consulta_uso',        'slug' => 'general_consulta',     'prio' => 'baja'],
        ];
    } elseif ($rxHdModulo === 'pedidos') {
        $rxHdQuickChips = [
            ['label' => 'No carga / error en tabla',   'tipo' => 'bug_interfaz',        'slug' => 'pedidos_error',        'prio' => 'alta'],
            ['label' => 'No deja editar o cambiar est.','tipo' => 'problema_pedido',    'slug' => 'pedidos_estado',       'prio' => 'normal'],
            ['label' => 'Dirección o cobertura errada','tipo' => 'error_datos',         'slug' => 'cobertura_cp',         'prio' => 'normal'],
            ['label' => 'Fallo con courier externo',   'tipo' => 'integracion_courier', 'slug' => 'forwarding_courier',   'prio' => 'alta'],
        ];
    } elseif ($rxHdModulo === 'logistica') {
        $rxHdQuickChips = [
            ['label' => 'Error al actualizar estado',  'tipo' => 'problema_pedido',     'slug' => 'logistica_panel',      'prio' => 'alta'],
            ['label' => 'Fallo en CSV / Excel',        'tipo' => 'bug_interfaz',        'slug' => 'logistica_panel',      'prio' => 'normal'],
            ['label' => 'Problema con reenvío courier','tipo' => 'integracion_courier', 'slug' => 'forwarding_courier',   'prio' => 'critica'],
            ['label' => 'Notificación incorrecta',     'tipo' => 'error_datos',         'slug' => 'logistica_panel',      'prio' => 'normal'],
        ];
    } elseif ($rxHdModulo === 'seguimiento') {
        $rxHdQuickChips = [
            ['label' => 'No funciona escáner QR',      'tipo' => 'bug_interfaz',        'slug' => 'seguimiento_tracking', 'prio' => 'alta'],
            ['label' => 'No sube foto POD',            'tipo' => 'bug_interfaz',        'slug' => 'seguimiento_tracking', 'prio' => 'alta'],
            ['label' => 'Estado de guía no coincide',  'tipo' => 'error_datos',         'slug' => 'seguimiento_tracking', 'prio' => 'normal'],
            ['label' => 'Duda de uso',                 'tipo' => 'consulta_uso',        'slug' => 'general_consulta',     'prio' => 'baja'],
        ];
    } elseif ($rxHdModulo === 'forwarding' || $rxHdModulo === 'webhooks') {
        $rxHdQuickChips = [
            ['label' => 'Courier rechazó el pedido',   'tipo' => 'integracion_courier', 'slug' => 'forwarding_courier',   'prio' => 'critica'],
            ['label' => 'Webhook no sincroniza',       'tipo' => 'integracion_courier', 'slug' => 'forwarding_courier',   'prio' => 'alta'],
            ['label' => 'Error en mapeo / regla',      'tipo' => 'error_datos',         'slug' => 'forwarding_courier',   'prio' => 'normal'],
            ['label' => 'Bug visual en logs',          'tipo' => 'bug_interfaz',        'slug' => 'general_visual',       'prio' => 'normal'],
        ];
    } elseif ($rxHdModulo === 'crm') {
        $rxHdQuickChips = [
            ['label' => 'Lead no llegó / duplicado',   'tipo' => 'integracion_courier', 'slug' => 'crm_relay',            'prio' => 'alta'],
            ['label' => 'Error al cambiar estado',     'tipo' => 'bug_interfaz',        'slug' => 'crm_relay',            'prio' => 'normal'],
            ['label' => 'Worker / integración caída',  'tipo' => 'integracion_courier', 'slug' => 'crm_relay',            'prio' => 'critica'],
            ['label' => 'Duda de uso CRM',             'tipo' => 'consulta_uso',        'slug' => 'general_consulta',     'prio' => 'baja'],
        ];
    } elseif (in_array($rxHdModulo, ['stock', 'productos', 'categorias'], true)) {
        $rxHdQuickChips = [
            ['label' => 'Diferencia de inventario',    'tipo' => 'error_datos',         'slug' => 'stock_inventario',     'prio' => 'alta'],
            ['label' => 'SKU / producto no aparece',   'tipo' => 'error_datos',         'slug' => 'stock_inventario',     'prio' => 'normal'],
            ['label' => 'Error al guardar movimiento', 'tipo' => 'bug_interfaz',        'slug' => 'stock_inventario',     'prio' => 'alta'],
            ['label' => 'Sugerencia de mejora',        'tipo' => 'mejora',              'slug' => 'general_mejora',       'prio' => 'baja'],
        ];
    } elseif (in_array($rxHdModulo, ['codigos_postales', 'paises', 'departamentos', 'municipios', 'barrios'], true)) {
        $rxHdQuickChips = [
            ['label' => 'Código postal faltante',      'tipo' => 'error_datos',         'slug' => 'cobertura_cp',         'prio' => 'normal'],
            ['label' => 'Error al importar archivo',   'tipo' => 'bug_interfaz',        'slug' => 'cobertura_cp',         'prio' => 'alta'],
            ['label' => 'Zona / barrio incorrecto',    'tipo' => 'error_datos',         'slug' => 'cobertura_cp',         'prio' => 'normal'],
            ['label' => 'Otra consulta',               'tipo' => 'consulta_uso',        'slug' => 'general_consulta',     'prio' => 'baja'],
        ];
    } else {
        $rxHdQuickChips = [
            ['label' => 'Algo no carga / error',       'tipo' => 'bug_interfaz',        'slug' => 'general_visual',       'prio' => 'alta'],
            ['label' => 'Problema con un pedido',      'tipo' => 'problema_pedido',     'slug' => 'pedidos_error',        'prio' => 'normal'],
            ['label' => 'Tengo una duda de uso',       'tipo' => 'consulta_uso',        'slug' => 'general_consulta',     'prio' => 'baja'],
            ['label' => 'Sugerir una mejora',          'tipo' => 'mejora',              'slug' => 'general_mejora',       'prio' => 'baja'],
        ];
    }

    $rxHdCatIdBySlug = [];
    foreach ($rxHdCategorias as $c) {
        $rxHdCatIdBySlug[$c['slug']] = (int)$c['id'];
    }
    $rxHdDefaultCatId = !empty($rxHdCategorias[0]['id']) ? (int)$rxHdCategorias[0]['id'] : 0;

    $rxHdConfig = [
        'baseUrl'            => $rxHdBaseUrl,
        'csrfToken'          => $rxHdCsrf,
        'modulo'             => $rxHdModulo,
        'moduloNombre'       => $rxHdModuloNombre,
        'interfaz'           => $rxHdInterfazKey,
        'interfazNombre'     => $rxHdInterfazNombre,
        'entidadTipo'        => $rxHdEntidadTipo,
        'entidadId'          => $rxHdEntidadId,
        'defaultCatId'       => $rxHdDefaultCatId,
        'catBySlug'          => $rxHdCatIdBySlug,
        'esHelpdeskPage'     => $rxHdEsHelpdeskPage,
        'catalogoInterfaces' => $rxHdCatalogoMap,
    ];
} catch (\Throwable $e) {
    error_log('[helpdesk_widget] ' . $e->getMessage());
    return;
}
?>
<style>
/* ══════ RutaEx Helpdesk Contextual Widget (aislado .rx-hd-*) ══════ */
@media print {
    .rx-hd-fab, .rx-hd-backdrop, .rx-hd-drawer { display: none !important; visibility: hidden !important; }
}
.rx-hd-fab.rx-hd-hidden { display: none !important; }
.rx-hd-switch-btn {
    background: none;
    border: none;
    color: #0B4EA2;
    font-size: 11.5px;
    font-weight: 700;
    cursor: pointer;
    padding: 0;
    text-decoration: underline;
}
.rx-hd-switch-btn:hover { color: #061C4C; }
.rx-hd-pill-last { background: #fef3c7; color: #92400e; display: none; }
.rx-hd-pill-last.rx-hd-show { display: inline-flex; }
.rx-hd-screen-picker { margin-top: 8px; display: none; }
.rx-hd-screen-picker.rx-hd-show { display: block; }
.rx-hd-other-tip {
    display: none;
    background: #fffbeb;
    border: 1px solid #fde68a;
    border-left: 3px solid #FF8A00;
    border-radius: 8px;
    padding: 8px 10px;
    font-size: 11.5px;
    color: #78350f;
    margin-bottom: 8px;
    line-height: 1.4;
}
.rx-hd-other-tip.rx-hd-show { display: block; }
.rx-hd-fab {
    position: fixed;
    right: 22px;
    bottom: 22px;
    z-index: 1046;
    display: inline-flex;
    align-items: center;
    gap: 9px;
    padding: 7px 15px 7px 7px;
    border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.22);
    background: linear-gradient(135deg, #061C4C 0%, #0B4EA2 100%);
    color: #ffffff;
    font-family: 'Inter', 'Segoe UI', sans-serif;
    font-size: 13px;
    font-weight: 600;
    letter-spacing: 0.1px;
    line-height: 1;
    cursor: pointer;
    box-shadow: 0 6px 20px rgba(6, 28, 76, 0.28), 0 2px 6px rgba(6, 28, 76, 0.14);
    transition: transform .18s ease, box-shadow .18s ease, background .18s ease;
    text-decoration: none;
}
.rx-hd-fab:hover {
    transform: translateY(-2px);
    box-shadow: 0 10px 26px rgba(6, 28, 76, 0.36), 0 4px 10px rgba(6, 28, 76, 0.18);
    color: #ffffff;
}
.rx-hd-fab:focus-visible {
    outline: 2px solid #FF8A00;
    outline-offset: 2px;
}
.rx-hd-fab-icon {
    position: relative;
    width: 32px;
    height: 32px;
    border-radius: 50%;
    background: rgba(255, 255, 255, 0.16);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
}
.rx-hd-fab-status {
    position: absolute;
    right: 0;
    bottom: 0;
    width: 9px;
    height: 9px;
    border-radius: 50%;
    background: #22c55e;
    border: 1.5px solid #0B4EA2;
}
@media (max-width: 576px) {
    .rx-hd-fab {
        right: 16px;
        bottom: 16px;
        width: 48px;
        height: 48px;
        padding: 0;
        justify-content: center;
    }
    .rx-hd-fab-icon { background: transparent; width: auto; height: auto; }
    .rx-hd-fab-status { right: -3px; bottom: -2px; }
    .rx-hd-fab-label { display: none; }
}

.rx-hd-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(6, 28, 76, 0.45);
    backdrop-filter: blur(2px);
    z-index: 1058;
    opacity: 0;
    pointer-events: none;
    transition: opacity .22s ease;
}
.rx-hd-backdrop.rx-hd-open { opacity: 1; pointer-events: auto; }

.rx-hd-drawer {
    position: fixed;
    top: 0;
    right: 0;
    height: 100vh;
    width: 440px;
    max-width: 100vw;
    background: #ffffff;
    z-index: 1060;
    display: flex;
    flex-direction: column;
    transform: translateX(102%);
    transition: transform .25s cubic-bezier(.22,.61,.36,1);
    box-shadow: -10px 0 36px rgba(6, 28, 76, 0.25);
    font-family: 'Inter', 'Segoe UI', sans-serif;
    color: #1e293b;
}
.rx-hd-drawer.rx-hd-open { transform: translateX(0); }
.rx-hd-drawer *, .rx-hd-drawer *::before, .rx-hd-drawer *::after { box-sizing: border-box; }

.rx-hd-header {
    background: linear-gradient(135deg, #061C4C 0%, #0B4EA2 100%);
    color: #fff;
    padding: 16px 20px;
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
}
.rx-hd-header h3 {
    margin: 0;
    font-size: 16px;
    font-weight: 700;
    color: #fff;
    line-height: 1.25;
}
.rx-hd-header p {
    margin: 3px 0 0;
    font-size: 12px;
    color: rgba(255,255,255,0.82);
}
.rx-hd-close {
    background: rgba(255,255,255,0.14);
    border: none;
    color: #fff;
    width: 32px;
    height: 32px;
    border-radius: 8px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
    flex-shrink: 0;
    transition: background .15s;
}
.rx-hd-close:hover { background: rgba(255,255,255,0.28); }

.rx-hd-body {
    flex: 1;
    overflow-y: auto;
    padding: 16px 20px 24px;
}

.rx-hd-context-box {
    background: #f0f6ff;
    border: 1px solid #bfdbfe;
    border-left: 4px solid #0B4EA2;
    border-radius: 10px;
    padding: 10px 12px;
    margin-bottom: 14px;
    font-size: 12.5px;
}
.rx-hd-context-title {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #0B4EA2;
    margin-bottom: 3px;
}
.rx-hd-context-screen {
    font-weight: 700;
    color: #061C4C;
    font-size: 13.5px;
}
.rx-hd-context-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 6px;
}
.rx-hd-pill {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-size: 11px;
    font-weight: 600;
    padding: 2px 8px;
    border-radius: 999px;
    background: #dbeafe;
    color: #1e40af;
}
.rx-hd-pill-err {
    background: #fee2e2;
    color: #b91c1c;
    display: none;
}
.rx-hd-pill-err.rx-hd-show { display: inline-flex; }

.rx-hd-step-label {
    font-size: 12px;
    font-weight: 700;
    color: #061C4C;
    margin: 12px 0 8px;
    display: flex;
    align-items: center;
    gap: 6px;
}
.rx-hd-step-num {
    width: 19px;
    height: 19px;
    border-radius: 50%;
    background: #FF8A00;
    color: #fff;
    font-size: 11px;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
}

.rx-hd-chips {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 7px;
    margin-bottom: 10px;
}
.rx-hd-chip {
    border: 1.5px solid #e2e8f0;
    background: #f8fafc;
    color: #334155;
    border-radius: 9px;
    padding: 8px 10px;
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    cursor: pointer;
    line-height: 1.25;
    transition: all .15s;
}
.rx-hd-chip:hover { border-color: #0B4EA2; background: #f0f6ff; color: #061C4C; }
.rx-hd-chip.rx-hd-active {
    border-color: #0B4EA2;
    background: #e0edff;
    color: #061C4C;
    box-shadow: 0 0 0 2px rgba(11, 78, 162, 0.14);
}

.rx-hd-field { margin-bottom: 10px; }
.rx-hd-label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    color: #334155;
    margin-bottom: 4px;
}
.rx-hd-input, .rx-hd-select, .rx-hd-textarea {
    width: 100%;
    border: 1.5px solid #cbd5e1;
    border-radius: 8px;
    padding: 8px 11px;
    font-size: 13px;
    font-family: inherit;
    color: #0f172a;
    background: #ffffff;
    outline: none;
    height: auto;
    box-shadow: none;
    transition: border-color .15s, box-shadow .15s;
    display: block;
}
.rx-hd-input:focus, .rx-hd-select:focus, .rx-hd-textarea:focus {
    border-color: #0B4EA2;
    box-shadow: 0 0 0 3px rgba(11, 78, 162, 0.14);
}
.rx-hd-textarea { resize: vertical; min-height: 78px; }

.rx-hd-prio-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 6px;
}
.rx-hd-prio-btn {
    border: 1.5px solid #e2e8f0;
    border-radius: 8px;
    padding: 7px 6px;
    background: #f8fafc;
    color: #475569;
    font-size: 11.5px;
    font-weight: 600;
    text-align: center;
    cursor: pointer;
    transition: all .15s;
}
.rx-hd-prio-btn.rx-hd-active[data-prio="normal"]  { border-color: #0B4EA2; background: #e0edff; color: #0B4EA2; }
.rx-hd-prio-btn.rx-hd-active[data-prio="alta"]    { border-color: #FF8A00; background: #fff3e0; color: #c2410c; }
.rx-hd-prio-btn.rx-hd-active[data-prio="critica"] { border-color: #dc2626; background: #fee2e2; color: #b91c1c; }

.rx-hd-capture-bar {
    display: flex;
    gap: 8px;
    margin-bottom: 8px;
}
.rx-hd-btn-cap {
    flex: 1;
    border: 1.5px dashed #0B4EA2;
    background: #f0f6ff;
    color: #0B4EA2;
    border-radius: 8px;
    padding: 8px 10px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
    transition: background .15s;
}
.rx-hd-btn-cap:hover { background: #dbeafe; }
.rx-hd-btn-cap:disabled { opacity: .65; cursor: wait; }

.rx-hd-dropzone {
    border: 1.5px dashed #cbd5e1;
    border-radius: 8px;
    padding: 10px;
    text-align: center;
    font-size: 11.5px;
    color: #64748b;
    background: #f8fafc;
    cursor: pointer;
    transition: border-color .15s, background .15s;
}
.rx-hd-dropzone:hover, .rx-hd-dropzone.rx-hd-drag {
    border-color: #0B4EA2;
    background: #f0f6ff;
    color: #0B4EA2;
}
.rx-hd-previews {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 8px;
}
.rx-hd-prev-item {
    position: relative;
    width: 78px;
    height: 60px;
    border-radius: 7px;
    border: 1px solid #cbd5e1;
    overflow: hidden;
    background: #f1f5f9;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 10px;
    padding: 3px;
    text-align: center;
    word-break: break-all;
}
.rx-hd-prev-item img { width: 100%; height: 100%; object-fit: cover; display: block; }
.rx-hd-prev-rm {
    position: absolute;
    top: 2px;
    right: 2px;
    width: 18px;
    height: 18px;
    border-radius: 50%;
    border: none;
    background: rgba(15, 23, 42, 0.8);
    color: #fff;
    font-size: 12px;
    line-height: 1;
    cursor: pointer;
    padding: 0;
}

.rx-hd-orden-wrap { position: relative; }
.rx-hd-orden-list {
    position: absolute;
    left: 0;
    right: 0;
    top: 100%;
    margin-top: 2px;
    background: #fff;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    box-shadow: 0 8px 20px rgba(0,0,0,0.12);
    z-index: 10;
    max-height: 180px;
    overflow-y: auto;
    display: none;
}
.rx-hd-orden-list.rx-hd-show { display: block; }
.rx-hd-orden-opt {
    padding: 7px 10px;
    font-size: 12px;
    border-bottom: 1px solid #f1f5f9;
    cursor: pointer;
}
.rx-hd-orden-opt:hover { background: #f0f6ff; }

.rx-hd-error-msg {
    display: none;
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
    border-radius: 8px;
    padding: 8px 10px;
    font-size: 12px;
    margin-top: 10px;
}
.rx-hd-error-msg.rx-hd-show { display: block; }

.rx-hd-footer {
    border-top: 1px solid #e2e8f0;
    padding: 12px 20px;
    background: #f8fafc;
    flex-shrink: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.rx-hd-submit {
    width: 100%;
    border: none;
    border-radius: 9px;
    padding: 11px 16px;
    background: linear-gradient(135deg, #FF8A00 0%, #E07900 100%);
    color: #fff;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
    box-shadow: 0 4px 12px rgba(255, 138, 0, 0.30);
    transition: opacity .15s, transform .15s;
}
.rx-hd-submit:hover { opacity: .95; transform: translateY(-1px); }
.rx-hd-submit:disabled { opacity: .65; cursor: wait; transform: none; }
.rx-hd-footer-link {
    text-align: center;
    font-size: 12px;
    color: #0B4EA2;
    text-decoration: none;
    font-weight: 600;
}
.rx-hd-footer-link:hover { text-decoration: underline; }

.rx-hd-success {
    text-align: center;
    padding: 28px 12px;
    display: none;
}
.rx-hd-success.rx-hd-show { display: block; }
.rx-hd-success-badge {
    width: 60px;
    height: 60px;
    border-radius: 50%;
    background: #dcfce7;
    color: #16a34a;
    margin: 0 auto 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 30px;
}
.rx-hd-success-code {
    display: inline-block;
    background: #eef2ff;
    color: #0B4EA2;
    border: 1px solid #c7d2fe;
    border-radius: 8px;
    padding: 6px 14px;
    font-size: 16px;
    font-weight: 800;
    letter-spacing: .5px;
    margin: 8px 0 16px;
}
.rx-hd-success-actions {
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.rx-hd-btn-sec {
    display: inline-block;
    text-align: center;
    width: 100%;
    border: 1.5px solid #0B4EA2;
    background: #fff;
    color: #0B4EA2;
    border-radius: 9px;
    padding: 10px 14px;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    text-decoration: none;
}
.rx-hd-btn-sec:hover { background: #f0f6ff; }
</style>

<!-- Botón flotante de Atención al Cliente -->
<button type="button" id="rxHdFab" class="rx-hd-fab<?= $rxHdOcultarFab ? ' rx-hd-hidden' : '' ?>"
        title="Atención al cliente · RutaEx-Latam"
        aria-label="Abrir atención al cliente y ayuda">
    <span class="rx-hd-fab-icon" aria-hidden="true">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 18v-6a9 9 0 0 1 18 0v6"></path>
            <path d="M21 19a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3zM3 19a2 2 0 0 0 2 2h1a2 2 0 0 0 2-2v-3a2 2 0 0 0-2-2H3z"></path>
            <path d="M21 19v1a3 3 0 0 1-3 3h-3"></path>
        </svg>
        <span class="rx-hd-fab-status"></span>
    </span>
    <span class="rx-hd-fab-label">Ayuda</span>
</button>

<!-- Backdrop -->
<div id="rxHdBackdrop" class="rx-hd-backdrop"></div>

<!-- Drawer lateral -->
<aside id="rxHdDrawer" class="rx-hd-drawer" role="dialog" aria-modal="true" aria-labelledby="rxHdTitle">
    <div class="rx-hd-header">
        <div>
            <h3 id="rxHdTitle">Atención al Cliente</h3>
            <p>RutaEx-Latam · ¿En qué podemos ayudarte?</p>
        </div>
        <button type="button" id="rxHdClose" class="rx-hd-close" aria-label="Cerrar">&times;</button>
    </div>

    <div class="rx-hd-body">
        <!-- Vista de formulario -->
        <form id="rxHdForm" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($rxHdCsrf, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="modulo" value="<?= htmlspecialchars($rxHdModulo, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="interfaz" value="<?= htmlspecialchars($rxHdInterfazKey, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="interfaz_nombre" value="<?= htmlspecialchars($rxHdInterfazNombre, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="entidad_tipo" value="<?= htmlspecialchars($rxHdEntidadTipo, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="entidad_id" value="<?= htmlspecialchars($rxHdEntidadId, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="tipo_problema" id="rxHdTipoInput" value="bug_interfaz">
            <input type="hidden" name="prioridad" id="rxHdPrioInput" value="normal">
            <input type="hidden" name="id_categoria" id="rxHdCatInput" value="<?= (int)$rxHdDefaultCatId ?>">
            <input type="hidden" name="captura_auto_base64" id="rxHdCapB64" value="">

            <!-- Banner contextual con selector de interfaz -->
            <div class="rx-hd-context-box">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                    <div class="rx-hd-context-title" id="rxHdContextTitle">
                        <?= $rxHdEsHelpdeskPage ? '¿Dónde ocurrió el problema?' : 'Detectamos tu pantalla actual' ?>
                    </div>
                    <button type="button" id="rxHdToggleScreenBtn" class="rx-hd-switch-btn">Cambiar pantalla</button>
                </div>
                <div class="rx-hd-context-screen" id="rxHdContextScreen"><?= htmlspecialchars($rxHdInterfazNombre, ENT_QUOTES, 'UTF-8') ?></div>
                <div class="rx-hd-context-meta">
                    <span class="rx-hd-pill" id="rxHdRoutePill">Ruta: <?= htmlspecialchars($rxHdInterfazKey, ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="rx-hd-pill rx-hd-pill-last" id="rxHdLastScreenBadge">Última pantalla visitada</span>
                    <?php if ($rxHdEntidadId !== ''): ?>
                    <span class="rx-hd-pill" id="rxHdEntityPill"><?= htmlspecialchars(ucfirst($rxHdEntidadTipo) . ' #' . $rxHdEntidadId, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                    <span id="rxHdErrPill" class="rx-hd-pill rx-hd-pill-err"></span>
                </div>
                <div class="rx-hd-screen-picker <?= $rxHdEsHelpdeskPage ? 'rx-hd-show' : '' ?>" id="rxHdScreenPicker">
                    <select id="rxHdInterfazSelect" class="rx-hd-select" aria-label="Selecciona la pantalla donde ocurrió el error">
                        <?php foreach ($rxHdCatalogoPorGrupo as $grupo => $opciones): ?>
                        <optgroup label="<?= htmlspecialchars($grupo, ENT_QUOTES, 'UTF-8') ?>">
                            <?php foreach ($opciones as $op): ?>
                            <option value="<?= htmlspecialchars(strtolower($op['interfaz']), ENT_QUOTES, 'UTF-8') ?>"
                                    <?= strtolower($op['interfaz']) === strtolower($rxHdInterfazKey) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($op['nombre'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Paso 1 -->
            <div class="rx-hd-step-label"><span class="rx-hd-step-num">1</span> ¿Qué está pasando? (1 clic)</div>
            <div class="rx-hd-chips" id="rxHdChips">
                <?php foreach ($rxHdQuickChips as $idx => $ch): ?>
                <button type="button"
                        class="rx-hd-chip <?= $idx === 0 ? 'rx-hd-active' : '' ?>"
                        data-label="<?= htmlspecialchars($ch['label'], ENT_QUOTES, 'UTF-8') ?>"
                        data-tipo="<?= htmlspecialchars($ch['tipo'], ENT_QUOTES, 'UTF-8') ?>"
                        data-slug="<?= htmlspecialchars($ch['slug'], ENT_QUOTES, 'UTF-8') ?>"
                        data-prio="<?= htmlspecialchars($ch['prio'], ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($ch['label'], ENT_QUOTES, 'UTF-8') ?>
                </button>
                <?php endforeach; ?>
            </div>

            <!-- Paso 2 -->
            <div class="rx-hd-step-label"><span class="rx-hd-step-num">2</span> Cuéntanos brevemente</div>
            <div class="rx-hd-field">
                <label class="rx-hd-label" for="rxHdAsunto">Resumen corto *</label>
                <input type="text" id="rxHdAsunto" name="asunto" class="rx-hd-input" maxlength="200" required placeholder="Ej: No me deja guardar la dirección del pedido">
            </div>

            <div class="rx-hd-field">
                <label class="rx-hd-label" for="rxHdDesc">¿Qué hiciste y qué error viste? *</label>
                <textarea id="rxHdDesc" name="descripcion" class="rx-hd-textarea" maxlength="5000" required placeholder="Describe los pasos para que soporte lo reproduzca rápido..."></textarea>
            </div>

            <div class="rx-hd-field rx-hd-orden-wrap">
                <label class="rx-hd-label" for="rxHdOrden"># de Orden / Pedido (opcional)</label>
                <input type="text" id="rxHdOrden" name="numero_orden_ref" class="rx-hd-input" maxlength="80" placeholder="Escribe para buscar o pegar el número...">
                <div id="rxHdOrdenList" class="rx-hd-orden-list"></div>
            </div>

            <div class="rx-hd-field">
                <label class="rx-hd-label">¿Qué tan urgente es?</label>
                <div class="rx-hd-prio-grid" id="rxHdPrioGrid">
                    <button type="button" class="rx-hd-prio-btn rx-hd-active" data-prio="normal">Normal<br><small style="font-weight:400">Puedo seguir</small></button>
                    <button type="button" class="rx-hd-prio-btn" data-prio="alta">Urgente<br><small style="font-weight:400">Me frena</small></button>
                    <button type="button" class="rx-hd-prio-btn" data-prio="critica">Crítico<br><small style="font-weight:400">Todo caído</small></button>
                </div>
            </div>

            <!-- Paso 3 -->
            <div class="rx-hd-step-label"><span class="rx-hd-step-num">3</span> Evidencia visual (opcional)</div>
            <div class="rx-hd-capture-bar" id="rxHdCapBar" <?= $rxHdEsHelpdeskPage ? 'style="display:none;"' : '' ?>>
                <button type="button" id="rxHdBtnCapture" class="rx-hd-btn-cap">📸 Capturar esta pantalla automáticamente</button>
            </div>
            <div id="rxHdOtherScreenTip" class="rx-hd-other-tip <?= $rxHdEsHelpdeskPage ? 'rx-hd-show' : '' ?>">
                Como estás reportando otra pantalla, pega aquí tu captura con <strong>Ctrl+V</strong> o sube el archivo.<br>
                Tip: para captura automática, pulsa el botón <strong>«Ayuda»</strong> abajo a la derecha mientras estás en la pantalla donde ocurre el inconveniente.
            </div>
            <div id="rxHdDropzone" class="rx-hd-dropzone" tabindex="0">
                Arrastra archivos, haz clic para subir o <strong>pega con Ctrl+V</strong><br>
                <small>Imágenes, PDF o CSV (máx. 3 archivos de 5 MB)</small>
                <input type="file" id="rxHdFileInput" multiple accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.csv,.txt" style="display:none">
            </div>
            <div id="rxHdPreviews" class="rx-hd-previews"></div>

            <div id="rxHdError" class="rx-hd-error-msg"></div>
        </form>

        <!-- Vista de confirmación -->
        <div id="rxHdSuccess" class="rx-hd-success">
            <div class="rx-hd-success-badge">&#10003;</div>
            <h4 style="margin:0;color:#061C4C;font-size:18px;font-weight:800">¡Reporte enviado!</h4>
            <p style="margin:6px 0 0;font-size:13px;color:#64748b">Nuestro equipo de soporte ya recibió el contexto de esta pantalla.</p>
            <div id="rxHdSuccessCode" class="rx-hd-success-code">HD-2026-00000</div>
            <div class="rx-hd-success-actions">
                <a id="rxHdSuccessLink" href="<?= htmlspecialchars($rxHdBaseUrl . 'helpdesk', ENT_QUOTES, 'UTF-8') ?>" class="rx-hd-submit" style="text-decoration:none">Ver seguimiento del ticket</a>
                <button type="button" id="rxHdSuccessClose" class="rx-hd-btn-sec">Seguir trabajando aquí</button>
            </div>
        </div>
    </div>

    <div class="rx-hd-footer" id="rxHdFooter">
        <button type="submit" form="rxHdForm" id="rxHdSubmitBtn" class="rx-hd-submit">Enviar reporte a Soporte</button>
        <a href="<?= htmlspecialchars($rxHdBaseUrl . 'helpdesk', ENT_QUOTES, 'UTF-8') ?>" class="rx-hd-footer-link">Ver mis tickets anteriores &rarr;</a>
    </div>
</aside>

<script>
window.RX_HELPDESK_CONFIG = <?= json_encode($rxHdConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
</script>
<script src="<?= htmlspecialchars($rxHdBaseUrl, ENT_QUOTES, 'UTF-8') ?>vista/js/helpdesk_editor.js?v=<?= @filemtime(__DIR__ . '/../js/helpdesk_editor.js') ?: '1' ?>" defer></script>
<script src="<?= htmlspecialchars($rxHdBaseUrl, ENT_QUOTES, 'UTF-8') ?>vista/js/helpdesk_widget.js?v=<?= @filemtime(__DIR__ . '/../js/helpdesk_widget.js') ?: '1' ?>" defer></script>

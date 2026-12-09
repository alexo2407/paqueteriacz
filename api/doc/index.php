<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Logistics API Documentation</title>

    <!-- Bootstrap CSS v5.3.2 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet"
        integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous" />
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Fira+Code:wght@400;500&display=swap" rel="stylesheet">
    <!-- Prism.js theme -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/prism/1.29.0/themes/prism-tomorrow.min.css" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/prism/1.29.0/plugins/line-numbers/prism-line-numbers.min.css" />

    <style>
        :root {
            /* Modern Color Palette */
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --secondary-gradient: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
            --success-gradient: linear-gradient(135deg, #48c6ef 0%, #6f86d6 100%);
            --warning-gradient: linear-gradient(135deg, #ffa751 0%, #ffe259 100%);
            
            --primary-color: #667eea;
            --primary-dark: #5568d3;
            --secondary-color: #764ba2;
            
            --success-color: #10b981;
            --warning-color: #f59e0b;
            --error-color: #ef4444;
            --info-color: #3b82f6;
            
            --text-primary: #1f2937;
            --text-secondary: #6b7280;
            --text-muted: #9ca3af;
            
            --bg-light: #f9fafb;
            --bg-white: #ffffff;
            --border-color: #e5e7eb;
            
            --shadow-sm: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            --shadow-md: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            --shadow-lg: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            --shadow-xl: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background: var(--bg-light);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            color: var(--text-primary);
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }

        /* Header with modern gradient */
        header {
            background: var(--primary-gradient);
            color: white;
            padding: 3rem 0;
            position: relative;
            overflow: hidden;
        }

        header::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: url('data:image/svg+xml,<svg width="100" height="100" xmlns="http://www.w3.org/2000/svg"><circle cx="50" cy="50" r="2" fill="white" opacity="0.1"/></svg>');
            opacity: 0.3;
        }

        header .container {
            position: relative;
            z-index: 1;
        }

        header h1 {
            font-size: 2.75rem;
            font-weight: 700;
            letter-spacing: -0.025em;
            margin-bottom: 0.5rem;
        }

        header .lead {
            font-size: 1.15rem;
            font-weight: 400;
            opacity: 0.95;
        }

        .navbar-brand {
            color: white !important;
            text-decoration: none;
            font-weight: 600;
            font-size: 1rem;
            padding: 0.5rem 1rem;
            border-radius: 0.5rem;
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(10px);
            transition: all 0.3s ease;
            display: inline-block;
        }

        .navbar-brand:hover {
            background: rgba(255, 255, 255, 0.2);
            transform: translateY(-2px);
        }

        .btn-outline-light {
            border: 2px solid rgba(255, 255, 255, 0.8);
            color: white;
            font-weight: 600;
            padding: 0.5rem 1.5rem;
            border-radius: 0.5rem;
            transition: all 0.3s ease;
        }

        .btn-outline-light:hover {
            background: white;
            color: var(--primary-color);
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.15);
        }

        /* Section containers with glassmorphism */
        .section-container {
            background: var(--bg-white);
            border-radius: 1rem;
            box-shadow: var(--shadow-md);
            padding: 2rem;
            margin-bottom: 2rem;
            border: 1px solid var(--border-color);
            transition: all 0.3s ease;
        }

        .section-container:hover {
            box-shadow: var(--shadow-lg);
            transform: translateY(-2px);
        }

        .section-title {
            color: var(--primary-color);
            font-weight: 700;
            font-size: 1.75rem;
            margin-bottom: 1.25rem;
            padding-bottom: 0.75rem;
            border-bottom: 3px solid var(--primary-color);
            display: inline-block;
        }

        /* Code blocks with enhanced styling */
        .code-block {
            background: #1e1e1e;
            color: #d4d4d4;
            padding: 1.25rem;
            border-radius: 0.75rem;
            font-family: 'Fira Code', 'Consolas', 'Monaco', monospace;
            font-size: 0.9rem;
            overflow-x: auto;
            box-shadow: var(--shadow-lg);
            border: 1px solid #2d2d2d;
            position: relative;
        }

        .code-block::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            background: var(--primary-gradient);
            border-radius: 0.75rem 0 0 0.75rem;
        }

        pre.code-block {
            margin-bottom: 1.5rem;
        }

        /* Prism token colors - VS Code inspired */
        .token.property, .token.key { color: #9cdcfe; }
        .token.string { color: #ce9178; }
        .token.number { color: #b5cea8; }
        .token.boolean, .token.null { color: #569cd6; }
        .token.punctuation, .token.operator { color: #d4d4d4; }
        .token.comment { color: #6a9955; font-style: italic; }
        .token.function { color: #dcdcaa; }
        .token.keyword { color: #c586c0; }

        /* Enhanced badges with semantic colors */
        .badge-endpoint {
            font-size: 0.85rem;
            font-weight: 600;
            color: white;
            padding: 0.4rem 0.9rem;
            border-radius: 0.5rem;
            margin-right: 0.5rem;
            display: inline-block;
            text-transform: uppercase;
            letter-spacing: 0.025em;
            box-shadow: var(--shadow-sm);
        }

        .badge-endpoint.badge-post {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            /* Green */
        }

        .badge-endpoint.badge-get {
            background: linear-gradient(135deg, #3b82f6 0%, #2563eb 100%);
            /* Blue */
        }

        .badge-endpoint.badge-put {
            background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
            /* Orange */
        }

        .badge-endpoint.badge-delete {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            /* Red */
        }

        /* Status badges with improved design */
        .status-badge {
            display: inline-block;
            padding: 0.35rem 0.75rem;
            border-radius: 0.5rem;
            font-size: 0.875rem;
            font-weight: 600;
            letter-spacing: 0.025em;
        }

        .status-200 { 
            background: linear-gradient(135deg, #d1fae5 0%, #a7f3d0 100%);
            color: #065f46;
            border: 1px solid #6ee7b7;
        }
        
        .status-202 { 
            background: linear-gradient(135deg, #dbeafe 0%, #bfdbfe 100%);
            color: #1e40af;
            border: 1px solid #93c5fd;
        }
        
        .status-400 { 
            background: linear-gradient(135deg, #fee2e2 0%, #fecaca 100%);
            color: #991b1b;
            border: 1px solid #fca5a5;
        }
        
        .status-401 { 
            background: linear-gradient(135deg, #fef3c7 0%, #fde68a 100%);
            color: #92400e;
            border: 1px solid #fcd34d;
        }
        
        .status-403 { 
            background: linear-gradient(135deg, #ffe4e6 0%, #fecdd3 100%);
            color: #881337;
            border: 1px solid #fda4af;
        }
        
        .status-404 { 
            background: linear-gradient(135deg, #f3f4f6 0%, #e5e7eb 100%);
            color: #374151;
            border: 1px solid #d1d5db;
        }

        /* Enhanced tables */
        .table {
            border-radius: 0.75rem;
            overflow: hidden;
            box-shadow: var(--shadow-sm);
        }

        .table thead {
            background: var(--primary-gradient);
            color: white;
        }

        .table thead th {
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.85rem;
            letter-spacing: 0.05em;
            padding: 1rem;
            border: none;
        }

        .table tbody tr {
            transition: all 0.2s ease;
        }

        .table tbody tr:hover {
            background: var(--bg-light);
            transform: scale(1.01);
        }

        .table tbody td {
            padding: 0.875rem 1rem;
            vertical-align: middle;
        }

        .table code {
            background: #f3f4f6;
            color: var(--primary-color);
            padding: 0.2rem 0.5rem;
            border-radius: 0.375rem;
            font-size: 0.875rem;
            font-weight: 600;
        }

        /* List improvements */
        ul, ol {
            margin-left: 1.5rem;
            margin-bottom: 1rem;
        }

        li {
            margin-bottom: 0.5rem;
            color: var(--text-primary);
        }

        li strong {
            color: var(--primary-color);
            font-weight: 600;
        }

        /* Typography improvements */
        h4 {
            color: var(--text-primary);
            font-weight: 600;
            font-size: 1.25rem;
            margin-top: 1.5rem;
            margin-bottom: 0.75rem;
        }

        p {
            color: var(--text-secondary);
            margin-bottom: 1rem;
            font-size: 1rem;
        }

        /* Footer */
        footer {
            background: linear-gradient(135deg, #1f2937 0%, #111827 100%);
            color: white;
            padding: 2rem 0;
            text-align: center;
            margin-top: 4rem;
        }

        footer p {
            margin: 0;
            color: rgba(255, 255, 255, 0.8);
        }

        /* Scrollbar styling */
        ::-webkit-scrollbar {
            width: 10px;
            height: 10px;
        }

        ::-webkit-scrollbar-track {
            background: var(--bg-light);
        }

        ::-webkit-scrollbar-thumb {
            background: var(--primary-gradient);
            border-radius: 5px;
        }

        ::-webkit-scrollbar-thumb:hover {
            background: var(--secondary-gradient);
        }

        /* Responsive improvements */
        @media (max-width: 768px) {
            header h1 {
                font-size: 2rem;
            }

            .section-container {
                padding: 1.5rem;
            }

            .code-block {
                font-size: 0.8rem;
            }
        }

        /* Language Toggle Button */
        .lang-toggle {
            position: relative;
            display: inline-flex;
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(10px);
            border-radius: 2rem;
            padding: 0.25rem;
            gap: 0.25rem;
        }

        .lang-toggle button {
            padding: 0.4rem 1rem;
            border: none;
            background: transparent;
            color: white;
            font-weight: 600;
            font-size: 0.875rem;
            border-radius: 1.5rem;
            cursor: pointer;
            transition: all 0.3s ease;
            z-index: 1;
        }

        .lang-toggle button.active {
            background: white;
            color: var(--primary-color);
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
        }

        .lang-toggle button:hover:not(.active) {
            background: rgba(255, 255, 255, 0.1);
        }

        /* Hide inactive language content */
        [data-lang]:not([data-lang="en"]) {
            display: none;
        }

        body.lang-es [data-lang="en"] {
            display: none;
        }

        body.lang-es [data-lang="es"] {
            display: block;
        }
        
        body.lang-es [data-lang="es"].d-inline {
            display: inline !important;
        }
        
        body.lang-es [data-lang="es"].table {
            display: table !important;
        }
    </style>
</head>

<body>
    <header>
        <div class="container d-flex justify-content-between align-items-center">
            <a class="navbar-brand" href="./">← <span data-lang="en">Home</span><span data-lang="es">Inicio</span></a>
            
            <!-- Language Toggle -->
            <div class="lang-toggle">
                <button id="lang-en" class="active" onclick="setLanguage('en')">🇬🇧 English</button>
                <button id="lang-es" onclick="setLanguage('es')">🇪🇸 Español</button>
            </div>
        </div>
        <div class="container text-center mt-4">
            <h1 data-lang="en">Logistics API & Integration</h1>
            <h1 data-lang="es">API de Logística e Integración</h1>
            <p class="lead" data-lang="en" style="color: white;">Comprehensive guide to consume the logistics system services</p>
            <p class="lead" data-lang="es" style="color: white;">Guía completa para consumir los servicios del sistema logístico</p>
            <p class="mt-3">
                <a class="btn btn-outline-light btn-sm" href="./crmdoc.php" target="_blank" data-lang="en">📋 CRM API Docs</a>
                <a class="btn btn-outline-light btn-sm" href="./crmdoc.php" target="_blank" data-lang="es">📋 Docs API CRM</a>
            </p>
        </div>
    </header>

    <div class="container mt-5">
        <!-- Nav tabs -->
        <ul class="nav nav-tabs mb-4" id="apiTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="general-tab" data-bs-toggle="tab" data-bs-target="#general" type="button" role="tab">
                    <span data-lang="en">🚀 Genera</span><span data-lang="es">🚀 General</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="auth-tab" data-bs-toggle="tab" data-bs-target="#auth" type="button" role="tab">
                    <span data-lang="en">🔐 Auth</span><span data-lang="es">🔐 Auth</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="orders-tab" data-bs-toggle="tab" data-bs-target="#orders" type="button" role="tab">
                    <span data-lang="en">📦 Orders</span><span data-lang="es">📦 Pedidos</span>
                </button>
            </li>
             <li class="nav-item" role="presentation">
                <button class="nav-link" id="products-tab" data-bs-toggle="tab" data-bs-target="#products" type="button" role="tab">
                     <span data-lang="en">🏷️ Products</span><span data-lang="es">🏷️ Productos</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="geo-tab" data-bs-toggle="tab" data-bs-target="#geo" type="button" role="tab">
                    <span data-lang="en">🌍 Geo</span><span data-lang="es">🌍 Geo</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="mensajeria-tab" data-bs-toggle="tab" data-bs-target="#mensajeria" type="button" role="tab">
                    <span data-lang="en">📱 Messenger App</span><span data-lang="es">📱 App Mensajería</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="historial-tab" data-bs-toggle="tab" data-bs-target="#historial" type="button" role="tab">
                    <span data-lang="en">📋 Status History</span><span data-lang="es">📋 Historial de Estados</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="webhooks-tab" data-bs-toggle="tab" data-bs-target="#webhooks" type="button" role="tab">
                    <span data-lang="en">🔗 Webhooks</span><span data-lang="es">🔗 Webhooks</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="reprogramaciones-tab" data-bs-toggle="tab" data-bs-target="#reprogramaciones" type="button" role="tab">
                    <span data-lang="en">📅 Rescheduled Orders</span><span data-lang="es">📅 Reprogramaciones</span>
                </button>
            </li>
        </ul>

        <!-- Tab panes -->
        <div class="tab-content" id="apiTabsContent">
            
            <!-- Tab: General -->
            <div class="tab-pane fade show active" id="general" role="tabpanel">
                
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Quick Reference</h2>
                    <h2 class="section-title" data-lang="es">Referencia Rápida</h2>
                    
                    <p data-lang="en">Welcome to the Logistics API. This system allows you to manage orders, products, and geographic data using standard HTTP requests.</p>
                    <p data-lang="es">Bienvenido a la API de Logística. Este sistema te permite gestionar pedidos, productos y datos geográficos usando peticiones HTTP estándar.</p>
                    
                    <h4 data-lang="en">✨ Key Concepts</h4>
                    <h4 data-lang="es">✨ Conceptos Clave</h4>
                    
                    <ul data-lang="en">
                        <li><strong>Base URL:</strong> <code>/api</code> (relative to your installation)</li>
                        <li><strong>Auth:</strong> JWT Bearer Token required for write operations.</li>
                        <li><strong>Response Format:</strong> All responses are JSON wrapped in a standard envelope.</li>
                        <li><strong>Dates:</strong> Format <code>YYYY-MM-DD HH:MM:SS</code> unless otherwise specified.</li>
                    </ul>
                    
                    <ul data-lang="es">
                        <li><strong>URL Base:</strong> <code>/api</code> (relativo a tu instalación)</li>
                        <li><strong>Auth:</strong> Token Bearer JWT requerido para operaciones de escritura.</li>
                        <li><strong>Formato Respuesta:</strong> Todas las respuestas son JSON envueltas en un sobre estándar.</li>
                        <li><strong>Fechas:</strong> Formato <code>YYYY-MM-DD HH:MM:SS</code> a menos que se especifique lo contrario.</li>
                    </ul>
                </div>

                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Standard Response Envelope</h2>
                    <h2 class="section-title" data-lang="es">Sobre de Respuesta Estándar</h2>
                    
                    <p data-lang="en">Every API response follows this consistent JSON structure:</p>
                    <p data-lang="es">Toda respuesta de la API sigue esta estructura JSON consistente:</p>
                    
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,           // boolean: did the request succeed?
    "message": "Operation...", // string: human-readable message
    "data": { ... }            // object/array: the requested payload
}</code></pre>

                    <h4 data-lang="en">Error Response Example</h4>
                    <h4 data-lang="es">Ejemplo de Respuesta de Error</h4>
                    
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": false,
    "message": "Invalid credentials",
    "error_code": 401          // optional: numeric error code
}</code></pre>
                </div>
                
                 <div class="section-container">
                    <h2 class="section-title" data-lang="en">Pagination</h2>
                    <h2 class="section-title" data-lang="es">Paginación</h2>
                    
                    <p data-lang="en">Endpoints that return lists (Orders, Products) support pagination via query parameters.</p>
                    <p data-lang="es">Los endpoints que retornan listas (Pedidos, Productos) soportan paginación vía parámetros GET.</p>
                    
                    <table class="table table-bordered" data-lang="en">
                        <thead><tr><th>Parameter</th><th>Type</th><th>Default</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>page</code></td><td>integer</td><td>1</td><td>Current page number</td></tr>
                            <tr><td><code>limit</code></td><td>integer</td><td>20</td><td>Items per page</td></tr>
                        </tbody>
                    </table>
                    
                    <table class="table table-bordered" data-lang="es">
                        <thead><tr><th>Parámetro</th><th>Tipo</th><th>Defecto</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>page</code></td><td>entero</td><td>1</td><td>Número de página actual</td></tr>
                            <tr><td><code>limit</code></td><td>entero</td><td>20</td><td>Elementos por página</td></tr>
                        </tbody>
                    </table>
                    
                    <h4 data-lang="en">Paginated Response</h4>
                    <h4 data-lang="es">Respuesta Paginada</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "data": [ ... ],
    "pagination": {
        "total": 150,
        "page": 1,
        "limit": 20,
        "total_pages": 8
    }
}</code></pre>
                </div>
                
                <!-- Get Order States Endpoint -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Get Order States</h2>
                    <h2 class="section-title" data-lang="es">Obtener Estados de Pedidos</h2>
                    
                    <p data-lang="en">Retrieve all available order states programmatically.</p>
                    <p data-lang="es">Obtener todos los estados de pedidos disponibles de forma programática.</p>
                    
                    <div class="code-block">
                        <span class="badge-endpoint badge-get">GET</span> /api/pedidos/estados
                        <span class="badge bg-success float-end">🌐 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                    </div>
                    
                    <h4 data-lang="en">Example Request</h4>
                    <h4 data-lang="es">Ejemplo de Petición</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/estados</code></pre>
                    
                    <h4 data-lang="en">Response <span class="status-badge status-200">200 OK</span></h4>
                    <h4 data-lang="es">Respuesta <span class="status-badge status-200">200 OK</span></h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "data": [
        {"id": 1, "nombre_estado": "En bodega"},
        {"id": 2, "nombre_estado": "En ruta o proceso"},
        {"id": 3, "nombre_estado": "Entregado"},
        {"id": 4, "nombre_estado": "Reprogramado"},
        {"id": 5, "nombre_estado": "Domicilio cerrado"},
        {"id": 6, "nombre_estado": "No hay quien reciba en domicilio"},
        {"id": 7, "nombre_estado": "Devuelto"},
        {"id": 8, "nombre_estado": "Domicilio no encontrado"},
        {"id": 9, "nombre_estado": "Rechazado"},
        {"id": 10, "nombre_estado": "No puede pagar recaudo"},
        {"id": 11, "nombre_estado": "Pendiente recolección"},
        {"id": 12, "nombre_estado": "Recolectado por mensajería"},
        {"id": 13, "nombre_estado": "Traslado a punto de distribución"},
        {"id": 14, "nombre_estado": "Entregado-liquidado"},
        {"id": 15, "nombre_estado": "Devuelto a bodega"},
        {"id": 16, "nombre_estado": "Incidencia"},
        {"id": 17, "nombre_estado": "Cancelado"},
        {"id": 18, "nombre_estado": "Correo"},
        {"id": 19, "nombre_estado": "Disponible para retirar en Agencia"}
    ]
}</code></pre>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">💡 Use Cases</strong>
                        <strong data-lang="es">💡 Casos de Uso</strong>
                        <ul class="mb-0 mt-2" data-lang="en">
                            <li>Populate status dropdown filters</li>
                            <li>Build dynamic order management UIs</li>
                            <li>Validate status IDs before updates</li>
                        </ul>
                        <ul class="mb-0 mt-2" data-lang="es">
                            <li>Poblar filtros dropdown de estados</li>
                            <li>Construir UIs dinámicas de gestión de pedidos</li>
                            <li>Validar IDs de estado antes de actualizar</li>
                        </ul>
                    </div>
                </div>
                
            <!-- Reference: Order Statuses -->
                 <div class="section-container">
                    <h2 class="section-title" data-lang="en">Order Status Reference</h2>
                    <h2 class="section-title" data-lang="es">Referencia de Estados</h2>
                    
                    <p data-lang="en">Use these IDs when filtering or updating order statuses.</p>
                    <p data-lang="es">Usa estos IDs al filtrar o actualizar estados de pedidos.</p>
                    
                    <table class="table table-bordered table-sm">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th><span data-lang="en">Status Name</span><span data-lang="es">Nombre Estado</span></th>
                                <th><span data-lang="en">Description</span><span data-lang="es">Descripción</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr><td><code>1</code></td><td>En bodega</td><td><span data-lang="en">Initial status, order received at warehouse.</span><span data-lang="es">Estado inicial, pedido recibido en bodega.</span></td></tr>
                            <tr><td><code>2</code></td><td>En ruta o proceso</td><td><span data-lang="en">Order is being delivered.</span><span data-lang="es">El pedido está en camino.</span></td></tr>
                            <tr><td><code>3</code></td><td>Entregado</td><td><span data-lang="en">Order successfully delivered.</span><span data-lang="es">Pedido entregado exitosamente.</span></td></tr>
                            <tr><td><code>4</code></td><td>Reprogramado</td><td><span data-lang="en">Delivery rescheduled for another day/time.</span><span data-lang="es">Entrega reprogramada para otro día/hora.</span></td></tr>
                            <tr><td><code>5</code></td><td>Domicilio cerrado</td><td><span data-lang="en">Delivery failed: location closed.</span><span data-lang="es">Falló entrega: lugar cerrado.</span></td></tr>
                            <tr><td><code>6</code></td><td>No hay quien reciba</td><td><span data-lang="en">Delivery failed: no recipient available.</span><span data-lang="es">Falló entrega: nadie para recibir.</span></td></tr>
                            <tr><td><code>7</code></td><td>Devuelto</td><td><span data-lang="en">Order returned to warehouse.</span><span data-lang="es">Pedido devuelto a bodega.</span></td></tr>
                            <tr><td><code>8</code></td><td>Domicilio no encontrado</td><td><span data-lang="en">Address could not be located.</span><span data-lang="es">No se encontró la dirección.</span></td></tr>
                            <tr><td><code>9</code></td><td>Rechazado</td><td><span data-lang="en">Customer rejected the order.</span><span data-lang="es">Cliente rechazó el pedido.</span></td></tr>
                            <tr><td><code>10</code></td><td>No puede pagar recaudo</td><td><span data-lang="en">Customer unable to pay on delivery.</span><span data-lang="es">Cliente no pudo pagar al recibir.</span></td></tr>
                            <tr><td><code>11</code></td><td>Pendiente recolección</td><td><span data-lang="en">Waiting for messenger pick up.</span><span data-lang="es">Esperando recolección por mensajería.</span></td></tr>
                            <tr><td><code>12</code></td><td>Recolectado</td><td><span data-lang="en">Picked up by the messenger service.</span><span data-lang="es">Recolectado por el servicio de mensajería.</span></td></tr>
                            <tr><td><code>13</code></td><td>Traslado</td><td><span data-lang="en">Being moved to distribution point.</span><span data-lang="es">En traslado hacia punto de distribución.</span></td></tr>
                            <tr><td><code>14</code></td><td>Entregado-liquidado</td><td><span data-lang="en">Order delivered and payment settled.</span><span data-lang="es">Pedido entregado y pago liquidado.</span></td></tr>
                            <tr><td><code>15</code></td><td>Devuelto a bodega</td><td><span data-lang="en">Delivered back to main warehouse.</span><span data-lang="es">Entregado de vuelta en bodega.</span></td></tr>
                            <tr><td><code>16</code></td><td>Incidencia</td><td><span data-lang="en">General delivery issue.</span><span data-lang="es">Incidencia general en la entrega.</span></td></tr>
                            <tr><td><code>17</code></td><td>Cancelado</td><td><span data-lang="en">Order cancelled.</span><span data-lang="es">Pedido cancelado.</span></td></tr>
                            <tr><td><code>18</code></td><td>Correo</td><td><span data-lang="en">Order dispatched via postal mail, delivery pending confirmation.</span><span data-lang="es">Pedido despachado por correo postal, entrega pendiente de confirmación.</span></td></tr>
                            <tr><td><code>19</code></td><td>Disponible para retirar en Agencia</td><td><span data-lang="en">Package available for pickup at the agency branch.</span><span data-lang="es">Paquete disponible para retiro en agencia.</span></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tab: Authentication -->
            <div class="tab-pane fade" id="auth" role="tabpanel">
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Authentication</h2>
                    <h2 class="section-title" data-lang="es">Autenticación</h2>
                    
                    <p data-lang="en">To perform write operations (create orders, products, etc.), you must obtain a JWT token.</p>
                    <p data-lang="es">Para realizar operaciones de escritura (crear pedidos, productos, etc.), debes obtener un token JWT.</p>

                    <div class="alert alert-info mt-3">
                        <i class="bi bi-info-circle-fill me-2"></i>
                        <strong data-lang="en">Role Access & Capabilities:</strong>
                        <strong data-lang="es">Accesos y Capacidades por Rol:</strong>
                        <div class="mt-2">
                            <ul class="mb-0 ps-3">
                                <li class="mb-2">
                                    <strong class="text-primary">Role: Client</strong>
                                    <div data-lang="en" class="small text-muted">Use this role for <strong>Order Management</strong>: Create new orders, manage massive shipments, and control inventory.</div>
                                    <div data-lang="es" class="small text-muted">Usa este rol para <strong>Gestión de Pedidos</strong>: Crear nuevos pedidos, administrar envíos masivos y controlar inventario.</div>
                                </li>
                                <li>
                                    <strong class="text-primary">Role: Provider</strong>
                                    <div data-lang="en" class="small text-muted">Use this role for <strong>Tracking & Visualization</strong>: View order history and real-time delivery status.</div>
                                    <div data-lang="es" class="small text-muted">Usa este rol para <strong>Seguimiento y Visualización</strong>: Ver historial de pedidos y estado de entrega en tiempo real.</div>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <h4 data-lang="en">1. Get Token</h4>
                    <h4 data-lang="es">1. Obtener Token</h4>
                    <div class="code-block">
                        <span class="badge-endpoint badge-post">POST</span> /api/auth/login
                        <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                    </div>

                    <h5 data-lang="en">Request Body</h5>
                    <h5 data-lang="es">Cuerpo de la Petición</h5>
                    <table class="table table-bordered" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Required</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>email</code></td><td>string</td><td>✅ Yes</td><td>Registered user email</td></tr>
                            <tr><td><code>password</code></td><td>string</td><td>✅ Yes</td><td>User password</td></tr>
                        </tbody>
                    </table>
                     <table class="table table-bordered" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Req.</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>email</code></td><td>string</td><td>✅ Sí</td><td>Email del usuario registrado</td></tr>
                            <tr><td><code>password</code></td><td>string</td><td>✅ Sí</td><td>Contraseña del usuario</td></tr>
                        </tbody>
                    </table>

                    <h5 data-lang="en">Example Request</h5>
                    <h5 data-lang="es">Ejemplo de Petición</h5>
                    <pre class="code-block line-numbers"><code class="language-bash">curl -X POST "http://localhost/paqueteriacz/api/auth/login" \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com", "password":"secure_password"}'</code></pre>

                    <h5 data-lang="en">Response <span class="status-badge status-200">200 OK</span></h5>
                    <h5 data-lang="es">Respuesta <span class="status-badge status-200">200 OK</span></h5>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "message": "Login exitoso",
    "data": {
        "token": "eyJ0e... (your_token_here) ... "
    }
}</code></pre>

                    <h4 data-lang="en">2. Use Token</h4>
                    <h4 data-lang="es">2. Usar el Token</h4>
                    <p data-lang="en">Include the token in the <code>Authorization</code> header for subsequent requests.</p>
                    <p data-lang="es">Incluye el token en el encabezado <code>Authorization</code> para las siguientes peticiones.</p>
                    
                    <div class="code-block">Authorization: Bearer &lt;YOUR_TOKEN&gt;</div>
                </div>
            </div>

            <!-- Tab: Orders -->
            <div class="tab-pane fade" id="orders" role="tabpanel">
                
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">List & View</h2>
                    <h2 class="section-title" data-lang="es">Listar y Ver</h2>
                    
                    <div class="mb-4">
                        <h4 data-lang="en">List Orders</h4>
                        <h4 data-lang="es">Listar Pedidos</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/pedidos/listar
                            <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                        </div>
                        <p data-lang="en">Retrieve a list of orders with advanced filtering and pagination. Use these parameters to refine your results.</p>
                        <p data-lang="es">Obtén una lista de pedidos con filtrado avanzado y paginación. Usa estos parámetros para refinar tus resultados.</p>
                        
                        <h5 class="mt-4" data-lang="en">Query Parameters (Filters)</h5>
                        <h5 class="mt-4" data-lang="es">Parámetros de Consulta (Filtros)</h5>
                        <div class="table-responsive">
                            <table class="table table-bordered table-sm">
                                <thead>
                                    <tr>
                                        <th><span data-lang="en">Parameter</span><span data-lang="es">Parámetro</span></th>
                                        <th><span data-lang="en">Type</span><span data-lang="es">Tipo</span></th>
                                        <th><span data-lang="en">Description</span><span data-lang="es">Descripción</span></th>
                                        <th><span data-lang="en">Example</span><span data-lang="es">Ejemplo</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr><td><code>page</code></td><td>int</td><td><span data-lang="en">Page number (default: 1)</span><span data-lang="es">Número de página (defecto: 1)</span></td><td><code>1</code></td></tr>
                                    <tr><td><code>limit</code></td><td>int</td><td><span data-lang="en">Results per page (max: 100)</span><span data-lang="es">Resultados por página (máx: 100)</span></td><td><code>20</code></td></tr>
                                    <tr><td><code>numero_orden</code></td><td>string</td><td><span data-lang="en">Order number</span><span data-lang="es">Número de orden externo</span></td><td><code>88002</code></td></tr>
                                    <tr><td><code>numero_cliente</code></td><td>int</td><td><span data-lang="en">Client ID</span><span data-lang="es">ID del cliente</span></td><td><code>10</code></td></tr>
                                </tbody>
                            </table>
                        </div>

                        <h5 class="mt-4" data-lang="en">Sample Request</h5>
                        <h5 class="mt-4" data-lang="es">Ejemplo de Uso</h5>
                        <pre class="code-block"><code>GET /api/pedidos/listar?numero_orden=88002&numero_cliente=10</code></pre>
                    </div>

                    <div class="mb-4">
                        <h4 data-lang="en">Get Single Order</h4>
                        <h4 data-lang="es">Ver Pedido</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/pedidos/ver?id=100
                            <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                        </div>
                        <p class="small text-muted" data-lang="en">Returns full details of a specific order by Internal ID (<code>id</code>). To look up an order by external order number, use <code>GET /api/pedidos/buscar?numero_orden=XXXX</code>.</p>
                        <p class="small text-muted" data-lang="es">Devuelve el detalle completo de un pedido por su ID interno (<code>id</code>). Para consultar por número de orden externo usa <code>GET /api/pedidos/buscar?numero_orden=XXXX</code>.</p>
                    </div>
                </div>

                <!-- Download PDF Label / Guide -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">🏷️ Download Shipping Label / Guide (PDF)</h2>
                    <h2 class="section-title" data-lang="es">🏷️ Descargar Guía / Etiqueta en PDF</h2>

                    <p data-lang="en">Generates and downloads the thermal shipping label (PDF) with Code 128 barcode, tracking QR code, recipient details, and COD amount for one or multiple orders (up to 50 per request). Returns binary <code>application/pdf</code> by default or JSON with <code>pdf_base64</code>.</p>
                    <p data-lang="es">Genera y descarga la guía/etiqueta térmica en PDF con código de barras Code 128, código QR de rastreo, datos del destinatario y monto a cobrar (COD) para uno o varios pedidos (hasta 50 por solicitud). Devuelve binario <code>application/pdf</code> por defecto o JSON con <code>pdf_base64</code>.</p>

                    <div class="code-block">
                        <span class="badge-endpoint badge-get">GET</span> /api/pedidos/etiqueta?numero_orden=88002
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                        <span class="badge bg-warning text-dark float-end me-1">📄 <span data-lang="en">PDF / Base64</span><span data-lang="es">PDF / Base64</span></span>
                    </div>

                    <h5 class="mt-4" data-lang="en">Query Parameters</h5>
                    <h5 class="mt-4" data-lang="es">Parámetros de Consulta</h5>
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr>
                                    <th><span data-lang="en">Parameter</span><span data-lang="es">Parámetro</span></th>
                                    <th><span data-lang="en">Type</span><span data-lang="es">Tipo</span></th>
                                    <th><span data-lang="en">Req.</span><span data-lang="es">Req.</span></th>
                                    <th><span data-lang="en">Description</span><span data-lang="es">Descripción</span></th>
                                    <th><span data-lang="en">Example</span><span data-lang="es">Ejemplo</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr><td><code>id</code></td><td>int</td><td>Cond.</td><td><span data-lang="en">Internal Order ID (required if no other identifier is sent).</span><span data-lang="es">ID interno del pedido (requerido si no se envía otro identificador).</span></td><td><code>100</code></td></tr>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>Cond.</td><td><span data-lang="en">Client external order number (automatically scoped to authenticated account).</span><span data-lang="es">Número de orden externo del cliente (filtrado automáticamente a tu cuenta).</span></td><td><code>88002</code></td></tr>
                                <tr><td><code>ids</code></td><td>string</td><td>Cond.</td><td><span data-lang="en">Comma-separated list of internal IDs (max 50).</span><span data-lang="es">Lista separada por comas de IDs internos (máx. 50).</span></td><td><code>100,101,102</code></td></tr>
                                <tr><td><code>numeros_orden</code></td><td>string</td><td>Cond.</td><td><span data-lang="en">Comma-separated list of order numbers (max 50).</span><span data-lang="es">Lista separada por comas de números de orden (máx. 50).</span></td><td><code>88002,88003</code></td></tr>
                                <tr><td><code>format</code></td><td>string</td><td>No</td><td><span data-lang="en"><code>pdf</code> (default, binary <code>application/pdf</code>) or <code>base64</code> (JSON envelope).</span><span data-lang="es"><code>pdf</code> (defecto, binario <code>application/pdf</code>) o <code>base64</code> (respuesta JSON).</span></td><td><code>base64</code></td></tr>
                                <tr><td><code>download</code></td><td>int</td><td>No</td><td><span data-lang="en">Send <code>1</code> to force <code>Content-Disposition: attachment</code> (when <code>format=pdf</code>).</span><span data-lang="es">Enviar <code>1</code> para forzar descarga como <code>attachment</code> (cuando <code>format=pdf</code>).</span></td><td><code>1</code></td></tr>
                                <tr><td><code>width</code> / <code>height</code></td><td>float</td><td>No</td><td><span data-lang="en">Custom label dimensions (default: <code>80</code> × <code>145</code> mm).</span><span data-lang="es">Dimensiones personalizadas de etiqueta (defecto: <code>80</code> × <code>145</code> mm).</span></td><td><code>width=4&amp;height=6</code></td></tr>
                                <tr><td><code>unit</code></td><td>string</td><td>No</td><td><span data-lang="en">Unit for width/height: <code>mm</code> (default), <code>cm</code>, <code>in</code>, <code>px</code>.</span><span data-lang="es">Unidad de medida: <code>mm</code> (defecto), <code>cm</code>, <code>in</code>, <code>px</code>.</span></td><td><code>in</code></td></tr>
                                <tr><td><code>fit</code></td><td>string</td><td>No</td><td><span data-lang="en">Scaling mode: <code>contain</code> (default), <code>fill</code>, <code>adapt</code>.</span><span data-lang="es">Modo de ajuste: <code>contain</code> (defecto), <code>fill</code>, <code>adapt</code>.</span></td><td><code>contain</code></td></tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="row mt-3">
                        <div class="col-md-6">
                            <h5 data-lang="en">Examples (Binary PDF &amp; 4×6 in)</h5>
                            <h5 data-lang="es">Ejemplos (PDF binario y tamaño 4×6 in)</h5>
                            <pre class="code-block line-numbers"><code class="language-bash"># Descargar PDF térmico estándar (80x145 mm)
curl -X GET "https://cruzvalle.website/api/pedidos/etiqueta?numero_orden=88002&amp;download=1" \
  -H "Authorization: Bearer &lt;YOUR_TOKEN&gt;" \
  --output etiqueta_88002.pdf

# Tamaño 4x6 pulgadas en Base64 (JSON)
curl -X GET "https://cruzvalle.website/api/pedidos/etiqueta?numero_orden=88002&amp;width=4&amp;height=6&amp;unit=in&amp;format=base64" \
  -H "Authorization: Bearer &lt;YOUR_TOKEN&gt;"</code></pre>
                        </div>
                        <div class="col-md-6">
                            <h5 data-lang="en">Response (<code>format=base64</code>)</h5>
                            <h5 data-lang="es">Respuesta (<code>format=base64</code>)</h5>
                            <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "message": "Etiqueta PDF generada correctamente.",
    "data": {
        "filename": "Etiqueta_Orden_88002.pdf",
        "mime_type": "application/pdf",
        "size_bytes": 5425,
        "total_etiquetas": 1,
        "pedidos": [
            {
                "id": 100,
                "numero_orden": "88002",
                "numero_traking": "TRK-2026-001",
                "estado": "En bodega"
            }
        ],
        "pdf_base64": "JVBERi0xLjMK..."
    }
}</code></pre>
                        </div>
                    </div>

                    <div class="alert alert-warning mt-2 mb-0">
                        <span data-lang="en"><strong>Note:</strong> Orders in <code>Cancelado (17)</code> status return <code>HTTP 409 Conflict</code> and cannot generate a label.</span>
                        <span data-lang="es"><strong>Nota:</strong> Los pedidos en estado <code>Cancelado (17)</code> responden <code>HTTP 409 Conflict</code> y no generan etiqueta.</span>
                    </div>
                </div>

                <!-- Create Order -->
                 <div class="section-container">
                    <h2 class="section-title" data-lang="en">Create Order</h2>
                    <h2 class="section-title" data-lang="es">Crear Pedido</h2>
                    
                    <p data-lang="en">Create a new delivery order. The system automatically validates stock, calculates pricing, and enforces security rules based on user role.</p>
                    <p data-lang="es">Crea un nuevo pedido de entrega. El sistema valida automáticamente el stock, calcula precios y aplica reglas de seguridad según el rol del usuario.</p>

                    <div class="alert alert-danger mt-3">
                        <strong data-lang="en">⚠️ Strict Required Fields:</strong>
                        <strong data-lang="es">⚠️ Campos estrictos (obligatorios):</strong>
                        <p class="mb-0 mt-2" data-lang="en">These fields are <strong>REQUIRED/STRICT</strong>. If any is missing, empty, or incorrect, the order <strong>WILL NOT</strong> be created and an HTTP 400 error will be returned with field-specific details.</p>
                        <p class="mb-0 mt-2" data-lang="es">Estos campos son <strong>REQUIRED/STRICT</strong>. Si falta alguno o viene vacío/incorrecto, el pedido <strong>NO</strong> se crea y se retorna HTTP 400 con detalle por campo.</p>
                    </div>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">📮 Auto-fill from Postal Code:</strong>
                        <strong data-lang="es">📮 Autocompletado desde Código Postal:</strong>
                        <p class="mb-0 mt-2" data-lang="en">If you send <code>codigo_postal</code>, the system will automatically resolve and fill <code>id_pais</code>, <code>id_departamento</code>, <code>id_municipio</code> and <code>id_barrio</code> from the postal code database — these fields become <strong>optional</strong> when the CP is recognized.</p>
                        <p class="mb-0 mt-2" data-lang="es">Si envías <code>codigo_postal</code>, el sistema resolverá y completará automáticamente <code>id_pais</code>, <code>id_departamento</code>, <code>id_municipio</code> e <code>id_barrio</code> desde la base de códigos postales. Estos campos se vuelven <strong>opcionales</strong> cuando el CP es reconocido.</p>
                    </div>

                    <div class="code-block">
                        <span class="badge-endpoint badge-post">POST</span> /api/pedidos/crear
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                        <span class="badge bg-warning text-dark float-end me-1">👤 <span data-lang="en">Role: Client</span><span data-lang="es">Rol: Cliente</span></span>
                    </div>

                    <h4 data-lang="en">🔑 Required Fields (Strict)</h4>
                    <h4 data-lang="es">🔑 Campos Obligatorios (Estrictos)</h4>
                    
                     <table class="table table-sm table-bordered" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Validation</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>numero_orden</code></td><td>integer</td><td>STRICT, > 0</td><td>External order ID (positive integer)</td></tr>
                            <tr><td><code>destinatario</code></td><td>string</td><td>STRICT</td><td>Recipient's full name</td></tr>
                            <tr><td><code>productos</code> / <code>producto_id</code></td><td>array / int</td><td>STRICT if <code>requiere_productos</code> is 1 or omitted</td><td>Array of products <code>[{ "producto_id": 184, "cantidad": 2, "precio_unitario": 12.16 }]</code> or single ID. Optional when <code>"requiere_productos": 0</code>.</td></tr>
                            <tr><td><code>id_cliente</code></td><td>integer</td><td>STRICT, exists</td><td>Client ID owner</td></tr>
                            <tr><td><code>id_proveedor</code></td><td>integer</td><td>STRICT, exists</td><td>Messenger/Provider ID assigned</td></tr>
                            <tr><td><code>telefono</code></td><td>string</td><td>STRICT</td><td>Contact phone</td></tr>
                            <tr><td><code>direccion</code></td><td>string</td><td>STRICT</td><td>Full delivery address</td></tr>
                            <tr><td><code>comentario</code></td><td>string</td><td>STRICT</td><td>Delivery notes</td></tr>
                            <tr><td><code>precio_total_local</code></td><td>decimal</td><td>STRICT, > 0 (or 0 if cortesia)</td><td>Total local price (can be 0 with <code>cortesia: 1</code> or <code>permitir_precio_cero: 1</code>)</td></tr>
                            <tr><td><code>es_combo</code></td><td>integer</td><td>STRICT (0 or 1)</td><td>1 for combo, 0 for standard</td></tr>
                            <tr><td><code>fecha_entrega</code></td><td>string</td><td>STRICT, format YYYY-MM-DD</td><td>Estimated delivery date (e.g. "2026-03-15")</td></tr>
                        </tbody>
                    </table>
                    
                    <table class="table table-sm table-bordered" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Validación</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>numero_orden</code></td><td>entero</td><td>ESTRICTO, > 0</td><td>ID externo del pedido (entero positivo)</td></tr>
                            <tr><td><code>destinatario</code></td><td>string</td><td>ESTRICTO</td><td>Nombre del destinatario</td></tr>
                            <tr><td><code>productos</code> / <code>producto_id</code></td><td>array / entero</td><td>ESTRICTO si <code>requiere_productos</code> es 1 u omitido</td><td>Array de productos <code>[{ "producto_id": 184, "cantidad": 2, "precio_unitario": 12.16 }]</code> o ID simple. Opcional con <code>"requiere_productos": 0</code>.</td></tr>
                            <tr><td><code>id_cliente</code></td><td>entero</td><td>ESTRICTO, existe</td><td>ID del cliente dueño</td></tr>
                            <tr><td><code>id_proveedor</code></td><td>entero</td><td>ESTRICTO, existe</td><td>ID del proveedor de mensajería asignado</td></tr>
                            <tr><td><code>telefono</code></td><td>string</td><td>ESTRICTO</td><td>Teléfono de contacto</td></tr>
                            <tr><td><code>direccion</code></td><td>string</td><td>ESTRICTO</td><td>Dirección completa</td></tr>
                            <tr><td><code>comentario</code></td><td>string</td><td>ESTRICTO</td><td>Notas de entrega</td></tr>
                            <tr><td><code>precio_total_local</code></td><td>decimal</td><td>ESTRICTO, > 0 (o 0 si cortesía)</td><td>Precio total local (puede ser 0 con <code>cortesia: 1</code> o <code>permitir_precio_cero: 1</code>)</td></tr>
                            <tr><td><code>es_combo</code></td><td>entero</td><td>ESTRICTO (0 o 1)</td><td>1 si es combo, 0 si estándar</td></tr>
                            <tr><td><code>fecha_entrega</code></td><td>string</td><td>ESTRICTO, formato YYYY-MM-DD</td><td>Fecha estimada de entrega (ej. "2026-03-15")</td></tr>
                        </tbody>
                    </table>
                    
                    <!-- Flag: cortesia / permitir_precio_cero -->
                    <div class="alert alert-info mt-3" data-lang="en">
                        <strong>🚩 Body Flag: <code>cortesia</code> / <code>permitir_precio_cero</code></strong>
                        <p class="mb-1 mt-2">Allows creating orders with <code>precio_total_local: 0</code> (e.g. warranty replacements, free samples, gifts, prepaid orders):</p>
                        <ul class="mb-0">
                            <li><strong>Omitted or <code>0</code> / <code>false</code></strong> → <code>precio_total_local</code> must be strictly <strong>&gt; 0</strong>.</li>
                            <li><strong><code>1</code> or <code>true</code></strong> → <code>precio_total_local</code> is allowed to be <strong>0</strong>. Order prices are safely set to 0.00 without being overwritten by product catalog prices.</li>
                        </ul>
                        <pre class="mt-2 mb-0"><code class="language-json">{ "precio_total_local": 0, "cortesia": 1 }</code></pre>
                    </div>
                    <div class="alert alert-info mt-3" data-lang="es">
                        <strong>🚩 Bandera en el Body: <code>cortesia</code> / <code>permitir_precio_cero</code></strong>
                        <p class="mb-1 mt-2">Permite crear pedidos con <code>precio_total_local: 0</code> (ej. muestras gratis, garantías, cortesías o pedidos prepagados sin cobro contra entrega):</p>
                        <ul class="mb-0">
                            <li><strong>Omitido o <code>0</code> / <code>false</code></strong> → <code>precio_total_local</code> debe ser estrictamente <strong>&gt; 0</strong>.</li>
                            <li><strong><code>1</code> o <code>true</code></strong> → Se permite <code>precio_total_local: 0</code>. Los precios del pedido se fijan en 0.00 sin ser sobreescritos por el catálogo.</li>
                        </ul>
                        <pre class="mt-2 mb-0"><code class="language-json">{ "precio_total_local": 0, "cortesia": 1 }</code></pre>
                    </div>

                    <!-- Flag: requiere_productos -->
                    <div class="alert alert-warning mt-3" data-lang="en">
                        <strong>🚩 Body Flag: <code>requiere_productos</code></strong>
                        <p class="mb-1 mt-2">Works exactly like <code>es_combo</code> — it’s a field you send in the JSON body:</p>
                        <ul class="mb-0">
                            <li><strong>Omitted or <code>1</code></strong> → Products are <strong>required</strong>. Omitting <code>productos</code>/<code>producto_id</code> returns HTTP 422.</li>
                            <li><strong><code>0</code></strong> → Products are <strong>optional</strong>. The order is created without product items.</li>
                            <li>Any other value returns a validation error.</li>
                        </ul>
                        <pre class="mt-2 mb-0"><code class="language-json">{ "requiere_productos": 0 }</code></pre>
                    </div>
                    <div class="alert alert-warning mt-3" data-lang="es">
                        <strong>🚩 Bandera en el Body: <code>requiere_productos</code></strong>
                        <p class="mb-1 mt-2">Funciona igual que <code>es_combo</code> — es un campo que envías en el body JSON:</p>
                        <ul class="mb-0">
                            <li><strong>Omitido o <code>1</code></strong> → Productos <strong>obligatorios</strong>. Omitir <code>productos</code>/<code>producto_id</code> retorna HTTP 422.</li>
                            <li><strong><code>0</code></strong> → Productos <strong>opcionales</strong>. El pedido se crea sin items de productos.</li>
                            <li>Cualquier otro valor retorna error de validación.</li>
                        </ul>
                        <pre class="mt-2 mb-0"><code class="language-json">{ "requiere_productos": 0 }</code></pre>
                    </div>

                    <!-- Box: Line-Item Pricing & Freezing -->
                    <div class="alert alert-success mt-3" data-lang="en">
                        <strong>🏷️ Line-Item Pricing & Historical Freezing (<code>precio_unitario</code>)</strong>
                        <p class="mb-1 mt-2">Each element in the <code>productos</code> array supports custom unit pricing:</p>
                        <ul class="mb-2">
                            <li><code>producto_id</code> (integer, required): Product ID from catalog.</li>
                            <li><code>cantidad</code> (integer, required): Quantity (> 0).</li>
                            <li><code>precio_unitario</code> (decimal, optional): Specific unit sale price for this line (e.g. <code>12.16</code>). If omitted, current catalog price is automatically captured.</li>
                            <li><code>descuento_porcentaje</code> (decimal, optional): Line discount percentage (e.g. <code>10.00</code> for 10%).</li>
                        </ul>
                        <p class="mb-0 small text-muted"><i class="bi bi-shield-check me-1"></i><strong>Price Snapshot:</strong> Line prices are frozen on the order at creation time. Future updates to the product catalog will not alter historical order details.</p>
                    </div>
                    <div class="alert alert-success mt-3" data-lang="es">
                        <strong>🏷️ Precios por Línea y Congelación Histórica (<code>precio_unitario</code>)</strong>
                        <p class="mb-1 mt-2">Cada elemento en el array <code>productos</code> soporta precios unitarios personalizados:</p>
                        <ul class="mb-2">
                            <li><code>producto_id</code> (entero, obligatorio): ID del producto en el catálogo.</li>
                            <li><code>cantidad</code> (entero, obligatorio): Cantidad (> 0).</li>
                            <li><code>precio_unitario</code> (decimal, opcional): Precio unitario de venta específico para esta línea (ej. <code>12.16</code>). Si se omite, se captura automáticamente el precio actual del catálogo.</li>
                            <li><code>descuento_porcentaje</code> (decimal, opcional): Porcentaje de descuento para la línea (ej. <code>10.00</code> para 10%).</li>
                        </ul>
                        <p class="mb-0 small text-muted"><i class="bi bi-shield-check me-1"></i><strong>Congelación de Precios:</strong> Los precios por línea quedan congelados en la orden al momento de su creación. Futuras modificaciones en el catálogo no alterarán los pedidos históricos.</p>
                    </div>

                    <!-- Box: Datos de Recolección (Origen) -->
                    <div class="alert alert-primary mt-3" data-lang="en">
                        <strong>📦 Pickup Details (Origin) / <code>recoleccion</code></strong>
                        <p class="mb-1 mt-2">You can optionally provide the origin address where the package must be picked up:</p>
                        <ul class="mb-2">
                            <li><strong>Optional Block:</strong> If omitted or absent, the order is created without pickup data.</li>
                            <li><strong>Required fields when provided:</strong> <code>direccion</code>, along with geographic hierarchy (<code>id_pais</code>, <code>id_departamento</code>, <code>id_municipio</code> or their text aliases <code>pais</code>, <code>departamento</code>, <code>municipio</code>).</li>
                            <li><strong>Optional fields:</strong> <code>contacto</code> (max 150), <code>telefono</code> (max 30, text preserving international prefix), <code>referencia</code> (max 255).</li>
                            <li><strong>Update Semantics:</strong>
                                <ul>
                                    <li><code>recoleccion</code> omitted: Existing pickup data is preserved.</li>
                                    <li><code>recoleccion: { ... }</code>: Upsert (partial updates merged with existing data).</li>
                                    <li><code>recoleccion: null</code>: Deletes the pickup record if permissions permit.</li>
                                    <li><code>recoleccion: {}</code>: Returns HTTP 422 validation error.</li>
                                </ul>
                            </li>
                        </ul>
                    </div>
                    <div class="alert alert-primary mt-3" data-lang="es">
                        <strong>📦 Datos de Recolección (Origen) / <code>recoleccion</code></strong>
                        <p class="mb-1 mt-2">Puedes enviar opcionalmente los datos del origen donde se recolecta el paquete:</p>
                        <ul class="mb-2">
                            <li><strong>Bloque Opcional:</strong> Si se omite, el pedido se crea sin datos de recolección.</li>
                            <li><strong>Campos obligatorios si se envía:</strong> <code>direccion</code>, junto a la jerarquía geográfica (<code>id_pais</code>, <code>id_departamento</code>, <code>id_municipio</code> o sus alias de texto <code>pais</code>, <code>departamento</code>, <code>municipio</code>).</li>
                            <li><strong>Campos opcionales:</strong> <code>contacto</code> (máx 150), <code>telefono</code> (máx 30, texto conservando prefijo internacional), <code>referencia</code> (máx 255).</li>
                            <li><strong>Semántica de Actualización:</strong>
                                <ul>
                                    <li><code>recoleccion</code> omitido: Se conservan los datos existentes de recolección.</li>
                                    <li><code>recoleccion: { ... }</code>: Crear o actualizar (actualizaciones parciales fusionadas con datos existentes).</li>
                                    <li><code>recoleccion: null</code>: Elimina el registro de recolección si los permisos lo permiten.</li>
                                    <li><code>recoleccion: {}</code>: Retorna error HTTP 422 de validación.</li>
                                </ul>
                            </li>
                        </ul>
                    </div>

                    <h5 class="mt-4" data-lang="en">📋 Example Request with Pickup (Recolección)</h5>
                    <h5 class="mt-4" data-lang="es">📋 Ejemplo de Petición con Recolección</h5>
                    <pre class="code-block"><code class="language-json">{
  "numero_orden": "ORD-2026-101",
  "id_proveedor": 12,
  "id_pais": 1,
  "id_departamento": 161,
  "id_municipio": 3800,
  "destinatario": "Cliente Destino",
  "telefono": "+50588881234",
  "direccion": "Semáforos de Plaza España 1c al sur",
  "precio_total_local": 250.00,
  "id_moneda": 1,
  "productos": [
    { "id_producto": 185, "cantidad": 2, "precio_unitario": 125.00 }
  ],
  "recoleccion": {
    "id_pais": 1,
    "id_departamento": 161,
    "id_municipio": 3800,
    "direccion": "Km 5 Carretera Norte, Bodega 4",
    "contacto": "Distribuidora Central S.A.",
    "telefono": "+50522445566",
    "referencia": "Portón blanco con logo azul"
  }
}</code></pre>

                 <!-- Bulk Orders -->

                 <div class="section-container">
                    <h2 class="section-title" data-lang="en">Bulk Import (Async)</h2>
                    <h2 class="section-title" data-lang="es">Importación Masiva (Async)</h2>
                    
                    <p data-lang="en">Import multiple orders efficiently. Use <code>auto_enqueue=true</code> to process in background.</p>
                    <p data-lang="es">Importa múltiples pedidos eficientemente. Usa <code>auto_enqueue=true</code> para procesar en segundo plano.</p>
                    
                    <div class="code-block">
                        <span class="badge-endpoint badge-post">POST</span> /api/pedidos/multiple?auto_enqueue=true
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                        <span class="badge bg-warning text-dark float-end me-1">👤 <span data-lang="en">Role: Client</span><span data-lang="es">Rol: Cliente</span></span>
                    </div>

                    <h4 data-lang="en">📋 Optional Details (Automatic)</h4>
                    <h4 data-lang="es">📋 Detalles Opcionales (Automáticos)</h4>
                    
                    <table class="table table-sm table-bordered" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Default</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>coordenadas</code></td><td>string</td><td>null</td><td>GPS format: "lat,long" (e.g. "14.6349,-90.5069")</td></tr>
                            <tr><td><code>latitud</code></td><td>float</td><td>null</td><td>Latitude (alternative to coordenadas)</td></tr>
                            <tr><td><code>longitud</code></td><td>float</td><td>null</td><td>Longitude (alternative to coordenadas)</td></tr>
                            <tr><td><code>id_barrio</code></td><td>integer</td><td>null</td><td>Neighborhood/District ID (if known)</td></tr>
                        </tbody>
                    </table>
                    
                    <table class="table table-sm table-bordered" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Defecto</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>coordenadas</code></td><td>string</td><td>null</td><td>Formato GPS: "lat,long" (ej. "14.6349,-90.5069")</td></tr>
                            <tr><td><code>latitud</code></td><td>float</td><td>null</td><td>Latitud (alternativa a coordenadas)</td></tr>
                            <tr><td><code>longitud</code></td><td>float</td><td>null</td><td>Longitud (alternativa a coordenadas)</td></tr>
                            <tr><td><code>id_barrio</code></td><td>entero</td><td>null</td><td>ID del barrio/distrito (si se conoce)</td></tr>
                        </tbody>
                    </table>

                    <h4 data-lang="en">🌍 Optional Fields - Geographic <span class="badge bg-info text-dark">Auto-fill from CP</span></h4>
                    <h4 data-lang="es">🌍 Campos Opcionales - Geográficos <span class="badge bg-info text-dark">Auto desde CP</span></h4>
                    
                    <table class="table table-sm table-bordered" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>codigo_postal</code></td><td>string</td><td>Postal code. When provided, auto-fills country, dept, municipality and neighborhood.</td></tr>
                            <tr><td><code>id_pais</code> or <code>pais</code></td><td>integer</td><td>Country ID. Optional if <code>codigo_postal</code> is recognized.</td></tr>
                            <tr><td><code>id_departamento</code> or <code>departamento</code></td><td>integer</td><td>State/Department ID. Optional if <code>codigo_postal</code> is recognized.</td></tr>
                            <tr><td><code>id_municipio</code> or <code>municipio</code></td><td>integer</td><td>City/Municipality ID. Optional if <code>codigo_postal</code> is recognized.</td></tr>
                            <tr><td><code>id_barrio</code> or <code>barrio</code></td><td>integer</td><td>Neighborhood/District ID. Optional, auto-filled from CP if available.</td></tr>
                            <tr><td><code>zona</code></td><td>string</td><td>Zone name. Optional.</td></tr>
                            <tr class="table-info">
                                <td><code>code_city</code> <span class="badge bg-info text-dark">HLExpress</span></td>
                                <td>string</td>
                                <td>City code sent as <code>city_dane_code</code> to HLExpress. Takes priority over <code>codigo_postal</code> when dispatching to HLExpress. Example: <code>100075918</code></td>
                            </tr>
                        </tbody>
                    </table>
                    
                    <table class="table table-sm table-bordered" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>codigo_postal</code></td><td>string</td><td>Código postal. Al enviarlo, el sistema auto-rellena país, depto, municipio y barrio.</td></tr>
                            <tr><td><code>id_pais</code> o <code>pais</code></td><td>entero</td><td>ID del país. Opcional si el <code>codigo_postal</code> es reconocido.</td></tr>
                            <tr><td><code>id_departamento</code> o <code>departamento</code></td><td>entero</td><td>ID del departamento. Opcional si el <code>codigo_postal</code> es reconocido.</td></tr>
                            <tr><td><code>id_municipio</code> o <code>municipio</code></td><td>entero</td><td>ID del municipio. Opcional si el <code>codigo_postal</code> es reconocido.</td></tr>
                            <tr><td><code>id_barrio</code> o <code>barrio</code></td><td>entero</td><td>ID del barrio. Opcional, se auto-rellena desde CP si está disponible.</td></tr>
                            <tr><td><code>zona</code></td><td>string</td><td>Nombre de la zona. Opcional.</td></tr>
                            <tr class="table-info">
                                <td><code>code_city</code> <span class="badge bg-info text-dark">HLExpress</span></td>
                                <td>string</td>
                                <td>Código de ciudad enviado como <code>city_dane_code</code> a HLExpress. Tiene prioridad sobre <code>codigo_postal</code> al despachar a HLExpress. Ej: <code>100075918</code></td>
                            </tr>
                        </tbody>
                    </table>

                    <h4 data-lang="en">📍 Optional Fields - Special Address <span class="badge bg-secondary">For orders without postal code</span></h4>
                    <h4 data-lang="es">📍 Campos Opcionales - Dirección Especial <span class="badge bg-secondary">Para pedidos sin código postal</span></h4>
                    
                    <div class="alert alert-warning" data-lang="en">
                        <i class="bi bi-info-circle-fill me-2"></i>
                        <strong>When to use:</strong> Use these fields when the order destination does <strong>not</strong> have a registered postal code in the system. 
                        These are text-based fields for special orders (e.g. international clients like Panama). 
                        If <code>codigo_postal</code> is provided, these fields are stored but <strong>not displayed</strong> in views.
                    </div>
                    <div class="alert alert-warning" data-lang="es">
                        <i class="bi bi-info-circle-fill me-2"></i>
                        <strong>Cuándo usarlos:</strong> Usa estos campos cuando el destino del pedido <strong>no</strong> tiene un código postal registrado en el sistema. 
                        Son campos de texto libre para pedidos especiales (ej. clientes internacionales como Panamá). 
                        Si se envía <code>codigo_postal</code>, estos campos se guardan pero <strong>no se muestran</strong> en las vistas.
                    </div>

                    <table class="table table-sm table-bordered" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Max Length</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>departmentName</code></td><td>string</td><td>150</td><td>Department/Province name (text)</td></tr>
                            <tr><td><code>municipalitiesName</code></td><td>string</td><td>150</td><td>Municipality/City name (text)</td></tr>
                            <tr><td><code>postalCode</code></td><td>string</td><td>20</td><td>Postal code (text, not homologated)</td></tr>
                            <tr><td><code>Location</code></td><td>string</td><td>255</td><td>Location reference (landmarks, plaza, etc.)</td></tr>
                            <tr><td><code>betweenStreets</code></td><td>string</td><td>255</td><td>Cross streets reference</td></tr>
                        </tbody>
                    </table>
                    
                    <table class="table table-sm table-bordered" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Largo Máx.</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>departmentName</code></td><td>string</td><td>150</td><td>Nombre del departamento/provincia (texto)</td></tr>
                            <tr><td><code>municipalitiesName</code></td><td>string</td><td>150</td><td>Nombre del municipio/ciudad (texto)</td></tr>
                            <tr><td><code>postalCode</code></td><td>string</td><td>20</td><td>Código postal (texto, no homologado)</td></tr>
                            <tr><td><code>Location</code></td><td>string</td><td>255</td><td>Referencia de ubicación (punto de referencia, plaza, etc.)</td></tr>
                            <tr><td><code>betweenStreets</code></td><td>string</td><td>255</td><td>Referencia de entre calles</td></tr>
                        </tbody>
                    </table>

                    <h4 data-lang="en">👥 Optional Fields - Assignments</h4>
                    <h4 data-lang="es">👥 Campos Opcionales - Asignaciones</h4>
                    
                    <table class="table table-sm table-bordered" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Default</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>id_estado</code></td><td>integer</td><td>1</td><td>Order status (see Status Reference)</td></tr>
                            <tr><td><code>id_vendedor</code></td><td>integer</td><td>null</td><td>Assigned delivery person</td></tr>
                            <tr><td><code>id_proveedor</code></td><td>integer</td><td>✅ Yes</td><td>Messenger/Provider ID assigned to the order</td></tr>
                            <tr><td><code>id_cliente</code></td><td>integer</td><td>null</td><td>Client ID</td></tr>
                            <tr><td><code>id_moneda</code></td><td>integer</td><td>null</td><td>Currency ID (auto-detected from provider's country if not provided)</td></tr>
                            <tr class="table-warning"><td><code>requiere_productos</code></td><td>integer</td><td>1</td><td>Product requirement flag: <code>1</code> = required (default), <code>0</code> = optional (order created without product items).</td></tr>
                        </tbody>
                    </table>
                    
                    <table class="table table-sm table-bordered" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Defecto</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>id_estado</code></td><td>entero</td><td>1</td><td>Estado del pedido (ver Referencia de Estados)</td></tr>
                            <tr><td><code>id_vendedor</code></td><td>entero</td><td>null</td><td>Repartidor asignado</td></tr>
                            <tr><td><code>id_proveedor</code></td><td>entero</td><td>✅ Sí</td><td>ID del usuario de mensajería (Proveedor) asignado</td></tr>
                            <tr><td><code>id_cliente</code></td><td>entero</td><td>null</td><td>ID del cliente</td></tr>
                            <tr><td><code>id_moneda</code></td><td>entero</td><td>null</td><td>ID de la moneda (auto-detectada del país del proveedor si no se envía)</td></tr>
                            <tr class="table-warning"><td><code>requiere_productos</code></td><td>entero</td><td>1</td><td>Bandera de productos: <code>1</code> = requeridos (defecto), <code>0</code> = opcionales (pedido se crea sin ítems de producto).</td></tr>
                        </tbody>
                    </table>

                    <h4 data-lang="en">💰 Optional Fields - Pricing</h4>
                    <h4 data-lang="es">💰 Campos Opcionales - Precios</h4>
                    
                    <table class="table table-sm table-bordered" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Auto-calculated</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>precio_total_local</code></td><td>decimal</td><td>No</td><td>Total price in local currency</td></tr>
                            <tr><td><code>precio_total_usd</code></td><td>decimal</td><td>Yes*</td><td>Total price in USD (auto-calc if local + currency provided)</td></tr>
                            <tr><td><code>tasa_conversion_usd</code></td><td>decimal</td><td>Yes*</td><td>Exchange rate used (auto-fetched from currency)</td></tr>
                            <tr><td><code>es_combo</code></td><td>boolean</td><td>Yes*</td><td>Whether it's a combo (auto-detected from product)</td></tr>
                        </tbody>
                    </table>
                    
                    <table class="table table-sm table-bordered" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Auto-calculado</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>precio_total_local</code></td><td>decimal</td><td>No</td><td>Precio total en moneda local</td></tr>
                            <tr><td><code>precio_total_usd</code></td><td>decimal</td><td>Sí*</td><td>Precio total en USD (auto-calc si local + moneda)</td></tr>
                            <tr><td><code>tasa_conversion_usd</code></td><td>decimal</td><td>Sí*</td><td>Tasa de cambio usada (auto desde moneda)</td></tr>
                            <tr><td><code>es_combo</code></td><td>boolean</td><td>Sí*</td><td>Si es combo (auto-detectado desde producto)</td></tr>
                        </tbody>
                    </table>

                    <h4 data-lang="en">✅ Success Response <span class="status-badge status-200">200 OK</span></h4>
                    <h4 data-lang="es">✅ Respuesta Exitosa <span class="status-badge status-200">200 OK</span></h4>

                    <p data-lang="en">When the order is created successfully, the API returns a <code>200 OK</code> response containing both the internal <code>pedido_id</code> and the external <code>numero_orden</code> in the <code>data</code> object.</p>
                    <p data-lang="es">Cuando el pedido se crea exitosamente, la API retorna una respuesta <code>200 OK</code> que contiene tanto el <code>pedido_id</code> interno como el <code>numero_orden</code> externo dentro del objeto <code>data</code>.</p>

                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "message": "Pedido creado correctamente.",
    "data": {
        "pedido_id": 28084,
        "numero_orden": 697896
    }
}</code></pre>

                    <h4 data-lang="en">❌ Error Response (Validation Error)</h4>
                    <h4 data-lang="es">❌ Respuesta de Error (Falla de Validación)</h4>
                    
                    <p data-lang="en">When strict rules are not met, a <code>400 Bad Request</code> is returned with a <code>VALIDATION_ERROR</code> message and a <code>fields</code> object mapping each field to its specific error.</p>
                    <p data-lang="es">Cuando no se cumplen las reglas estrictas, se devuelve <code>400 Bad Request</code> con el mensaje <code>VALIDATION_ERROR</code> y un objeto <code>fields</code> que detalla el error por cada campo.</p>
                    
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": false,
    "message": "VALIDATION_ERROR",
    "fields": {
        "numero_orden": "El número de orden ya existe para este cliente.",
        "id_departamento": "El departamento no pertenece al país seleccionado.",
        "telefono": "El campo 'telefono' debe tener al menos 7 caracteres."
    }
}</code></pre>

                    <h4 data-lang="en">✅ Automatic Validations</h4>
                    <h4 data-lang="es">✅ Validaciones Automáticas</h4>
                    
                    <ul data-lang="en">
                        <li><strong>Geography Hierarchy:</strong> Rejects if Department doesn't match Country, or Municipality doesn't match Department.</li>
                        <li><strong>CP Normalization:</strong> Postal codes are converted to uppercase and stripped of spaces/dashes before saving.</li>
                        <li><strong>Order Uniqueness:</strong> Scoped by <code>id_cliente</code> to prevent collision between different clients' numbering.</li>
                        <li><strong>Stock validation:</strong> Ensures sufficient inventory before creating order.</li>
                        <li><strong>Foreign key validation:</strong> Verifies that all IDs (vendor, provider, client, currency) exist in database.</li>
                    </ul>
                    
                    <ul data-lang="es">
                        <li><strong>Jerarquía Geográfica:</strong> Rechaza si el Depto no coincide con el País, o el Muni no coincide con el Depto.</li>
                        <li><strong>Normalización de CP:</strong> Los códigos postales se convierten a mayúsculas y se limpian de espacios/guiones.</li>
                        <li><strong>Unicidad de Orden:</strong> Validada por <code>id_cliente</code> para evitar colisiones entre numeración de distintos clientes.</li>
                        <li><strong>Validación de stock:</strong> Asegura inventario suficiente antes de crear.</li>
                        <li><strong>Validación FK:</strong> Verifica que todos los IDs (vendedor, proveedor, cliente, moneda) existan en BD.</li>
                    </ul>

                    <h4 data-lang="en">🔐 Security Rules</h4>
                    <h4 data-lang="es">🔐 Reglas de Seguridad</h4>
                    
                    <p data-lang="en"><strong>Provider Assignment:</strong> This field is strict. You must explicitly provide the ID of the user (role Provider) who will handle the delivery.</p>
                    <p data-lang="es"><strong>Asignación de Proveedor:</strong> Este campo es estricto. Debes proporcionar explícitamente el ID del usuario (rol Proveedor) que gestionará la entrega.</p>

                    <h4 data-lang="en">📝 Example: Minimal Order (auto-fill from postal code)</h4>
                    <h4 data-lang="es">📝 Ejemplo: Pedido Mínimo (auto-relleno desde código postal)</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "numero_orden": 697896,
    "destinatario": "Carlos Mendoza",
    "id_cliente": 9,
    "telefono": "(502) 5555-1234",
    "direccion": "6 Avenida 12-34 Zona 3",
    "comentario": "Dejar con el guardia si no hay nadie.",
    "id_proveedor": 12,
    "zona": "Zona 3 Centro",
    "codigo_postal": "46400",
    "fecha_entrega": "2026-03-15",
    "precio_total_local": 250.75,
    "es_combo": 1,
    "productos": [
        { "producto_id": 49, "cantidad": 10 }
    ]
    // id_pais, id_departamento, id_municipio se auto-rellenan desde el CP
}</code></pre>

                    <h4 data-lang="en">🚚 Example: Order with HLExpress city code</h4>
                    <h4 data-lang="es">🚚 Ejemplo: Pedido con código de ciudad HLExpress</h4>
                    <div class="alert alert-info" data-lang="en"><i class="bi bi-info-circle-fill me-2"></i><strong>HLExpress:</strong> When this order is dispatched to HLExpress, the <code>code_city</code> value is sent as <code>city_dane_code</code>. It takes priority over <code>codigo_postal</code> for this field.</div>
                    <div class="alert alert-info" data-lang="es"><i class="bi bi-info-circle-fill me-2"></i><strong>HLExpress:</strong> Al despachar este pedido a HLExpress, el valor de <code>code_city</code> se envía como <code>city_dane_code</code>. Tiene prioridad sobre <code>codigo_postal</code> para ese campo.</div>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "numero_orden": 697896,
    "destinatario": "Carlos Mendoza",
    "id_cliente": 9,
    "telefono": "(502) 5555-1234",
    "direccion": "6 Avenida 12-34 Zona 3",
    "comentario": "Dejar con el guardia si no hay nadie.",
    "id_proveedor": 12,
    "codigo_postal": "46400",
    "code_city": "100075918",
    "fecha_entrega": "2026-03-15",
    "precio_total_local": 250.75,
    "es_combo": 1,
    "productos": [
        { "producto_id": 49, "cantidad": 10 }
    ]
}</code></pre>

                    <h4 data-lang="en">📝 Example: Special Order (no postal code, custom address fields)</h4>
                    <h4 data-lang="es">📝 Ejemplo: Pedido Especial (sin código postal, campos de dirección personalizados)</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "numero_orden": 697897,
    "destinatario": "Ana Sofia Ramos",
    "id_cliente": 9,
    "telefono": "50761234567",
    "direccion": "Calle 50, Edificio Global Bank, Piso 3",
    "comentario": "Entregar en recepción.",
    "id_proveedor": 12,
    "fecha_entrega": "2026-03-20",
    "precio_total_local": 320.00,
    "es_combo": 0,
    "departmentName": "Panamá",
    "municipalitiesName": "San Miguelito",
    "postalCode": "0801",
    "Location": "Plaza Central, frente al supermercado",
    "betweenStreets": "Entre Calle 5ta y Avenida Balboa",
    "productos": [
        { "producto_id": 49, "cantidad": 5 }
    ]
}</code></pre>

                    <h4 data-lang="en">📝 Example: Manual location fields (IDs)</h4>
                    <h4 data-lang="es">📝 Ejemplo: Campos de ubicación manuales (IDs)</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "numero_orden": 697898,
    "destinatario": "Roberto Fuentes",
    "id_cliente": 9,
    "telefono": "(502) 4444-9876",
    "direccion": "18 Calle 2-10 Zona 15",
    "comentario": "Llamar antes de entregar.",
    "id_proveedor": 12,
    "id_pais": 1,
    "id_departamento": 1,
    "id_municipio": 1,
    "zona": "Vista Hermosa",
    "fecha_entrega": "2026-03-20",
    "precio_total_local": 320.00,
    "es_combo": 1,
    "productos": [
        { "producto_id": 49, "cantidad": 5 }
    ]
}</code></pre>

                    <h4 data-lang="en">📝 Example: Complete Multi-Product Combo</h4>
                    <h4 data-lang="es">📝 Ejemplo: Pedido Completo con Múltiples Productos y Combo</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "numero_orden": 697898,
    "destinatario": "Roberto Fuentes",
    "id_cliente": 9,
    "telefono": "(502) 3333-5678",
    "direccion": "Diagonal 12 8-55 Zona 10",
    "comentario": "Entregar en horario de oficina.",
    "id_proveedor": 12,
    "zona": "Pradera",
    "codigo_postal": "01010",
    "id_moneda": 2,
    "fecha_entrega": "2026-03-25",
    "es_combo": 1,
    "precio_total_local": 780.50,
    "productos": [
        { "producto_id": 49, "cantidad": 3 },
        { "producto_id": 50, "cantidad": 2 }
    ]
}</code></pre>

                    <h4 data-lang="en">🏷️ Example: Order with Custom Line Prices (<code>precio_unitario</code>)</h4>
                    <h4 data-lang="es">🏷️ Ejemplo: Pedido con Precios Unitarios Personalizados (<code>precio_unitario</code>)</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "numero_orden": 697899,
    "destinatario": "Laura Gutiérrez",
    "id_cliente": 9,
    "telefono": "(502) 5555-9876",
    "direccion": "10 Calle 4-56 Zona 10",
    "comentario": "Llamar antes de entregar.",
    "id_proveedor": 12,
    "codigo_postal": "01010",
    "fecha_entrega": "2026-03-22",
    "precio_total_local": 360.00,
    "es_combo": 1,
    "productos": [
        { "producto_id": 184, "cantidad": 2, "precio_unitario": 12.16 },
        { "producto_id": 49, "cantidad": 1, "precio_unitario": 15.00, "descuento_porcentaje": 5.0 }
    ]
}</code></pre>

                    <h4 data-lang="en">📦 Example: Order Without Products (<code>requiere_productos: 0</code>)</h4>
                    <h4 data-lang="es">📦 Ejemplo: Pedido Sin Productos (<code>requiere_productos: 0</code>)</h4>
                    <div class="alert alert-warning" data-lang="en"><strong>⚠️ Note:</strong> When sending <code>"requiere_productos": 0</code>, omit the <code>productos</code> array entirely. The order is registered without product items.</div>
                    <div class="alert alert-warning" data-lang="es"><strong>⚠️ Nota:</strong> Al enviar <code>"requiere_productos": 0</code>, omite completamente el array <code>productos</code>. El pedido se registra sin ítems de producto.</div>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "numero_orden": 697900,
    "destinatario": "Maria López",
    "id_cliente": 9,
    "telefono": "50588887777",
    "direccion": "De la Catedral 2 cuadras al lago, Managua",
    "comentario": "Entregar en recepción.",
    "id_proveedor": 12,
    "codigo_postal": "11001",
    "fecha_entrega": "2026-03-20",
    "precio_total_local": 450.00,
    "es_combo": 0,
    "requiere_productos": 0
    // No se incluye el campo "productos" — el pedido se crea sin ítems
}</code></pre>

                 </div>



                 
                 <!-- Bulk Orders -->
                 <div class="section-container">
                    <h2 class="section-title" data-lang="en">Bulk Import (Async)</h2>
                    <h2 class="section-title" data-lang="es">Importación Masiva (Async)</h2>
                    
                    <p data-lang="en">Import multiple orders efficiently. Use <code>auto_enqueue=true</code> to process in background.</p>
                    <p data-lang="es">Importa múltiples pedidos eficientemente. Usa <code>auto_enqueue=true</code> para procesar en segundo plano.</p>
                    
                    <div class="code-block">
                        <span class="badge-endpoint badge-post">POST</span> /api/pedidos/multiple?auto_enqueue=true
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                    </div>
                    
                    <h4 data-lang="en">Success Response (202 Accepted)</h4>
                    <h4 data-lang="es">Respuesta Exitosa (202 Accepted)</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "message": "Proceso iniciado",
    "results": [
        { "numero_orden": 10050, "success": true, "job_queued": true },
        { "numero_orden": 10051, "success": true, "job_queued": true }
    ]
}</code></pre>

                    <h4 data-lang="en" class="mt-4">Advanced Example: Multiple Products & Combo</h4>
                    <h4 data-lang="es" class="mt-4">Ejemplo Avanzado: Múltiples Productos y Combos</h4>
                    
                    <pre class="code-block line-numbers"><code class="language-json">{
    "pedidos": [
        {
            "numero_orden": 697901,
            "destinatario": "Luis Herrera",
            "id_cliente": 9,
            "telefono": "(502) 1111-2222",
            "direccion": "Ruta Nacional 9 Km 45",
            "comentario": "Entregar en recepción.",
            "id_proveedor": 12,
            "codigo_postal": "46400",
            "fecha_entrega": "2026-03-15",
            "precio_total_local": 250.75,
            "es_combo": 1,
            "productos": [
                { "producto_id": 49, "cantidad": 5 },
                { "producto_id": 50, "cantidad": 3 }
            ]
        },
        {
            "numero_orden": 697902,
            "destinatario": "Marta Lopez",
            "id_cliente": 9,
            "telefono": "(502) 3333-4444",
            "direccion": "Colonia El Naranjo Mz. 4",
            "comentario": "Tocar timbre dos veces.",
            "id_proveedor": 12,
            "codigo_postal": "46400",
            "fecha_entrega": "2026-03-22",
            "precio_total_local": 480.00,
            "es_combo": 1,
            "productos": [
                { "producto_id": 49, "cantidad": 2 },
                { "producto_id": 51, "cantidad": 1 }
            ]
        }
    ]
}</code></pre>
                 </div>

                 <div class="section-container" id="pedidos-actualizar">
                    <h2 class="section-title" data-lang="en">✏️ Update Order</h2>
                    <h2 class="section-title" data-lang="es">✏️ Editar / Actualizar Pedido</h2>

                    <p data-lang="en">Partially updates an existing order identified by <code>id</code>, <code>id_pedido</code>, or <code>numero_orden</code>. Available to administrators and clients with the <code>puede_editar_pedidos</code> permission enabled in Admin (disabled by default for all clients). Only orders in non-terminal states (not Entregado, Devuelto, Liquidado, or Cancelado) and not manually locked can be edited by clients.</p>
                    <p data-lang="es">Permite actualizar de forma parcial un pedido existente identificado por <code>id</code>, <code>id_pedido</code> o <code>numero_orden</code>. Disponible para administradores y clientes con el permiso <code>puede_editar_pedidos</code> activado desde Administración (desactivado por defecto para todos los clientes). Los clientes solo pueden editar pedidos propios en estados no terminales (excluye Entregado, Devuelto, Liquidado y Cancelado) y sin bloqueo manual.</p>

                    <div class="code-block">
                        <span class="badge-endpoint badge-post">POST / PUT / PATCH</span> /api/pedidos/actualizar
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated + Permission</span><span data-lang="es">Autenticado + Permiso</span></span>
                    </div>

                    <h4 data-lang="en">Request Body <small class="text-muted fw-normal">(application/json)</small></h4>
                    <h4 data-lang="es">Cuerpo de la Petición <small class="text-muted fw-normal">(application/json)</small></h4>

                    <table class="table table-sm table-bordered mt-2" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>numero_orden</code> / <code>id</code> / <code>id_pedido</code></td><td>string / int</td><td>Order identifier (at least one required). Clients cannot modify <code>numero_orden</code> when passing <code>id</code>.</td></tr>
                            <tr><td><code>destinatario</code> (or <code>nombre</code> + <code>apellido</code>)</td><td>string</td><td>Recipient full name (if <code>nombre</code>/<code>apellido</code> are sent, they are concatenated into <code>destinatario</code>).</td></tr>
                            <tr><td><code>telefono</code>, <code>correo</code> (alias <code>email</code>)</td><td>string</td><td>Recipient phone (7–20 chars) and email address.</td></tr>
                            <tr><td><code>direccion</code>, <code>zona</code>, <code>betweenStreets</code> (alias <code>entre_calles</code>)</td><td>string</td><td>Delivery address, zone, and street references.</td></tr>
                            <tr><td><code>codigo_postal</code>, <code>id_pais</code>, <code>id_departamento</code>, <code>id_municipio</code>, <code>id_barrio</code></td><td>string / int</td><td>Geographic location fields and postal code.</td></tr>
                            <tr><td><code>departmentName</code>, <code>municipalitiesName</code>, <code>Location</code>, <code>code_city</code></td><td>string</td><td>Textual location / courier city code fields.</td></tr>
                            <tr><td><code>latitud</code>, <code>longitud</code> (or <code>coordenadas</code>)</td><td>float / string</td><td>GPS coordinates (<code>coordenadas</code> accepts <code>"lat,lng"</code>).</td></tr>
                            <tr><td><code>comentario</code>, <code>observaciones_combo</code>, <code>fecha_entrega</code></td><td>string / date</td><td>Notes and scheduled delivery date (<code>YYYY-MM-DD</code>).</td></tr>
                            <tr><td><code>peso</code>, <code>unidad_peso</code>, <code>bultos</code>, <code>recoleccion</code></td><td>number / string / object</td><td>Package weight, unit, parcel count (&ge; 1), and optional pickup details.</td></tr>
                        </tbody>
                    </table>

                    <table class="table table-sm table-bordered mt-2" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>numero_orden</code> / <code>id</code> / <code>id_pedido</code></td><td>string / int</td><td>Identificador del pedido (enviar al menos uno). Los clientes no pueden modificar <code>numero_orden</code>.</td></tr>
                            <tr><td><code>destinatario</code> (o <code>nombre</code> + <code>apellido</code>)</td><td>string</td><td>Nombre del destinatario (si envías <code>nombre</code> y/o <code>apellido</code>, se concatenan automáticamente en <code>destinatario</code>).</td></tr>
                            <tr><td><code>telefono</code>, <code>correo</code> (alias <code>email</code>)</td><td>string</td><td>Teléfono (7–20 caracteres) y correo electrónico del destinatario.</td></tr>
                            <tr><td><code>direccion</code>, <code>zona</code>, <code>betweenStreets</code> (alias <code>entre_calles</code>)</td><td>string</td><td>Dirección de entrega, zona/sector y referencias entre calles.</td></tr>
                            <tr><td><code>codigo_postal</code>, <code>id_pais</code>, <code>id_departamento</code>, <code>id_municipio</code>, <code>id_barrio</code></td><td>string / int</td><td>Ubicación geográfica y código postal.</td></tr>
                            <tr><td><code>departmentName</code>, <code>municipalitiesName</code>, <code>Location</code>, <code>code_city</code></td><td>string</td><td>Nombres de ubicación en texto libre y código ciudad.</td></tr>
                            <tr><td><code>latitud</code>, <code>longitud</code> (o <code>coordenadas</code>)</td><td>float / string</td><td>Coordenadas GPS (<code>coordenadas</code> acepta <code>"lat,lng"</code>).</td></tr>
                            <tr><td><code>comentario</code>, <code>observaciones_combo</code>, <code>fecha_entrega</code></td><td>string / fecha</td><td>Observaciones y fecha estimada de entrega (<code>YYYY-MM-DD</code>).</td></tr>
                            <tr><td><code>peso</code>, <code>unidad_peso</code>, <code>bultos</code>, <code>recoleccion</code></td><td>number / string / objeto</td><td>Peso, unidad (<code>kg</code>, <code>lb</code>), cantidad de bultos (&ge; 1) y datos de recolección.</td></tr>
                        </tbody>
                    </table>

                    <div class="alert alert-warning mt-2">
                        <strong data-lang="en">🔒 Protected fields for clients:</strong>
                        <strong data-lang="es">🔒 Campos protegidos para clientes:</strong>
                        <span data-lang="en"><code>productos</code>, <code>precio_*</code>, <code>id_moneda</code>, <code>es_combo</code>, <code>id_estado</code>, <code>numero_orden</code>, <code>numero_traking</code>, <code>courier_service</code>, <code>id_cliente</code>, <code>id_proveedor</code>, and <code>id_vendedor</code> return <code>403 Forbidden</code> if sent for modification.</span>
                        <span data-lang="es"><code>productos</code>, <code>precio_*</code>, <code>id_moneda</code>, <code>es_combo</code>, <code>id_estado</code>, <code>numero_orden</code>, <code>numero_traking</code>, <code>courier_service</code>, <code>id_cliente</code>, <code>id_proveedor</code> e <code>id_vendedor</code> devuelven <code>403 Forbidden</code> si el cliente intenta modificarlos.</span>
                    </div>

                    <h5 data-lang="en">Example Request (cURL)</h5>
                    <h5 data-lang="es">Ejemplo de Petición (cURL)</h5>
                    <pre class="code-block line-numbers"><code class="language-bash">curl -X POST "https://rutaexlatam.com/api/pedidos/actualizar" \
  -H "Authorization: Bearer &lt;YOUR_TOKEN&gt;" \
  -H "Content-Type: application/json" \
  -d '{
    "numero_orden": "697896",
    "nombre": "Carlos",
    "apellido": "Mendoza",
    "telefono": "88887777",
    "direccion": "Contiguo al Parque Central, casa #12",
    "zona": "Distrito I",
    "peso": 2.5,
    "unidad_peso": "kg",
    "bultos": 1
  }'</code></pre>

                    <h5 data-lang="en">Success Response <span class="status-badge status-200">200 OK</span></h5>
                    <h5 data-lang="es">Respuesta Exitosa <span class="status-badge status-200">200 OK</span></h5>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "message": "Pedido actualizado correctamente.",
    "data": {
        "id_pedido": 1245,
        "numero_orden": "697896",
        "campos_actualizados": ["destinatario", "telefono", "direccion", "zona", "peso", "unidad_peso", "bultos"],
        "pedido": { "id": 1245, "numero_orden": "697896", "destinatario": "Carlos Mendoza", "...": "..." }
    }
}</code></pre>

                    <h5 data-lang="en">Error Responses (<span class="status-badge status-403">403</span> / <span class="status-badge status-404">404</span> / <span class="status-badge status-400">422</span>)</h5>
                    <h5 data-lang="es">Respuestas de Error (<span class="status-badge status-403">403</span> / <span class="status-badge status-404">404</span> / <span class="status-badge status-400">422</span>)</h5>
                    <pre class="code-block line-numbers"><code class="language-json">// 403 - Permiso deshabilitado o campo protegido / estado terminal
{ "success": false, "message": "ERROR_PERMISOS", "data": { "detail": "Tu cuenta no tiene habilitada la edición de pedidos. Contacta al administrador." } }

// 422 - Error de validación
{ "success": false, "message": "VALIDATION_ERROR", "data": null, "fields": { "telefono": "El teléfono debe tener entre 7 y 20 caracteres." } }</code></pre>
                 </div>

                 <div class="section-container" id="pedidos-comentario">
                    <h2 class="section-title" data-lang="en">💬 Add Tracking Comment (No Status Change)</h2>
                    <h2 class="section-title" data-lang="es">💬 Agregar Comentario en Tracking (Sin Cambio de Estado)</h2>

                    <p data-lang="en">Appends a follow-up comment directly to the order's tracking timeline (<code>pedidos_historial_estados</code>) <strong>without modifying the order status</strong> and without firing status-change webhooks. Reflected immediately in <code>GET /api/pedidos/historial</code>, <code>GET /api/pedidos/estado_pedidos</code>, and internal tracking views. Requires admin role or <code>puede_editar_pedidos = 1</code>.</p>
                    <p data-lang="es">Agrega un comentario de seguimiento directamente al historial/tracking del pedido (<code>pedidos_historial_estados</code>) <strong>sin cambiar el estado actual del pedido</strong> y sin disparar webhooks de cambio de estado. Se refleja de inmediato en <code>GET /api/pedidos/historial</code>, <code>GET /api/pedidos/estado_pedidos</code> y las vistas internas de seguimiento. Requiere rol administrador o tener habilitado <code>puede_editar_pedidos = 1</code>.</p>

                    <div class="code-block">
                        <span class="badge-endpoint badge-post">POST</span> /api/pedidos/comentario
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated + Permission</span><span data-lang="es">Autenticado + Permiso</span></span>
                    </div>

                    <h4 data-lang="en">Request Body <small class="text-muted fw-normal">(application/json)</small></h4>
                    <h4 data-lang="es">Cuerpo de la Petición <small class="text-muted fw-normal">(application/json)</small></h4>

                    <table class="table table-sm table-bordered mt-2" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Req.</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>numero_orden</code> / <code>id_pedido</code></td><td>string / int</td><td>✅</td><td>Order identifier (at least one required)</td></tr>
                            <tr><td><code>comentario</code></td><td>string</td><td>✅</td><td>Follow-up comment text (1–1000 chars; optional aliases: <code>observaciones</code>, <code>motivo</code>)</td></tr>
                        </tbody>
                    </table>

                    <table class="table table-sm table-bordered mt-2" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Req.</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>numero_orden</code> / <code>id_pedido</code></td><td>string / int</td><td>✅</td><td>Identificador del pedido (enviar al menos uno)</td></tr>
                            <tr><td><code>comentario</code></td><td>string</td><td>✅</td><td>Texto del comentario para el seguimiento (1–1000 caracteres; alias opcionales: <code>observaciones</code>, <code>motivo</code>)</td></tr>
                        </tbody>
                    </table>

                    <h5 data-lang="en">Example Request (cURL &amp; JavaScript)</h5>
                    <h5 data-lang="es">Ejemplo de Petición (cURL y JavaScript)</h5>
                    <pre class="code-block line-numbers"><code class="language-bash">curl -X POST "https://rutaexlatam.com/api/pedidos/comentario" \
  -H "Authorization: Bearer &lt;YOUR_TOKEN&gt;" \
  -H "Content-Type: application/json" \
  -d '{
    "numero_orden": "697896",
    "comentario": "El destinatario confirmó disponibilidad después de las 3:00 PM"
  }'</code></pre>

                    <h5 data-lang="en">Success Response <span class="status-badge status-200">200 OK</span></h5>
                    <h5 data-lang="es">Respuesta Exitosa <span class="status-badge status-200">200 OK</span></h5>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "message": "Comentario agregado al seguimiento del pedido 697896.",
    "data": {
        "id_historial": 148201,
        "id_pedido": 1245,
        "numero_orden": "697896",
        "id_estado": 2,
        "estado": "En ruta o proceso",
        "comentario": "El destinatario confirmó disponibilidad después de las 3:00 PM",
        "realizado_por": "Nuvo Nicaragua",
        "fecha": "2026-12-03 19:15:00"
    }
}</code></pre>
                 </div>

                 <div class="section-container">
                    <h2 class="section-title" data-lang="en">Currency Management (Monedas)</h2>
                    <h2 class="section-title" data-lang="es">Gestión de Monedas</h2>

                    <p data-lang="en">Administrative endpoints to list, create, update and delete currencies.</p>
                    <p data-lang="es">Endpoints administrativos para listar, crear, actualizar y eliminar monedas.</p>

                    <div class="code-block"><span class="badge-endpoint badge-get">GET</span> /api/monedas/listar</div>
                    <div class="code-block"><span class="badge-endpoint badge-get">GET</span> /api/monedas/ver?id=1</div>
                    <div class="code-block"><span class="badge-endpoint badge-post">POST</span> /api/monedas/crear</div>
                    <div class="code-block"><span class="badge-endpoint badge-put">POST/PUT</span> /api/monedas/actualizar?id=1</div>
                    <div class="code-block"><span class="badge-endpoint badge-delete">DELETE</span> /api/monedas/eliminar?id=1</div>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">Auth:</strong>
                        <strong data-lang="es">Auth:</strong>
                        <span data-lang="en"> Requires Bearer token with permissions for currency administration.</span>
                        <span data-lang="es"> Requiere Bearer token con permisos de administración de monedas.</span>
                    </div>
                 </div>
            </div>
            </div>

            <!-- Tab: Products -->
            <div class="tab-pane fade" id="products" role="tabpanel" aria-labelledby="products-tab">
                 <div class="section-container">
                    <h2 class="section-title" data-lang="en">Product Management</h2>
                    <h2 class="section-title" data-lang="es">Gestión de Productos</h2>
                    
                    <div class="mb-4">
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/productos/listar
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                        <p data-lang="en" class="mt-2">List all available products with current stock.</p>
                        <p data-lang="es" class="mt-2">Listar todos los productos disponibles con stock actual.</p>

                        <h5 data-lang="en" class="mt-3">Query Parameters</h5>
                        <h5 data-lang="es" class="mt-3">Parámetros de Consulta</h5>
                        
                        <table class="table table-sm table-bordered mt-2" data-lang="en">
                            <thead><tr><th>Parameter</th><th>Type</th><th>Description</th></tr></thead>
                            <tbody>
                                <tr><td><code>page</code></td><td>integer</td><td>Page number (default 1)</td></tr>
                                <tr><td><code>limit</code></td><td>integer</td><td>Items per page (default 50)</td></tr>
                                <tr><td><code>id_cliente</code></td><td>integer</td><td>Filter by Creator/Client ID</td></tr>
                                <tr><td><code>categoria_id</code></td><td>integer</td><td>Filter by Category ID</td></tr>
                                 <tr><td><code>marca</code></td><td>string</td><td>Filter by Brand name (exact match)</td></tr>
                                <tr><td><code>sku</code></td><td>string</td><td>Filter by exact SKU</td></tr>
                                <tr><td><code>activo</code></td><td>boolean</td><td>Filter by active status (1/0 or true/false)</td></tr>
                            </tbody>
                        </table>
                        
                        <table class="table table-sm table-bordered mt-2" data-lang="es">
                            <thead><tr><th>Parámetro</th><th>Tipo</th><th>Descripción</th></tr></thead>
                            <tbody>
                                <tr><td><code>page</code></td><td>entero</td><td>Número de página (defecto 1)</td></tr>
                                <tr><td><code>limit</code></td><td>entero</td><td>Items por página (defecto 50)</td></tr>
                                <tr><td><code>id_cliente</code></td><td>entero</td><td>Filtrar por ID de Cliente/Creador</td></tr>
                                <tr><td><code>categoria_id</code></td><td>entero</td><td>Filtrar por ID de Categoría</td></tr>
                                <tr><td><code>marca</code></td><td>string</td><td>Filtrar por Marca (coincidencia exacta)</td></tr>
                                <tr><td><code>sku</code></td><td>string</td><td>Filtrar por SKU exacto</td></tr>
                                <tr><td><code>activo</code></td><td>boolean</td><td>Filtrar por estado activo (1/0 o true/false)</td></tr>
                            </tbody>
                        </table>

                        <h5 data-lang="en" class="mt-3">📝 Usage Examples</h5>
                        <h5 data-lang="es" class="mt-3">📝 Ejemplos de Uso</h5>

                        <pre class="code-block line-numbers"><code class="language-bash"># 1. List products created by client ID 15
GET /api/productos/listar?id_cliente=15

# 2. List only active products in category 8
GET /api/productos/listar?activo=1&categoria_id=8

# 3. Filter by brand
GET /api/productos/listar?marca=Samsung

# 4. Combined filter with pagination
GET /api/productos/listar?id_cliente=15&activo=1&page=2&limit=10</code></pre>
                    </div>

                    <div class="mb-4">
                         <div class="code-block">
                            <span class="badge-endpoint badge-post">POST</span> /api/productos/crear
                            <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                            <span class="badge bg-warning text-dark float-end me-1">👤 <span data-lang="en">Role: Client</span><span data-lang="es">Rol: Cliente</span></span>
                        </div>
                         <p data-lang="en" class="mt-2">Create a new product.</p>
                         <p data-lang="es" class="mt-2">Crear un nuevo producto.</p>
                         
                         <h5 data-lang="en" class="mt-3">Request Body</h5>
                         <h5 data-lang="es" class="mt-3">Cuerpo de la Petición</h5>
                         <table class="table table-sm table-bordered mt-2">
                             <thead>
                                 <tr>
                                     <th><span data-lang="en">Field</span><span data-lang="es">Campo</span></th>
                                     <th><span data-lang="en">Type</span><span data-lang="es">Tipo</span></th>
                                     <th><span data-lang="en">Req.</span><span data-lang="es">Req.</span></th>
                                     <th><span data-lang="en">Description</span><span data-lang="es">Descripción</span></th>
                                 </tr>
                             </thead>
                             <tbody>
                                 <tr><td><code>nombre</code></td><td>string</td><td>✅</td><td><span data-lang="en">Product name</span><span data-lang="es">Nombre del producto</span></td></tr>
                                 <tr><td><code>sku</code></td><td>string</td><td>❌</td><td><span data-lang="en">Unique identifier (SKU)</span><span data-lang="es">Identificador único (SKU)</span></td></tr>
                                 <tr><td><code>descripcion</code></td><td>string</td><td>❌</td><td><span data-lang="en">Product description</span><span data-lang="es">Descripción del producto</span></td></tr>
                                 <tr><td><code>precio_usd</code></td><td>number</td><td>❌</td><td><span data-lang="en">Price in USD</span><span data-lang="es">Precio en USD</span></td></tr>
                                 <tr><td><code>stock</code></td><td>integer</td><td>❌</td><td><span data-lang="en">Initial stock level</span><span data-lang="es">Nivel de stock inicial</span></td></tr>
                             </tbody>
                         </table>
                    </div>
                    
                    <h4 data-lang="en">Product Object Model</h4>
                    <h4 data-lang="es">Modelo de Objeto Producto</h4>
                     <pre class="code-block line-numbers"><code class="language-json">{
    "id": 1,
    "nombre": "Protein Shake",
    "sku": "PROT-SHK-001",
    "precio_usd": "45.00",
    "stock_total": 150,
    "descripcion": "High quality whey protein"
}</code></pre>
                 </div>

                 <div class="section-container">
                    <h2 class="section-title" data-lang="en">Update & Delete</h2>
                    <h2 class="section-title" data-lang="es">Actualizar y Eliminar</h2>

                    <div class="mb-4">
                        <h4 data-lang="en">Update Product</h4>
                        <h4 data-lang="es">Actualizar Producto</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-put">POST</span> /api/productos/actualizar
                            <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                            <span class="badge bg-warning text-dark float-end me-1">👤 <span data-lang="en">Role: Client</span><span data-lang="es">Rol: Cliente</span></span>
                        </div> 
                        <small class="text-muted d-block mb-2">Note: Use POST with <code>id</code> param or check PHP config for PUT support.</small>

                        <pre class="code-block line-numbers"><code class="language-json">{
    "id": 1,
    "nombre": "Protein Shake V2",
    "sku": "PROT-SHK-001-B",
    "precio_usd": 48.00,
    "descripcion": "New formula"
}</code></pre>
                    </div>

                    <div class="mb-4">
                         <h4 data-lang="en">Get Single Product</h4>
                         <h4 data-lang="es">Ver Producto Individual</h4>
                         <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/productos/ver?id=1
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                    </div>
                 </div>
            </div>

            <!-- Tab: Geo -->
            <div class="tab-pane fade" id="geo" role="tabpanel">
                
                <!-- Get All Geoinfo -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">🗺️ Get All Geographic Data</h2>
                    <h2 class="section-title" data-lang="es">🗺️ Obtener Todos los Datos Geográficos</h2>
                    
                    <p data-lang="en">Retrieve complete hierarchical geographic data (countries, departments, municipalities, neighborhoods).</p>
                    <p data-lang="es">Obtener datos geográficos jerárquicos completos (países, departamentos, municipios, barrios).</p>
                    
                    <div class="code-block">
                        <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/listar
                        <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                    </div>
                     
                    <h4 data-lang="en">Response Structure</h4>
                    <h4 data-lang="es">Estructura de Respuesta</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "data": {
        "paises": [
            { "id": 1, "nombre": "Nicaragua", "codigo_iso": "NI" }
        ],
        "departamentos": [
            { "id": 1, "nombre": "Managua", "id_pais": 1 }
        ],
        "municipios": [
            { "id": 1, "nombre": "Managua", "id_departamento": 1, "codigo_postal": "10000" }
        ],
        "barrios": [
            { "id": 1, "nombre": "Altamira", "id_municipio": 1, "codigo_postal": "10100" }
        ]
    }
}</code></pre>
                </div>

                <!-- Countries Endpoints -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">🌎 Countries (Países)</h2>
                    <h2 class="section-title" data-lang="es">🌎 Países</h2>
                    
                    <div class="mb-4">
                        <h4 data-lang="en">List All Countries</h4>
                        <h4 data-lang="es">Listar Todos los Países</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/paises
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                        
                        <pre class="code-block line-numbers mt-3"><code class="language-json">// Response
[
    {
        "id": 1,
        "nombre": "Nicaragua",
        "codigo_iso": "NI",
        "id_moneda_local": 1
    },
    {
        "id": 2,
        "nombre": "Honduras",
        "codigo_iso": "HN",
        "id_moneda_local": 2
    }
]</code></pre>
                    </div>
                    
                    <div class="mb-4">
                        <h4 data-lang="en">Get Single Country</h4>
                        <h4 data-lang="es">Obtener País Individual</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/paises?id=1
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                    </div>
                </div>

                <!-- Departments Endpoints -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">🏛️ Departments (Departamentos)</h2>
                    <h2 class="section-title" data-lang="es">🏛️ Departamentos</h2>
                    
                    <div class="mb-4">
                        <h4 data-lang="en">List All Departments</h4>
                        <h4 data-lang="es">Listar Todos los Departamentos</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/departamentos
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <h4 data-lang="en">Filter by Country</h4>
                        <h4 data-lang="es">Filtrar por País</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/departamentos<strong>?id_pais=1</strong>
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                        
                        <table class="table table-sm table-bordered mt-3" data-lang="en">
                            <thead><tr><th>Parameter</th><th>Type</th><th>Description</th></tr></thead>
                            <tbody>
                                <tr><td><code>id_pais</code></td><td>integer</td><td>Filter departments by country ID</td></tr>
                            </tbody>
                        </table>
                        
                        <table class="table table-sm table-bordered mt-3" data-lang="es">
                            <thead><tr><th>Parámetro</th><th>Tipo</th><th>Descripción</th></tr></thead>
                            <tbody>
                                <tr><td><code>id_pais</code></td><td>entero</td><td>Filtrar departamentos por ID de país</td></tr>
                            </tbody>
                        </table>
                        
                        <pre class="code-block line-numbers mt-3"><code class="language-json">// Response
[
    {
        "id": 1,
        "nombre": "Managua",
        "id_pais": 1
    },
    {
        "id": 2,
        "nombre": "Granada",
        "id_pais": 1
    }
]</code></pre>
                    </div>
                </div>

                <!-- Municipalities Endpoints -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">🏘️ Municipalities (Municipios)</h2>
                    <h2 class="section-title" data-lang="es">🏘️ Municipios</h2>
                    
                    <div class="mb-4">
                        <h4 data-lang="en">List All Municipalities</h4>
                        <h4 data-lang="es">Listar Todos los Municipios</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/municipios
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <h4 data-lang="en">Filter by Department</h4>
                        <h4 data-lang="es">Filtrar por Departamento</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/municipios<strong>?id_departamento=1</strong>
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                        
                        <table class="table table-sm table-bordered mt-3" data-lang="en">
                            <thead><tr><th>Parameter</th><th>Type</th><th>Description</th></tr></thead>
                            <tbody>
                                <tr><td><code>id_departamento</code></td><td>integer</td><td>Filter municipalities by department ID</td></tr>
                            </tbody>
                        </table>
                        
                        <table class="table table-sm table-bordered mt-3" data-lang="es">
                            <thead><tr><th>Parámetro</th><th>Tipo</th><th>Descripción</th></tr></thead>
                            <tbody>
                                <tr><td><code>id_departamento</code></td><td>entero</td><td>Filtrar municipios por ID de departamento</td></tr>
                            </tbody>
                        </table>
                        
                        <pre class="code-block line-numbers mt-3"><code class="language-json">// Response
[
    {
        "id": 1,
        "nombre": "Managua",
        "id_departamento": 1,
        "codigo_postal": "10000"
    },
    {
        "id": 2,
        "nombre": "Tipitapa",
        "id_departamento": 1,
        "codigo_postal": "11000"
    }
]</code></pre>
                    </div>
                </div>

                <!-- Neighborhoods Endpoints -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">🏠 Neighborhoods (Barrios)</h2>
                    <h2 class="section-title" data-lang="es">🏠 Barrios</h2>
                    
                    <div class="mb-4">
                        <h4 data-lang="en">List All Neighborhoods</h4>
                        <h4 data-lang="es">Listar Todos los Barrios</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/barrios
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <h4 data-lang="en">Filter by Municipality</h4>
                        <h4 data-lang="es">Filtrar por Municipio</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/barrios<strong>?id_municipio=1</strong>
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                        
                        <table class="table table-sm table-bordered mt-3" data-lang="en">
                            <thead><tr><th>Parameter</th><th>Type</th><th>Description</th></tr></thead>
                            <tbody>
                                <tr><td><code>id_municipio</code></td><td>integer</td><td>Filter neighborhoods by municipality ID</td></tr>
                            </tbody>
                        </table>
                        
                        <table class="table table-sm table-bordered mt-3" data-lang="es">
                            <thead><tr><th>Parámetro</th><th>Tipo</th><th>Descripción</th></tr></thead>
                            <tbody>
                                <tr><td><code>id_municipio</code></td><td>entero</td><td>Filtrar barrios por ID de municipio</td></tr>
                            </tbody>
                        </table>
                        
                        <pre class="code-block line-numbers mt-3"><code class="language-json">// Response
[
    {
        "id": 1,
        "nombre": "Altamira",
        "id_municipio": 1,
        "codigo_postal": "10100"
    },
    {
        "id": 2,
        "nombre": "Bolonia",
    }\n]\</code></pre>
                    </div>
                </div>
                
                <!-- Postal Codes Endpoints -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">📮 Postal Codes (Códigos Postales)</h2>
                    <h2 class="section-title" data-lang="es">📮 Códigos Postales</h2>
                    
                    <p data-lang="en">Resolve postal codes to geographic locations or find postal codes by zone.</p>
                    <p data-lang="es">Resolver códigos postales a ubicaciones geográficas o buscar códigos postales por zona.</p>
                    
                    <div class="mb-5">
                        <h4 data-lang="en">Resolve Postal Code</h4>
                        <h4 data-lang="es">Resolver Código Postal</h4>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/codigos_postales?action=resolve&cp=<strong>&lt;cp&gt;</strong>[&amp;id_pais=<strong>&lt;id&gt;</strong>]
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                        
                        <table class="table table-sm table-bordered mt-3">
                            <thead><tr><th><span data-lang="en">Parameter</span><span data-lang="es">Parámetro</span></th><th><span data-lang="en">Type</span><span data-lang="es">Tipo</span></th><th><span data-lang="en">Req.</span><span data-lang="es">Req.</span></th><th><span data-lang="en">Description</span><span data-lang="es">Descripción</span></th></tr></thead>
                            <tbody>
                                <tr><td><code>cp</code></td><td>string</td><td>✅</td><td><span data-lang="en">Postal code to search</span><span data-lang="es">Código postal a buscar</span></td></tr>
                                <tr><td><code>id_pais</code></td><td>integer</td><td>❌</td><td><span data-lang="en">Filter by specific country ID</span><span data-lang="es">Filtrar por ID de país específico</span></td></tr>
                            </tbody>
                        </table>
                        
                        <pre class="code-block line-numbers mt-3"><code class="language-json">// Response Example (Single Match/Specific)
{
    "ok": true,
    "data": {
        "normalized_cp": "08001",
        "matches": [
            {
                "id_codigo_postal": 542,
                "id_pais": 1,
                "pais": "España",
                "codigo_postal": "08001",
                "id_departamento": 8,
                "departamento": "Barcelona",
                "id_municipio": 12,
                "municipio": "Barcelona",
                "id_barrio": null,
                "barrio": null,
                "partial": false
            }
        ]
    }
}</code></pre>
                    </div>

                    <div class="mb-4">
                        <h4 data-lang="en">Find by Zone</h4>
                        <h4 data-lang="es">Buscar por Zona</h4>
                        <p data-lang="en">Get the postal code for a specific neighborhood.</p>
                        <p data-lang="es">Obtener el código postal para un barrio específico.</p>
                        <div class="code-block">
                            <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/codigos_postales?action=find_by_zone&id_pais=<strong>&lt;id&gt;</strong>&id_barrio=<strong>&lt;id&gt;</strong>
                            <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                        </div>
                    </div>
                </div>

                <!-- Search Endpoint -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">🔍 Unified Search</h2>
                    <h2 class="section-title" data-lang="es">🔍 Búsqueda Unificada</h2>
                    
                    <p data-lang="en">Search across all geographic entities (países, departamentos, municipios, barrios) with autocomplete/typeahead functionality.</p>
                    <p data-lang="es">Buscar en todas las entidades geográficas (países, departamentos, municipios, barrios) con funcionalidad de autocomplete/typeahead.</p>
                    
                    <div class="code-block">
                        <span class="badge-endpoint badge-get">GET</span> /api/geoinfo/buscar?q=<strong>&lt;query&gt;</strong>
                        <span class="badge bg-success float-end">🔓 <span data-lang="en">Public</span><span data-lang="es">Público</span></span>
                    </div>
                    
                    <h4 data-lang="en">Query Parameters</h4>
                    <h4 data-lang="es">Parámetros de Consulta</h4>
                    
                    <table class="table table-sm table-bordered" data-lang="en">
                        <thead><tr><th>Parameter</th><th>Type</th><th>Required</th><th>Description</th></tr></thead>
                        <tbody>
                            <tr><td><code>q</code></td><td>string</td><td>✅ Yes</td><td>Search query (min 2 chars)</td></tr>
                            <tr><td><code>tipo</code></td><td>string</td><td>❌ No</td><td>Filter by type: <code>pais</code>, <code>departamento</code>, <code>municipio</code>, <code>barrio</code></td></tr>
                            <tr><td><code>pais_id</code></td><td>integer</td><td>❌ No</td><td>Filter results within country</td></tr>
                            <tr><td><code>departamento_id</code></td><td>integer</td><td>❌ No</td><td>Filter results within department</td></tr>
                            <tr><td><code>municipio_id</code></td><td>integer</td><td>❌ No</td><td>Filter results within municipality</td></tr>
                        </tbody>
                    </table>
                    
                    <table class="table table-sm table-bordered" data-lang="es">
                        <thead><tr><th>Parámetro</th><th>Tipo</th><th>Requerido</th><th>Descripción</th></tr></thead>
                        <tbody>
                            <tr><td><code>q</code></td><td>string</td><td>✅ Sí</td><td>Consulta de búsqueda (mín 2 caracteres)</td></tr>
                            <tr><td><code>tipo</code></td><td>string</td><td>❌ No</td><td>Filtrar por tipo: <code>pais</code>, <code>departamento</code>, <code>municipio</code>, <code>barrio</code></td></tr>
                            <tr><td><code>pais_id</code></td><td>entero</td><td>❌ No</td><td>Filtrar resultados dentro de país</td></tr>
                            <tr><td><code>departamento_id</code></td><td>entero</td><td>❌ No</td><td>Filtrar resultados dentro de departamento</td></tr>
                            <tr><td><code>municipio_id</code></td><td>entero</td><td>❌ No</td><td>Filtrar resultados dentro de municipio</td></tr>
                        </tbody>
                    </table>
                    
                    
                    <h4 data-lang="en">Example Requests</h4>
                    <h4 data-lang="es">Ejemplos de Peticiones</h4>
                    
                    <pre class="code-block line-numbers"><code class="language-bash"># 1. Basic search (all types)
GET /api/geoinfo/buscar?q=Guatemala

# 2. Search only countries
GET /api/geoinfo/buscar?q=Guat&tipo=pais

# 3. Search municipalities containing "San"
GET /api/geoinfo/buscar?q=San&tipo=municipio

# 4. Search within specific country (Nicaragua = 1)
GET /api/geoinfo/buscar?q=San&tipo=municipio&pais_id=1

# 5. Search neighborhoods in specific municipality
GET /api/geoinfo/buscar?q=Alta&tipo=barrio&municipio_id=1

# 6. Autocomplete for cascading dropdown
GET /api/geoinfo/buscar?q=Mana&tipo=departamento&pais_id=1</code></pre>

                    <h4 class="mt-4" data-lang="en">Practical Use Cases</h4>
                    <h4 class="mt-4" data-lang="es">Casos de Uso Prácticos</h4>
                    
                    <div class="alert alert-secondary">
                        <strong data-lang="en">🎯 Use Case 1: Country Autocomplete</strong>
                        <strong data-lang="es">🎯 Caso de Uso 1: Autocomplete de País</strong>
                        <pre class="mt-2 mb-0"><code class="language-javascript">// User types "Gua"
fetch('/api/geoinfo/buscar?q=Gua&tipo=pais')
  .then(r => r.json())
  .then(data => {
    // Shows: Guatemala, Guinea, etc.
    populateCountryDropdown(data.data);
  });</code></pre>
                    </div>

                    <div class="alert alert-secondary mt-2">
                        <strong data-lang="en">🎯 Use Case 2: Cascading Location Selector</strong>
                        <strong data-lang="es">🎯 Caso de Uso 2: Selector de Ubicación en Cascada</strong>
                        <pre class="mt-2 mb-0"><code class="language-javascript">// Step 1: User selects country
const selectedCountryId = 6; // Guatemala

// Step 2: Search departments in that country
fetch(`/api/geoinfo/buscar?q=${userInput}&tipo=departamento&pais_id=${selectedCountryId}`)
  .then(r => r.json())
  .then(data => populateDepartmentDropdown(data.data));

// Step 3: Search municipalities in selected department
const selectedDepartmentId = 80;
fetch(`/api/geoinfo/buscar?q=${userInput}&tipo=municipio&departamento_id=${selectedDepartmentId}`)
  .then(r => r.json())
  .then(data => populateMunicipalityDropdown(data.data));</code></pre>
                    </div>

                    <div class="alert alert-secondary mt-2">
                        <strong data-lang="en">🎯 Use Case 3: Quick Global Search</strong>
                        <strong data-lang="es">🎯 Caso de Uso 3: Búsqueda Global Rápida</strong>
                        <pre class="mt-2 mb-0"><code class="language-javascript">// Search everywhere, get prioritized results
fetch('/api/geoinfo/buscar?q=Managua')
  .then(r => r.json())
  .then(data => {
    // Returns:
    // 1. Departamento "Managua" (priority 3)
    // 2. Municipio "Managua" (priority 5)
    displayResults(data.data);
  });</code></pre>
                    </div>
                    
                    <h4 data-lang="en">Example Response</h4>
                    <h4 data-lang="es">Ejemplo de Respuesta</h4>
                    
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "data": [
        {
            "id": 6,
            "tipo": "pais",
            "nombre": "Guatemala",
            "codigo_iso": "GUAT",
            "codigo_postal": null,
            "id_pais": null,
            "pais": null,
            "id_departamento": null,
            "departamento": null,
            "id_municipio": null,
            "municipio": null
        },
        {
            "id": 80,
            "tipo": "departamento",
            "nombre": "Guatemala",
            "codigo_iso": null,
            "codigo_postal": null,
            "id_pais": 6,
            "pais": "Guatemala",
            "id_departamento": null,
            "departamento": null,
            "id_municipio": null,
            "municipio": null
        },
        {
            "id": 1278,
            "tipo": "municipio",
            "nombre": "Antigua Guatemala",
            "codigo_iso": null,
            "codigo_postal": "3001",
            "id_pais": 6,
            "pais": "Guatemala",
            "id_departamento": 89,
            "departamento": "Sacatepequez",
            "id_municipio": null,
            "municipio": null
        },
        {
            "id": 7747,
            "tipo": "barrio",
            "nombre": "Antigua Guatemala",
            "codigo_iso": null,
            "codigo_postal": "3001",
            "id_pais": 6,
            "pais": "Guatemala",
            "id_departamento": 89,
            "departamento": "Sacatepequez",
            "id_municipio": 1278,
            "municipio": "Antigua Guatemala"
        }
    ],
    "query": "Guatemala",
    "filters": []
}</code></pre>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">💡 Key Features</strong>
                        <strong data-lang="es">💡 Características Clave</strong>
                        <ul class="mb-0 mt-2" data-lang="en">
                            <li><strong>Priority Ordering:</strong> Countries first, then departments, municipalities, and neighborhoods</li>
                            <li><strong>Postal Codes:</strong> Neighborhoods inherit postal code from parent municipality if not set</li>
                            <li><strong>Hierarchical Data:</strong> Includes parent entity names for complete context</li>
                            <li><strong>Performance:</strong> Limited to 20 results, perfect for autocomplete/typeahead</li>
                        </ul>
                        <ul class="mb-0 mt-2" data-lang="es">
                            <li><strong>Orden por Prioridad:</strong> Países primero, luego departamentos, municipios y barrios</li>
                            <li><strong>Códigos Postales:</strong> Barrios heredan código postal del municipio si no tienen</li>
                            <li><strong>Datos Jerárquicos:</strong> Incluye nombres de entidades padre para contexto completo</li>
                            <li><strong>Rendimiento:</strong> Limitado a 20 resultados, perfecto para autocomplete/typeahead</li>
                        </ul>
                    </div>
                </div>
                
                <!-- Usage Example
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">💡 Cascading Dropdown Example</h2>
                    <h2 class="section-title" data-lang="es">💡 Ejemplo de Dropdown en Cascada</h2>
                    
                    <p data-lang="en">Common pattern for building dependent geographic selectors:</p>
                    <p data-lang="es">Patrón común para construir selectores geográficos dependientes:</p>
                    
                    <pre class="code-block line-numbers"><code class="language-javascript">// 1. Load all countries on page load
fetch('/api/geoinfo/paises')
    .then(r => r.json())
    .then(data => populateCountries(data));

// 2. When user selects country, load departments
countrySelect.addEventListener('change', (e) => {
    const paisId = e.target.value;
    fetch(`/api/geoinfo/departamentos?id_pais=${paisId}`)
        .then(r => r.json())
        .then(data => populateDepartments(data));
});

// 3. When user selects department, load municipalities
departmentSelect.addEventListener('change', (e) => {
    const deptoId = e.target.value;
    fetch(`/api/geoinfo/municipios?id_departamento=${deptoId}`)
        .then(r => r.json())
        .then(data => populateMunicipalities(data));
});

// 4. When user selects municipality, load neighborhoods
municipalitySelect.addEventListener('change', (e) => {
    const munId = e.target.value;
    fetch(`/api/geoinfo/barrios?id_municipio=${munId}`)
        .then(r => r.json())
        .then(data => populateNeighborhoods(data));
});</code></pre>
                </div>-->
            </div> 


            <!-- Tab: Client App -->
            <div class="tab-pane fade" id="mensajeria" role="tabpanel" aria-labelledby="mensajeria-tab">
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Messenger Application API</h2>
                    <h2 class="section-title" data-lang="es">API App de Mensajería</h2>
                    
                        <p data-lang="en">Specialized endpoints for the delivery provider app.</p>
                        <p data-lang="es">Endpoints especializados para la app de los proveedores de mensajería (logística).</p>
                    
                        <!-- Messenger Orders -->
                        <div class="mb-5">
                            <h4 data-lang="en">Assigned Orders</h4>
                            <h4 data-lang="es">Mis Asignaciones</h4>
                            <p data-lang="en">Get list of orders assigned to the authenticated provider.</p>
                            <p data-lang="es">Obtener lista de pedidos asignados al proveedor autenticado.</p>
    
                            <div class="code-block">
                                <span class="badge-endpoint badge-get">GET</span> /api/mensajeria/pedidos?page=1&limit=20
                                <span class="badge bg-info text-dark float-end">👤 <span data-lang="en">Role: Messenger</span><span data-lang="es">Rol: Mensajería</span></span>
                            </div>

                         <table class="table table-sm table-bordered mt-2">
                             <thead><tr><th>Field / Campo</th><th>Req.</th><th>Type</th><th>Description</th></tr></thead>
                             <tbody>
                                 <tr><td><code>page</code></td><td>No</td><td>integer</td><td>
                                    <span data-lang="en">Page number (default: 1).</span>
                                    <span data-lang="es">Número de página (por defecto: 1).</span>
                                 </td></tr>
                                 <tr><td><code>limit</code></td><td>No</td><td>integer</td><td>
                                    <span data-lang="en">Items per page (default: 20, max: 100).</span>
                                    <span data-lang="es">Items por página (por defecto: 20, máx: 100).</span>
                                 </td></tr>
                                 <tr><td><code>estado</code></td><td>No</td><td>integer</td><td>
                                    <span data-lang="en">Filter by status ID.</span>
                                    <span data-lang="es">Filtrar por ID de estado.</span>
                                 </td></tr>
                             </tbody>
                        </table>

                        <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "data": [
        {
            "ID_Pedido": 100,
            "Numero_Orden": "ORD-2025-001",
            "Estado": "En ruta",
            "Cliente": "Juan Pérez"
        }
    ],
    "pagination": {
        "total": 45,
        "page": 1,
        "limit": 20,
        "total_pages": 3
    }
}</code></pre>
                    </div>

                        <!-- Messenger Status Update -->
                        <div class="mb-4">
                            <h4 data-lang="en">Change Order Status</h4>
                            <h4 data-lang="es">Cambiar Estado de Pedido</h4>
                            <p data-lang="en">Allows providers and clients to update delivery progress states. Permission rules apply based on role.</p>
                            <p data-lang="es">Permite a proveedores y clientes actualizar los estados de progreso de entrega. Se aplican reglas de permiso según el rol.</p>

                            <div class="alert alert-warning mt-2">
                                <i class="fas fa-lock"></i>
                                <strong data-lang="en">🔒 Role-based restrictions:</strong>
                                <strong data-lang="es">🔒 Restricciones por rol:</strong>
                                <ul class="mb-0 mt-1" data-lang="en">
                                    <li><strong>Client (rol=4):</strong> Allowed target states: <code>Reprogramado (4)</code>, <code>Rechazado (9)</code>, and <code>Cancelado (17)</code>. Cannot set status to <code>Entregado (3)</code> or <code>Devuelto (7)</code>, nor modify orders already in those terminal states.</li>
                                    <li><strong>Messenger/Provider (rol=5):</strong> Full access — can use any valid state including <code>3</code> and <code>7</code>.</li>
                                    <li><strong>Admin:</strong> No restrictions.</li>
                                </ul>
                                <ul class="mb-0 mt-1" data-lang="es">
                                    <li><strong>Cliente (rol=4):</strong> Puede cambiar pedidos a <code>Reprogramado (4)</code>, <code>Rechazado (9)</code> o <code>Cancelado (17)</code>. No puede usar <code>Entregado (3)</code> ni <code>Devuelto (7)</code> como destino, ni modificar pedidos que ya estén en esos estados terminales.</li>
                                    <li><strong>Mensajería/Proveedor (rol=5):</strong> Acceso completo — puede usar cualquier estado válido incluyendo <code>3</code> y <code>7</code>.</li>
                                    <li><strong>Admin:</strong> Sin restricciones.</li>
                                </ul>
                            </div>
    
                            <div class="code-block">
                                <span class="badge-endpoint badge-post">POST</span> /api/mensajeria/cambiar_estado
                                <span class="badge bg-info text-dark float-end">👤 <span data-lang="en">Role: Client / Messenger</span><span data-lang="es">Rol: Cliente / Mensajería</span></span>
                            </div>
                        
                         <table class="table table-sm table-bordered mt-2">
                             <thead><tr><th>Field / Campo</th><th>Req.</th><th>Allowed Values / Valores Permitidos</th><th>Description</th></tr></thead>
                             <tbody>
                                 <tr><td><code>id_pedido</code></td><td>Cond.</td><td>integer (ID)</td><td>
                                    <span data-lang="en">Internal Order ID (alias: <code>id</code>). <strong>Required</strong> if <code>numero_orden</code> not provided.</span>
                                    <span data-lang="es">ID interno del pedido (alias: <code>id</code>). <strong>Requerido</strong> si no se envía <code>numero_orden</code>.</span>
                                 </td></tr>
                                 <tr><td><code>numero_orden</code></td><td>Cond.</td><td>string</td><td>
                                    <span data-lang="en">External Order Number. <strong>Required</strong> if <code>id_pedido</code> not provided.</span>
                                    <span data-lang="es">Número de orden externo. <strong>Requerido</strong> si no se envía <code>id_pedido</code>.</span>
                                 </td></tr>
                                 <tr><td><code>estado</code></td><td>Yes</td><td>integer</td><td>
                                    <span data-lang="en">Target Status ID (alias: <code>id_estado</code>). Clients: <code>4</code> (Rescheduled), <code>9</code> (Rejected), <code>17</code> (Cancelled). Messengers: any valid status.</span>
                                    <span data-lang="es">ID del estado destino (alias: <code>id_estado</code>). Clientes: <code>4</code> (Reprogramado), <code>9</code> (Rechazado), <code>17</code> (Cancelado). Mensajería: cualquier estado válido.</span>
                                 </td></tr>
                                 <tr><td><code>motivo</code></td><td>Cond.</td><td>string</td><td>
                                    <span data-lang="en">Reason / notes (alias: <code>observaciones</code>). <strong>Mandatory</strong> if status=7; optional for Cancel (17) and others.</span>
                                    <span data-lang="es">Motivo / observaciones. <strong>Obligatorio</strong> si estado=7; opcional para Cancelado (17) y otros estados.</span>
                                 </td></tr>
                             </tbody>
                        </table>

                        <div class="row">
                            <div class="col-md-4">
                                <h5 data-lang="en">Cancel Order (Client / Admin)</h5>
                                <h5 data-lang="es">Anular Pedido (Cliente / Admin)</h5>
                                <pre class="code-block line-numbers"><code class="language-json">{
    "numero_orden": "EXT-88002",
    "estado": 17,
    "motivo": "Anulado por el cliente"
}</code></pre>
                            </div>
                            <div class="col-md-4">
                                <h5 data-lang="en">Reschedule (By ID or Order Num)</h5>
                                <h5 data-lang="es">Reprogramar (ID o Núm. Orden)</h5>
                                <pre class="code-block line-numbers"><code class="language-json">{
    "id_pedido": 150,
    "estado": 4,
    "motivo": "Reprogramar"
}</code></pre>
                            </div>
                            <div class="col-md-4">
                                <h5 data-lang="en">Return (Messenger — Mandatory Motive)</h5>
                                <h5 data-lang="es">Devolución (Mensajería — Motivo Oblig.)</h5>
                                <pre class="code-block line-numbers"><code class="language-json">{
    "numero_orden": "EXT-88002",
    "estado": 7,
    "motivo": "Dirección incorrecta"
}</code></pre>
                            </div>
                        </div>

                        <h5 data-lang="en">Error Response (Forbidden transition)</h5>
                        <h5 data-lang="es">Respuesta de Error (Transición prohibida)</h5>
                        <pre class="code-block line-numbers"><code class="language-json">{
    "success": false,
    "message": "No se puede cambiar el estado de un pedido que ya ha sido entregado."
}</code></pre>
                    </div>
                </div>
            </div>

            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- Tab: Historial de Estados                                    -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <div class="tab-pane fade" id="historial" role="tabpanel">

                <!-- Descripción general -->
                <!-- Descripción general -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Order Status History</h2>
                    <h2 class="section-title" data-lang="es">Historial de Cambios de Estado</h2>

                    <p data-lang="en">This endpoint allows you to query the full audit trail of status changes for any order. Each record shows the previous state, the new state, the comment left at the time of the change, and who performed it.</p>
                    <p data-lang="es">Este endpoint permite consultar el historial completo de cambios de estado de los pedidos. Cada registro muestra el estado anterior, el estado nuevo, el comentario del cambio y quién lo realizó.</p>

                    <div class="d-flex gap-2 flex-wrap mb-3">
                        <a href="#historial-transiciones" class="btn btn-sm btn-outline-primary active">
                            <span>🔍 <strong>GET /api/pedidos/historial</strong> (<span data-lang="en">Audit Trail</span><span data-lang="es">Historial de Cambios</span>)</span>
                        </a>
                        <a href="#historial-estado-actual" class="btn btn-sm btn-outline-secondary">
                            <span>📦 <strong>GET /api/pedidos/estado_pedidos</strong> (<span data-lang="en">Current Status & Delta Tracking</span><span data-lang="es">Estado Actual y Tracking Delta</span>)</span>
                        </a>
                    </div>

                    <div class="code-block" id="historial-transiciones">
                        <span class="badge-endpoint badge-get">GET</span> /api/pedidos/historial
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                    </div>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">💡 Tip:</strong>
                        <strong data-lang="es">💡 Tip:</strong>
                        <span data-lang="en"> All filters are optional and can be combined freely. Without filters, all history is returned paginated.</span>
                        <span data-lang="es"> Todos los filtros son opcionales y combinables libremente. Sin filtros, se devuelve todo el historial paginado.</span>
                    </div>
                </div>

                <!-- Parámetros -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Query Parameters</h2>
                    <h2 class="section-title" data-lang="es">Parámetros de Consulta</h2>

                    <!-- EN table -->
                    <div class="table-responsive" data-lang="en">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr>
                                    <th>Parameter</th>
                                    <th>Type</th>
                                    <th>Default</th>
                                    <th>Description</th>
                                    <th>Example</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>—</td><td>Filter by order number</td><td><code>100045</code></td></tr>
                                <tr><td><code>id_pedido</code></td><td>integer</td><td>—</td><td>Filter by internal order ID</td><td><code>45</code></td></tr>
                                <tr><td><code>id_estado_anterior</code></td><td>integer</td><td>—</td><td>Filter by exact previous state ID</td><td><code>1</code></td></tr>
                                <tr><td><code>id_estado_nuevo</code></td><td>integer</td><td>—</td><td>Filter by exact new state ID</td><td><code>3</code></td></tr>
                                <tr><td><code>id_estados</code></td><td>string</td><td>—</td><td>Comma-separated state IDs — matches previous <strong>OR</strong> new state</td><td><code>1,2,3</code></td></tr>
                                <tr><td><code>fecha_desde</code></td><td>date</td><td>—</td><td>Start date of the change (Y-m-d)</td><td><code>2026-03-01</code></td></tr>
                                <tr><td><code>fecha_hasta</code></td><td>date</td><td>—</td><td>End date of the change (Y-m-d)</td><td><code>2026-03-31</code></td></tr>
                                <tr><td><code>fecha_actualizacion_desde</code></td><td>datetime/date</td><td>—</td><td>Filter status changes on/after timestamp (alias: <code>fecha_actualizacion</code>)</td><td><code>2026-09-20 14:00:00</code></td></tr>
                                <tr><td><code>fecha_actualizacion_hasta</code></td><td>datetime/date</td><td>—</td><td>Filter status changes on/before timestamp</td><td><code>2026-09-21 23:59:59</code></td></tr>
                                <tr><td><code>id_usuario</code></td><td>integer</td><td>—</td><td>Filter by user who made the change</td><td><code>7</code></td></tr>
                                <tr><td><code>page</code></td><td>integer</td><td>1</td><td>Page number</td><td><code>2</code></td></tr>
                                <tr><td><code>limit</code></td><td>integer</td><td>20</td><td>Records per page (max 100)</td><td><code>50</code></td></tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- ES table -->
                    <div class="table-responsive" data-lang="es">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr>
                                    <th>Parámetro</th>
                                    <th>Tipo</th>
                                    <th>Defecto</th>
                                    <th>Descripción</th>
                                    <th>Ejemplo</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>—</td><td>Filtrar por número de orden</td><td><code>100045</code></td></tr>
                                <tr><td><code>id_pedido</code></td><td>entero</td><td>—</td><td>Filtrar por ID interno del pedido</td><td><code>45</code></td></tr>
                                <tr><td><code>id_estado_anterior</code></td><td>entero</td><td>—</td><td>Filtrar por ID exacto del estado anterior</td><td><code>1</code></td></tr>
                                <tr><td><code>id_estado_nuevo</code></td><td>entero</td><td>—</td><td>Filtrar por ID exacto del estado nuevo</td><td><code>3</code></td></tr>
                                <tr><td><code>id_estados</code></td><td>string</td><td>—</td><td>IDs de estados separados por coma — coincide con anterior <strong>O</strong> nuevo</td><td><code>1,2,3</code></td></tr>
                                <tr><td><code>fecha_desde</code></td><td>fecha</td><td>—</td><td>Fecha inicio del cambio (Y-m-d)</td><td><code>2026-03-01</code></td></tr>
                                <tr><td><code>fecha_hasta</code></td><td>fecha</td><td>—</td><td>Fecha fin del cambio (Y-m-d)</td><td><code>2026-03-31</code></td></tr>
                                <tr><td><code>fecha_actualizacion_desde</code></td><td>fecha/hora</td><td>—</td><td>Filtrar cambios a partir de fecha/hora (alias: <code>fecha_actualizacion</code>)</td><td><code>2026-09-20 14:00:00</code></td></tr>
                                <tr><td><code>fecha_actualizacion_hasta</code></td><td>fecha/hora</td><td>—</td><td>Filtrar cambios hasta fecha/hora</td><td><code>2026-09-21 23:59:59</code></td></tr>
                                <tr><td><code>id_usuario</code></td><td>entero</td><td>—</td><td>Filtrar por usuario que realizó el cambio</td><td><code>7</code></td></tr>
                                <tr><td><code>page</code></td><td>entero</td><td>1</td><td>Número de página</td><td><code>2</code></td></tr>
                                <tr><td><code>limit</code></td><td>entero</td><td>20</td><td>Registros por página (máx 100)</td><td><code>50</code></td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Ejemplos de uso -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Usage Examples</h2>
                    <h2 class="section-title" data-lang="es">Ejemplos de Uso</h2>

                    <h4 data-lang="en">1. Full history (paginated)</h4>
                    <h4 data-lang="es">1. Historial completo (paginado)</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/historial
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h4 data-lang="en">2. History for a specific order</h4>
                    <h4 data-lang="es">2. Historial de un pedido específico</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/historial?numero_orden=100045
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h4 data-lang="en">3. Changes to "Delivered" state in March 2026</h4>
                    <h4 data-lang="es">3. Cambios a estado "Entregado" en marzo 2026</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/historial?id_estado_nuevo=3&amp;fecha_desde=2026-03-01&amp;fecha_hasta=2026-03-31
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h4 data-lang="en">4. Orders that passed through states 1, 2 or 7</h4>
                    <h4 data-lang="es">4. Pedidos que pasaron por los estados 1, 2 o 7</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/historial?id_estados=1,2,7&amp;page=1&amp;limit=50
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h4 data-lang="en">5. Full cURL example</h4>
                    <h4 data-lang="es">5. Ejemplo completo con cURL</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">curl -X GET "http://localhost/paqueteriacz/api/pedidos/historial?numero_orden=100045&amp;page=1&amp;limit=20" \
  -H "Authorization: Bearer eyJ0eXAiOiJKV1QiLC..." \
  -H "Content-Type: application/json"</code></pre>

                    <h4 data-lang="en">6. JavaScript (fetch)</h4>
                    <h4 data-lang="es">6. JavaScript (fetch)</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">const params = new URLSearchParams({
  numero_orden: '100045',
  page: 1,
  limit: 20
});

const res = await fetch(`/api/pedidos/historial?${params}`, {
  headers: { 'Authorization': 'Bearer ' + token }
});
const json = await res.json();
console.log(json.data);       // array de cambios
console.log(json.pagination); // metadatos de paginación</code></pre>

                    <h4 data-lang="en">7. PHP (cURL)</h4>
                    <h4 data-lang="es">7. PHP (cURL)</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL            => 'http://localhost/paqueteriacz/api/pedidos/historial?numero_orden=100045',
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token]
]);
$response = json_decode(curl_exec($ch), true);
curl_close($ch);

foreach ($response['data'] as $cambio) {
    echo $cambio['fecha_cambio'] . ': '
       . $cambio['estado_anterior'] . ' → '
       . $cambio['estado_nuevo'] . PHP_EOL;
}</code></pre>
                </div>

                <!-- Estructura de Respuesta -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Response Structure</h2>
                    <h2 class="section-title" data-lang="es">Estructura de Respuesta</h2>

                    <h4 data-lang="en">Success <span class="status-badge status-200">200 OK</span></h4>
                    <h4 data-lang="es">Éxito <span class="status-badge status-200">200 OK</span></h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "message": "Se encontraron 42 registros en el historial.",
    "data": [
        {
            "id": 12,
            "id_pedido": 45,
            "numero_orden": "100045",
            "id_estado_anterior": 1,
            "estado_anterior": "En bodega",
            "id_estado_nuevo": 2,
            "estado_nuevo": "En ruta o proceso",
            "comentario": "Recogido por mensajero",
            "id_usuario": 7,
            "realizado_por": "Juan Pérez",
            "fecha_cambio": "2026-03-04 09:30:00"
        },
        {
            "id": 11,
            "id_pedido": 45,
            "numero_orden": "100045",
            "id_estado_anterior": null,
            "estado_anterior": null,
            "id_estado_nuevo": 1,
            "estado_nuevo": "En bodega",
            "comentario": null,
            "id_usuario": 3,
            "realizado_por": "María García",
            "fecha_cambio": "2026-03-03 14:00:00"
        }
    ],
    "pagination": {
        "total": 42,
        "per_page": 20,
        "current_page": 1,
        "total_pages": 3,
        "has_next": true,
        "has_prev": false
    }
}</code></pre>

                    <h4 class="mt-4" data-lang="en">Response Fields</h4>
                    <h4 class="mt-4" data-lang="es">Campos de la Respuesta</h4>

                    <!-- EN fields table -->
                    <div class="table-responsive" data-lang="en">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr><th>Field</th><th>Type</th><th>Description</th></tr>
                            </thead>
                            <tbody>
                                <tr><td><code>id</code></td><td>integer</td><td>Unique ID of the history record</td></tr>
                                <tr><td><code>id_pedido</code></td><td>integer</td><td>Internal order ID</td></tr>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>Order number (client reference)</td></tr>
                                <tr><td><code>id_estado_anterior</code></td><td>integer|null</td><td>Previous state ID (null if this was the first transition)</td></tr>
                                <tr><td><code>estado_anterior</code></td><td>string|null</td><td>Previous state name</td></tr>
                                <tr><td><code>id_estado_nuevo</code></td><td>integer</td><td>New state ID after the change</td></tr>
                                <tr><td><code>estado_nuevo</code></td><td>string</td><td>New state name</td></tr>
                                <tr><td><code>comentario</code></td><td>string|null</td><td>Observation or comment recorded at the time of the change</td></tr>
                                <tr><td><code>id_usuario</code></td><td>integer</td><td>ID of the user who made the change</td></tr>
                                <tr><td><code>realizado_por</code></td><td>string</td><td>Full name of the user who made the change</td></tr>
                                <tr><td><code>fecha_cambio</code></td><td>datetime</td><td>Date and time of the state change</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- ES fields table -->
                    <div class="table-responsive" data-lang="es">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr><th>Campo</th><th>Tipo</th><th>Descripción</th></tr>
                            </thead>
                            <tbody>
                                <tr><td><code>id</code></td><td>entero</td><td>ID único del registro de historial</td></tr>
                                <tr><td><code>id_pedido</code></td><td>entero</td><td>ID interno del pedido</td></tr>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>Número de orden (referencia del cliente)</td></tr>
                                <tr><td><code>id_estado_anterior</code></td><td>entero|null</td><td>ID del estado anterior (null si es la primera transición)</td></tr>
                                <tr><td><code>estado_anterior</code></td><td>string|null</td><td>Nombre del estado anterior</td></tr>
                                <tr><td><code>id_estado_nuevo</code></td><td>entero</td><td>ID del estado nuevo después del cambio</td></tr>
                                <tr><td><code>estado_nuevo</code></td><td>string</td><td>Nombre del estado nuevo</td></tr>
                                <tr><td><code>comentario</code></td><td>string|null</td><td>Observación o comentario registrado al momento del cambio</td></tr>
                                <tr><td><code>id_usuario</code></td><td>entero</td><td>ID del usuario que realizó el cambio</td></tr>
                                <tr><td><code>realizado_por</code></td><td>string</td><td>Nombre completo del usuario que realizó el cambio</td></tr>
                                <tr><td><code>fecha_cambio</code></td><td>datetime</td><td>Fecha y hora del cambio de estado</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Error responses -->
                    <h4 class="mt-4" data-lang="en">Error Responses</h4>
                    <h4 class="mt-4" data-lang="es">Respuestas de Error</h4>
                    <pre class="code-block line-numbers"><code class="language-json">// 401 - No token
{
    "success": false,
    "message": "Token de autorización requerido.",
    "data": null
}

// 400 - Bad date format
{
    "success": false,
    "message": "Formato de fecha_desde inválido. Use Y-m-d (ej: 2026-03-01).",
    "data": null
}</code></pre>
                </div>

                <!-- Referencia de estados -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">State ID Reference</h2>
                    <h2 class="section-title" data-lang="es">Referencia de IDs de Estado</h2>

                    <p data-lang="en">Use these IDs in <code>id_estado_anterior</code>, <code>id_estado_nuevo</code> or <code>id_estados</code> filter parameters.</p>
                    <p data-lang="es">Usa estos IDs en los parámetros de filtro <code>id_estado_anterior</code>, <code>id_estado_nuevo</code> o <code>id_estados</code>.</p>

                    <div class="table-responsive">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th><span data-lang="en">State Name</span><span data-lang="es">Nombre del Estado</span></th>
                                    <th><span data-lang="en">Category</span><span data-lang="es">Categoría</span></th>
                                    <th><span data-lang="en">Description</span><span data-lang="es">Descripción</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td><code>1</code></td>
                                    <td>En bodega</td>
                                    <td><span class="badge" style="background:#6c757d"><span data-lang="en">Initial</span><span data-lang="es">Inicial</span></span></td>
                                    <td><span data-lang="en">Order received and stored at warehouse</span><span data-lang="es">Pedido recibido y almacenado en bodega</span></td>
                                </tr>
                                <tr>
                                    <td><code>2</code></td>
                                    <td>En ruta o proceso</td>
                                    <td><span class="badge" style="background:#3b82f6"><span data-lang="en">In Transit</span><span data-lang="es">En tránsito</span></span></td>
                                    <td><span data-lang="en">Order is out for delivery</span><span data-lang="es">Pedido en camino al destinatario</span></td>
                                </tr>
                                <tr>
                                    <td><code>3</code></td>
                                    <td>Entregado</td>
                                    <td><span class="badge" style="background:#10b981"><span data-lang="en">Completed</span><span data-lang="es">Completado</span></span></td>
                                    <td><span data-lang="en">Order successfully delivered to recipient</span><span data-lang="es">Pedido entregado exitosamente al destinatario</span></td>
                                </tr>
                                <tr>
                                    <td><code>4</code></td>
                                    <td>Reprogramado</td>
                                    <td><span class="badge" style="background:#f59e0b"><span data-lang="en">Rescheduled</span><span data-lang="es">Reprogramado</span></span></td>
                                    <td><span data-lang="en">Delivery rescheduled for another day/time</span><span data-lang="es">Entrega reprogramada para otra fecha/hora</span></td>
                                </tr>
                                <tr>
                                    <td><code>5</code></td>
                                    <td>Domicilio cerrado</td>
                                    <td><span class="badge" style="background:#ef4444"><span data-lang="en">Issue</span><span data-lang="es">Incidencia</span></span></td>
                                    <td><span data-lang="en">Delivery failed: location was closed</span><span data-lang="es">Falló la entrega: el domicilio estaba cerrado</span></td>
                                </tr>
                                <tr>
                                    <td><code>6</code></td>
                                    <td>No hay quien reciba</td>
                                    <td><span class="badge" style="background:#ef4444"><span data-lang="en">Issue</span><span data-lang="es">Incidencia</span></span></td>
                                    <td><span data-lang="en">Delivery failed: no one available to receive</span><span data-lang="es">Falló la entrega: nadie disponible para recibir</span></td>
                                </tr>
                                <tr>
                                    <td><code>7</code></td>
                                    <td>Devuelto</td>
                                    <td><span class="badge" style="background:#dc2626"><span data-lang="en">Returned</span><span data-lang="es">Devuelto</span></span></td>
                                    <td><span data-lang="en">Order returned to warehouse</span><span data-lang="es">Pedido devuelto a bodega</span></td>
                                </tr>
                                <tr>
                                    <td><code>8</code></td>
                                    <td>Domicilio no encontrado</td>
                                    <td><span class="badge" style="background:#ef4444"><span data-lang="en">Issue</span><span data-lang="es">Incidencia</span></span></td>
                                    <td><span data-lang="en">Address could not be located</span><span data-lang="es">La dirección no pudo ser ubicada</span></td>
                                </tr>
                                <tr>
                                    <td><code>9</code></td>
                                    <td>Rechazado</td>
                                    <td><span class="badge" style="background:#7c3aed"><span data-lang="en">Rejected</span><span data-lang="es">Rechazado</span></span></td>
                                    <td><span data-lang="en">Customer refused to receive the order</span><span data-lang="es">El cliente rechazó recibir el pedido</span></td>
                                </tr>
                                <tr>
                                    <td><code>10</code></td>
                                    <td>No puede pagar recaudo</td>
                                    <td><span class="badge" style="background:#ef4444"><span data-lang="en">Issue</span><span data-lang="es">Incidencia</span></span></td>
                                    <td><span data-lang="en">Customer unable to pay cash on delivery</span><span data-lang="es">Cliente no pudo pagar el recaudo al recibir</span></td>
                                </tr>
                                <tr>
                                    <td><code>11</code></td>
                                    <td>Pendiente recolección</td>
                                    <td><span class="badge" style="background:#3b82f6"><span data-lang="en">In Transit</span><span data-lang="es">En tránsito</span></span></td>
                                    <td><span data-lang="en">Waiting for messenger pick up</span><span data-lang="es">Esperando recolección por mensajería</span></td>
                                </tr>
                                <tr>
                                    <td><code>12</code></td>
                                    <td>Recolectado por mensajería</td>
                                    <td><span class="badge" style="background:#3b82f6"><span data-lang="en">In Transit</span><span data-lang="es">En tránsito</span></span></td>
                                    <td><span data-lang="en">Picked up by the messenger service</span><span data-lang="es">Recolectado por el servicio de mensajería</span></td>
                                </tr>
                                <tr>
                                    <td><code>13</code></td>
                                    <td>Traslado a punto</td>
                                    <td><span class="badge" style="background:#3b82f6"><span data-lang="en">In Transit</span><span data-lang="es">En tránsito</span></span></td>
                                    <td><span data-lang="en">Being moved to distribution point</span><span data-lang="es">En traslado hacia punto de distribución</span></td>
                                </tr>
                                <tr>
                                    <td><code>14</code></td>
                                    <td>Entregado-liquidado</td>
                                    <td><span class="badge" style="background:#059669"><span data-lang="en">Settled</span><span data-lang="es">Liquidado</span></span></td>
                                    <td><span data-lang="en">Order delivered and payment settled</span><span data-lang="es">Pedido entregado y pago liquidado</span></td>
                                </tr>
                                <tr>
                                    <td><code>15</code></td>
                                    <td>Devuelto a bodega</td>
                                    <td><span class="badge" style="background:#dc2626"><span data-lang="en">Returned</span><span data-lang="es">Devuelto</span></span></td>
                                    <td><span data-lang="en">Final return: delivered back to main warehouse</span><span data-lang="es">Devolución final: entregado de vuelta en bodega</span></td>
                                </tr>
                                <tr>
                                    <td><code>16</code></td>
                                    <td>Incidencia</td>
                                    <td><span class="badge" style="background:#ef4444"><span data-lang="en">Issue</span><span data-lang="es">Incidencia</span></span></td>
                                    <td><span data-lang="en">General delivery issue</span><span data-lang="es">Incidencia general en la entrega</span></td>
                                </tr>
                                <tr>
                                    <td><code>17</code></td>
                                    <td>Cancelado</td>
                                    <td><span class="badge" style="background:#1f2937"><span data-lang="en">Cancelled</span><span data-lang="es">Cancelado</span></span></td>
                                    <td><span data-lang="en">Order cancelled</span><span data-lang="es">Pedido cancelado</span></td>
                                </tr>
                                <tr>
                                    <td><code>18</code></td>
                                    <td>Correo</td>
                                    <td><span class="badge" style="background:#3b82f6"><span data-lang="en">In Transit</span><span data-lang="es">En tránsito</span></span></td>
                                    <td><span data-lang="en">Order dispatched via postal mail, delivery pending confirmation</span><span data-lang="es">Pedido despachado por correo postal, entrega pendiente de confirmación</span></td>
                                </tr>
                                <tr>
                                    <td><code>19</code></td>
                                    <td>Disponible para retirar en Agencia</td>
                                    <td><span class="badge" style="background:#f59e0b"><span data-lang="en">Pending Pickup</span><span data-lang="es">Pendiente retiro</span></span></td>
                                    <td><span data-lang="en">Package could not be delivered to address; available for pickup at agency branch</span><span data-lang="es">El paquete no pudo entregarse en domicilio; disponible para retiro en agencia</span></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="alert alert-warning mt-3">
                        <strong data-lang="en">⚠️ Note:</strong>
                        <strong data-lang="es">⚠️ Nota:</strong>
                        <span data-lang="en"> The list of states above may grow over time. Use <code>GET /api/pedidos/estados</code> to always retrieve the current, up-to-date list from the database.</span>
                        <span data-lang="es"> La lista de estados puede crecer con el tiempo. Usa <code>GET /api/pedidos/estados</code> para obtener siempre la lista actualizada desde la base de datos.</span>
                    </div>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">🔧 How history records are created:</strong>
                        <strong data-lang="es">🔧 Cómo se generan los registros del historial:</strong>
                        <ul class="mb-0 mt-2" data-lang="en">
                            <li>Each state change is recorded automatically by a <strong>database trigger</strong> (<code>AFTER UPDATE</code> on <code>pedidos</code>).</li>
                            <li>When an operator adds a comment/observation during a state change (e.g. from the Logistics dashboard), the PHP layer updates the <code>observaciones</code> column of the latest history record for that order.</li>
                            <li>This two-step approach prevents duplicate entries — the trigger owns the INSERT, PHP only annotates it.</li>
                        </ul>
                        <ul class="mb-0 mt-2" data-lang="es">
                            <li>Cada cambio de estado es registrado automáticamente por un <strong>trigger de base de datos</strong> (<code>AFTER UPDATE</code> sobre la tabla <code>pedidos</code>).</li>
                            <li>Cuando un operador incluye un comentario/observación durante el cambio de estado (por ejemplo desde el panel de Logística), la capa PHP actualiza la columna <code>observaciones</code> del último registro de historial de ese pedido.</li>
                            <li>Este enfoque en dos pasos evita entradas duplicadas: el trigger es dueño del INSERT, PHP solo lo anota.</li>
                        </ul>
                    </div>
                </div>

                <!-- Estado de jobs logísticos -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">⚙️ Logistics Job Status</h2>
                    <h2 class="section-title" data-lang="es">⚙️ Estado de Jobs Logísticos</h2>

                    <p data-lang="en">Returns processing jobs related to logistics automation (validation, guide generation, tracking updates) for one or many orders.</p>
                    <p data-lang="es">Devuelve los trabajos de procesamiento relacionados con automatización logística (validación, guía, tracking) para uno o varios pedidos.</p>

                    <div class="code-block">
                        <span class="badge-endpoint badge-get">GET</span> /api/pedidos/status
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                    </div>

                    <h4 class="mt-4" data-lang="en">Modes</h4>
                    <h4 class="mt-4" data-lang="es">Modos</h4>
                    <ul data-lang="en">
                        <li><code>?numero_orden=87416381</code> Single order</li>
                        <li><code>?numeros_orden=87416381,87416382</code> Batch (max 50)</li>
                        <li>No params: provider dashboard summary</li>
                    </ul>
                    <ul data-lang="es">
                        <li><code>?numero_orden=87416381</code> Pedido único</li>
                        <li><code>?numeros_orden=87416381,87416382</code> Lote (máx 50)</li>
                        <li>Sin parámetros: resumen de dashboard del proveedor</li>
                    </ul>

                    <h4 class="mt-4" data-lang="en">Single Response <span class="status-badge status-200">200 OK</span></h4>
                    <h4 class="mt-4" data-lang="es">Respuesta Single <span class="status-badge status-200">200 OK</span></h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
  "success": true,
  "message": "Estado trabajos pedido",
  "data": {
    "numero_orden": "87416381",
    "has_jobs": true,
    "jobs": [
      {
        "job_type": "validar_direccion",
        "status": "completed",
        "attempts": 1,
        "updated_at": "2026-04-08 14:20:00",
        "error": null
      }
    ],
    "observacion_estado": "Estado cambiado automáticamente",
    "fecha_observacion_estado": "2026-04-07 16:15:00",
    "observacion_por": "Proveedor RutaEX Pulox CR"
  }
}</code></pre>

                    <h4 class="mt-4" data-lang="en">Batch Response <span class="status-badge status-200">200 OK</span></h4>
                    <h4 class="mt-4" data-lang="es">Respuesta Batch <span class="status-badge status-200">200 OK</span></h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
  "success": true,
  "message": "Resultados batch",
  "data": {
    "results": [
      {
        "numero_orden": "87416381",
        "found": true,
        "jobs": [],
        "observacion_estado": null,
        "fecha_observacion_estado": null,
        "observacion_por": null
      }
    ]
  }
}</code></pre>
                </div>

                <!-- Estado actual de pedidos -->
                <div class="section-container" id="historial-estado-actual">
                    <h2 class="section-title" data-lang="en">📦 Current Order Status</h2>
                    <h2 class="section-title" data-lang="es">📦 Estado Actual de Pedidos</h2>

                    <p data-lang="en">Returns the <strong>current state</strong> of each order directly from the <code>pedidos</code> table. Unlike <code>/historial</code> (which shows state changes), this endpoint shows every order with its present status — including orders that have never had a recorded state change.</p>
                    <p data-lang="es">Devuelve el <strong>estado actual</strong> de cada pedido directamente desde la tabla <code>pedidos</code>. A diferencia de <code>/historial</code> (que muestra cambios de estado), este endpoint muestra todos los pedidos con su estado vigente — incluyendo pedidos que nunca tuvieron un cambio de estado registrado.</p>

                    <div class="code-block">
                        <span class="badge-endpoint badge-get">GET</span> /api/pedidos/estado_pedidos
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                    </div>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">💡 When to use this vs /historial:</strong>
                        <strong data-lang="es">💡 ¿Cuándo usar este vs /historial?</strong>
                        <ul class="mb-0 mt-2" data-lang="en">
                            <li>Use <code>/estado_pedidos</code> to know <strong>where an order is right now</strong>.</li>
                            <li>Use <code>/historial</code> to see <strong>how it got there</strong> (the full audit trail of transitions).</li>
                        </ul>
                        <ul class="mb-0 mt-2" data-lang="es">
                            <li>Usa <code>/estado_pedidos</code> para saber <strong>dónde está un pedido ahora mismo</strong>.</li>
                            <li>Usa <code>/historial</code> para ver <strong>cómo llegó ahí</strong> (trazabilidad completa de transiciones).</li>
                        </ul>
                    </div>

                    <!-- Parámetros -->
                    <h4 class="mt-4" data-lang="en">Query Parameters</h4>
                    <h4 class="mt-4" data-lang="es">Parámetros de Consulta</h4>

                    <div class="table-responsive" data-lang="en">
                        <table class="table table-bordered table-sm">
                            <thead><tr><th>Parameter</th><th>Type</th><th>Default</th><th>Description</th><th>Example</th></tr></thead>
                            <tbody>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>—</td><td>Exact order number</td><td><code>81154737</code></td></tr>
                                <tr><td><code>id_estado</code></td><td>integer</td><td>—</td><td>Filter by current state ID</td><td><code>1</code></td></tr>
                                <tr><td><code>id_cliente</code></td><td>integer</td><td>—</td><td>Filter by client ID</td><td><code>5</code></td></tr>
                                <tr><td><code>id_proveedor</code></td><td>integer</td><td>—</td><td>Filter by provider/messenger ID</td><td><code>3</code></td></tr>
                                <tr><td><code>fecha_desde</code></td><td>date</td><td>—</td><td>Order entry date start (Y-m-d)</td><td><code>2026-03-01</code></td></tr>
                                <tr><td><code>fecha_hasta</code></td><td>date</td><td>—</td><td>Order entry date end (Y-m-d)</td><td><code>2026-03-31</code></td></tr>
                                <tr><td><code>fecha_actualizacion_desde</code></td><td>datetime/date</td><td>—</td><td>Delta tracking: orders updated on/after timestamp (alias: <code>fecha_actualizacion</code>)</td><td><code>2026-09-20 14:00:00</code></td></tr>
                                <tr><td><code>fecha_actualizacion_hasta</code></td><td>datetime/date</td><td>—</td><td>Delta tracking: orders updated on/before timestamp</td><td><code>2026-09-21 23:59:59</code></td></tr>
                                <tr><td><code>page</code></td><td>integer</td><td>1</td><td>Page number</td><td><code>2</code></td></tr>
                                <tr><td><code>limit</code></td><td>integer</td><td>20</td><td>Records per page (max 100)</td><td><code>50</code></td></tr>
                            </tbody>
                        </table>
                    </div>

                    <div class="table-responsive" data-lang="es">
                        <table class="table table-bordered table-sm">
                            <thead><tr><th>Parámetro</th><th>Tipo</th><th>Defecto</th><th>Descripción</th><th>Ejemplo</th></tr></thead>
                            <tbody>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>—</td><td>Número de orden exacto</td><td><code>81154737</code></td></tr>
                                <tr><td><code>id_estado</code></td><td>entero</td><td>—</td><td>Filtrar por ID de estado actual</td><td><code>1</code></td></tr>
                                <tr><td><code>id_cliente</code></td><td>entero</td><td>—</td><td>Filtrar por ID de cliente</td><td><code>5</code></td></tr>
                                <tr><td><code>id_proveedor</code></td><td>entero</td><td>—</td><td>Filtrar por ID de proveedor/mensajero</td><td><code>3</code></td></tr>
                                <tr><td><code>fecha_desde</code></td><td>fecha</td><td>—</td><td>Fecha ingreso desde (Y-m-d)</td><td><code>2026-03-01</code></td></tr>
                                <tr><td><code>fecha_hasta</code></td><td>fecha</td><td>—</td><td>Fecha ingreso hasta (Y-m-d)</td><td><code>2026-03-31</code></td></tr>
                                <tr><td><code>fecha_actualizacion_desde</code></td><td>fecha/hora</td><td>—</td><td>Tracking delta: pedidos actualizados a partir de fecha/hora (alias: <code>fecha_actualizacion</code>)</td><td><code>2026-09-20 14:00:00</code></td></tr>
                                <tr><td><code>fecha_actualizacion_hasta</code></td><td>fecha/hora</td><td>—</td><td>Tracking delta: pedidos actualizados hasta fecha/hora</td><td><code>2026-09-21 23:59:59</code></td></tr>
                                <tr><td><code>page</code></td><td>entero</td><td>1</td><td>Número de página</td><td><code>2</code></td></tr>
                                <tr><td><code>limit</code></td><td>entero</td><td>20</td><td>Registros por página (máx 100)</td><td><code>50</code></td></tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Ejemplos -->
                    <h4 class="mt-4" data-lang="en">Usage Examples</h4>
                    <h4 class="mt-4" data-lang="es">Ejemplos de Uso</h4>

                    <h5 data-lang="en">1. All orders (paginated)</h5>
                    <h5 data-lang="es">1. Todos los pedidos (paginado)</h5>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/estado_pedidos
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h5 data-lang="en">2. Specific order</h5>
                    <h5 data-lang="es">2. Pedido específico</h5>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/estado_pedidos?numero_orden=81154737
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h5 data-lang="en">3. Delta tracking (incremental updates)</h5>
                    <h5 data-lang="es">3. Tracking delta (actualizaciones incrementales)</h5>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/estado_pedidos?fecha_actualizacion_desde=2026-09-20+14:00:00
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h5 data-lang="en">4. Orders by entry date range</h5>
                    <h5 data-lang="es">4. Pedidos por rango de fecha de ingreso</h5>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/estado_pedidos?fecha_desde=2026-03-01&amp;fecha_hasta=2026-03-20
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <!-- Respuesta -->
                    <h4 class="mt-4" data-lang="en">Response <span class="status-badge status-200">200 OK</span></h4>
                    <h4 class="mt-4" data-lang="es">Respuesta <span class="status-badge status-200">200 OK</span></h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "message": "Se encontraron 3 pedidos.",
    "data": [
        {
            "id": 45,
            "numero_orden": "81154737",
            "destinatario": "Juan Pérez",
            "id_estado": 1,
            "estado_actual": "En bodega",
            "observacion_estado": "Estado cambiado automáticamente",
            "fecha_observacion_estado": "2026-03-10 09:10:00",
            "observacion_por": "Proveedor RutaEX Pulox CR",
            "fecha_ingreso": "2026-03-10 09:00:00",
            "fecha_actualizacion": "2026-03-10 09:00:00"
        },
        {
            "id": 46,
            "numero_orden": "81154738",
            "destinatario": "María López",
            "id_estado": 3,
            "estado_actual": "Entregado",
            "observacion_estado": null,
            "fecha_observacion_estado": null,
            "observacion_por": null,
            "fecha_ingreso": "2026-03-11 10:30:00",
            "fecha_actualizacion": "2026-03-12 14:20:00"
        }
    ],
    "pagination": {
        "total": 3,
        "per_page": 20,
        "current_page": 1,
        "total_pages": 1,
        "has_next": false,
        "has_prev": false
    }
}</code></pre>

                    <!-- Campos -->
                    <h4 class="mt-4" data-lang="en">Response Fields</h4>
                    <h4 class="mt-4" data-lang="es">Campos de la Respuesta</h4>
                    <div class="table-responsive" data-lang="en">
                        <table class="table table-bordered table-sm">
                            <thead><tr><th>Field</th><th>Type</th><th>Description</th></tr></thead>
                            <tbody>
                                <tr><td><code>id</code></td><td>integer</td><td>Internal order ID</td></tr>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>Order number (client reference)</td></tr>
                                <tr><td><code>destinatario</code></td><td>string</td><td>Recipient name</td></tr>
                                <tr><td><code>id_estado</code></td><td>integer</td><td>Current state ID</td></tr>
                                <tr><td><code>estado_actual</code></td><td>string</td><td>Current state name</td></tr>
                                <tr><td><code>observacion_estado</code></td><td>string/null</td><td>Latest observation/comment for the order status</td></tr>
                                <tr><td><code>fecha_observacion_estado</code></td><td>datetime/null</td><td>Timestamp of the latest observation</td></tr>
                                <tr><td><code>observacion_por</code></td><td>string/null</td><td>User/provider who registered the latest observation</td></tr>
                                <tr><td><code>fecha_ingreso</code></td><td>datetime</td><td>Date the order was registered</td></tr>
                                <tr><td><code>fecha_actualizacion</code></td><td>datetime</td><td>Date of last update</td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="table-responsive" data-lang="es">
                        <table class="table table-bordered table-sm">
                            <thead><tr><th>Campo</th><th>Tipo</th><th>Descripción</th></tr></thead>
                            <tbody>
                                <tr><td><code>id</code></td><td>entero</td><td>ID interno del pedido</td></tr>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>Número de orden (referencia del cliente)</td></tr>
                                <tr><td><code>destinatario</code></td><td>string</td><td>Nombre del destinatario</td></tr>
                                <tr><td><code>id_estado</code></td><td>entero</td><td>ID del estado actual</td></tr>
                                <tr><td><code>estado_actual</code></td><td>string</td><td>Nombre del estado actual</td></tr>
                                <tr><td><code>observacion_estado</code></td><td>string/null</td><td>Última observación/comentario del estado</td></tr>
                                <tr><td><code>fecha_observacion_estado</code></td><td>datetime/null</td><td>Fecha/hora de la última observación</td></tr>
                                <tr><td><code>observacion_por</code></td><td>string/null</td><td>Usuario/proveedor que registró la observación</td></tr>
                                <tr><td><code>fecha_ingreso</code></td><td>datetime</td><td>Fecha en que se registró el pedido</td></tr>
                                <tr><td><code>fecha_actualizacion</code></td><td>datetime</td><td>Fecha de la última actualización</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
            <!-- /Tab: Historial de Estados -->

            <!-- Tab: Webhooks -->
            <div class="tab-pane fade" id="webhooks" role="tabpanel">
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">🔗 Forwarding Provider Status Webhook</h2>
                    <h2 class="section-title" data-lang="es">🔗 Webhook de Estados (Forwarding)</h2>

                    <p data-lang="en">Endpoint designed to receive real-time order status updates from Forwarding Providers.</p>
                    <p data-lang="es">Endpoint diseñado para recibir actualizaciones de estado de pedidos en tiempo real desde Proveedores de Forwarding.</p>

                    <div class="code-block">
                        <span class="badge-endpoint badge-post">POST</span> /api/forwarding/webhook_estados.php
                        <span class="badge bg-warning text-dark float-end">🔒 <span data-lang="en">Bearer Token Required</span><span data-lang="es">Requiere Bearer Token</span></span>
                    </div>

                    <h4 class="mt-4" data-lang="en">Headers</h4>
                    <h4 class="mt-4" data-lang="es">Headers</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">Authorization: Bearer &lt;webhook_secret&gt;
Content-Type: application/json</code></pre>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">💡 Authentication:</strong>
                        <strong data-lang="es">💡 Autenticación:</strong>
                        <span data-lang="en"> The <code>webhook_secret</code> must match the token configured in the corresponding <strong>Provider</strong> settings within the Forwarding module.</span>
                        <span data-lang="es"> El <code>webhook_secret</code> debe coincidir con el token configurado en los ajustes del <strong>Proveedor</strong> correspondiente dentro del módulo de Forwarding.</span>
                    </div>

                    <h4 class="mt-4" data-lang="en">Expected JSON Payload</h4>
                    <h4 class="mt-4" data-lang="es">JSON Esperado</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
  "customersId": 54,
  "auditUser": "rutaexmex.api",
  "state": "Reprogramado",
  "substate": "Nuevo Intento",
  "dateToReceive": "2026-05-04",
  "notes": "Entrega programada para mañana.",
  "ordersNumbers": [
    { "orderNumber": "123987123456" },
    { "orderNumber": "414141" }
  ]
}</code></pre>

                    <h4 class="mt-4" data-lang="en">Field Mapping</h4>
                    <h4 class="mt-4" data-lang="es">Mapeo de Campos</h4>
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm" data-lang="en">
                            <thead><tr><th>Provider Field</th><th>Description</th></tr></thead>
                            <tbody>
                                <tr><td><code>state</code> &amp; <code>substate</code></td><td>Mapped to internal states (e.g. Reprogramado, Cancelado).</td></tr>
                                <tr><td><code>dateToReceive</code></td><td>Updates order delivery date (Required if state is Reprogramado). Format: YYYY-MM-DD.</td></tr>
                                <tr><td><code>notes</code> &amp; <code>auditUser</code></td><td>Appended to the order's status history log.</td></tr>
                                <tr><td><code>ordersNumbers</code></td><td>List of order numbers to apply the status update to.</td></tr>
                            </tbody>
                        </table>
                        <table class="table table-bordered table-sm" data-lang="es">
                            <thead><tr><th>Campo del Proveedor</th><th>Descripción</th></tr></thead>
                            <tbody>
                                <tr><td><code>state</code> y <code>substate</code></td><td>Mapeado a estados internos (Ej. Reprogramado, Cancelado).</td></tr>
                                <tr><td><code>dateToReceive</code></td><td>Actualiza la fecha de entrega (Obligatorio si el estado es Reprogramado). Formato: YYYY-MM-DD.</td></tr>
                                <tr><td><code>notes</code> y <code>auditUser</code></td><td>Se añade al historial de estados del pedido.</td></tr>
                                <tr><td><code>ordersNumbers</code></td><td>Lista de números de orden a los que aplicar la actualización.</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <h4 class="mt-4" data-lang="en">Response <span class="status-badge status-200">200 OK</span></h4>
                    <h4 class="mt-4" data-lang="es">Respuesta <span class="status-badge status-200">200 OK</span></h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
  "success": true,
  "processed": 1,
  "failed": 1,
  "results": [
    { "orderNumber": "123987123456", "updated": true },
    { "orderNumber": "414141", "updated": false, "error": "Orden no encontrada en el sistema." }
  ]
}</code></pre>
                </div>

                <!-- ══════════════════════════════════════════════════════
                     POST /api/forwarding/webhook_dovexpress.php
                     ══════════════════════════════════════════════════════ -->
                <div class="section-container mt-4">
                    <h2 class="section-title" data-lang="en">📦 DovExpress Costa Rica Status &amp; POD Webhook</h2>
                    <h2 class="section-title" data-lang="es">📦 Webhook de Estados y POD — DovExpress Costa Rica</h2>

                    <p data-lang="en">Dedicated endpoint to receive real-time tracking status updates and Proof of Delivery (POD photos/signatures) pushed by <strong>DovExpress Costa Rica</strong>.</p>
                    <p data-lang="es">Endpoint dedicado para recibir en tiempo real actualizaciones de estado y Pruebas de Entrega (POD fotos/firmas) enviadas por <strong>DovExpress Costa Rica</strong>.</p>

                    <div class="code-block">
                        <span class="badge-endpoint badge-post">POST</span> /api/forwarding/webhook_dovexpress.php
                        <span class="badge bg-warning text-dark float-end">🔒 <span data-lang="en">api-key Header Required</span><span data-lang="es">Requiere Header api-key</span></span>
                    </div>

                    <h4 class="mt-4" data-lang="en">Headers</h4>
                    <h4 class="mt-4" data-lang="es">Headers</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">api-key: &lt;DOVEXPRESS_API_KEY&gt;
Content-Type: application/json</code></pre>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">💡 Authentication &amp; Registration:</strong>
                        <strong data-lang="es">💡 Autenticación y Registro:</strong>
                        <span data-lang="en"> Validated in constant time against the active <code>dovexpress</code> provider's <code>api_key</code> (deprecated <code>Authorization: Basic</code> is ignored; HTTPS is enforced in production). Register this URL in DovExpress via <code>PUT /api/webhook</code> or the <strong>Webhook Self-Service</strong> panel inside <em>Forwarding → Providers</em>. Must return HTTP <code>200</code> within 15s (DovExpress does not retry failed deliveries; use <code>cli/dovexpress_sync.php</code> as polling fallback).</span>
                        <span data-lang="es"> Se valida en tiempo constante contra el <code>api_key</code> del proveedor <code>dovexpress</code> activo (el header deprecado <code>Authorization: Basic</code> se ignora; en producción exige HTTPS). Registra esta URL en DovExpress mediante <code>PUT /api/webhook</code> o el panel <strong>Webhook Self-Service</strong> en <em>Forwarding → Proveedores</em>. Responde estrictamente HTTP <code>200</code> (&lt;15 s, ya que DovExpress no reintenta fallos; usa <code>cli/dovexpress_sync.php</code> como respaldo por polling).</span>
                    </div>

                    <h4 class="mt-4" data-lang="en">Expected JSON Payload</h4>
                    <h4 class="mt-4" data-lang="es">JSON Esperado</h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
  "data": {
    "id": "8c8e2d10-1234-4abc-9def-001122334455",
    "code": "DOV_300145",
    "reference_id": "PM-CR-2026-0001",
    "currentStatus": {
      "code": 5015,
      "statusName": "Delivered",
      "statusNameEs": "Entregado",
      "createdAt": "2026-08-20T18:30:45.000Z",
      "pod": [
        { "type": "photo", "url": "https://dovexpress.s3.amazonaws.com/uploads/photos/pod1.jpg" },
        { "type": "signature", "url": "https://dovexpress.s3.amazonaws.com/uploads/signatures/sig1.png" }
      ]
    },
    "statuses": []
  }
}</code></pre>

                    <h4 class="mt-4" data-lang="en">Field Mapping</h4>
                    <h4 class="mt-4" data-lang="es">Mapeo de Campos</h4>
                    <div class="table-responsive">
                        <table class="table table-bordered table-sm" data-lang="en">
                            <thead><tr><th>DovExpress Field</th><th>Description</th></tr></thead>
                            <tbody>
                                <tr><td><code>data.code</code> / <code>data.reference_id</code></td><td>Resolves the internal order via <code>forwarding_guias</code>, <code>pedidos.numero_traking</code>, or <code>pedidos.numero_orden</code>.</td></tr>
                                <tr><td><code>data.currentStatus.code</code></td><td>Numeric DOV status code (<code>5001</code>–<code>5047</code>) mapped via <code>forwarding_status_mapping</code>; final states (<code>3</code> Delivered, <code>7</code> Returned) are protected from regressions.</td></tr>
                                <tr><td><code>data.currentStatus.createdAt</code></td><td>UTC ISO-8601 timestamp converted to <code>America/Costa_Rica</code> (UTC-6) and deduplicated in <code>forwarding_webhook_events</code>.</td></tr>
                                <tr><td><code>data.currentStatus.pod[]</code></td><td>Supports multiple <code>photo</code> and <code>signature</code> attachments with optional local replication to <code>cache/pods/dovexpress/</code>.</td></tr>
                                <tr><td><code>data: null</code></td><td>Handled gracefully as HTTP <code>200 OK</code> no-op when the guide no longer exists between event emission and delivery.</td></tr>
                            </tbody>
                        </table>
                        <table class="table table-bordered table-sm" data-lang="es">
                            <thead><tr><th>Campo DovExpress</th><th>Descripción</th></tr></thead>
                            <tbody>
                                <tr><td><code>data.code</code> / <code>data.reference_id</code></td><td>Localiza el pedido interno mediante <code>forwarding_guias</code>, <code>pedidos.numero_traking</code> o <code>pedidos.numero_orden</code>.</td></tr>
                                <tr><td><code>data.currentStatus.code</code></td><td>Código DOV numérico (<code>5001</code>–<code>5047</code>) homologado vía <code>forwarding_status_mapping</code>; protege estados finales (<code>3</code> Entregado, <code>7</code> Devuelto).</td></tr>
                                <tr><td><code>data.currentStatus.createdAt</code></td><td>Fecha UTC ISO-8601 convertida a horario <code>America/Costa_Rica</code> (UTC-6) y deduplicada en <code>forwarding_webhook_events</code>.</td></tr>
                                <tr><td><code>data.currentStatus.pod[]</code></td><td>Soporta múltiples archivos <code>photo</code> y <code>signature</code> con réplica local opcional en <code>cache/pods/dovexpress/</code>.</td></tr>
                                <tr><td><code>data: null</code></td><td>Se responde HTTP <code>200 OK</code> (no-op) cuando la guía dejó de existir antes de la entrega del webhook.</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <h4 class="mt-4" data-lang="en">Response <span class="status-badge status-200">200 OK</span></h4>
                    <h4 class="mt-4" data-lang="es">Respuesta <span class="status-badge status-200">200 OK</span></h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
  "success": true,
  "http_code": 200,
  "found": true,
  "id_pedido": 1284,
  "code": "DOV_300145",
  "events_recorded": 1,
  "status_updated": true,
  "notified": true,
  "latest_code": "5015",
  "new_state_id": 3,
  "new_state_name": "Entregado"
}</code></pre>
                </div>
            </div>
            <!-- /Tab: Webhooks -->

            <!-- ═══════════════════════════════════════════════════════════ -->
            <!-- Tab: Reprogramaciones                                       -->
            <!-- ═══════════════════════════════════════════════════════════ -->
            <div class="tab-pane fade" id="reprogramaciones" role="tabpanel">

                <!-- ══════════════════════════════════════════════════════
                     POST /api/pedidos/reprogramar  (PRIMERO)
                     ══════════════════════════════════════════════════════ -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">📅 Reschedule an Order</h2>
                    <h2 class="section-title" data-lang="es">📅 Reprogramar un Pedido</h2>

                    <p data-lang="en">Changes the order status to the indicated state (ID 4 = <strong>Rescheduled</strong> by default), updates the delivery date, optionally reassigns the client, and records the reason in the status history. The operation is atomic — all changes happen inside a single transaction.</p>
                    <p data-lang="es">Cambia el estado del pedido al estado indicado (ID 4 = <strong>Reprogramado</strong> por defecto), actualiza la fecha de entrega, opcionalmente reasigna el cliente y registra el motivo en el historial de estados. La operación es atómica — todos los cambios ocurren dentro de una sola transacción.</p>

                    <div class="code-block">
                        <span class="badge-endpoint badge-post">POST</span> /api/pedidos/reprogramar
                        <span class="badge bg-warning text-dark float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                    </div>

                    <!-- Request Body Table EN -->
                    <h4 data-lang="en">Request Body <small class="text-muted fw-normal">(application/json)</small></h4>
                    <h4 data-lang="es">Cuerpo de la Petición <small class="text-muted fw-normal">(application/json)</small></h4>

                    <table class="table table-bordered" data-lang="en">
                        <thead><tr><th>Field</th><th>Type</th><th>Required</th><th>Description</th><th>Example</th></tr></thead>
                        <tbody>
                            <tr><td><code>numero_orden</code></td><td>string</td><td>✅ Yes</td><td>Order number to reschedule</td><td><code>"81154737"</code></td></tr>
                            <tr><td><code>fecha_entrega</code></td><td>string</td><td>⚠️ Cond.</td><td>New delivery date (ISO 8601 — YYYY-MM-DD). <strong>Required only when <code>id_estado = 4</code></strong> (Rescheduled). Optional for other states.</td><td><code>"2026-05-20"</code></td></tr>
                            <tr><td><code>id_estado</code></td><td>integer</td><td>⬜ No</td><td>Target state ID. Must exist in <code>estados_pedidos</code>. Defaults to <code>4</code> (Rescheduled).</td><td><code>4</code></td></tr>
                            <tr><td><code>id_cliente</code></td><td>integer</td><td>⬜ No</td><td>Client ID to assign to the order. If provided, updates <code>id_cliente</code> in the same atomic transaction.</td><td><code>42</code></td></tr>
                            <tr><td><code>motivo</code></td><td>string</td><td>⬜ No</td><td>Reason for rescheduling</td><td><code>"Cliente ausente"</code></td></tr>
                        </tbody>
                    </table>

                    <table class="table table-bordered" data-lang="es">
                        <thead><tr><th>Campo</th><th>Tipo</th><th>Req.</th><th>Descripción</th><th>Ejemplo</th></tr></thead>
                        <tbody>
                            <tr><td><code>numero_orden</code></td><td>string</td><td>✅ Sí</td><td>Número de orden a reprogramar</td><td><code>"81154737"</code></td></tr>
                            <tr><td><code>fecha_entrega</code></td><td>string</td><td>⚠️ Cond.</td><td>Nueva fecha de entrega (ISO 8601 — YYYY-MM-DD). <strong>Solo requerida cuando <code>id_estado = 4</code></strong> (Reprogramado). Opcional para otros estados.</td><td><code>"2026-05-20"</code></td></tr>
                            <tr><td><code>id_estado</code></td><td>entero</td><td>⬜ No</td><td>ID del estado destino. Debe existir en <code>estados_pedidos</code>. Por defecto <code>4</code> (Reprogramado).</td><td><code>4</code></td></tr>
                            <tr><td><code>id_cliente</code></td><td>entero</td><td>⬜ No</td><td>ID del cliente a asignar al pedido. Si se provee, actualiza <code>id_cliente</code> en la misma transacción atómica.</td><td><code>42</code></td></tr>
                            <tr><td><code>motivo</code></td><td>string</td><td>⬜ No</td><td>Razón de la reprogramación</td><td><code>"Cliente ausente"</code></td></tr>
                        </tbody>
                    </table>

                    <!-- curl example -->
                    <h4 data-lang="en">Example Request (curl)</h4>
                    <h4 data-lang="es">Ejemplo de Petición (curl)</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">curl -X POST "http://localhost/paqueteriacz/api/pedidos/reprogramar" \
  -H "Authorization: Bearer &lt;YOUR_TOKEN&gt;" \
  -H "Content-Type: application/json" \
  -d '{
    "numero_orden": "81154737",
    "fecha_entrega": "2026-05-20",
    "id_estado": 4,
    "id_cliente": 42,
    "motivo": "Cliente ausente en primer intento"
  }'</code></pre>

                    <!-- JS example -->
                    <h4 data-lang="en">Example Request (JavaScript)</h4>
                    <h4 data-lang="es">Ejemplo de Petición (JavaScript)</h4>
                    <pre class="code-block line-numbers"><code class="language-javascript">const res = await fetch('/api/pedidos/reprogramar', {
  method: 'POST',
  headers: {
    'Authorization': 'Bearer &lt;YOUR_TOKEN&gt;',
    'Content-Type': 'application/json'
  },
  body: JSON.stringify({
    numero_orden: '81154737',
    fecha_entrega: '2026-05-20',
    id_estado: 4,
    id_cliente: 42,
    motivo: 'Cliente ausente en primer intento'
  })
});
const json = await res.json();
console.log(json.data); // { numero_orden, id_estado, id_cliente, fecha_entrega, motivo, reprogramado_en }</code></pre>

                    <!-- Success response -->
                    <h4 data-lang="en">Response <span class="status-badge status-200">200 OK</span></h4>
                    <h4 data-lang="es">Respuesta <span class="status-badge status-200">200 OK</span></h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
  "success": true,
  "message": "Pedido 81154737 reprogramado para el 2026-05-20.",
  "data": {
    "numero_orden":    "81154737",
    "id_estado":       4,
    "id_cliente":      42,
    "fecha_entrega":   "2026-05-20",
    "motivo":          "Cliente ausente en primer intento",
    "reprogramado_en": "2026-05-05 14:30:00"
  }
}</code></pre>

                    <!-- Error responses -->
                    <h4 data-lang="en">Error Responses</h4>
                    <h4 data-lang="es">Respuestas de Error</h4>
                    <table class="table table-bordered table-sm">
                        <thead><tr><th>HTTP</th><th><span data-lang="en">Cause</span><span data-lang="es">Causa</span></th></tr></thead>
                        <tbody>
                            <tr><td><span class="status-badge status-400">400</span></td><td><span data-lang="en">Missing required fields, invalid date format, past date, or non-existent <code>id_estado</code>.</span><span data-lang="es">Campos requeridos faltantes, formato de fecha inválido, fecha en el pasado o <code>id_estado</code> inexistente.</span></td></tr>
                            <tr><td><span class="status-badge status-401">401</span></td><td><span data-lang="en">Missing or invalid JWT token.</span><span data-lang="es">Token JWT ausente o inválido.</span></td></tr>
                            <tr><td><span class="status-badge status-403">403</span></td><td><span data-lang="en">No permission over the order, or role not allowed to use the target state.</span><span data-lang="es">Sin permiso sobre el pedido, o el rol no puede usar el estado destino.</span></td></tr>
                            <tr><td><span class="status-badge status-404">404</span></td><td><span data-lang="en">Order not found.</span><span data-lang="es">Pedido no encontrado.</span></td></tr>
                        </tbody>
                    </table>

                    <div class="alert alert-info mt-3">
                        <strong data-lang="en">💡 Key Behaviors</strong>
                        <strong data-lang="es">💡 Comportamientos Clave</strong>
                        <ul class="mb-0 mt-2" data-lang="en">
                            <li><strong>Atomic transaction:</strong> State change + date update + optional client reassignment + history entry happen in one DB transaction.</li>
                            <li><strong>State validation:</strong> <code>id_estado</code> must be in range 1–13 or 15–17. Returns <code>400</code> if outside this range or non-existent.</li>
                            <li><strong>fecha_entrega:</strong> Only required when <code>id_estado = 4</code> (Reprogramado). Optional for all other states.</li>
                            <li><strong>Client reassignment:</strong> If <code>id_cliente</code> is provided, the order's client is updated in the same transaction.</li>
                            <li><strong>Role restrictions:</strong> Clients (rol=4) cannot use <code>Entregado (3)</code> or <code>Devuelto (7)</code>. Blocked if order is already in a terminal state. Messengers (rol=5) and admins have full access.</li>
                            <li><strong>Default state:</strong> If <code>id_estado</code> is omitted, defaults to <code>4</code> (Reprogramado).</li>
                        </ul>
                        <ul class="mb-0 mt-2" data-lang="es">
                            <li><strong>Transacción atómica:</strong> Cambio de estado + actualización de fecha + reasignación opcional de cliente + entrada en historial ocurren en una sola transacción DB.</li>
                            <li><strong>Validación de estado:</strong> <code>id_estado</code> debe estar en el rango 1–13 o 15–17. Retorna <code>400</code> si está fuera del rango o no existe.</li>
                            <li><strong>fecha_entrega:</strong> Solo requerida cuando <code>id_estado = 4</code> (Reprogramado). Opcional para cualquier otro estado.</li>
                            <li><strong>Reasignación de cliente:</strong> Si se provee <code>id_cliente</code>, el cliente del pedido se actualiza en la misma transacción.</li>
                            <li><strong>Restricciones por rol:</strong> Clientes (rol=4) no pueden usar <code>Entregado (3)</code> ni <code>Devuelto (7)</code>. Bloqueados si el pedido ya está en estado terminal. Mensajería (rol=5) y admins tienen acceso completo.</li>
                            <li><strong>Estado por defecto:</strong> Si se omite <code>id_estado</code>, usa <code>4</code> (Reprogramado).</li>
                        </ul>
                    </div>
                </div>

                <!-- ══════════════════════════════════════════════════════
                     GET /api/pedidos/reprogramaciones  (SEGUNDO)
                     ══════════════════════════════════════════════════════ -->

                <!-- Descripción general -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">📅 Rescheduled Orders</h2>
                    <h2 class="section-title" data-lang="es">📅 Consulta de Órdenes Reprogramadas</h2>

                    <p data-lang="en">Standard endpoint to query all orders currently in <strong>Rescheduled</strong> status (state ID 4). Returns the new delivery date, the reason for rescheduling, who performed it, and when. The response is automatically scoped to the authenticated client — admins see all orders.</p>
                    <p data-lang="es">Endpoint estándar para consultar todas las órdenes actualmente en estado <strong>Reprogramado</strong> (ID 4). Devuelve la nueva fecha de entrega, el motivo del cambio, quién lo realizó y cuándo. La respuesta se limita automáticamente al cliente autenticado — los administradores ven todos los pedidos.</p>

                    <div class="code-block">
                        <span class="badge-endpoint badge-get">GET</span> /api/pedidos/reprogramaciones
                        <span class="badge bg-primary float-end">🔐 <span data-lang="en">Authenticated</span><span data-lang="es">Autenticado</span></span>
                    </div>

                    <div class="alert alert-success mt-3">
                        <strong data-lang="en">✅ Key difference vs /estado_pedidos?id_estado=4:</strong>
                        <strong data-lang="es">✅ Diferencia clave vs /estado_pedidos?id_estado=4:</strong>
                        <ul class="mb-0 mt-2" data-lang="en">
                            <li>Returns <code>fecha_entrega</code> (the new scheduled delivery date).</li>
                            <li>Returns <code>motivo</code> (reason recorded at the time of rescheduling).</li>
                            <li>Returns <code>reprogramado_por</code> (who changed the state — user or external API).</li>
                            <li>Returns <code>fecha_reprogramacion</code> (exact timestamp the reschedule was logged).</li>
                            <li>Date filters apply to <strong>when the reschedule occurred</strong>, not order entry date.</li>
                        </ul>
                        <ul class="mb-0 mt-2" data-lang="es">
                            <li>Devuelve <code>fecha_entrega</code> (la nueva fecha de entrega programada).</li>
                            <li>Devuelve <code>motivo</code> (razón registrada al momento de reprogramar).</li>
                            <li>Devuelve <code>reprogramado_por</code> (quién cambió el estado — usuario o API externa).</li>
                            <li>Devuelve <code>fecha_reprogramacion</code> (timestamp exacto en que se registró la reprogramación).</li>
                            <li>Los filtros de fecha aplican sobre <strong>cuándo ocurrió la reprogramación</strong>, no la fecha de ingreso del pedido.</li>
                        </ul>
                    </div>
                </div>

                <!-- Parámetros -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Query Parameters</h2>
                    <h2 class="section-title" data-lang="es">Parámetros de Consulta</h2>

                    <div class="alert alert-info">
                        <span data-lang="en">All parameters are optional and combinable. Without filters, all rescheduled orders visible to the authenticated user are returned.</span>
                        <span data-lang="es">Todos los parámetros son opcionales y combinables. Sin filtros, se devuelven todas las órdenes reprogramadas visibles para el usuario autenticado.</span>
                    </div>

                    <!-- EN table -->
                    <div class="table-responsive" data-lang="en">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr><th>Parameter</th><th>Type</th><th>Default</th><th>Description</th><th>Example</th></tr>
                            </thead>
                            <tbody>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>—</td><td>Filter by exact order number</td><td><code>81154737</code></td></tr>
                                <tr><td><code>fecha_desde</code></td><td>date</td><td>—</td><td>Rescheduling date start (Y-m-d)</td><td><code>2026-05-01</code></td></tr>
                                <tr><td><code>fecha_hasta</code></td><td>date</td><td>—</td><td>Rescheduling date end (Y-m-d)</td><td><code>2026-05-31</code></td></tr>
                                <tr><td><code>page</code></td><td>integer</td><td>1</td><td>Page number</td><td><code>2</code></td></tr>
                                <tr><td><code>limit</code></td><td>integer</td><td>20</td><td>Records per page (max 100)</td><td><code>50</code></td></tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- ES table -->
                    <div class="table-responsive" data-lang="es">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr><th>Parámetro</th><th>Tipo</th><th>Defecto</th><th>Descripción</th><th>Ejemplo</th></tr>
                            </thead>
                            <tbody>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>—</td><td>Filtrar por número de orden exacto</td><td><code>81154737</code></td></tr>
                                <tr><td><code>fecha_desde</code></td><td>fecha</td><td>—</td><td>Fecha de reprogramación desde (Y-m-d)</td><td><code>2026-05-01</code></td></tr>
                                <tr><td><code>fecha_hasta</code></td><td>fecha</td><td>—</td><td>Fecha de reprogramación hasta (Y-m-d)</td><td><code>2026-05-31</code></td></tr>
                                <tr><td><code>page</code></td><td>entero</td><td>1</td><td>Número de página</td><td><code>2</code></td></tr>
                                <tr><td><code>limit</code></td><td>entero</td><td>20</td><td>Registros por página (máx 100)</td><td><code>50</code></td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Ejemplos de uso -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Usage Examples</h2>
                    <h2 class="section-title" data-lang="es">Ejemplos de Uso</h2>

                    <h4 data-lang="en">1. All rescheduled orders (paginated)</h4>
                    <h4 data-lang="es">1. Todas las órdenes reprogramadas (paginado)</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/reprogramaciones
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h4 data-lang="en">2. Specific rescheduled order</h4>
                    <h4 data-lang="es">2. Reprogramación de un pedido específico</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/reprogramaciones?numero_orden=81154737
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h4 data-lang="en">3. Rescheduled during May 2026</h4>
                    <h4 data-lang="es">3. Reprogramadas durante mayo 2026</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">GET /api/pedidos/reprogramaciones?fecha_desde=2026-05-01&amp;fecha_hasta=2026-05-31
Authorization: Bearer &lt;YOUR_TOKEN&gt;</code></pre>

                    <h4 data-lang="en">4. Full cURL example</h4>
                    <h4 data-lang="es">4. Ejemplo completo con cURL</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">curl -X GET "http://localhost/paqueteriacz/api/pedidos/reprogramaciones?fecha_desde=2026-05-01&amp;page=1&amp;limit=50" \
  -H "Authorization: Bearer eyJ0eXAiOiJKV1QiLC..." \
  -H "Content-Type: application/json"</code></pre>

                    <h4 data-lang="en">5. JavaScript (fetch)</h4>
                    <h4 data-lang="es">5. JavaScript (fetch)</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">const params = new URLSearchParams({
  fecha_desde: '2026-05-01',
  fecha_hasta: '2026-05-31',
  page: 1,
  limit: 50
});

const res = await fetch(`/api/pedidos/reprogramaciones?${params}`, {
  headers: { 'Authorization': 'Bearer ' + token }
});
const json = await res.json();
console.log(json.data);       // array de reprogramaciones
console.log(json.pagination); // metadatos de paginación</code></pre>

                    <h4 data-lang="en">6. PHP (cURL)</h4>
                    <h4 data-lang="es">6. PHP (cURL)</h4>
                    <pre class="code-block line-numbers"><code class="language-bash">$ch = curl_init();
curl_setopt_array($ch, [
  CURLOPT_URL            => 'http://localhost/paqueteriacz/api/pedidos/reprogramaciones?fecha_desde=2026-05-01',
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token]
]);
$response = json_decode(curl_exec($ch), true);
curl_close($ch);

foreach ($response['data'] as $orden) {
    echo $orden['numero_orden'] . ' → nueva entrega: ' . $orden['fecha_entrega']
       . ' (reprogramado por: ' . $orden['reprogramado_por'] . ')' . PHP_EOL;
}</code></pre>
                </div>

                <!-- Estructura de Respuesta -->
                <div class="section-container">
                    <h2 class="section-title" data-lang="en">Response Structure</h2>
                    <h2 class="section-title" data-lang="es">Estructura de Respuesta</h2>

                    <h4 data-lang="en">Success <span class="status-badge status-200">200 OK</span></h4>
                    <h4 data-lang="es">Éxito <span class="status-badge status-200">200 OK</span></h4>
                    <pre class="code-block line-numbers"><code class="language-json">{
    "success": true,
    "message": "Se encontraron 3 órdenes reprogramadas.",
    "data": [
        {
            "numero_orden":          "81154737",
            "destinatario":          "Juan Pérez",
            "direccion":             "Av. Central 123, Col. Centro",
            "estado_actual":         "Reprogramado",
            "fecha_entrega":         "2026-05-20",
            "motivo":                "Cliente ausente en primer intento",
            "reprogramado_por":      "rutaexmex.api",
            "fecha_reprogramacion":  "2026-05-05 14:30:00"
        },
        {
            "numero_orden":          "81154738",
            "destinatario":          "María López",
            "direccion":             "Calle 5 Norte #22",
            "estado_actual":         "Reprogramado",
            "fecha_entrega":         "2026-05-22",
            "motivo":                "Domicilio cerrado",
            "reprogramado_por":      "Carlos Mendoza",
            "fecha_reprogramacion":  "2026-05-05 09:15:00"
        }
    ],
    "pagination": {
        "total":        3,
        "per_page":     20,
        "current_page": 1,
        "total_pages":  1,
        "has_next":     false,
        "has_prev":     false
    }
}</code></pre>

                    <h4 class="mt-4" data-lang="en">Response Fields</h4>
                    <h4 class="mt-4" data-lang="es">Campos de la Respuesta</h4>

                    <!-- EN fields table -->
                    <div class="table-responsive" data-lang="en">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr><th>Field</th><th>Type</th><th>Description</th></tr>
                            </thead>
                            <tbody>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>Order number (client reference)</td></tr>
                                <tr><td><code>destinatario</code></td><td>string</td><td>Recipient full name</td></tr>
                                <tr><td><code>direccion</code></td><td>string</td><td>Delivery address</td></tr>
                                <tr><td><code>estado_actual</code></td><td>string</td><td>Always <code>"Reprogramado"</code></td></tr>
                                <tr><td><code>fecha_entrega</code></td><td>date / null</td><td>New scheduled delivery date (<code>YYYY-MM-DD</code>). Null if the field was not updated.</td></tr>
                                <tr><td><code>motivo</code></td><td>string / null</td><td>Reason recorded when the order was rescheduled</td></tr>
                                <tr><td><code>reprogramado_por</code></td><td>string / null</td><td>Name of the user or external API that changed the status</td></tr>
                                <tr><td><code>fecha_reprogramacion</code></td><td>datetime / null</td><td>Timestamp of the last rescheduling event (America/Managua)</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- ES fields table -->
                    <div class="table-responsive" data-lang="es">
                        <table class="table table-bordered table-sm">
                            <thead>
                                <tr><th>Campo</th><th>Tipo</th><th>Descripción</th></tr>
                            </thead>
                            <tbody>
                                <tr><td><code>numero_orden</code></td><td>string</td><td>Número de orden (referencia del cliente)</td></tr>
                                <tr><td><code>destinatario</code></td><td>string</td><td>Nombre completo del destinatario</td></tr>
                                <tr><td><code>direccion</code></td><td>string</td><td>Dirección de entrega</td></tr>
                                <tr><td><code>estado_actual</code></td><td>string</td><td>Siempre <code>"Reprogramado"</code></td></tr>
                                <tr><td><code>fecha_entrega</code></td><td>fecha / null</td><td>Nueva fecha de entrega programada (<code>YYYY-MM-DD</code>). Null si el campo no fue actualizado.</td></tr>
                                <tr><td><code>motivo</code></td><td>string / null</td><td>Razón registrada cuando se reprogramó el pedido</td></tr>
                                <tr><td><code>reprogramado_por</code></td><td>string / null</td><td>Nombre del usuario o API externa que cambió el estado</td></tr>
                                <tr><td><code>fecha_reprogramacion</code></td><td>datetime / null</td><td>Timestamp del último evento de reprogramación (America/Managua)</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Error responses -->
                    <h4 class="mt-4" data-lang="en">Error Responses</h4>
                    <h4 class="mt-4" data-lang="es">Respuestas de Error</h4>
                    <pre class="code-block line-numbers"><code class="language-json">// 401 - Sin token
{
    "success": false,
    "message": "Token de autorización requerido.",
    "data": null
}

// 400 - Formato de fecha incorrecto
{
    "success": false,
    "message": "Formato de fecha_desde inválido. Use YYYY-MM-DD.",
    "data": null
}

// 200 - Sin resultados
{
    "success": true,
    "message": "No se encontraron órdenes reprogramadas con los filtros indicados.",
    "data": []
}</code></pre>
                </div>

            </div>
            <!-- /Tab: Reprogramaciones -->

        </div>
    </div>

    <footer>
        <div class="container">
            <p>Logistics API System &copy; <?php echo date('Y'); ?></p>
        </div>
    </footer>

    <!-- Bootstrap JavaScript Libraries -->
    <script src="https://cdn.jsdelivr.net/npm/@popperjs/core@2.11.8/dist/umd/popper.min.js"
        integrity="sha384-I7E8VVD/ismYTF4hNIPjVp/Zjvgyol6VFvRkX/vR+Vc4jQkC+hVqc2pM8ODewa9r" crossorigin="anonymous">
    </script>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.min.js"
        integrity="sha384-BBtl+eGJRgqQAUMxJ7pMwbEyER4l1g+O15P+16Ep7Q9Q+zqX6gSbd85u4mG4QzX+" crossorigin="anonymous">
    </script>
    
    <!-- Prism.js -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/prism/1.29.0/prism.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/prism/1.29.0/plugins/line-numbers/prism-line-numbers.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/prism/1.29.0/components/prism-json.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/prism/1.29.0/components/prism-bash.min.js"></script>

    <script>
        function setLanguage(lang) {
            document.body.className = 'lang-' + lang;
            document.querySelectorAll('.lang-toggle button').forEach(btn => btn.classList.remove('active'));
            document.getElementById('lang-' + lang).classList.add('active');
            
            // Persist preference
            localStorage.setItem('api-docs-lang', lang);
        }

        // Initialize language
        document.addEventListener('DOMContentLoaded', () => {
            const savedLang = localStorage.getItem('api-docs-lang') || 'es';
            setLanguage(savedLang);
        });
    </script>
</body>

</html>

<?php
/**
 * Catálogo preparado de zonas logísticas por código postal de Costa Rica (CRxxxxx).
 *
 * Estado actual: vacío ([]). Mientras no se poble, `resolveOrderZona()` utiliza
 * el valor estructurado en `pedidos.zona` y, si está vacío, el fallback sobre
 * `comentario` y `direccion` (detectando conflictos GAM/Rural).
 *
 * Migración futura a mapeo determinista (sin cambiar la lógica de negocio):
 *   Descomentar/poblar entradas con clave normalizada `CRxxxxx` y valor `'GAM'` o `'Rural'`.
 *   Ejemplo:
 *     return [
 *         'CR10101' => 'GAM',   // San José - San José - Carmen
 *         'CR40205' => 'GAM',   // Heredia - Barva - Santa Lucía
 *         'CR50401' => 'Rural', // Guanacaste - Bagaces - Bagaces
 *         'CR70201' => 'Rural', // Limón - Pococí - Guápiles
 *     ];
 *
 * Mapeo territorial de Costa Rica (para columnas del reporte):
 *   - Departamento = Provincia (ej. San José, Heredia, Cartago, Alajuela, Guanacaste, Puntarenas, Limón)
 *   - Municipio    = Cantón    (ej. Barva, Desamparados, Pérez Zeledón, Oreamuno, Pococí)
 *   - Barrio       = Distrito  (ej. Santa Lucía, Carmen, Rivas, Guápiles)
 *   - Zona         = Clasificación logística operativa (`GAM` / `Rural` / `Revisar (GAM/Rural)`).
 *                    NUNCA se sobrescribe con provincia/departamento.
 */

return [
    // 'CR10101' => 'GAM',
    // 'CR40205' => 'GAM',
    // 'CR50401' => 'Rural',
];

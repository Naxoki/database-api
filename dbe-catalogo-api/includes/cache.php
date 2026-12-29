<?php
// Caché: transients por sitio + ruta; se invalida entera al guardar cualquier dato del catálogo.
if (!defined('ABSPATH')) exit;

// Devuelve el resultado guardado en caché o lo calcula con $fn y lo guarda (por sitio + ruta).
function dbe_cat_cache($clave, callable $fn) {
    $version         = (int) get_option('dbe_catalogo_cache_ver', 1);
    $clave_transient = 'dbe_cat_' . md5(DBE_CAT_VERSION . '|' . $version . '|' . dbe_cat_sitio() . '|' . $clave);
    $respuesta       = get_transient($clave_transient);
    if ($respuesta !== false) return $respuesta;
    $respuesta = $fn();
    if (!is_wp_error($respuesta)) set_transient($clave_transient, $respuesta, DBE_CATALOGO_CACHE_TTL);
    return $respuesta;
}

// Invalida toda la caché subiendo el número de versión que forma parte de la clave.
function dbe_cat_cache_limpiar() {
    update_option('dbe_catalogo_cache_ver', (int) get_option('dbe_catalogo_cache_ver', 1) + 1, false);
}

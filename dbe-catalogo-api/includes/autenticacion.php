<?php
// Autenticación: header X-DBE-Catalogo-Key y sitio de la petición.
if (!defined('ABSPATH')) exit;

// Guarda (o lee) el ID del sitio autenticado durante la petición actual.
function dbe_cat_sitio($set = null) {
    static $sitio = null;
    if ($set !== null) $sitio = (int) $set;
    return $sitio;
}

// Valida la clave API de la petición y deja registrado qué sitio la hizo.
function dbe_cat_permiso(WP_REST_Request $req) {
    // Toma la clave del header (o de ?key= si está permitido para pruebas).
    $key = $req->get_header('x-dbe-catalogo-key');
    if (!$key && DBE_CATALOGO_KEY_EN_URL) $key = $req->get_param('key');
    if (!$key) {
        return new WP_Error('sin_clave', 'Falta el header X-DBE-Catalogo-Key.', ['status' => 401]);
    }
    // Busca un sitio publicado con esa clave.
    $ids = get_posts([
        'post_type' => 'sitio', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids',
        'meta_key' => 'sitio_api_key', 'meta_value' => sanitize_text_field($key),
    ]);
    if (!$ids) {
        return new WP_Error('clave_invalida', 'Clave inválida o sitio desactivado.', ['status' => 401]);
    }
    dbe_cat_sitio($ids[0]);
    return true;
}

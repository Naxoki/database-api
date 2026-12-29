<?php
// Sitios: clave API automática y lista de sitios activos.
if (!defined('ABSPATH')) exit;

// Al guardar una ficha de Sitio, genera su clave API si todavía no tiene.
add_action('acf/save_post', function ($post_id) {
    if (get_post_type($post_id) !== 'sitio') return;
    if (!get_field('sitio_api_key', $post_id)) {
        update_field('sitio_api_key', wp_generate_password(32, false), $post_id);
    }
}, 20);

// Devuelve los IDs de los sitios publicados (los que tienen la clave activa).
function dbe_cat_sitios_activos() {
    return get_posts(['post_type' => 'sitio', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids']);
}

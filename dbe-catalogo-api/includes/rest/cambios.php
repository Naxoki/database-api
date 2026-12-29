<?php
// Ruta /cambios.
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function () {
    // Cambios desde una fecha (respaldo si se pierde un aviso): ?desde=2026-11-12T00:00:00Z
    dbe_cat_ruta('/cambios', function (WP_REST_Request $req) {
        $desde = strtotime((string) $req->get_param('desde'));
        if (!$desde) return new WP_Error('desde_invalido', 'Indica ?desde= con una fecha ISO.', ['status' => 400]);
        // Contenidos modificados desde esa fecha, en cualquier estado.
        $ids = get_posts([
            'post_type' => DBE_CAT_TIPOS, 'posts_per_page' => -1, 'fields' => 'ids',
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future', 'trash'],
            'date_query' => [['column' => 'post_modified_gmt', 'after' => gmdate('Y-m-d H:i:s', $desde)]],
        ]);
        $cambios = array_map(fn($id) => [
            'tipo' => get_post_type($id), 'id' => (int) $id, 'slug' => dbe_cat_slug($id),
            'accion' => get_post_status($id) === 'publish' ? 'actualizado' : 'retirado',
            'updated_at' => get_post_modified_time('c', true, $id),
        ], $ids);
        // Se suman los borrados definitivos, que ya no existen para consultarlos.
        foreach ((array) get_option('dbe_catalogo_borrados', []) as $borrado) {
            if (strtotime($borrado['updated_at']) > $desde) $cambios[] = $borrado;
        }
        // Y el cambio de reglas de la propia ficha del sitio.
        if (get_post_modified_time('U', true, dbe_cat_sitio()) > $desde) {
            $cambios[] = ['tipo' => 'sitio', 'id' => dbe_cat_sitio(), 'slug' => null, 'accion' => 'reglas', 'updated_at' => get_post_modified_time('c', true, dbe_cat_sitio())];
        }
        return $cambios;
    }, false);
});

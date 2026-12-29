<?php
// API nativa de WordPress cerrada al público para los contenidos del catálogo.
if (!defined('ABSPATH')) exit;

// Rechaza las rutas nativas de WordPress de estos contenidos a quien no pueda editar.
add_filter('rest_pre_dispatch', function ($res, $server, $req) {
    if (!DBE_CATALOGO_CERRAR_API_NATIVA || current_user_can('edit_posts')) return $res;
    if (preg_match('#^/wp/v2/(bomba|marca|kit|sitio|bomba_categoria|kit_categoria|marca_tecnologia)(/|$)#', $req->get_route())) {
        return new WP_Error('rest_forbidden', 'Usa /wp-json/' . DBE_CAT_NS . '/', ['status' => 401]);
    }
    return $res;
}, 10, 3);

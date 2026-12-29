<?php
// Rutas /bombas y /bombas/{slug}.
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function () {
    // Listado de bombas: ?categoria=metalicas&marca=fta-pump&tecnologia=diafragma (paginable: ?por_pagina=12&pagina=1)
    dbe_cat_ruta('/bombas', function (WP_REST_Request $req) {
        $extra = ['fields' => 'ids'];
        // Filtro opcional por categoría (slug).
        if ($categoria_pedida = $req->get_param('categoria')) {
            // Acepta el slug nativo (metalicas) o el traducido (metalic); si no existe, no devuelve nada.
            $termino = dbe_cat_resolver_termino($categoria_pedida, 'bomba_categoria');
            $extra['tax_query'] = [['taxonomy' => 'bomba_categoria', 'field' => 'term_id', 'terms' => [$termino ? $termino->term_id : -1]]];
        }
        // Filtro opcional por marca (slug); si no existe, no devuelve nada.
        if ($marca_pedida = $req->get_param('marca')) {
            $marca = get_page_by_path(sanitize_title($marca_pedida), OBJECT, 'marca');
            $extra['meta_query'][] = ['key' => 'bomba_marca', 'value' => $marca ? $marca->ID : -1];
        }
        // Filtro opcional por tecnología: bombas cuya marca (visible) tiene esa tecnología.
        if ($tecnologia_pedida = $req->get_param('tecnologia')) {
            $marcas = dbe_cat_marcas_con_tecnologia($tecnologia_pedida, dbe_cat_sitio());
            $extra['meta_query'][] = ['key' => 'bomba_marca', 'value' => $marcas ?: [-1], 'compare' => 'IN'];
        }
        return dbe_cat_paginar($req, get_posts(dbe_cat_query_bombas(dbe_cat_sitio(), $extra)), 'dbe_cat_bomba_resumen');
    });

    // Ficha completa: /bombas/f05m
    dbe_cat_ruta('/bombas/(?P<slug>[a-zA-Z0-9_\-]+)', function (WP_REST_Request $req) {
        $ids = get_posts(dbe_cat_query_bombas(dbe_cat_sitio(), ['name' => sanitize_title($req['slug']), 'fields' => 'ids']));
        return $ids ? dbe_cat_bomba_completa($ids[0])
                    : new WP_Error('no_encontrada', 'Bomba no encontrada.', ['status' => 404]);
    });
});

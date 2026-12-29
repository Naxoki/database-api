<?php
// Rutas /kits y /kits/{slug}.
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function () {
    // Todos los kits publicados (tengan o no bombas): ?buscar=476-194&categoria=humedos&marca=fta-pump&tecnologia=diafragma
    // (paginable: ?por_pagina=20&pagina=1)
    dbe_cat_ruta('/kits', function (WP_REST_Request $req) {
        $sitio_id = dbe_cat_sitio();
        $kits     = dbe_cat_kits_visibles($sitio_id);
        // Búsqueda por código ignorando espacios, puntos, guiones y mayúsculas.
        if ($busqueda = $req->get_param('buscar')) {
            $normalizar = fn($texto) => strtolower(preg_replace('/[\s\.\-_]+/', '', $texto));
            $busqueda_normalizada = $normalizar($busqueda);
            $kits = array_filter($kits, fn($kit_id) => strpos($normalizar(get_the_title($kit_id)), $busqueda_normalizada) !== false);
        }
        // Filtro por categoría de kit (slug).
        if ($categoria_pedida = $req->get_param('categoria')) {
            $termino = dbe_cat_resolver_termino($categoria_pedida, 'kit_categoria');
            $kits    = array_filter($kits, fn($kit_id) => $termino && has_term($termino->term_id, 'kit_categoria', $kit_id));
        }
        // Filtro por marca (slug): una marca que el sitio no ve no devuelve nada.
        if ($marca_pedida = $req->get_param('marca')) {
            $marca    = get_page_by_path(sanitize_title($marca_pedida), OBJECT, 'marca');
            $marca_id = $marca && in_array($marca->ID, dbe_cat_marcas_visibles($sitio_id), true) ? $marca->ID : 0;
            $kits     = array_filter($kits, fn($kit_id) => $marca_id && in_array($marca_id, dbe_cat_ids(get_field('kit_marcas', $kit_id)), true));
        }
        // Filtro por tecnología: kits con al menos una marca (visible) de esa tecnología.
        if ($tecnologia_pedida = $req->get_param('tecnologia')) {
            $marcas = dbe_cat_marcas_con_tecnologia($tecnologia_pedida, $sitio_id);
            $kits   = array_filter($kits, fn($kit_id) => (bool) array_intersect($marcas, dbe_cat_ids(get_field('kit_marcas', $kit_id))));
        }
        // Resumen de cada kit + sus bombas visibles (misma forma que en la ficha); con ?por_pagina=, solo los de la página.
        return dbe_cat_paginar($req, $kits, function ($kit_id) use ($sitio_id) {
            $datos = dbe_cat_kit_resumen($kit_id);
            $datos['kit_bombas'] = dbe_cat_kit_bombas($kit_id, $sitio_id);
            return $datos;
        });
    });

    // Ficha de kit: /kits/476-194-351
    dbe_cat_ruta('/kits/(?P<slug>[a-zA-Z0-9_\-\.]+)', function (WP_REST_Request $req) {
        $kit      = get_page_by_path(sanitize_title($req['slug']), OBJECT, 'kit');
        $sitio_id = dbe_cat_sitio();
        // 404 si no existe o el sitio no lo ve.
        if (!$kit || !in_array($kit->ID, dbe_cat_kits_visibles($sitio_id), true)) {
            return new WP_Error('no_encontrado', 'Kit no encontrado.', ['status' => 404]);
        }
        $datos = dbe_cat_kit_resumen($kit->ID);
        $datos['idioma']       = dbe_cat_idioma();
        $datos['kit_detalles'] = dbe_cat_html(dbe_cat_campo('kit_detalles', $kit->ID));
        // Botones extras (misma forma que en la bomba): [{titulo, enlace, id}], sin las filas sin enlace.
        $datos['kit_botones_extras'] = dbe_cat_botones_extras($kit->ID, 'kit_botones_extras');
        // Solo las marcas y bombas del kit que este sitio puede ver.
        $datos['kit_marcas']   = array_map('dbe_cat_marca_resumen', dbe_cat_solo_marcas_visibles(dbe_cat_ids(get_field('kit_marcas', $kit->ID))));
        $datos['kit_bombas']   = dbe_cat_kit_bombas($kit->ID, $sitio_id);
        return $datos;
    });
});

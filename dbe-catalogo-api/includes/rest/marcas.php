<?php
// Rutas /marcas y /marcas/{slug}.
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function () {
    // Marcas que permite la regla del sitio (tengan o no bombas): ?tecnologia=diafragma
    dbe_cat_ruta('/marcas', function (WP_REST_Request $req) {
        $sitio_id = dbe_cat_sitio();
        $marcas   = dbe_cat_marcas_visibles($sitio_id);
        // Filtro opcional por tecnología (slug nativo o traducido); si no existe, no devuelve nada.
        if ($tecnologia_pedida = $req->get_param('tecnologia')) {
            $marcas = dbe_cat_marcas_con_tecnologia($tecnologia_pedida, $sitio_id);
        }
        return array_values(array_map(function ($marca_id) use ($sitio_id) {
            $datos = dbe_cat_marca_resumen($marca_id);
            $portadas                   = dbe_cat_marca_portadas($marca_id);
            $datos['marca_portada']     = $portadas[0]['imagen'] ?? null;       // primera portada
            $datos['marca_portada_alt'] = $portadas[0]['imagen_alt'] ?? null;
            $datos['marca_color']       = dbe_cat_marca_color($marca_id);
            $datos['marca_descripcion_corta'] = dbe_cat_texto(dbe_cat_campo('marca_descripcion_corta', $marca_id));
            $datos['bomba_categoria']   = dbe_cat_terminos($marca_id, 'bomba_categoria');
            $datos['marca_tecnologia']  = dbe_cat_terminos($marca_id, 'marca_tecnologia', true);
            $datos['bombas']            = dbe_cat_marca_bombas($marca_id, $sitio_id);   // misma forma que en la ficha
            return $datos;
        }, $marcas));
    });

    // Ficha de marca: /marcas/fta-pump
    dbe_cat_ruta('/marcas/(?P<slug>[a-zA-Z0-9_\-]+)', function (WP_REST_Request $req) {
        $marca    = get_page_by_path(sanitize_title($req['slug']), OBJECT, 'marca');
        $sitio_id = dbe_cat_sitio();
        // 404 si no existe o el sitio no la ve.
        if (!$marca || !in_array($marca->ID, dbe_cat_marcas_visibles($sitio_id), true)) {
            return new WP_Error('no_encontrada', 'Marca no encontrada.', ['status' => 404]);
        }
        $id    = $marca->ID;
        $datos = dbe_cat_marca_resumen($id);
        $datos['marca_logos']             = dbe_cat_marca_logos($id);                           // con el alt y el tipo de cada logo
        $datos['marca_logo']              = array_column($datos['marca_logos'], 'imagen');      // solo las URL
        $datos['marca_logo_alt']          = array_column($datos['marca_logos'], 'imagen_alt');  // alt de cada logo, mismo orden
        $datos['marca_portadas']          = dbe_cat_marca_portadas($id);                        // con el alt y el tipo de cada portada
        $datos['marca_portada']           = $datos['marca_portadas'][0]['imagen'] ?? null;      // primera portada (URL)
        $datos['marca_portada_alt']       = $datos['marca_portadas'][0]['imagen_alt'] ?? null;
        $datos['idioma']                  = dbe_cat_idioma();
        $datos['marca_descripcion_corta'] = dbe_cat_texto(dbe_cat_campo('marca_descripcion_corta', $id));
        $datos['marca_descripcion_larga'] = dbe_cat_html(dbe_cat_campo('marca_descripcion_larga', $id));
        $datos['marca_color']             = dbe_cat_marca_color($id);
        // Marcas relacionadas que este sitio puede ver.
        $datos['marca_relacion']          = array_map('dbe_cat_marca_enlace', dbe_cat_solo_marcas_visibles(dbe_cat_ids(get_field('marca_relacion', $id))));
        $datos['bomba_categoria']         = dbe_cat_terminos($id, 'bomba_categoria');
        $datos['marca_tecnologia']        = dbe_cat_terminos($id, 'marca_tecnologia', true);
        // Bombas y kits de la marca que este sitio puede ver.
        $datos['bombas'] = dbe_cat_marca_bombas($id, $sitio_id);
        $datos['kits'] = array_values(array_map('dbe_cat_kit_resumen',
            array_filter(dbe_cat_kits_visibles($sitio_id), fn($kit_id) => in_array($id, dbe_cat_ids(get_field('kit_marcas', $kit_id)), true))));
        return $datos;
    });
});

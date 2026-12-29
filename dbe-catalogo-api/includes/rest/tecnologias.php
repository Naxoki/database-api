<?php
// Ruta /tecnologias/{slug}.
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function () {
    // Ficha de tecnología con sus marcas: /tecnologias/diafragma (slug nativo o traducido)
    dbe_cat_ruta('/tecnologias/(?P<slug>[a-zA-Z0-9_\-]+)', function (WP_REST_Request $req) {
        $tecnologia = dbe_cat_resolver_termino($req['slug'], 'marca_tecnologia');
        if (!$tecnologia) return new WP_Error('no_encontrada', 'Tecnología no encontrada.', ['status' => 404]);
        return [
            'idioma'      => dbe_cat_idioma(),
            'slug'        => dbe_cat_slug_termino($tecnologia),
            'slug_base'   => $tecnologia->slug,
            'titulo'      => dbe_cat_termino_texto($tecnologia, 'titulo', $tecnologia->name),
            'descripcion' => dbe_cat_termino_texto($tecnologia, 'descripcion', $tecnologia->description),
            // Solo las marcas que este sitio puede ver; [] si no hay.
            'marcas'      => array_map('dbe_cat_marca_enlace', dbe_cat_marcas_con_tecnologia($tecnologia->slug, dbe_cat_sitio())),
        ];
    });
});

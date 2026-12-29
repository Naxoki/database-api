<?php
// Ruta /categorias.
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function () {
    // Categorías de bomba y de kit, y tecnologías de marca
    dbe_cat_ruta('/categorias', function () {
        // Formatea los términos de una taxonomía (la foto solo existe en las de bomba; la descripción larga, en las categorías).
        $formatear = function ($taxonomia, $con_foto, $con_larga = true) {
            // Las taxonomías van en orden ascendente (los tipos de contenido, en descendente).
            $terminos = get_terms(['taxonomy' => $taxonomia, 'hide_empty' => false, 'order' => 'ASC']);
            if (is_wp_error($terminos)) return [];
            return array_map(fn($termino) => array_filter([
                'slug'        => dbe_cat_slug_termino($termino),
                'slug_base'   => $termino->slug,
                'titulo'      => dbe_cat_termino_texto($termino, 'titulo', $termino->name),
                'descripcion' => dbe_cat_termino_texto($termino, 'descripcion', $termino->description),
                'descripcion_larga' => $con_larga ? dbe_cat_termino_texto($termino, 'descripcion_larga', '') : false,
                'padre'       => $termino->parent ? (($padre = get_term($termino->parent)) && !is_wp_error($padre) ? dbe_cat_slug_termino($padre) : null) : null,
                'foto'        => $con_foto ? (dbe_cat_url_archivo(get_field('bomba_categoria_foto', $termino)) ?: null) : false,
                'foto_alt'    => $con_foto ? dbe_cat_imagen_alt(get_field('bomba_categoria_foto', $termino)) : false,
            ], fn($valor) => $valor !== false), $terminos);
        };
        return ['idioma' => dbe_cat_idioma(), 'bomba_categoria' => $formatear('bomba_categoria', true), 'kit_categoria' => $formatear('kit_categoria', false),
                'marca_tecnologia' => $formatear('marca_tecnologia', false, false)];
    });
});

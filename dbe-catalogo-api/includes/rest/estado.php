<?php
// Ruta /estado.
if (!defined('ABSPATH')) exit;

add_action('rest_api_init', function () {
    // Diagnóstico: confirma que la clave funciona y qué ve el sitio.
    dbe_cat_ruta('/estado', function () {
        $sitio_id = dbe_cat_sitio();
        $codigo_extra = get_field('sitio_codigo_extra', $sitio_id, false);
        return [
            'sitio'   => get_the_title($sitio_id),
            // Siempre listas. marcas_incluidas vacía = no ve ninguna marca ni bomba; las demás vacías = sin restricción.
            'reglas'  => [
                'marcas_incluidas' => array_map('get_the_title', dbe_cat_ids(get_field('sitio_marcas', $sitio_id))),
                'categorias'       => array_map(fn($termino_id) => get_term($termino_id)->slug ?? '', dbe_cat_ids(get_field('sitio_categorias', $sitio_id))),
                'bombas_incluidas' => array_map('get_the_title', dbe_cat_ids(get_field('sitio_incluir_bombas', $sitio_id))),
                'marcas_externas'  => array_map('get_the_title', dbe_cat_marcas_externas($sitio_id)),
            ],
            'totales' => [
                'bombas' => count(dbe_cat_bombas_visibles($sitio_id)),
                'kits'   => count(dbe_cat_kits_visibles($sitio_id)),
                'marcas' => count(dbe_cat_marcas_visibles($sitio_id)),
            ],
            'idiomas' => [
                'defecto'    => dbe_cat_idioma_defecto($sitio_id),
                'permitidos' => dbe_cat_idiomas_sitio($sitio_id),
                'actual'     => dbe_cat_idioma(),   // el de esta petición (?idioma= o el del sitio)
            ],
            // Código propio del sitio para insertar en sus páginas (sin formato de ACF: sin <p> automáticos); null si está vacío.
            // No usa dbe_cat_texto(): es código y debe salir intacto, con sus saltos de línea.
            'sitio_codigo_extra' => dbe_cat_vacio($codigo_extra) ? null : (string) $codigo_extra,
            'version' => DBE_CAT_VERSION,
            'hora'    => gmdate('c'),
        ];
    }, false);
});

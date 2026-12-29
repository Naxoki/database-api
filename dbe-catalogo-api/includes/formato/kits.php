<?php
// Formato de kits: resumen.
if (!defined('ABSPATH')) exit;

// Resumen de un kit (el que se entrega en los listados).
function dbe_cat_kit_resumen($id) {
    $imagen = get_field('kit_imagen', $id);
    return [
        'id'              => (int) $id,
        'slug'            => dbe_cat_slug($id),
        'kit_codigo'      => get_the_title($id),
        'kit_descripcion' => dbe_cat_texto(dbe_cat_campo('kit_descripcion', $id)),
        'kit_imagen'      => dbe_cat_url_archivo($imagen) ?: null,
        'kit_imagen_alt'  => dbe_cat_imagen_alt($imagen),
        'kit_categoria'   => dbe_cat_terminos($id, 'kit_categoria'),
        'updated_at'      => get_post_modified_time('c', true, $id),
    ];
}

<?php
// Formato común: términos de taxonomías (slug traducido) y botones extras.
if (!defined('ABSPATH')) exit;

// Slug de un término en el idioma de la petición: campo {taxonomía}_slug_{idioma} (ej. metalic); si falta, el slug nativo.
function dbe_cat_slug_termino($termino) {
    $idioma = dbe_cat_idioma();
    if ($idioma === DBE_CAT_IDIOMA_BASE) return $termino->slug;
    $slug_traducido = sanitize_title((string) get_field($termino->taxonomy . '_slug_' . $idioma, $termino));
    return $slug_traducido !== '' ? $slug_traducido : $termino->slug;
}

// Busca un término por su slug nativo o por el slug traducido (cualquier idioma); null si no existe.
function dbe_cat_resolver_termino($slug, $taxonomia) {
    $slug = sanitize_title((string) $slug);
    if ($slug === '') return null;
    if ($termino = get_term_by('slug', $slug, $taxonomia)) return $termino;
    foreach (DBE_CAT_IDIOMAS as $idioma) {
        if ($idioma === DBE_CAT_IDIOMA_BASE) continue;
        $encontrados = get_terms(['taxonomy' => $taxonomia, 'hide_empty' => false, 'number' => 1,
            'meta_query' => [['key' => $taxonomia . '_slug_' . $idioma, 'value' => $slug]]]);
        if ($encontrados && !is_wp_error($encontrados)) return $encontrados[0];
    }
    return null;
}

// Lista de términos de una taxonomía como [{slug, slug_base, titulo}] (slug y textos en el idioma de la petición).
function dbe_cat_terminos($post_id, $taxonomia, $con_descripcion = false) {
    $terminos = get_the_terms($post_id, $taxonomia);
    if (!$terminos || is_wp_error($terminos)) return [];
    return array_map(fn($termino) => [
        'slug'      => dbe_cat_slug_termino($termino),
        'slug_base' => $termino->slug,
        'titulo'    => dbe_cat_termino_texto($termino, 'titulo', $termino->name),
    ] + ($con_descripcion ? ['descripcion' => dbe_cat_termino_texto($termino, 'descripcion', $termino->description)] : []), $terminos);
}

// Botones extras
// $base es el nombre del repeater (bomba_botones_extras, kit_botones_extras): los subcampos lo llevan como prefijo.
function dbe_cat_botones_extras($post_id, $base) {
    return array_values(array_filter(array_map(fn($boton) => [
        'titulo' => dbe_cat_texto(dbe_cat_fila($boton, $base . '_titulo')),
        'enlace' => trim((string) ($boton[$base . '_enlace'] ?? '')),
        'id'     => dbe_cat_texto($boton[$base . '_id'] ?? ''),
    ], dbe_cat_filas(get_field($base, $post_id))), fn($item) => $item['enlace'] !== ''));
}

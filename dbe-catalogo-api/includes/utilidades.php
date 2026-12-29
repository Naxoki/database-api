<?php
// Utilidades generales: IDs, textos vacíos, formato de textos y HTML, filas de repeater y slugs.
if (!defined('ABSPATH')) exit;

// Convierte un valor de ACF (id, lista o vacío) en una lista de enteros sin ceros.
function dbe_cat_ids($valor) {
    return array_values(array_filter(array_map('intval', (array) $valor)));
}

// Deja solo los IDs cuyo contenido está publicado.
function dbe_cat_publicados(array $ids) {
    return array_values(array_filter($ids, fn($id) => get_post_status($id) === 'publish'));
}

// Indica si un valor de ACF está vacío (null, false o texto en blanco).
function dbe_cat_vacio($valor) {
    return $valor === null || $valor === false || trim((string) (is_array($valor) ? '' : $valor)) === '';
}

// Texto para la respuesta: cada salto de línea (\r\n, \n) pasa a ser un <br>.
// Devuelve null si está vacío (los textos vacíos nunca salen como "").
function dbe_cat_texto($valor) {
    return dbe_cat_vacio($valor) ? null : preg_replace('/[ \t]*(\r\n|\r|\n)[ \t]*/', '<br>', trim((string) $valor));
}

// Igual, pero para los campos del editor visual: ya traen sus etiquetas (<p>, <li>), así que el salto pasa a ser un espacio.
function dbe_cat_html($valor) {
    return dbe_cat_vacio($valor) ? null : trim(preg_replace('/[ \t]*[\r\n][ \t\r\n]*/', ' ', (string) $valor));
}

// Filas de un repeater como lista de arrays. ACF devuelve false si está vacío y (array) false daría [false]: aquí da [].
function dbe_cat_filas($valor) {
    return is_array($valor) ? array_values(array_filter($valor, 'is_array')) : [];
}

// Slug de un contenido (usa el slug deseado si el post aún no tiene uno definitivo).
function dbe_cat_slug($id) {
    return get_post_meta($id, '_wp_desired_post_slug', true) ?: get_post_field('post_name', $id);
}

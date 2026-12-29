<?php
// Reglas del sitio: qué bombas, kits y marcas ve (incluidas las marcas externas) y en qué orden.
if (!defined('ABSPATH')) exit;

// Arma los argumentos de WP_Query para las bombas que un sitio puede ver (según sus reglas).
function dbe_cat_query_bombas($sitio_id, array $extra = []) {
    $args = [
        'post_type' => 'bomba', 'post_status' => 'publish', 'posts_per_page' => -1,
        // Orden manual descendente y, a igual orden, por título.
        'orderby' => ['menu_order' => 'DESC', 'title' => 'ASC'], 'meta_query' => [], 'tax_query' => [],
    ];
    // Las tres reglas se suman: la bomba debe cumplirlas todas.
    // Marcas incluidas (vacío = ninguna): el sitio solo ve las bombas de las marcas elegidas.
    // Sin marcas elegidas se filtra por el ID 0, que no existe, para que no salga ninguna bomba.
    $marcas_incluidas = dbe_cat_ids(get_field('sitio_marcas', $sitio_id));
    $args['meta_query'][] = ['key' => 'bomba_marca', 'value' => $marcas_incluidas ?: [0], 'compare' => 'IN'];
    // Categorías permitidas (vacío = todas).
    if ($categorias = dbe_cat_ids(get_field('sitio_categorias', $sitio_id))) {
        $args['tax_query'][] = ['taxonomy' => 'bomba_categoria', 'field' => 'term_id', 'terms' => $categorias];
    }
    // Bombas incluidas (vacío = todas): si hay selección, el sitio solo ve esas.
    if ($bombas_incluidas = dbe_cat_ids(get_field('sitio_incluir_bombas', $sitio_id))) {
        $args['post__in'] = $bombas_incluidas;
    }
    // Filtros extra de cada endpoint (los de meta/tax se suman a las reglas).
    foreach ($extra as $argumento => $valor) {
        $args[$argumento] = in_array($argumento, ['meta_query', 'tax_query'], true) ? array_merge($args[$argumento], $valor) : $valor;
    }
    return $args;
}

// IDs de las bombas visibles para el sitio (se calcula una vez por petición).
function dbe_cat_bombas_visibles($sitio_id) {
    static $memo = [];
    if (!isset($memo[$sitio_id])) {
        $memo[$sitio_id] = array_map('intval', get_posts(dbe_cat_query_bombas($sitio_id, ['fields' => 'ids'])));
    }
    return $memo[$sitio_id];
}

// IDs publicados de un tipo de contenido (opcionalmente solo los de $solo_ids), en el orden manual descendente  y, a igual orden, por título en orden natural.
// Los tipos de contenido van en DESC; las taxonomías, en ASC (ver /categorias).
// Sin orden manual (todos en 0) queda igual que antes: por título.
function dbe_cat_publicados_ordenados($tipo, array $solo_ids = []) {
    $args = ['post_type' => $tipo, 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids'];
    if ($solo_ids) $args['post__in'] = $solo_ids;
    $ids = array_map('intval', get_posts($args));
    usort($ids, fn($id_a, $id_b) => ((int) get_post_field('menu_order', $id_b) <=> (int) get_post_field('menu_order', $id_a))
        ?: strnatcasecmp(get_the_title($id_a), get_the_title($id_b)));
    return $ids;
}

// IDs de los kits visibles: todos los publicados, tengan o no bombas (el sitio no tiene regla de kits), ordenados por código.
function dbe_cat_kits_visibles($sitio_id) {
    static $memo = [];
    if (!isset($memo[$sitio_id])) $memo[$sitio_id] = dbe_cat_publicados_ordenados('kit');
    return $memo[$sitio_id];
}

// IDs de las marcas visibles: las publicadas que se eligieron en sitio_marcas, tengan o no bombas.
// Vacío = ninguna (desde la v2.39.0; antes, vacío = todas). Ojo: dbe_cat_publicados_ordenados() sin IDs devuelve todas.
function dbe_cat_marcas_visibles($sitio_id) {
    static $memo = [];
    if (!isset($memo[$sitio_id])) {
        $marcas_incluidas = dbe_cat_ids(get_field('sitio_marcas', $sitio_id));
        $memo[$sitio_id]  = $marcas_incluidas ? dbe_cat_publicados_ordenados('marca', $marcas_incluidas) : [];
    }
    return $memo[$sitio_id];
}

// IDs de las marcas externas del sitio (sitio_marcas_externas): solo las que además son visibles.
// Una marca marcada como externa pero no permitida por sitio_marcas no cuenta (la regla principal manda).
function dbe_cat_marcas_externas($sitio_id) {
    static $memo = [];
    if (!isset($memo[$sitio_id])) {
        $memo[$sitio_id] = array_values(array_intersect(
            dbe_cat_ids(get_field('sitio_marcas_externas', $sitio_id)),
            dbe_cat_marcas_visibles($sitio_id)
        ));
    }
    return $memo[$sitio_id];
}

// true si la marca es externa para el sitio de la petición (abre un enlace externo en vez de su ficha).
function dbe_cat_marca_externa($marca_id) {
    return in_array((int) $marca_id, dbe_cat_marcas_externas(dbe_cat_sitio()), true);
}

// Deja solo las marcas que el sitio puede ver (las reglas del sitio mandan siempre).
function dbe_cat_solo_marcas_visibles(array $marcas) {
    return array_values(array_intersect($marcas, dbe_cat_marcas_visibles(dbe_cat_sitio())));
}

// IDs de las marcas visibles para el sitio que tienen la tecnología pedida (slug nativo o traducido).
// La tecnología es de la marca: así se filtran también bombas y kits. Si no existe, lista vacía.
function dbe_cat_marcas_con_tecnologia($tecnologia_pedida, $sitio_id) {
    $tecnologia = dbe_cat_resolver_termino($tecnologia_pedida, 'marca_tecnologia');
    if (!$tecnologia) return [];
    return array_values(array_filter(dbe_cat_marcas_visibles($sitio_id),
        fn($marca_id) => has_term($tecnologia->term_id, 'marca_tecnologia', $marca_id)));
}

// Bombas de un kit que el sitio puede ver, como resúmenes ([] si no tiene o todas están fuera de sus reglas).
function dbe_cat_kit_bombas($kit_id, $sitio_id) {
    return array_values(array_map('dbe_cat_bomba_resumen',
        array_intersect(dbe_cat_bombas_visibles($sitio_id), dbe_cat_ids(get_field('kit_bombas', $kit_id)))));
}

// Bombas de una marca que el sitio puede ver, como resúmenes ([] si no tiene o todas están fuera de sus reglas).
function dbe_cat_marca_bombas($marca_id, $sitio_id) {
    return array_values(array_map('dbe_cat_bomba_resumen', array_filter(dbe_cat_bombas_visibles($sitio_id),
        fn($bomba_id) => (int) get_field('bomba_marca', $bomba_id) === (int) $marca_id)));
}

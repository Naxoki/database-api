<?php
// Idiomas: ?idioma=es|en, idioma por defecto de cada sitio y lectura de campos traducibles con respaldo al español.
if (!defined('ABSPATH')) exit;

// Guarda (o lee) el idioma resuelto de la petición actual.
function dbe_cat_idioma($set = null) {
    static $idioma = DBE_CAT_IDIOMA_BASE;
    if ($set !== null) $idioma = $set;
    return $idioma;
}

// Idiomas que el sitio puede usar (campo sitio_idiomas); si no está definido, solo el base.
function dbe_cat_idiomas_sitio($sitio_id) {
    $permitidos = array_values(array_intersect(DBE_CAT_IDIOMAS, array_map('strval', (array) get_field('sitio_idiomas', $sitio_id))));
    return $permitidos ?: [DBE_CAT_IDIOMA_BASE];
}

// Idioma por defecto del sitio; si no es uno de los permitidos, el primero de los permitidos.
function dbe_cat_idioma_defecto($sitio_id) {
    $permitidos = dbe_cat_idiomas_sitio($sitio_id);
    $defecto = (string) get_field('sitio_idioma_defecto', $sitio_id);
    return in_array($defecto, $permitidos, true) ? $defecto : $permitidos[0];
}

// Idioma efectivo: el pedido en ?idioma= si el sitio lo permite; si no, el del sitio (sin error).
function dbe_cat_resolver_idioma($sitio_id, $pedido) {
    $pedido = sanitize_key((string) $pedido);
    return in_array($pedido, dbe_cat_idiomas_sitio($sitio_id), true) ? $pedido : dbe_cat_idioma_defecto($sitio_id);
}

// Lee un campo traducible de un post o término: campo_{idioma}, con respaldo al idioma base.
function dbe_cat_campo($base, $origen) {
    $idioma = dbe_cat_idioma();
    $valor  = get_field($base . '_' . $idioma, $origen);
    if (dbe_cat_vacio($valor) && $idioma !== DBE_CAT_IDIOMA_BASE) $valor = get_field($base . '_' . DBE_CAT_IDIOMA_BASE, $origen);
    return $valor;
}

// Lee un subcampo traducible de una fila de repeater: base_{idioma}, con respaldo al idioma base.
function dbe_cat_fila(array $fila, $base) {
    $idioma = dbe_cat_idioma();
    $valor  = $fila[$base . '_' . $idioma] ?? '';
    if (dbe_cat_vacio($valor) && $idioma !== DBE_CAT_IDIOMA_BASE) $valor = $fila[$base . '_' . DBE_CAT_IDIOMA_BASE] ?? '';
    return $valor;
}

// Texto traducido de un término (campo {taxonomía}_{campo}_{idioma}); si no hay, usa el nombre/descripción nativos.
function dbe_cat_termino_texto($termino, $campo, $nativo) {
    $valor = dbe_cat_campo($termino->taxonomy . '_' . $campo, $termino);
    return dbe_cat_texto(dbe_cat_vacio($valor) ? $nativo : $valor);
}

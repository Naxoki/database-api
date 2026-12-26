<?php
/**
 * Plugin Name: Catálogo API
 * Description: API del catálogo de bombas para los sitios consumidores: /wp-json/dbe-catalogo/v1/
 * Version: 2.39.0
 * Requires PHP: 7.4
 */

// Salir si se abre el archivo fuera de WordPress.
if (!defined('ABSPATH')) exit;

/* ------------------------------------------------------------------
 * Configuración (se puede sobrescribir en wp-config.php)
 * ------------------------------------------------------------------ */
// Permite ?key= en la URL. Solo para pruebas en el navegador.
if (!defined('DBE_CATALOGO_KEY_EN_URL'))        define('DBE_CATALOGO_KEY_EN_URL', false);
// Bloquea /wp-json/wp/v2/bomba, /marca, /kit... a quien no haya iniciado sesión.
if (!defined('DBE_CATALOGO_CERRAR_API_NATIVA')) define('DBE_CATALOGO_CERRAR_API_NATIVA', true);
// Duración de la caché de respuestas (se invalida sola al guardar).
if (!defined('DBE_CATALOGO_CACHE_TTL'))         define('DBE_CATALOGO_CACHE_TTL', 12 * HOUR_IN_SECONDS);

// Versión del plugin (entra en la clave de caché; subirla junto a "Version:").
define('DBE_CAT_VERSION', '2.39.0');
// Máximo de elementos por página en /bombas y /kits (?por_pagina=).
define('DBE_CAT_POR_PAGINA_MAX', 100);
// Idiomas disponibles en el catálogo (cada texto traducible tiene un campo por idioma: campo_es, campo_en).
define('DBE_CAT_IDIOMAS', ['es', 'en']);
// Idioma base: respaldo cuando falta una traducción.
define('DBE_CAT_IDIOMA_BASE', 'es');
// Namespace de las rutas REST: /wp-json/dbe-catalogo/v1/.
define('DBE_CAT_NS', 'dbe-catalogo/v1');
// Tipos de contenido que disparan avisos y entran en /cambios.
define('DBE_CAT_TIPOS', ['bomba', 'marca', 'kit']);
// Campo ACF del texto alternativo de las imágenes (grupo «Opciones imagenes»): imagen_alt_{idioma}, salvo el español (nativo).
define('DBE_CAT_CAMPO_ALT', 'imagen_alt');

// Migración desde la v1.x (una sola vez): conserva el registro de borrados que usa /cambios.
if (get_option('dbe_catalogo_borrados', null) === null && is_array($dbe_viejo = get_option('catalogo_borrados', null))) {
    update_option('dbe_catalogo_borrados', $dbe_viejo, false);
}
unset($dbe_viejo);

/* ==================================================================
 * 1. SITIOS: claves automáticas
 * ================================================================== */
// Al guardar una ficha de Sitio, genera su clave API si todavía no tiene.
add_action('acf/save_post', function ($post_id) {
    if (get_post_type($post_id) !== 'sitio') return;
    if (!get_field('sitio_api_key', $post_id)) {
        update_field('sitio_api_key', wp_generate_password(32, false), $post_id);
    }
}, 20);

// Devuelve los IDs de los sitios publicados (los que tienen la clave activa).
function dbe_cat_sitios_activos() {
    return get_posts(['post_type' => 'sitio', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids']);
}

/* ==================================================================
 * 2. AUTENTICACIÓN: header X-DBE-Catalogo-Key
 * ================================================================== */
// Guarda (o lee) el ID del sitio autenticado durante la petición actual.
function dbe_cat_sitio($set = null) {
    static $sitio = null;
    if ($set !== null) $sitio = (int) $set;
    return $sitio;
}

// Valida la clave API de la petición y deja registrado qué sitio la hizo.
function dbe_cat_permiso(WP_REST_Request $req) {
    // Toma la clave del header (o de ?key= si está permitido para pruebas).
    $key = $req->get_header('x-dbe-catalogo-key');
    if (!$key && DBE_CATALOGO_KEY_EN_URL) $key = $req->get_param('key');
    if (!$key) {
        return new WP_Error('sin_clave', 'Falta el header X-DBE-Catalogo-Key.', ['status' => 401]);
    }
    // Busca un sitio publicado con esa clave.
    $ids = get_posts([
        'post_type' => 'sitio', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids',
        'meta_key' => 'sitio_api_key', 'meta_value' => sanitize_text_field($key),
    ]);
    if (!$ids) {
        return new WP_Error('clave_invalida', 'Clave inválida o sitio desactivado.', ['status' => 401]);
    }
    dbe_cat_sitio($ids[0]);
    return true;
}

/* ==================================================================
 * 3. REGLAS DEL SITIO → qué bombas, kits y marcas ve
 * ================================================================== */
// Convierte un valor de ACF (id, lista o vacío) en una lista de enteros sin ceros.
function dbe_cat_ids($valor) {
    return array_values(array_filter(array_map('intval', (array) $valor)));
}

// Deja solo los IDs cuyo contenido está publicado.
function dbe_cat_publicados(array $ids) {
    return array_values(array_filter($ids, fn($id) => get_post_status($id) === 'publish'));
}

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

// Enlace al fabricante de la marca, o null si falta.
function dbe_cat_marca_enlace_fabricante($marca_id) {
    return trim((string) get_field('marca_enlace_fabricante', $marca_id)) ?: null;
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

/* ==================================================================
 * 3B. IDIOMAS: ?idioma=es|en, con idioma por defecto por sitio
 * ================================================================== */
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

// Indica si un valor de ACF está vacío (null, false o texto en blanco).
function dbe_cat_vacio($valor) {
    return $valor === null || $valor === false || trim((string) (is_array($valor) ? '' : $valor)) === '';
}

// Lee un campo traducible de un post o término: campo_{idioma}, con respaldo al idioma base.
function dbe_cat_campo($base, $origen) {
    $idioma = dbe_cat_idioma();
    $valor  = get_field($base . '_' . $idioma, $origen);
    if (dbe_cat_vacio($valor) && $idioma !== DBE_CAT_IDIOMA_BASE) $valor = get_field($base . '_' . DBE_CAT_IDIOMA_BASE, $origen);
    return $valor;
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

/* ==================================================================
 * 4. FORMATO DE LAS RESPUESTAS
 * ================================================================== */
// Slug de un contenido (usa el slug deseado si el post aún no tiene uno definitivo).
function dbe_cat_slug($id) {
    return get_post_meta($id, '_wp_desired_post_slug', true) ?: get_post_field('post_name', $id);
}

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

// Logos de una marca como [{imagen, imagen_alt, tipo}] (lee marca_logo_imagen o, si no existe, el nombre anterior "imagen"; tipo = valor del select marca_logo_tipo).
function dbe_cat_marca_logos($id) {
    $logos = [];
    foreach (dbe_cat_filas(get_field('marca_logo', $id)) as $fila) {
        $valor  = $fila['marca_logo_imagen'] ?? ($fila['imagen'] ?? '');
        $imagen = dbe_cat_url_archivo($valor);
        if ($imagen !== '') $logos[] = ['imagen' => $imagen, 'imagen_alt' => dbe_cat_imagen_alt($valor), 'tipo' => dbe_cat_texto($fila['marca_logo_tipo'] ?? '')];
    }
    return $logos;
}

// Color de la marca como "#rrggbb" (selector de color de ACF); null si está vacío o no es un color válido.
function dbe_cat_marca_color($id) {
    return sanitize_hex_color((string) get_field('marca_color', $id)) ?: null;
}

// Registro de la marca como el texto de su opción en el ACF ("®" o "™"); null si no está registrada o no se eligió.
// Se lee la etiqueta del radio marca_registro (field_6b22db2ca2838): si cambia en el ACF, cambia en la API.
function dbe_cat_marca_registro($marca_id) {
    $valor = (string) get_field('marca_registro', $marca_id);
    if ($valor === '' || $valor === 'no_registrada') return null;
    $campo = function_exists('acf_get_field') ? acf_get_field('field_6b22db2ca2838') : null;
    return dbe_cat_texto($campo['choices'][$valor] ?? '');
}

// Portadas de una marca como [{imagen, imagen_alt, tipo}] (repeater marca_portada: marca_portada_imagen y el select marca_portada_tipo).
function dbe_cat_marca_portadas($id) {
    $portadas = [];
    foreach (dbe_cat_filas(get_field('marca_portada', $id)) as $fila) {
        $valor  = $fila['marca_portada_imagen'] ?? '';
        $imagen = dbe_cat_url_archivo($valor);
        if ($imagen !== '') $portadas[] = ['imagen' => $imagen, 'imagen_alt' => dbe_cat_imagen_alt($valor), 'tipo' => dbe_cat_texto($fila['marca_portada_tipo'] ?? '')];
    }
    return $portadas;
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

// Datos básicos de una marca (id, slug, nombre y primer logo).
function dbe_cat_marca_resumen($id) {
    if (!$id) return null;
    $logo = dbe_cat_marca_logos($id)[0] ?? [];
    return [
        'id'           => (int) $id,
        'slug'         => dbe_cat_slug($id),
        'marca_titulo' => get_the_title($id),
        'marca_logo'   => $logo['imagen'] ?? null,
        'marca_logo_alt' => $logo['imagen_alt'] ?? null,
        'marca_registro'          => dbe_cat_marca_registro($id),
        'marca_externa'           => dbe_cat_marca_externa($id),
        'marca_enlace_fabricante' => dbe_cat_marca_enlace_fabricante($id),
    ];
}

// Marca en su forma mínima para enlazarla: [slug, titulo, logo, logo_alt, registro, descripcion, externa, enlace_fabricante]
function dbe_cat_marca_enlace($marca_id) {
    $logo = dbe_cat_marca_logos($marca_id)[0] ?? [];
    return [
        'slug'        => dbe_cat_slug($marca_id),
        'titulo'      => get_the_title($marca_id),
        'logo'        => $logo['imagen'] ?? null,
        'logo_alt'    => $logo['imagen_alt'] ?? null,
        'registro'    => dbe_cat_marca_registro($marca_id),
        'descripcion' => dbe_cat_texto(dbe_cat_campo('marca_descripcion_corta', $marca_id)),
        'externa'     => dbe_cat_marca_externa($marca_id),
        'enlace_fabricante' => dbe_cat_marca_enlace_fabricante($marca_id),
    ];
}

// URL de un campo de imagen o archivo (acepta URL, array de ACF o ID de adjunto), con ?v= de la fecha del archivo.
function dbe_cat_url_archivo($valor) {
    if (is_array($valor))                    $url = (string) ($valor['url'] ?? '');
    elseif (is_numeric($valor) && $valor)    $url = (string) wp_get_attachment_url((int) $valor);
    else                                     $url = (string) $valor;
    return dbe_cat_url_con_version($url);
}

// Agrega ?v=<fecha de modificación del archivo, dmYHis en la zona horaria del sitio> a una URL de wp-content/uploads,
// para que el navegador o un CDN no muestren la copia vieja de un archivo reemplazado (ej. ?v=02122026153045).
// Si la URL no es de uploads o el archivo no existe en el disco, se devuelve tal cual.
function dbe_cat_url_con_version($url) {
    static $subidas = null;
    if ($url === '') return '';
    if ($subidas === null) $subidas = wp_upload_dir(null, false);
    // Se compara sin el protocolo (http/https) para no fallar si la URL guardada usa el otro.
    $base     = preg_replace('#^https?:#i', '', untrailingslashit((string) $subidas['baseurl']));
    $sin_prot = preg_replace('#^https?:#i', '', strtok($url, '?#'));
    if ($base === '' || strpos($sin_prot, $base . '/') !== 0) return $url;
    $relativo = rawurldecode(substr($sin_prot, strlen($base)));
    if (strpos($relativo, '..') !== false) return $url;   // nunca salir de la carpeta de uploads
    $archivo = untrailingslashit((string) $subidas['basedir']) . $relativo;
    $fecha   = is_file($archivo) ? filemtime($archivo) : false;
    if (!$fecha) return $url;
    return $url . (strpos($url, '?') === false ? '?' : '&') . 'v=' . wp_date('dmYHis', $fecha);
}

// ID del adjunto de un campo de imagen (acepta URL, array de ACF o ID); 0 si no es de la Biblioteca de medios.
// Los campos devuelven la URL, así que se busca el adjunto por ella (una vez por URL en cada petición).
function dbe_cat_adjunto_id($valor) {
    static $por_url = [];
    if (is_array($valor))   return (int) ($valor['ID'] ?? ($valor['id'] ?? 0));
    if (is_numeric($valor)) return (int) $valor;
    $url = preg_replace('/[?#].*$/', '', trim((string) $valor));
    if ($url === '') return 0;
    if (!isset($por_url[$url])) $por_url[$url] = (int) attachment_url_to_postid($url);
    return $por_url[$url];
}

// Texto alternativo de una imagen en el idioma de la petición: el español es el «Texto alternativo» nativo de
// WordPress (_wp_attachment_image_alt) y los demás idiomas, el campo ACF imagen_alt_{idioma} del adjunto
// (grupo «Opciones imagenes»), con respaldo al español. null si no hay texto o la imagen no es un adjunto.
function dbe_cat_imagen_alt($valor) {
    $adjunto_id = dbe_cat_adjunto_id($valor);
    if (!$adjunto_id) return null;
    $idioma = dbe_cat_idioma();
    $alt    = $idioma !== DBE_CAT_IDIOMA_BASE ? get_field(DBE_CAT_CAMPO_ALT . '_' . $idioma, $adjunto_id) : '';
    if (dbe_cat_vacio($alt)) $alt = get_post_meta($adjunto_id, '_wp_attachment_image_alt', true);
    return dbe_cat_texto($alt);
}

// Foto de la bomba: la primera imagen de la galería, como {url, alt}.
function dbe_cat_bomba_foto(array $galeria) {
    foreach ($galeria as $fila) {
        if (!empty($fila['bomba_galeria_imagen'])) {
            return ['url' => dbe_cat_url_archivo($fila['bomba_galeria_imagen']) ?: null, 'alt' => dbe_cat_imagen_alt($fila['bomba_galeria_imagen'])];
        }
    }
    return ['url' => null, 'alt' => null];
}

// Resumen de una bomba (el que se entrega en los listados).
function dbe_cat_bomba_resumen($id) {
    $foto = dbe_cat_bomba_foto(dbe_cat_filas(get_field('bomba_galeria', $id)));
    return [
        'id'                 => (int) $id,
        'slug'               => dbe_cat_slug($id),
        'bomba_titulo'       => get_the_title($id),
        'bomba_titulo_corto' => dbe_cat_texto(dbe_cat_campo('bomba_titulo_corto', $id)),
        'bomba_titulo_largo' => dbe_cat_texto(dbe_cat_campo('bomba_titulo_largo', $id)),
        'bomba_foto'         => $foto['url'],
        'bomba_foto_alt'     => $foto['alt'],
        'bomba_marca'        => dbe_cat_marca_resumen((int) get_field('bomba_marca', $id)),
        'bomba_categoria'    => dbe_cat_terminos($id, 'bomba_categoria'),
        'updated_at'         => get_post_modified_time('c', true, $id),
    ];
}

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

// Ficha completa de una bomba: resumen + galería, especificaciones, secciones, kits y equivalentes.
function dbe_cat_bomba_completa($id) {
    $datos = dbe_cat_bomba_resumen($id);
    $kits  = dbe_cat_publicados(dbe_cat_ids(get_field('bomba_kits', $id)));
    $datos['idioma'] = dbe_cat_idioma();   // idioma aplicado a los textos de esta ficha

    // Datos propios de la ficha: descripción (traducible), nomenclatura y botones extras con enlace.
    // Editores visuales (wysiwyg): ya traen sus etiquetas, así que usan dbe_cat_html() y no agregan <br>.
    $datos['bomba_descripcion']  = dbe_cat_html(dbe_cat_campo('bomba_descripcion', $id));
    $datos['bomba_descripcion_larga'] = dbe_cat_html(dbe_cat_campo('bomba_descripcion_larga', $id));
    $datos['bomba_nomenclatura'] = dbe_cat_texto(get_field('bomba_nomenclatura', $id));
    $datos['bomba_botones_extras'] = dbe_cat_botones_extras($id, 'bomba_botones_extras');

    // Galería de imágenes (textos en el idioma de la petición).
    $datos['bomba_galeria'] = array_map(fn($foto) => [
        'imagen'      => dbe_cat_url_archivo($foto['bomba_galeria_imagen'] ?? '') ?: null,
        'imagen_alt'  => dbe_cat_imagen_alt($foto['bomba_galeria_imagen'] ?? ''),
        'titulo'      => dbe_cat_texto(dbe_cat_fila($foto, 'bomba_galeria_titulo')),
        'descripcion' => dbe_cat_texto(dbe_cat_fila($foto, 'bomba_galeria_descripcion')),
    ], dbe_cat_filas(get_field('bomba_galeria', $id)));

    // Especificaciones (repeater "bomba_grupos"). Cada clave es el nombre ACF sin el prefijo del padre.
    // "tipo" es solo un identificador (especificaciones, capacidades, construccion, dimensiones, adicional).
    $datos['bomba_grupos'] = array_map(fn($grupo) => [
        'variante' => dbe_cat_texto(dbe_cat_fila($grupo, 'bomba_grupos_variante')),
        'tipo'     => dbe_cat_texto($grupo['bomba_grupos_tipo'] ?? '') ?? 'especificaciones',
        'items'    => array_map(fn($item) => [
            'etiqueta'  => dbe_cat_texto(dbe_cat_fila($item, 'bomba_grupos_items_etiqueta')),
            'valor'     => dbe_cat_texto(dbe_cat_fila($item, 'bomba_grupos_items_valor')),
            'destacado' => !empty($item['bomba_grupos_items_destacado']),
        ], dbe_cat_filas($grupo['bomba_grupos_items'] ?? [])),
        'nota'     => dbe_cat_texto(dbe_cat_fila($grupo, 'bomba_grupos_nota')),
    ], dbe_cat_filas(get_field('bomba_grupos', $id)));

    // Secciones de imágenes (Curva, Explotado, Repuestos, Dimensiones...)
    $datos['bomba_secciones'] = array_map(fn($seccion) => [
        'titulo'   => dbe_cat_texto(dbe_cat_fila($seccion, 'bomba_secciones_titulo')),
        'imagenes' => array_map(fn($imagen) => [
            'foto'        => dbe_cat_url_archivo($imagen['bomba_secciones_imagenes_foto'] ?? '') ?: null,
            'foto_alt'    => dbe_cat_imagen_alt($imagen['bomba_secciones_imagenes_foto'] ?? ''),
            'titulo'      => dbe_cat_texto(dbe_cat_fila($imagen, 'bomba_secciones_imagenes_titulo')),
            'descripcion' => dbe_cat_texto(dbe_cat_fila($imagen, 'bomba_secciones_imagenes_descripcion')),
        ], dbe_cat_filas($seccion['bomba_secciones_imagenes'] ?? [])),
    ], dbe_cat_filas(get_field('bomba_secciones', $id)));

    // Documentos descargables (fichas técnicas, manuales...): solo las filas que tienen archivo.
    $datos['bomba_documentos'] = array_values(array_filter(array_map(fn($documento) => [
        'titulo'  => dbe_cat_texto(dbe_cat_fila($documento, 'bomba_documento_titulo')),
        'imagen'  => dbe_cat_url_archivo($documento['bomba_documento_imagen'] ?? '') ?: null,
        'imagen_alt' => dbe_cat_imagen_alt($documento['bomba_documento_imagen'] ?? ''),
        'archivo' => dbe_cat_url_archivo($documento['bomba_documento_archivo'] ?? ''),
    ], dbe_cat_filas(get_field('bomba_documentos', $id))), fn($item) => $item['archivo'] !== ''));

    // Kits relacionados y bombas equivalentes (solo las publicadas).
    $datos['bomba_kits']         = array_map('dbe_cat_kit_resumen', $kits);
    $datos['bomba_equivalentes'] = array_map(
        fn($equivalente_id) => ['slug' => dbe_cat_slug($equivalente_id), 'bomba_titulo' => get_the_title($equivalente_id)],
        dbe_cat_publicados(dbe_cat_ids(get_field('bomba_equivalentes', $id)))
    );
    return $datos;
}

/* ==================================================================
 * 5. CACHÉ: se invalida entera al guardar cualquier dato del catálogo
 * ================================================================== */
// Devuelve el resultado guardado en caché o lo calcula con $fn y lo guarda (por sitio + ruta).
function dbe_cat_cache($clave, callable $fn) {
    $version         = (int) get_option('dbe_catalogo_cache_ver', 1);
    $clave_transient = 'dbe_cat_' . md5(DBE_CAT_VERSION . '|' . $version . '|' . dbe_cat_sitio() . '|' . $clave);
    $respuesta       = get_transient($clave_transient);
    if ($respuesta !== false) return $respuesta;
    $respuesta = $fn();
    if (!is_wp_error($respuesta)) set_transient($clave_transient, $respuesta, DBE_CATALOGO_CACHE_TTL);
    return $respuesta;
}

// Invalida toda la caché subiendo el número de versión que forma parte de la clave.
function dbe_cat_cache_limpiar() {
    update_option('dbe_catalogo_cache_ver', (int) get_option('dbe_catalogo_cache_ver', 1) + 1, false);
}

/* ==================================================================
 * 6. ENDPOINTS
 * ================================================================== */
// Paginación opcional de un listado (/bombas, /kits): ?por_pagina=12&pagina=2.
// Sin ?por_pagina= devuelve la lista completa, como siempre. Con él, devuelve
// {paginacion: {total_items, total_paginas, pagina, por_pagina, anterior, siguiente}, items}
// y arma los resúmenes solo de los IDs de la página pedida.
// anterior / siguiente: número de página o null si no hay. Una página fuera de rango trae items: [],
// los totales reales, y anterior apunta a la última página real (para poder volver).
function dbe_cat_paginar(WP_REST_Request $req, array $ids, callable $armar) {
    $ids = array_values($ids);
    $por_pagina_pedida = $req->get_param('por_pagina');
    if ($por_pagina_pedida === null || $por_pagina_pedida === '') return array_map($armar, $ids);
    $por_pagina = min(DBE_CAT_POR_PAGINA_MAX, max(1, (int) $por_pagina_pedida));
    $pagina     = max(1, (int) $req->get_param('pagina'));
    $total      = count($ids);
    $paginas    = max(1, (int) ceil($total / $por_pagina));
    return [
        'paginacion' => [
            'total_items'   => $total,
            'total_paginas' => $paginas,
            'pagina'        => $pagina,
            'por_pagina'    => $por_pagina,
            'anterior'      => $pagina > 1 ? min($pagina - 1, $paginas) : null,
            'siguiente'     => $pagina < $paginas ? $pagina + 1 : null,
        ],
        'items'      => array_map($armar, array_slice($ids, ($pagina - 1) * $por_pagina, $por_pagina)),
    ];
}

// Registra una ruta GET protegida por clave, con caché opcional y cabecera Cache-Control.
function dbe_cat_ruta($ruta, callable $fn, $cachear = true) {
    register_rest_route(DBE_CAT_NS, $ruta, [
        'methods'             => 'GET',
        'permission_callback' => 'dbe_cat_permiso',
        'callback'            => function (WP_REST_Request $req) use ($ruta, $fn, $cachear) {
            // Resuelve el idioma de la petición (?idioma= o el del sitio) antes de armar la respuesta.
            $idioma = dbe_cat_idioma(dbe_cat_resolver_idioma(dbe_cat_sitio(), $req->get_param('idioma')));
            // La clave de caché incluye la ruta, el idioma ya resuelto y los demás parámetros (sin ?key= ni ?idioma=).
            $parametros = $req->get_query_params();
            unset($parametros['key'], $parametros['idioma']);
            ksort($parametros);
            $clave = $ruta . '|' . $idioma . '|' . wp_json_encode($req->get_url_params()) . wp_json_encode($parametros);
            // Un error fatal al armar la respuesta se devuelve como JSON (500) con el detalle, en vez de la página de error de WordPress.
            try {
                $data = $cachear ? dbe_cat_cache($clave, fn() => $fn($req)) : $fn($req);
            } catch (Throwable $error) {
                error_log('[dbe-catalogo] ' . $ruta . ': ' . $error->getMessage() . ' en ' . $error->getFile() . ':' . $error->getLine());
                return new WP_Error('error_interno', get_class($error) . ': ' . $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')', ['status' => 500]);
            }
            if (is_wp_error($data)) return $data;
            $res = rest_ensure_response($data);
            $res->header('Cache-Control', 'private, max-age=300');
            $res->header('Content-Language', $idioma);
            return $res;
        },
    ]);
}

// Registra todas las rutas del catálogo cuando WordPress inicia la API REST.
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

    // Listado de bombas: ?categoria=metalicas&marca=fta-pump&tecnologia=diafragma (paginable: ?por_pagina=12&pagina=1)
    dbe_cat_ruta('/bombas', function (WP_REST_Request $req) {
        $extra = ['fields' => 'ids'];
        // Filtro opcional por categoría (slug).
        if ($categoria_pedida = $req->get_param('categoria')) {
            // Acepta el slug nativo (metalicas) o el traducido (metalic); si no existe, no devuelve nada.
            $termino = dbe_cat_resolver_termino($categoria_pedida, 'bomba_categoria');
            $extra['tax_query'] = [['taxonomy' => 'bomba_categoria', 'field' => 'term_id', 'terms' => [$termino ? $termino->term_id : -1]]];
        }
        // Filtro opcional por marca (slug); si no existe, no devuelve nada.
        if ($marca_pedida = $req->get_param('marca')) {
            $marca = get_page_by_path(sanitize_title($marca_pedida), OBJECT, 'marca');
            $extra['meta_query'][] = ['key' => 'bomba_marca', 'value' => $marca ? $marca->ID : -1];
        }
        // Filtro opcional por tecnología: bombas cuya marca (visible) tiene esa tecnología.
        if ($tecnologia_pedida = $req->get_param('tecnologia')) {
            $marcas = dbe_cat_marcas_con_tecnologia($tecnologia_pedida, dbe_cat_sitio());
            $extra['meta_query'][] = ['key' => 'bomba_marca', 'value' => $marcas ?: [-1], 'compare' => 'IN'];
        }
        return dbe_cat_paginar($req, get_posts(dbe_cat_query_bombas(dbe_cat_sitio(), $extra)), 'dbe_cat_bomba_resumen');
    });

    // Ficha completa: /bombas/f05m
    dbe_cat_ruta('/bombas/(?P<slug>[a-zA-Z0-9_\-]+)', function (WP_REST_Request $req) {
        $ids = get_posts(dbe_cat_query_bombas(dbe_cat_sitio(), ['name' => sanitize_title($req['slug']), 'fields' => 'ids']));
        return $ids ? dbe_cat_bomba_completa($ids[0])
                    : new WP_Error('no_encontrada', 'Bomba no encontrada.', ['status' => 404]);
    });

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

    // Cambios desde una fecha (respaldo si se pierde un aviso): ?desde=2026-11-12T00:00:00Z
    dbe_cat_ruta('/cambios', function (WP_REST_Request $req) {
        $desde = strtotime((string) $req->get_param('desde'));
        if (!$desde) return new WP_Error('desde_invalido', 'Indica ?desde= con una fecha ISO.', ['status' => 400]);
        // Contenidos modificados desde esa fecha, en cualquier estado.
        $ids = get_posts([
            'post_type' => DBE_CAT_TIPOS, 'posts_per_page' => -1, 'fields' => 'ids',
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future', 'trash'],
            'date_query' => [['column' => 'post_modified_gmt', 'after' => gmdate('Y-m-d H:i:s', $desde)]],
        ]);
        $cambios = array_map(fn($id) => [
            'tipo' => get_post_type($id), 'id' => (int) $id, 'slug' => dbe_cat_slug($id),
            'accion' => get_post_status($id) === 'publish' ? 'actualizado' : 'retirado',
            'updated_at' => get_post_modified_time('c', true, $id),
        ], $ids);
        // Se suman los borrados definitivos, que ya no existen para consultarlos.
        foreach ((array) get_option('dbe_catalogo_borrados', []) as $borrado) {
            if (strtotime($borrado['updated_at']) > $desde) $cambios[] = $borrado;
        }
        // Y el cambio de reglas de la propia ficha del sitio.
        if (get_post_modified_time('U', true, dbe_cat_sitio()) > $desde) {
            $cambios[] = ['tipo' => 'sitio', 'id' => dbe_cat_sitio(), 'slug' => null, 'accion' => 'reglas', 'updated_at' => get_post_modified_time('c', true, dbe_cat_sitio())];
        }
        return $cambios;
    }, false);
});

/* ==================================================================
 * 7. AVISOS (WEBHOOKS)
 * ================================================================== */
// Arma el contenido de un aviso: qué cambió, de qué contenido y cuándo.
function dbe_cat_payload($post, $accion) {
    return ['tipo' => $post->post_type, 'id' => (int) $post->ID, 'slug' => dbe_cat_slug($post->ID),
            'accion' => $accion, 'updated_at' => gmdate('c')];
}

// Lista de avisos pendientes de esta petición: dbe_cat_cola() la lee, dbe_cat_cola($item) agrega, dbe_cat_cola(null, true) la vacía.
function dbe_cat_cola($item = null, $vaciar = false) {
    static $cola = [];
    if ($vaciar) { $pendientes = $cola; $cola = []; return $pendientes; }
    if ($item !== null) $cola[] = $item;
    return $cola;
}

// Pone en la cola de esta petición un aviso para cada sitio que tenga webhook (una sola vez por cambio).
function dbe_cat_avisar(array $sitios, array $payload) {
    static $hecho = [];
    // Evita repetir el mismo aviso si WordPress guarda el post más de una vez.
    $firma = $payload['tipo'] . $payload['id'] . $payload['accion'];
    if (isset($hecho[$firma])) return;
    $hecho[$firma] = true;
    foreach ($sitios as $sitio_id) {
        if (get_field('sitio_webhook_url', $sitio_id)) dbe_cat_cola([(int) $sitio_id, $payload]);
    }
    // La cola se envía al terminar la petición (se registra una sola vez).
    if (!has_action('shutdown', 'dbe_cat_enviar_cola')) add_action('shutdown', 'dbe_cat_enviar_cola', 5);
}

// Envía los avisos en cola al terminar la petición, sin depender de WP-Cron; si uno falla, programa el reintento.
function dbe_cat_enviar_cola() {
    $cola = dbe_cat_cola(null, true);
    if (!$cola) return;
    // Responde al navegador primero (si el servidor lo permite) para no hacer esperar al editor.
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    foreach ($cola as $item) {
        [$sitio, $payload] = $item;
        $resultado = dbe_cat_enviar_webhook($sitio, $payload);
        // Si falla, el reintento 2 sale por WP-Cron a los 5 min (el 3 a los 10 min).
        if (strpos($resultado, 'HTTP 2') !== 0) {
            wp_schedule_single_event(time() + 300, 'dbe_catalogo_webhook', [$sitio, $payload, 2]);
        }
    }
}

// Envía el aviso por POST firmado (HMAC-SHA256 con la clave del sitio) y anota el resultado.
function dbe_cat_enviar_webhook($sitio_id, array $payload) {
    $url = get_field('sitio_webhook_url', $sitio_id);
    if (!$url) return 'sin URL de webhook';
    $body = wp_json_encode($payload);
    $res  = wp_remote_post($url, [
        'timeout' => 10,
        'headers' => [
            'Content-Type'     => 'application/json',
            'X-DBE-Catalogo-Firma' => hash_hmac('sha256', $body, (string) get_field('sitio_api_key', $sitio_id)),
        ],
        'body' => $body,
    ]);
    $code  = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
    $texto = $code ? "HTTP $code" : 'error: ' . $res->get_error_message();
    // Guarda el resultado para mostrarlo como "Último aviso" en la ficha del sitio.
    update_post_meta($sitio_id, '_dbe_catalogo_ultimo_webhook',
        wp_date('Y-m-d H:i') . " · {$payload['tipo']} {$payload['accion']} · $texto");
    return $texto;
}

// Tarea de WP-Cron solo para REINTENTOS: reenvía el aviso fallido (intentos 2 y 3, a los 5 y 10 min).
add_action('dbe_catalogo_webhook', function ($sitio_id, $payload, $intento) {
    if (get_post_status($sitio_id) !== 'publish') return;
    $resultado = dbe_cat_enviar_webhook($sitio_id, $payload);
    $ok = strpos($resultado, 'HTTP 2') === 0;
    if (!$ok && $intento < 3) {
        wp_schedule_single_event(time() + 300 * $intento, 'dbe_catalogo_webhook', [$sitio_id, $payload, $intento + 1]);
    }
}, 10, 3);

// Guardar, publicar, despublicar, papelera, restaurar (después de que ACF guarda: prioridad 99)
add_action('save_post', function ($id, $post) {
    // Ignora revisiones, autoguardados y borradores automáticos.
    if (wp_is_post_revision($id) || wp_is_post_autosave($id) || $post->post_status === 'auto-draft') return;
    // Un Sitio publicado avisa solo a sí mismo que cambiaron sus reglas.
    if ($post->post_type === 'sitio') {
        dbe_cat_cache_limpiar();
        if ($post->post_status === 'publish') dbe_cat_avisar([$id], dbe_cat_payload($post, 'reglas'));
        return;
    }
    if (!in_array($post->post_type, DBE_CAT_TIPOS, true)) return;
    // Bomba, marca o kit: limpia la caché y avisa a todos los sitios activos.
    dbe_cat_cache_limpiar();
    dbe_cat_avisar(dbe_cat_sitios_activos(), dbe_cat_payload($post, $post->post_status === 'publish' ? 'actualizado' : 'retirado'));
}, 99, 2);

// Borrado definitivo
add_action('before_delete_post', function ($id) {
    $post = get_post($id);
    if (!$post || !in_array($post->post_type, DBE_CAT_TIPOS, true)) return;
    $aviso = dbe_cat_payload($post, 'retirado');
    // Anota el borrado (máx. 500) para que /cambios pueda informarlo después.
    $log = array_slice(array_merge([$aviso], (array) get_option('dbe_catalogo_borrados', [])), 0, 500);
    update_option('dbe_catalogo_borrados', $log, false);
    dbe_cat_cache_limpiar();
    dbe_cat_avisar(dbe_cat_sitios_activos(), $aviso);
});

// Categorías: al crear, editar o borrar un término, limpia la caché y avisa a los sitios.
foreach (['bomba_categoria', 'kit_categoria', 'marca_tecnologia'] as $taxonomia) {
    foreach (['created_', 'edited_', 'delete_'] as $evento) {
        add_action($evento . $taxonomia, function ($term_id) use ($taxonomia) {
            dbe_cat_cache_limpiar();
            dbe_cat_avisar(dbe_cat_sitios_activos(), ['tipo' => $taxonomia, 'id' => (int) $term_id, 'slug' => '',
                'accion' => 'actualizado', 'updated_at' => gmdate('c')]);
        });
    }
}

// Orden manual (arrastrar y soltar): los plugins de orden guardan menu_order por AJAX directo en la base de datos,
// sin pasar por save_post, así que sin esto la API seguiría entregando el orden viejo hasta que venza la caché.
// Acciones AJAX de Post Types Order / Category Order and Taxonomy Terms Order (update-custom-type-order*,
// update-taxonomy-order) y de Simple Custom Post Order / Intuitive Custom Post Order (update-menu-order*).
// Se registra al inicio (prioridad 1) y se ejecuta al terminar la petición, cuando el orden ya quedó guardado.
foreach (['update-custom-type-order', 'update-custom-type-order-archive', 'update-taxonomy-order',
          'update-menu-order', 'update-menu-order-tags'] as $accion_orden) {
    add_action('wp_ajax_' . $accion_orden, function () {
        if (!has_action('shutdown', 'dbe_cat_orden_cambiado')) add_action('shutdown', 'dbe_cat_orden_cambiado', 1);
    }, 1);
}

// Limpia la caché y avisa a los sitios que cambió el orden (tipo "orden": el aviso no se refiere a un contenido).
function dbe_cat_orden_cambiado() {
    dbe_cat_cache_limpiar();
    dbe_cat_avisar(dbe_cat_sitios_activos(), ['tipo' => 'orden', 'id' => 0, 'slug' => null,
        'accion' => 'actualizado', 'updated_at' => gmdate('c')]);
}

// Imágenes y archivos (adjuntos): borrar o reemplazar uno cambia lo que entrega la API (una URL que deja de existir
// o un ?v= nuevo), pero no pasa por save_post de la bomba, marca o kit. Se limpia la caché y se avisa a los sitios.
function dbe_cat_adjunto_cambiado($adjunto_id, $accion) {
    $adjunto = get_post($adjunto_id);
    if (!$adjunto || $adjunto->post_type !== 'attachment') return;
    dbe_cat_cache_limpiar();
    dbe_cat_avisar(dbe_cat_sitios_activos(), dbe_cat_payload($adjunto, $accion));
}

// Adjuntos creados en esta petición: al subir un archivo nuevo WordPress también guarda sus metadatos,
// y eso no debe avisar (un archivo nuevo no cambia nada hasta que se elige en un campo y se guarda el contenido).
function dbe_cat_adjuntos_nuevos($adjunto_id = null) {
    static $nuevos = [];
    if ($adjunto_id !== null) $nuevos[(int) $adjunto_id] = true;
    return $nuevos;
}
add_action('add_attachment', 'dbe_cat_adjuntos_nuevos');

// Adjuntos que se borran en esta petición: al borrarlos, WordPress también borra sus metadatos (el alt incluido),
// y eso no debe sumar un aviso «actualizado» al «retirado».
function dbe_cat_adjuntos_borrados($adjunto_id = null) {
    static $borrados = [];
    if ($adjunto_id !== null) $borrados[(int) $adjunto_id] = true;
    return $borrados;
}

// Borrado de un adjunto desde la Biblioteca de medios.
add_action('delete_attachment', function ($adjunto_id) {
    dbe_cat_adjuntos_borrados($adjunto_id);
    dbe_cat_adjunto_cambiado($adjunto_id, 'retirado');
});

// Archivo de un adjunto existente reemplazado o editado (editor de imágenes, plugins de reemplazo, regenerar miniaturas).
add_filter('wp_update_attachment_metadata', function ($metadatos, $adjunto_id) {
    if (!isset(dbe_cat_adjuntos_nuevos()[(int) $adjunto_id])) dbe_cat_adjunto_cambiado($adjunto_id, 'actualizado');
    return $metadatos;
}, 10, 2);

// Texto alternativo de una imagen editado (nativo en español o imagen_alt_{idioma} de ACF): cambia lo que entrega
// la API (*_alt) sin pasar por save_post del contenido. update_metadata solo dispara estas acciones si el valor cambió.
// Se ignoran los adjuntos recién subidos (todavía no están en ningún campo) y los que se están borrando.
function dbe_cat_alt_cambiado($meta_id, $adjunto_id, $meta_clave) {
    $claves = ['_wp_attachment_image_alt'];
    foreach (DBE_CAT_IDIOMAS as $idioma) {
        if ($idioma !== DBE_CAT_IDIOMA_BASE) $claves[] = DBE_CAT_CAMPO_ALT . '_' . $idioma;
    }
    if (!in_array($meta_clave, $claves, true)) return;
    if (isset(dbe_cat_adjuntos_nuevos()[(int) $adjunto_id]) || isset(dbe_cat_adjuntos_borrados()[(int) $adjunto_id])) return;
    dbe_cat_adjunto_cambiado($adjunto_id, 'actualizado');
}
add_action('added_post_meta', 'dbe_cat_alt_cambiado', 10, 3);
add_action('updated_post_meta', 'dbe_cat_alt_cambiado', 10, 3);
add_action('deleted_post_meta', fn($meta_ids, $adjunto_id, $meta_clave) => dbe_cat_alt_cambiado(0, $adjunto_id, $meta_clave), 10, 3);

// Plugin «Enable Media Replace»: avisa al terminar el reemplazo (por si no actualiza los metadatos).
add_action('enable-media-replace-upload-done', function ($url_nueva, $url_anterior = '', $adjunto_id = 0) {
    if ($adjunto_id) dbe_cat_adjunto_cambiado($adjunto_id, 'actualizado');
}, 10, 3);

/* ==================================================================
 * 8. VALIDACIÓN: el código del kit (título) no se repite
 * ================================================================== */
// Si el código de un kit ya existe en otro kit, lo deja como borrador y avisa en el panel.
add_filter('wp_insert_post_data', function ($data, $postarr) {
    if ($data['post_type'] !== 'kit' || in_array($data['post_status'], ['auto-draft', 'trash', 'draft'], true)) return $data;
    $codigo = trim(wp_unslash($data['post_title']));
    if ($codigo === '') return $data;
    global $wpdb;
    // Busca otro kit (distinto de este) con el mismo título.
    $duplicado = $wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'kit' AND post_status NOT IN ('trash','auto-draft','inherit')
         AND post_title = %s AND ID <> %d LIMIT 1", $codigo, (int) ($postarr['ID'] ?? 0)));
    if ($duplicado) {
        $data['post_status'] = 'draft';
        dbe_cat_aviso_admin('warning', sprintf('El código «%s» ya existe en otro kit. Este kit quedó como borrador.', $codigo));
    }
    return $data;
}, 10, 2);

// El slug traducido de una categoría no puede repetirse ni chocar con el slug nativo de otra de la misma taxonomía.
add_filter('acf/validate_value', function ($valido, $valor, $campo) {
    if ($valido !== true || !preg_match('/^(bomba_categoria|kit_categoria|marca_tecnologia)_slug_[a-z]{2}$/', (string) ($campo['name'] ?? ''), $coincidencias)) return $valido;
    $taxonomia = $coincidencias[1];
    $slug = sanitize_title((string) $valor);
    if ($slug === '') return $valido;
    $propio = isset($_POST['tag_ID']) ? (int) $_POST['tag_ID'] : 0; // término que se está editando
    $nativo = get_term_by('slug', $slug, $taxonomia);
    if ($nativo && (int) $nativo->term_id !== $propio) return 'Ese slug ya lo usa otra categoría.';
    $otro = get_terms(['taxonomy' => $taxonomia, 'hide_empty' => false, 'exclude' => $propio ? [$propio] : [], 'number' => 1,
        'meta_query' => [['key' => $campo['name'], 'value' => $slug]]]);
    if ($otro && !is_wp_error($otro)) return 'Ese slug ya lo usa otra categoría.';
    return $valido;
}, 10, 3);

/* ==================================================================
 * 9. API NATIVA CERRADA para el público
 * ================================================================== */
// Rechaza las rutas nativas de WordPress de estos contenidos a quien no pueda editar.
add_filter('rest_pre_dispatch', function ($res, $server, $req) {
    if (!DBE_CATALOGO_CERRAR_API_NATIVA || current_user_can('edit_posts')) return $res;
    if (preg_match('#^/wp/v2/(bomba|marca|kit|sitio|bomba_categoria|kit_categoria|marca_tecnologia)(/|$)#', $req->get_route())) {
        return new WP_Error('rest_forbidden', 'Usa /wp-json/' . DBE_CAT_NS . '/', ['status' => 401]);
    }
    return $res;
}, 10, 3);

/* ==================================================================
 * 10. PANEL: caja de pruebas en cada Sitio + avisos
 * ================================================================== */
// Guarda un mensaje para mostrarlo una vez en el panel al usuario actual.
function dbe_cat_aviso_admin($tipo, $msg) {
    set_transient('dbe_catalogo_aviso_' . get_current_user_id(), [$tipo, $msg], 60);
}

// Muestra (y borra) el mensaje pendiente del usuario en el panel de administración.
add_action('admin_notices', function () {
    $clave = 'dbe_catalogo_aviso_' . get_current_user_id();
    if ($aviso = get_transient($clave)) {
        delete_transient($clave);
        printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($aviso[0]), esc_html($aviso[1]));
    }
});

// Caja lateral "Conexión y pruebas" en la ficha de cada Sitio.
add_action('add_meta_boxes_sitio', function () {
    add_meta_box('dbe_catalogo_pruebas', 'Conexión y pruebas', function ($post) {
        $key = get_field('sitio_api_key', $post->ID);
        if (!$key) { echo '<p>Publica el sitio para generar su clave.</p>'; return; }
        // URL base de la API y comando curl listo para probar.
        $base = rest_url(DBE_CAT_NS . '/');
        echo '<p><strong>Base de la API</strong><br><code style="word-break:break-all">' . esc_html($base) . '</code></p>';
        echo '<p><strong>Prueba con curl</strong><br><code style="word-break:break-all">'
           . esc_html('curl -H "X-DBE-Catalogo-Key: ' . $key . '" ' . $base . 'estado') . '</code></p>';
        // Enlace para abrir /estado en el navegador (solo si se permite ?key=).
        if (DBE_CATALOGO_KEY_EN_URL) {
            echo '<p><a href="' . esc_url(add_query_arg('key', $key, $base . 'estado')) . '" target="_blank">Abrir /estado en el navegador</a></p>';
        }
        // Resultado del último aviso enviado a este sitio.
        $ultimo = get_post_meta($post->ID, '_dbe_catalogo_ultimo_webhook', true);
        echo '<p><strong>Último aviso</strong><br>' . esc_html($ultimo ?: 'Ninguno todavía') . '</p>';
        // Botón de aviso de prueba (solo si el sitio tiene webhook).
        if (get_field('sitio_webhook_url', $post->ID)) {
            $url = wp_nonce_url(admin_url('admin-post.php?action=dbe_catalogo_probar_webhook&sitio=' . $post->ID), 'dbe_catalogo_probar_' . $post->ID);
            echo '<p><a class="button" href="' . esc_url($url) . '">Enviar aviso de prueba</a></p>';
        }
    }, 'sitio', 'side');
});

// Acción del botón "Enviar aviso de prueba": envía el aviso y vuelve a la ficha con el resultado.
add_action('admin_post_dbe_catalogo_probar_webhook', function () {
    $id = (int) ($_GET['sitio'] ?? 0);
    check_admin_referer('dbe_catalogo_probar_' . $id);
    if (!current_user_can('edit_post', $id)) wp_die('Sin permiso.');
    $resultado = dbe_cat_enviar_webhook($id, ['tipo' => 'prueba', 'id' => 0, 'slug' => '', 'accion' => 'prueba', 'updated_at' => gmdate('c')]);
    dbe_cat_aviso_admin(strpos($resultado, 'HTTP 2') === 0 ? 'success' : 'error', 'Aviso de prueba: ' . $resultado);
    wp_safe_redirect(get_edit_post_link($id, 'url'));
    exit;
});

/* ==================================================================
 * 11. CÓDIGO EXTRA DEL SITIO: viaja codificado desde el panel
 * ================================================================== */
define('DBE_CAT_CAMPO_CODIGO_EXTRA', 'field_6b09d0e442371');   // clave ACF de sitio_codigo_extra
define('DBE_CAT_PREFIJO_CODIFICADO', 'b64:');

// Decodifica el valor y solo deja cambiarlo a quien puede escribir HTML sin filtrar (por defecto, el
// administrador): este código se inserta en las páginas de los sitios.
add_filter('acf/update_value/key=' . DBE_CAT_CAMPO_CODIGO_EXTRA, function ($valor, $post_id) {
    $valor    = (string) $valor;
    $anterior = (string) get_post_meta($post_id, 'sitio_codigo_extra', true);
    if (strpos($valor, DBE_CAT_PREFIJO_CODIFICADO) === 0) {
        $decodificado = base64_decode(substr($valor, strlen(DBE_CAT_PREFIJO_CODIFICADO)), true);
        if ($decodificado === false) {
            dbe_cat_aviso_admin('error', 'El código extra llegó dañado y no se guardó; se mantuvo el anterior.');
            return $anterior;
        }
        $valor = $decodificado;
    }
    if ($valor !== $anterior && !current_user_can('unfiltered_html')) {
        dbe_cat_aviso_admin('error', 'No tienes permiso para cambiar el código extra (requiere «unfiltered_html»); se mantuvo el anterior.');
        return $anterior;
    }
    return $valor;
}, 10, 2);

// En la ficha de Sitio: el textarea queda sin "name" (solo para escribir) y un campo oculto con ese
// "name" lleva el texto en base64. Así viaja codificado en todo envío: guardar, validación de ACF y autoguardado.
// Si el navegador no tiene TextEncoder, no se toca nada y el campo viaja como texto normal.
add_action('admin_footer', function () {
    $pantalla = get_current_screen();
    if (!$pantalla || $pantalla->base !== 'post' || $pantalla->post_type !== 'sitio') return;
    ?>
<script>
(function () {
    var nombre = 'acf[<?php echo esc_js(DBE_CAT_CAMPO_CODIGO_EXTRA); ?>]';
    var prefijo = '<?php echo esc_js(DBE_CAT_PREFIJO_CODIFICADO); ?>';
    var area = document.querySelector('textarea[name="' + nombre + '"]');
    if (!area || !window.TextEncoder) return;
    var oculto = document.createElement('input');
    oculto.type = 'hidden';
    oculto.name = nombre;
    area.removeAttribute('name');
    area.parentNode.insertBefore(oculto, area);
    function codificar() {
        var bytes = new TextEncoder().encode(area.value), binario = '';
        for (var indice = 0; indice < bytes.length; indice++) binario += String.fromCharCode(bytes[indice]);
        oculto.value = area.value === '' ? '' : prefijo + btoa(binario);
    }
    area.addEventListener('input', codificar);
    area.addEventListener('change', codificar);
    codificar();
})();
</script>
    <?php
});

/* ==================================================================
 * 12. MARCAS EXTERNAS DEL SITIO: solo se eligen entre las marcas incluidas
 * ================================================================== */
define('DBE_CAT_CAMPO_MARCAS', 'field_sitio_marcas');                   // clave ACF de sitio_marcas («Incluir marcas»)
define('DBE_CAT_CAMPO_MARCAS_EXTERNAS', 'field_6b1c5a5c7ff7a');         // clave ACF de sitio_marcas_externas

// Marcas incluidas para las opciones: las que están elegidas en pantalla (las envía el JS, aunque aún no se
// guarden) o, si no llegan, las guardadas. Lista vacía = el sitio no ve ninguna.
function dbe_cat_marcas_incluidas_en_panel($sitio_id) {
    if (isset($_POST['dbe_marcas_en_pantalla'])) {
        return dbe_cat_ids(explode(',', (string) wp_unslash($_POST['dbe_marcas_incluidas'] ?? '')));
    }
    return dbe_cat_ids(get_field('sitio_marcas', $sitio_id, false));
}

// Opciones de «Marcas externas»: solo las marcas de «Incluir marcas» (si está vacío, ninguna).
add_filter('acf/fields/relationship/query/key=' . DBE_CAT_CAMPO_MARCAS_EXTERNAS, function ($args, $field, $post_id) {
    $args['post__in'] = dbe_cat_marcas_incluidas_en_panel($post_id) ?: [0];   // [0]: ninguna opción
    return $args;
}, 10, 3);

// Al guardar, «Marcas externas» conserva solo las marcas que siguen en «Incluir marcas».
// (La API ya ignora las externas no permitidas; esto evita que el panel muestre algo que no aplica.)
add_filter('acf/update_value/key=' . DBE_CAT_CAMPO_MARCAS_EXTERNAS, function ($valor, $post_id) {
    $externas = dbe_cat_ids($valor);
    if (isset($_POST['acf'][DBE_CAT_CAMPO_MARCAS])) {
        $marcas_incluidas = dbe_cat_ids(wp_unslash($_POST['acf'][DBE_CAT_CAMPO_MARCAS]));
    } else {
        $marcas_incluidas = dbe_cat_ids(get_field('sitio_marcas', $post_id, false));
    }
    if (!$externas) return $valor;   // nada que limpiar (si «Incluir marcas» está vacío, se quitan todas)
    $quitadas = array_diff($externas, $marcas_incluidas);
    if (!$quitadas) return $valor;
    dbe_cat_aviso_admin('warning', 'Se quitaron de «Marcas externas» las marcas que no están en «Incluir marcas»: '
        . implode(', ', array_map('get_the_title', $quitadas)) . '.');
    return array_map('strval', array_values(array_intersect($externas, $marcas_incluidas)));
}, 10, 2);

// En la ficha de Sitio: cada búsqueda de «Marcas externas» envía las marcas elegidas en pantalla, y la lista
// de opciones se recarga al agregar o quitar una marca en «Incluir marcas», sin tener que guardar.
add_action('admin_footer', function () {
    $pantalla = get_current_screen();
    if (!$pantalla || $pantalla->base !== 'post' || $pantalla->post_type !== 'sitio') return;
    ?>
<script>
(function () {
    if (typeof acf === 'undefined' || !acf.add_filter) return;
    var claveMarcas   = '<?php echo esc_js(DBE_CAT_CAMPO_MARCAS); ?>';
    var claveExternas = '<?php echo esc_js(DBE_CAT_CAMPO_MARCAS_EXTERNAS); ?>';

    function marcasEnPantalla() {
        var entradas = document.querySelectorAll('input[name="acf[' + claveMarcas + '][]"]'), ids = [];
        for (var indice = 0; indice < entradas.length; indice++) if (entradas[indice].value) ids.push(entradas[indice].value);
        return ids.join(',');
    }

    acf.add_filter('relationship_ajax_data', function (datos, campo) {
        if (campo && campo.get && campo.get('key') === claveExternas) {
            datos.dbe_marcas_en_pantalla = 1;
            datos.dbe_marcas_incluidas = marcasEnPantalla();
        }
        return datos;
    });

    acf.addAction('ready', function () {
        var envoltura = document.querySelector('.acf-field[data-key="' + claveMarcas + '"]');
        if (!envoltura || !window.MutationObserver) return;
        var ultima = marcasEnPantalla(), espera = null;
        new MutationObserver(function () {
            clearTimeout(espera);
            espera = setTimeout(function () {
                var actual = marcasEnPantalla();
                if (actual === ultima) return;
                ultima = actual;
                var externas = acf.getField(claveExternas);
                if (!externas || typeof externas.fetch !== 'function') return;
                externas.set('paged', 1);
                if (typeof externas.$list === 'function') externas.$list('choices').html('');
                externas.fetch();
            }, 300);
        }).observe(envoltura, { childList: true, subtree: true });
    });
})();
</script>
    <?php
});

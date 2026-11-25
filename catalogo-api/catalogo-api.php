<?php
/**
 * Plugin Name: Catálogo API
 * Description: API del catálogo de bombas para los sitios consumidores: /wp-json/dbe-catalogo/v1/
 * Version: 2.4.0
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
define('DBE_CAT_VERSION', '2.4.0');
// Idiomas disponibles en el catálogo (cada texto traducible tiene un campo por idioma: campo_es, campo_en).
define('DBE_CAT_IDIOMAS', ['es', 'en']);
// Idioma base: respaldo cuando falta una traducción.
define('DBE_CAT_IDIOMA_BASE', 'es');
// Namespace de las rutas REST: /wp-json/dbe-catalogo/v1/.
define('DBE_CAT_NS', 'dbe-catalogo/v1');
// Tipos de contenido que disparan avisos y entran en /cambios.
define('DBE_CAT_TIPOS', ['bomba', 'marca', 'kit']);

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
        'orderby' => 'title', 'order' => 'ASC', 'meta_query' => [], 'tax_query' => [],
    ];
    // Regla de marcas (vacío = todas).
    if ($marcas = dbe_cat_ids(get_field('sitio_marcas', $sitio_id))) {
        $args['meta_query'][] = ['key' => 'bomba_marca', 'value' => $marcas, 'compare' => 'IN'];
    }
    // Regla de categorías (vacío = todas).
    if ($cats = dbe_cat_ids(get_field('sitio_categorias', $sitio_id))) {
        $args['tax_query'][] = ['taxonomy' => 'bomba_categoria', 'field' => 'term_id', 'terms' => $cats];
    }
    // Excepciones puntuales.
    if ($excluir = dbe_cat_ids(get_field('sitio_excluir', $sitio_id))) {
        $args['post__not_in'] = $excluir;
    }
    // Filtros extra de cada endpoint (los de meta/tax se suman a las reglas).
    foreach ($extra as $k => $v) {
        $args[$k] = in_array($k, ['meta_query', 'tax_query'], true) ? array_merge($args[$k], $v) : $v;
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

// IDs de los kits visibles: los de las bombas visibles, publicados y ordenados por código.
function dbe_cat_kits_visibles($sitio_id) {
    $kits = [];
    foreach (dbe_cat_bombas_visibles($sitio_id) as $b) {
        $kits = array_merge($kits, dbe_cat_ids(get_field('bomba_kits', $b)));
    }
    $kits = dbe_cat_publicados(array_values(array_unique($kits)));
    usort($kits, fn($a, $b) => strnatcasecmp(get_the_title($a), get_the_title($b)));
    return $kits;
}

// IDs de las marcas visibles: las de las bombas visibles, publicadas y ordenadas por nombre.
function dbe_cat_marcas_visibles($sitio_id) {
    $marcas = [];
    foreach (dbe_cat_bombas_visibles($sitio_id) as $b) $marcas[] = (int) get_field('bomba_marca', $b);
    $marcas = dbe_cat_publicados(array_values(array_unique(array_filter($marcas))));
    usort($marcas, fn($a, $b) => strnatcasecmp(get_the_title($a), get_the_title($b)));
    return $marcas;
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
    $p = array_values(array_intersect(DBE_CAT_IDIOMAS, array_map('strval', (array) get_field('sitio_idiomas', $sitio_id))));
    return $p ?: [DBE_CAT_IDIOMA_BASE];
}

// Idioma por defecto del sitio; si no es uno de los permitidos, el primero de los permitidos.
function dbe_cat_idioma_defecto($sitio_id) {
    $permitidos = dbe_cat_idiomas_sitio($sitio_id);
    $d = (string) get_field('sitio_idioma_defecto', $sitio_id);
    return in_array($d, $permitidos, true) ? $d : $permitidos[0];
}

// Idioma efectivo: el pedido en ?idioma= si el sitio lo permite; si no, el del sitio (sin error).
function dbe_cat_resolver_idioma($sitio_id, $pedido) {
    $pedido = sanitize_key((string) $pedido);
    return in_array($pedido, dbe_cat_idiomas_sitio($sitio_id), true) ? $pedido : dbe_cat_idioma_defecto($sitio_id);
}

// Indica si un valor de ACF está vacío (null, false o texto en blanco).
function dbe_cat_vacio($v) {
    return $v === null || $v === false || trim((string) (is_array($v) ? '' : $v)) === '';
}

// Lee un campo traducible de un post o término: campo_{idioma}, con respaldo al idioma base.
function dbe_cat_campo($base, $origen) {
    $i = dbe_cat_idioma();
    $v = get_field($base . '_' . $i, $origen);
    if (dbe_cat_vacio($v) && $i !== DBE_CAT_IDIOMA_BASE) $v = get_field($base . '_' . DBE_CAT_IDIOMA_BASE, $origen);
    return $v;
}

// Lee un subcampo traducible de una fila de repeater: base_{idioma}, con respaldo al idioma base.
function dbe_cat_fila(array $fila, $base) {
    $i = dbe_cat_idioma();
    $v = $fila[$base . '_' . $i] ?? '';
    if (dbe_cat_vacio($v) && $i !== DBE_CAT_IDIOMA_BASE) $v = $fila[$base . '_' . DBE_CAT_IDIOMA_BASE] ?? '';
    return $v;
}

// Texto traducido de un término (campo {taxonomía}_{campo}_{idioma}); si no hay, usa el nombre/descripción nativos.
function dbe_cat_termino_texto($t, $campo, $nativo) {
    $v = dbe_cat_campo($t->taxonomy . '_' . $campo, $t);
    return dbe_cat_vacio($v) ? (string) $nativo : (string) $v;
}

/* ==================================================================
 * 4. FORMATO DE LAS RESPUESTAS
 * ================================================================== */
// Slug de un contenido (usa el slug deseado si el post aún no tiene uno definitivo).
function dbe_cat_slug($id) {
    return get_post_meta($id, '_wp_desired_post_slug', true) ?: get_post_field('post_name', $id);
}

// Slug de un término en el idioma de la petición: campo {taxonomía}_slug_{idioma} (ej. metalic); si falta, el slug nativo.
function dbe_cat_slug_termino($t) {
    $i = dbe_cat_idioma();
    if ($i === DBE_CAT_IDIOMA_BASE) return $t->slug;
    $v = sanitize_title((string) get_field($t->taxonomy . '_slug_' . $i, $t));
    return $v !== '' ? $v : $t->slug;
}

// Busca un término por su slug nativo o por el slug traducido (cualquier idioma); null si no existe.
function dbe_cat_resolver_termino($slug, $tax) {
    $slug = sanitize_title((string) $slug);
    if ($slug === '') return null;
    if ($t = get_term_by('slug', $slug, $tax)) return $t;
    foreach (DBE_CAT_IDIOMAS as $i) {
        if ($i === DBE_CAT_IDIOMA_BASE) continue;
        $f = get_terms(['taxonomy' => $tax, 'hide_empty' => false, 'number' => 1,
            'meta_query' => [['key' => $tax . '_slug_' . $i, 'value' => $slug]]]);
        if ($f && !is_wp_error($f)) return $f[0];
    }
    return null;
}

// Lista de términos de una taxonomía como [{slug, slug_base, titulo}] (slug y título en el idioma de la petición).
function dbe_cat_terminos($post_id, $tax) {
    $terms = get_the_terms($post_id, $tax);
    if (!$terms || is_wp_error($terms)) return [];
    return array_map(fn($t) => [
        'slug'      => dbe_cat_slug_termino($t),
        'slug_base' => $t->slug,
        'titulo'    => dbe_cat_termino_texto($t, 'titulo', $t->name),
    ], $terms);
}

// Logos de una marca como [{imagen, id_logo}] (lee marca_logo_imagen o, si no existe, el nombre anterior "imagen").
function dbe_cat_marca_logos($id) {
    $out = [];
    foreach ((array) get_field('marca_logo', $id) as $f) {
        $img = dbe_cat_url_archivo($f['marca_logo_imagen'] ?? ($f['imagen'] ?? ''));
        if ($img !== '') $out[] = ['imagen' => $img, 'id_logo' => (string) ($f['marca_logo_id_logo'] ?? '')];
    }
    return $out;
}

// Portadas de una marca como [{imagen, id_portada}] (repeater marca_portada: marca_portada_imagen y marca_portada_id).
function dbe_cat_marca_portadas($id) {
    $out = [];
    foreach ((array) get_field('marca_portada', $id) as $f) {
        $img = dbe_cat_url_archivo($f['marca_portada_imagen'] ?? '');
        if ($img !== '') $out[] = ['imagen' => $img, 'id_portada' => (string) ($f['marca_portada_id'] ?? '')];
    }
    return $out;
}

// Botón opcional (grupo con título traducible y enlace): null si el interruptor está apagado o no hay enlace.
function dbe_cat_boton($activo, $grupo, $base_titulo, $base_enlace) {
    if (empty($activo) || !is_array($grupo)) return null;
    $enlace = trim((string) ($grupo[$base_enlace] ?? ''));
    if ($enlace === '') return null;
    return ['titulo' => (string) dbe_cat_fila($grupo, $base_titulo), 'enlace' => $enlace];
}

// Datos básicos de una marca (id, slug, nombre y primer logo).
function dbe_cat_marca_resumen($id) {
    if (!$id) return null;
    $logos = array_column(dbe_cat_marca_logos($id), 'imagen');
    return [
        'id'           => (int) $id,
        'slug'         => dbe_cat_slug($id),
        'marca_titulo' => get_the_title($id),
        'marca_logo'   => $logos[0] ?? null,
    ];
}

// URL de un campo de imagen o archivo (acepta URL, array de ACF o ID de adjunto).
function dbe_cat_url_archivo($v) {
    if (is_array($v)) return (string) ($v['url'] ?? '');
    if (is_numeric($v) && $v) return (string) wp_get_attachment_url((int) $v);
    return (string) $v;
}

// Foto de la bomba: la primera imagen de la galería.
function dbe_cat_bomba_foto(array $galeria) {
    foreach ($galeria as $f) {
        if (!empty($f['bomba_galeria_imagen'])) return dbe_cat_url_archivo($f['bomba_galeria_imagen']);
    }
    return null;
}

// Resumen de una bomba (el que se entrega en los listados).
function dbe_cat_bomba_resumen($id) {
    return [
        'id'                 => (int) $id,
        'slug'               => dbe_cat_slug($id),
        'bomba_titulo'       => get_the_title($id),
        'bomba_titulo_corto' => (string) dbe_cat_campo('bomba_titulo_corto', $id),
        'bomba_titulo_largo' => (string) dbe_cat_campo('bomba_titulo_largo', $id),
        'bomba_foto'         => dbe_cat_bomba_foto((array) get_field('bomba_galeria', $id)),
        'bomba_marca'        => dbe_cat_marca_resumen((int) get_field('bomba_marca', $id)),
        'bomba_categoria'    => dbe_cat_terminos($id, 'bomba_categoria'),
        'updated_at'         => get_post_modified_time('c', true, $id),
    ];
}

// Resumen de un kit (el que se entrega en los listados).
function dbe_cat_kit_resumen($id) {
    return [
        'id'              => (int) $id,
        'slug'            => dbe_cat_slug($id),
        'kit_codigo'      => get_the_title($id),
        'kit_descripcion' => (string) dbe_cat_campo('kit_descripcion', $id),
        'kit_imagen'      => get_field('kit_imagen', $id) ?: null,
        'kit_categoria'   => dbe_cat_terminos($id, 'kit_categoria'),
        'updated_at'      => get_post_modified_time('c', true, $id),
    ];
}

// Ficha completa de una bomba: resumen + galería, especificaciones, secciones, kits y equivalentes.
function dbe_cat_bomba_completa($id) {
    $d    = dbe_cat_bomba_resumen($id);
    $kits = dbe_cat_publicados(dbe_cat_ids(get_field('bomba_kits', $id)));
    $d['idioma'] = dbe_cat_idioma();   // idioma aplicado a los textos de esta ficha

    // Datos propios de la ficha: descripción (traducible), nomenclatura y botones extras con enlace.
    $d['bomba_descripcion']  = (string) dbe_cat_campo('bomba_descripcion', $id);
    $d['bomba_nomenclatura'] = (string) get_field('bomba_nomenclatura', $id);
    $d['bomba_botones_extras'] = array_values(array_filter(array_map(fn($b) => [
        'titulo' => (string) dbe_cat_fila($b, 'bomba_botones_extras_titulo'),
        'enlace' => trim((string) ($b['bomba_botones_extras_enlace'] ?? '')),
    ], (array) get_field('bomba_botones_extras', $id)), fn($x) => $x['enlace'] !== ''));

    // Galería de imágenes con su botón opcional (textos en el idioma de la petición).
    $d['bomba_galeria'] = array_map(fn($f) => [
        'imagen'      => dbe_cat_url_archivo($f['bomba_galeria_imagen'] ?? '') ?: null,
        'titulo'      => (string) dbe_cat_fila($f, 'bomba_galeria_titulo'),
        'descripcion' => (string) dbe_cat_fila($f, 'bomba_galeria_descripcion'),
        'boton'       => dbe_cat_boton($f['bomba_imagen_boton_active'] ?? false, $f['bomba_galeria_boton'] ?? null, 'bomba_galeria_boton_titulo', 'bomba_galeria_boton_enlace'),
    ], (array) get_field('bomba_galeria', $id));

    // Especificaciones: acepta el nombre recomendado o el actual ("grupos")
    $grupos = get_field('bomba_especificaciones', $id) ?: get_field('grupos', $id);
    $d['bomba_especificaciones'] = array_map(fn($g) => [
        'titulo' => (string) dbe_cat_fila($g, 'variante'),
        'items'  => array_map(fn($i) => [
            'etiqueta' => (string) dbe_cat_fila($i, 'etiqueta'),
            'valor'    => (string) dbe_cat_fila($i, 'valor'),
        ], (array) ($g['items'] ?? [])),
        'nota'   => (string) dbe_cat_fila($g, 'nota'),
    ], (array) $grupos);

    // Secciones de imágenes (Curva, Explotado, Repuestos, Dimensiones...)
    $d['bomba_secciones'] = array_map(fn($s) => [
        'titulo'   => (string) dbe_cat_fila($s, 'titulo_seccion'),
        'imagenes' => array_map(fn($i) => [
            'imagen'      => $i['imagen'] ?? null,
            'titulo'      => (string) dbe_cat_fila($i, 'titulo'),
            'descripcion' => (string) dbe_cat_fila($i, 'descripcion'),
        ], (array) ($s['imagenes'] ?? [])),
    ], (array) get_field('bomba_tabs_rep', $id));

    // Documentos descargables (fichas técnicas, manuales...): solo las filas que tienen archivo.
    $d['bomba_documentos'] = array_values(array_filter(array_map(fn($f) => [
        'titulo'  => (string) dbe_cat_fila($f, 'bomba_documento_titulo'),
        'imagen'  => dbe_cat_url_archivo($f['bomba_documento_imagen'] ?? '') ?: null,
        'archivo' => dbe_cat_url_archivo($f['bomba_documento_archivo'] ?? ''),
    ], (array) get_field('bomba_documentos', $id)), fn($x) => $x['archivo'] !== ''));

    // Kits relacionados y bombas equivalentes (solo las publicadas).
    $d['bomba_kits']         = array_map('dbe_cat_kit_resumen', $kits);
    $d['bomba_equivalentes'] = array_map(
        fn($e) => ['slug' => dbe_cat_slug($e), 'bomba_titulo' => get_the_title($e)],
        dbe_cat_publicados(dbe_cat_ids(get_field('bomba_equivalentes', $id)))
    );
    return $d;
}

/* ==================================================================
 * 5. CACHÉ: se invalida entera al guardar cualquier dato del catálogo
 * ================================================================== */
// Devuelve el resultado guardado en caché o lo calcula con $fn y lo guarda (por sitio + ruta).
function dbe_cat_cache($clave, callable $fn) {
    $ver = (int) get_option('dbe_catalogo_cache_ver', 1);
    $k   = 'dbe_cat_' . md5(DBE_CAT_VERSION . '|' . $ver . '|' . dbe_cat_sitio() . '|' . $clave);
    $v   = get_transient($k);
    if ($v !== false) return $v;
    $v = $fn();
    if (!is_wp_error($v)) set_transient($k, $v, DBE_CATALOGO_CACHE_TTL);
    return $v;
}

// Invalida toda la caché subiendo el número de versión que forma parte de la clave.
function dbe_cat_cache_limpiar() {
    update_option('dbe_catalogo_cache_ver', (int) get_option('dbe_catalogo_cache_ver', 1) + 1, false);
}

/* ==================================================================
 * 6. ENDPOINTS
 * ================================================================== */
// Registra una ruta GET protegida por clave, con caché opcional y cabecera Cache-Control.
function dbe_cat_ruta($ruta, callable $fn, $cachear = true) {
    register_rest_route(DBE_CAT_NS, $ruta, [
        'methods'             => 'GET',
        'permission_callback' => 'dbe_cat_permiso',
        'callback'            => function (WP_REST_Request $req) use ($ruta, $fn, $cachear) {
            // Resuelve el idioma de la petición (?idioma= o el del sitio) antes de armar la respuesta.
            $idioma = dbe_cat_idioma(dbe_cat_resolver_idioma(dbe_cat_sitio(), $req->get_param('idioma')));
            // La clave de caché incluye la ruta, el idioma ya resuelto y los demás parámetros (sin ?key= ni ?idioma=).
            $p = $req->get_query_params();
            unset($p['key'], $p['idioma']);
            ksort($p);
            $clave = $ruta . '|' . $idioma . '|' . wp_json_encode($req->get_url_params()) . wp_json_encode($p);
            $data  = $cachear ? dbe_cat_cache($clave, fn() => $fn($req)) : $fn($req);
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
        $s = dbe_cat_sitio();
        return [
            'sitio'   => get_the_title($s),
            'reglas'  => [
                'marcas'     => array_map('get_the_title', dbe_cat_ids(get_field('sitio_marcas', $s))) ?: 'todas',
                'categorias' => array_map(fn($t) => get_term($t)->slug ?? '', dbe_cat_ids(get_field('sitio_categorias', $s))) ?: 'todas',
                'excluidas'  => count(dbe_cat_ids(get_field('sitio_excluir', $s))),
            ],
            'totales' => [
                'bombas' => count(dbe_cat_bombas_visibles($s)),
                'kits'   => count(dbe_cat_kits_visibles($s)),
                'marcas' => count(dbe_cat_marcas_visibles($s)),
            ],
            'idiomas' => [
                'defecto'    => dbe_cat_idioma_defecto($s),
                'permitidos' => dbe_cat_idiomas_sitio($s),
                'actual'     => dbe_cat_idioma(),   // el de esta petición (?idioma= o el del sitio)
            ],
            'version' => DBE_CAT_VERSION,
            'hora'    => gmdate('c'),
        ];
    }, false);

    // Listado de bombas: ?categoria=metalicas&marca=fta-pump
    dbe_cat_ruta('/bombas', function (WP_REST_Request $req) {
        $extra = ['fields' => 'ids'];
        // Filtro opcional por categoría (slug).
        if ($c = $req->get_param('categoria')) {
            // Acepta el slug nativo (metalicas) o el traducido (metalic); si no existe, no devuelve nada.
            $t = dbe_cat_resolver_termino($c, 'bomba_categoria');
            $extra['tax_query'] = [['taxonomy' => 'bomba_categoria', 'field' => 'term_id', 'terms' => [$t ? $t->term_id : -1]]];
        }
        // Filtro opcional por marca (slug); si no existe, no devuelve nada.
        if ($m = $req->get_param('marca')) {
            $marca = get_page_by_path(sanitize_title($m), OBJECT, 'marca');
            $extra['meta_query'] = [['key' => 'bomba_marca', 'value' => $marca ? $marca->ID : -1]];
        }
        return array_map('dbe_cat_bomba_resumen', get_posts(dbe_cat_query_bombas(dbe_cat_sitio(), $extra)));
    });

    // Ficha completa: /bombas/f05m
    dbe_cat_ruta('/bombas/(?P<slug>[a-zA-Z0-9_\-]+)', function (WP_REST_Request $req) {
        $ids = get_posts(dbe_cat_query_bombas(dbe_cat_sitio(), ['name' => sanitize_title($req['slug']), 'fields' => 'ids']));
        return $ids ? dbe_cat_bomba_completa($ids[0])
                    : new WP_Error('no_encontrada', 'Bomba no encontrada.', ['status' => 404]);
    });

    // Kits de las bombas visibles: ?buscar=476-194&categoria=humedos
    dbe_cat_ruta('/kits', function (WP_REST_Request $req) {
        $kits = dbe_cat_kits_visibles(dbe_cat_sitio());
        // Búsqueda por código ignorando espacios, puntos, guiones y mayúsculas.
        if ($b = $req->get_param('buscar')) {
            $norm = fn($s) => strtolower(preg_replace('/[\s\.\-_]+/', '', $s));
            $q    = $norm($b);
            $kits = array_filter($kits, fn($k) => strpos($norm(get_the_title($k)), $q) !== false);
        }
        // Filtro por categoría de kit (slug).
        if ($c = $req->get_param('categoria')) {
            $t    = dbe_cat_resolver_termino($c, 'kit_categoria');
            $kits = array_filter($kits, fn($k) => $t && has_term($t->term_id, 'kit_categoria', $k));
        }
        // Filtro por marca (slug).
        if ($m = $req->get_param('marca')) {
            $marca = get_page_by_path(sanitize_title($m), OBJECT, 'marca');
            $kits  = array_filter($kits, fn($k) => $marca && in_array($marca->ID, dbe_cat_ids(get_field('kit_marcas', $k)), true));
        }
        return array_values(array_map('dbe_cat_kit_resumen', $kits));
    });

    // Ficha de kit: /kits/476-194-351
    dbe_cat_ruta('/kits/(?P<slug>[a-zA-Z0-9_\-\.]+)', function (WP_REST_Request $req) {
        $kit = get_page_by_path(sanitize_title($req['slug']), OBJECT, 'kit');
        $s   = dbe_cat_sitio();
        // 404 si no existe o el sitio no lo ve.
        if (!$kit || !in_array($kit->ID, dbe_cat_kits_visibles($s), true)) {
            return new WP_Error('no_encontrado', 'Kit no encontrado.', ['status' => 404]);
        }
        $d = dbe_cat_kit_resumen($kit->ID);
        $d['idioma']       = dbe_cat_idioma();
        $d['kit_detalles'] = (string) dbe_cat_campo('kit_detalles', $kit->ID);
        // Botón adicional opcional: null si está apagado o sin enlace.
        $d['kit_boton']    = dbe_cat_boton(get_field('kit_boton_active', $kit->ID), get_field('kit_adicional_boton', $kit->ID), 'kit_adicional_boton_titulo', 'kit_adicional_boton_enlace');
        $d['kit_marcas']   = array_map('dbe_cat_marca_resumen', dbe_cat_publicados(dbe_cat_ids(get_field('kit_marcas', $kit->ID))));
        // Solo las bombas del kit que este sitio puede ver.
        $d['kit_bombas']   = array_values(array_map('dbe_cat_bomba_resumen',
            array_intersect(dbe_cat_ids(get_field('kit_bombas', $kit->ID)), dbe_cat_bombas_visibles($s))));
        return $d;
    });

    // Marcas con al menos una bomba visible: ?tecnologia=diafragma
    dbe_cat_ruta('/marcas', function (WP_REST_Request $req) {
        $marcas = dbe_cat_marcas_visibles(dbe_cat_sitio());
        // Filtro opcional por tecnología (slug nativo o traducido); si no existe, no devuelve nada.
        if ($c = $req->get_param('tecnologia')) {
            $t      = dbe_cat_resolver_termino($c, 'marca_tecnologia');
            $marcas = array_filter($marcas, fn($m) => $t && has_term($t->term_id, 'marca_tecnologia', $m));
        }
        return array_values(array_map(function ($m) {
            $d = dbe_cat_marca_resumen($m);
            $d['marca_portada']     = dbe_cat_marca_portadas($m)[0]['imagen'] ?? null;   // primera portada
            $d['marca_descripcion_corta'] = (string) dbe_cat_campo('marca_descripcion_corta', $m);
            $d['bomba_categoria']   =dbe_cat_terminos($m, 'bomba_categoria');
            $d['marca_tecnologia']  = dbe_cat_terminos($m, 'marca_tecnologia');
            return $d;
        }, $marcas));
    });

    // Ficha de marca: /marcas/fta-pump
    dbe_cat_ruta('/marcas/(?P<slug>[a-zA-Z0-9_\-]+)', function (WP_REST_Request $req) {
        $marca = get_page_by_path(sanitize_title($req['slug']), OBJECT, 'marca');
        $s     = dbe_cat_sitio();
        // 404 si no existe o el sitio no la ve.
        if (!$marca || !in_array($marca->ID, dbe_cat_marcas_visibles($s), true)) {
            return new WP_Error('no_encontrada', 'Marca no encontrada.', ['status' => 404]);
        }
        $id = $marca->ID;
        $d  = dbe_cat_marca_resumen($id);
        $d['marca_logo']              = array_column(dbe_cat_marca_logos($id), 'imagen');   // solo las URL
        $d['marca_logos']             = dbe_cat_marca_logos($id);                           // con el ID de cada logo
        $d['marca_portadas']          = dbe_cat_marca_portadas($id);                        // con el ID de cada portada
        $d['marca_portada']           = $d['marca_portadas'][0]['imagen'] ?? null;          // primera portada (URL)
        $d['idioma']                  = dbe_cat_idioma();
        $d['marca_descripcion_corta'] = (string) dbe_cat_campo('marca_descripcion_corta', $id);
        $d['marca_descripcion_larga'] = (string) dbe_cat_campo('marca_descripcion_larga', $id);
        $d['marca_enlace_fabricante'] = (string) get_field('marca_enlace_fabricante', $id);
        $d['marca_relacion']          = array_map('get_the_title', dbe_cat_publicados(dbe_cat_ids(get_field('marca_relacion', $id))));
        $d['bomba_categoria']         = dbe_cat_terminos($id, 'bomba_categoria');
        $d['marca_tecnologia']        = dbe_cat_terminos($id, 'marca_tecnologia');
        // Bombas y kits de la marca que este sitio puede ver.
        $d['bombas'] = array_map('dbe_cat_bomba_resumen',
            get_posts(dbe_cat_query_bombas($s, ['fields' => 'ids', 'meta_query' => [['key' => 'bomba_marca', 'value' => $id]]])));
        $d['kits'] = array_values(array_map('dbe_cat_kit_resumen',
            array_filter(dbe_cat_kits_visibles($s), fn($k) => in_array($id, dbe_cat_ids(get_field('kit_marcas', $k)), true))));
        return $d;
    });

    // Categorías de bomba y de kit, y tecnologías de marca
    dbe_cat_ruta('/categorias', function () {
        // Formatea los términos de una taxonomía (la foto solo existe en las de bomba).
        $fmt = function ($tax, $con_foto) {
            $terms = get_terms(['taxonomy' => $tax, 'hide_empty' => false]);
            if (is_wp_error($terms)) return [];
            return array_map(fn($t) => array_filter([
                'slug'        => dbe_cat_slug_termino($t),
                'slug_base'   => $t->slug,
                'titulo'      => dbe_cat_termino_texto($t, 'titulo', $t->name),
                'descripcion' => dbe_cat_termino_texto($t, 'descripcion', $t->description),
                'descripcion_larga' => dbe_cat_termino_texto($t, 'descripcion_larga', ''),
                'padre'       => $t->parent ? (($p = get_term($t->parent)) && !is_wp_error($p) ? dbe_cat_slug_termino($p) : null) : null,
                'foto'        => $con_foto ? (get_field('bomba_categoria_foto', $t) ?: null) : false,
            ], fn($v) => $v !== false), $terms);
        };
        return ['idioma' => dbe_cat_idioma(), 'bomba_categoria' => $fmt('bomba_categoria', true), 'kit_categoria' => $fmt('kit_categoria', false),
                'marca_tecnologia' => $fmt('marca_tecnologia', false)];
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
        $out = array_map(fn($id) => [
            'tipo' => get_post_type($id), 'id' => (int) $id, 'slug' => dbe_cat_slug($id),
            'accion' => get_post_status($id) === 'publish' ? 'actualizado' : 'retirado',
            'updated_at' => get_post_modified_time('c', true, $id),
        ], $ids);
        // Se suman los borrados definitivos, que ya no existen para consultarlos.
        foreach ((array) get_option('dbe_catalogo_borrados', []) as $b) {
            if (strtotime($b['updated_at']) > $desde) $out[] = $b;
        }
        // Y el cambio de reglas de la propia ficha del sitio.
        if (get_post_modified_time('U', true, dbe_cat_sitio()) > $desde) {
            $out[] = ['tipo' => 'sitio', 'id' => dbe_cat_sitio(), 'slug' => '', 'accion' => 'reglas', 'updated_at' => get_post_modified_time('c', true, dbe_cat_sitio())];
        }
        return $out;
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
    if ($vaciar) { $c = $cola; $cola = []; return $c; }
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
    foreach ($sitios as $s) {
        if (get_field('sitio_webhook_url', $s)) dbe_cat_cola([(int) $s, $payload]);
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
        $r = dbe_cat_enviar_webhook($sitio, $payload);
        // Si falla, el reintento 2 sale por WP-Cron a los 5 min (el 3 a los 10 min).
        if (strpos($r, 'HTTP 2') !== 0) {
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
    $r = dbe_cat_enviar_webhook($sitio_id, $payload);
    $ok = strpos($r, 'HTTP 2') === 0;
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
    $p = dbe_cat_payload($post, 'retirado');
    // Anota el borrado (máx. 500) para que /cambios pueda informarlo después.
    $log = array_slice(array_merge([$p], (array) get_option('dbe_catalogo_borrados', [])), 0, 500);
    update_option('dbe_catalogo_borrados', $log, false);
    dbe_cat_cache_limpiar();
    dbe_cat_avisar(dbe_cat_sitios_activos(), $p);
});

// Categorías: al crear, editar o borrar un término, limpia la caché y avisa a los sitios.
foreach (['bomba_categoria', 'kit_categoria', 'marca_tecnologia'] as $tax) {
    foreach (['created_', 'edited_', 'delete_'] as $ev) {
        add_action($ev . $tax, function ($term_id) use ($tax) {
            dbe_cat_cache_limpiar();
            dbe_cat_avisar(dbe_cat_sitios_activos(), ['tipo' => $tax, 'id' => (int) $term_id, 'slug' => '',
                'accion' => 'actualizado', 'updated_at' => gmdate('c')]);
        });
    }
}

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
    $dup = $wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'kit' AND post_status NOT IN ('trash','auto-draft','inherit')
         AND post_title = %s AND ID <> %d LIMIT 1", $codigo, (int) ($postarr['ID'] ?? 0)));
    if ($dup) {
        $data['post_status'] = 'draft';
        dbe_cat_aviso_admin('warning', sprintf('El código «%s» ya existe en otro kit. Este kit quedó como borrador.', $codigo));
    }
    return $data;
}, 10, 2);

// El slug traducido de una categoría no puede repetirse ni chocar con el slug nativo de otra de la misma taxonomía.
add_filter('acf/validate_value', function ($valido, $valor, $campo) {
    if ($valido !== true || !preg_match('/^(bomba_categoria|kit_categoria|marca_tecnologia)_slug_[a-z]{2}$/', (string) ($campo['name'] ?? ''), $m)) return $valido;
    $tax = $m[1];
    $slug = sanitize_title((string) $valor);
    if ($slug === '') return $valido;
    $propio = isset($_POST['tag_ID']) ? (int) $_POST['tag_ID'] : 0; // término que se está editando
    $nativo = get_term_by('slug', $slug, $tax);
    if ($nativo && (int) $nativo->term_id !== $propio) return 'Ese slug ya lo usa otra categoría.';
    $otro = get_terms(['taxonomy' => $tax, 'hide_empty' => false, 'exclude' => $propio ? [$propio] : [], 'number' => 1,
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
    $k = 'dbe_catalogo_aviso_' . get_current_user_id();
    if ($a = get_transient($k)) {
        delete_transient($k);
        printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($a[0]), esc_html($a[1]));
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
    $r = dbe_cat_enviar_webhook($id, ['tipo' => 'prueba', 'id' => 0, 'slug' => '', 'accion' => 'prueba', 'updated_at' => gmdate('c')]);
    dbe_cat_aviso_admin(strpos($r, 'HTTP 2') === 0 ? 'success' : 'error', 'Aviso de prueba: ' . $r);
    wp_safe_redirect(get_edit_post_link($id, 'url'));
    exit;
});

<?php
/**
 * Plugin Name: Catálogo API
 * Description: API del catálogo de bombas para los sitios consumidores: /wp-json/catalogo/v1/
 * Version: 1.1.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) exit;

/* ------------------------------------------------------------------
 * Configuración (se puede sobrescribir en wp-config.php)
 * ------------------------------------------------------------------ */
// Permite ?key= en la URL. Solo para pruebas en el navegador.
if (!defined('CATALOGO_KEY_EN_URL'))        define('CATALOGO_KEY_EN_URL', false);
// Bloquea /wp-json/wp/v2/bomba, /marca, /kit... a quien no haya iniciado sesión.
if (!defined('CATALOGO_CERRAR_API_NATIVA')) define('CATALOGO_CERRAR_API_NATIVA', true);
// Duración de la caché de respuestas (se invalida sola al guardar).
if (!defined('CATALOGO_CACHE_TTL'))         define('CATALOGO_CACHE_TTL', 12 * HOUR_IN_SECONDS);

define('CAT_VERSION', '1.1.0');
define('CAT_NS', 'catalogo/v1');
define('CAT_TIPOS', ['bomba', 'marca', 'kit']);

/* ==================================================================
 * 1. SITIOS: claves automáticas
 * ================================================================== */
add_action('acf/save_post', function ($post_id) {
    if (get_post_type($post_id) !== 'sitio') return;
    if (!get_field('sitio_api_key', $post_id)) {
        update_field('sitio_api_key', wp_generate_password(32, false), $post_id);
    }
}, 20);

function cat_sitios_activos() {
    return get_posts(['post_type' => 'sitio', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids']);
}

/* ==================================================================
 * 2. AUTENTICACIÓN: header X-Catalogo-Key
 * ================================================================== */
function cat_sitio($set = null) {
    static $sitio = null;
    if ($set !== null) $sitio = (int) $set;
    return $sitio;
}

function cat_permiso(WP_REST_Request $req) {
    $key = $req->get_header('x-catalogo-key');
    if (!$key && CATALOGO_KEY_EN_URL) $key = $req->get_param('key');
    if (!$key) {
        return new WP_Error('sin_clave', 'Falta el header X-Catalogo-Key.', ['status' => 401]);
    }
    $ids = get_posts([
        'post_type' => 'sitio', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids',
        'meta_key' => 'sitio_api_key', 'meta_value' => sanitize_text_field($key),
    ]);
    if (!$ids) {
        return new WP_Error('clave_invalida', 'Clave inválida o sitio desactivado.', ['status' => 401]);
    }
    cat_sitio($ids[0]);
    return true;
}

/* ==================================================================
 * 3. REGLAS DEL SITIO → qué bombas, kits y marcas ve
 * ================================================================== */
function cat_ids($valor) {
    return array_values(array_filter(array_map('intval', (array) $valor)));
}

function cat_publicados(array $ids) {
    return array_values(array_filter($ids, fn($id) => get_post_status($id) === 'publish'));
}

function cat_query_bombas($sitio_id, array $extra = []) {
    $args = [
        'post_type' => 'bomba', 'post_status' => 'publish', 'posts_per_page' => -1,
        'orderby' => 'title', 'order' => 'ASC', 'meta_query' => [], 'tax_query' => [],
    ];
    if ($marcas = cat_ids(get_field('sitio_marcas', $sitio_id))) {
        $args['meta_query'][] = ['key' => 'bomba_marca', 'value' => $marcas, 'compare' => 'IN'];
    }
    if ($cats = cat_ids(get_field('sitio_categorias', $sitio_id))) {
        $args['tax_query'][] = ['taxonomy' => 'bomba_categoria', 'field' => 'term_id', 'terms' => $cats];
    }
    if ($excluir = cat_ids(get_field('sitio_excluir', $sitio_id))) {
        $args['post__not_in'] = $excluir;
    }
    foreach ($extra as $k => $v) {
        $args[$k] = in_array($k, ['meta_query', 'tax_query'], true) ? array_merge($args[$k], $v) : $v;
    }
    return $args;
}

function cat_bombas_visibles($sitio_id) {
    static $memo = [];
    if (!isset($memo[$sitio_id])) {
        $memo[$sitio_id] = array_map('intval', get_posts(cat_query_bombas($sitio_id, ['fields' => 'ids'])));
    }
    return $memo[$sitio_id];
}

function cat_kits_visibles($sitio_id) {
    $kits = [];
    foreach (cat_bombas_visibles($sitio_id) as $b) {
        $kits = array_merge($kits, cat_ids(get_field('bomba_kits', $b)));
    }
    $kits = cat_publicados(array_values(array_unique($kits)));
    usort($kits, fn($a, $b) => strnatcasecmp(get_the_title($a), get_the_title($b)));
    return $kits;
}

function cat_marcas_visibles($sitio_id) {
    $marcas = [];
    foreach (cat_bombas_visibles($sitio_id) as $b) $marcas[] = (int) get_field('bomba_marca', $b);
    $marcas = cat_publicados(array_values(array_unique(array_filter($marcas))));
    usort($marcas, fn($a, $b) => strnatcasecmp(get_the_title($a), get_the_title($b)));
    return $marcas;
}

/* ==================================================================
 * 4. FORMATO DE LAS RESPUESTAS
 * ================================================================== */
function cat_slug($id) {
    return get_post_meta($id, '_wp_desired_post_slug', true) ?: get_post_field('post_name', $id);
}

function cat_terminos($post_id, $tax) {
    $terms = get_the_terms($post_id, $tax);
    if (!$terms || is_wp_error($terms)) return [];
    return array_map(fn($t) => ['slug' => $t->slug, 'titulo' => $t->name], $terms);
}

function cat_marca_resumen($id) {
    if (!$id) return null;
    $logos = array_values(array_filter(array_column((array) get_field('marca_logo', $id), 'imagen')));
    return [
        'id'           => (int) $id,
        'slug'         => cat_slug($id),
        'marca_titulo' => get_the_title($id),
        'marca_logo'   => $logos[0] ?? null,
    ];
}

function cat_bomba_foto(array $galeria) {
    foreach ($galeria as $f) {
        if (!empty($f['bomba_imagen_principal']) && !empty($f['bomba_galeria_imagen'])) return $f['bomba_galeria_imagen'];
    }
    return $galeria[0]['bomba_galeria_imagen'] ?? null;
}

function cat_bomba_resumen($id) {
    return [
        'id'                 => (int) $id,
        'slug'               => cat_slug($id),
        'bomba_titulo'       => get_the_title($id),
        'bomba_titulo_corto' => (string) get_field('bomba_titulo_corto', $id),
        'bomba_titulo_largo' => (string) get_field('bomba_titulo_largo', $id),
        'bomba_foto'         => cat_bomba_foto((array) get_field('bomba_galeria', $id)),
        'bomba_marca'        => cat_marca_resumen((int) get_field('bomba_marca', $id)),
        'bomba_categoria'    => cat_terminos($id, 'bomba_categoria'),
        'updated_at'         => get_post_modified_time('c', true, $id),
    ];
}

function cat_kit_resumen($id) {
    return [
        'id'              => (int) $id,
        'slug'            => cat_slug($id),
        'kit_codigo'      => get_the_title($id),
        'kit_descripcion' => (string) get_field('kit_descripcion', $id),
        'kit_imagen'      => get_field('kit_imagen', $id) ?: null,
        'kit_categoria'   => cat_terminos($id, 'kit_categoria'),
        'updated_at'      => get_post_modified_time('c', true, $id),
    ];
}

function cat_bomba_completa($id) {
    $d    = cat_bomba_resumen($id);
    $kits = cat_publicados(cat_ids(get_field('bomba_kits', $id)));

    $d['bomba_galeria'] = array_map(fn($f) => [
        'imagen'      => $f['bomba_galeria_imagen'] ?? null,
        'titulo'      => (string) ($f['bomba_galeria_titulo'] ?? ''),
        'descripcion' => (string) ($f['bomba_galeria_descripcion'] ?? ''),
        'principal'   => !empty($f['bomba_imagen_principal']),
        'botones'     => array_values(array_map(fn($b) => [
            'titulo' => (string) ($b['bomba_galeria_boton_titulo'] ?? ''),
            'enlace' => (string) ($b['bomba_galeria_boton_enlace'] ?? ''),
        ], (array) ($f['bomba_galeria_botones'] ?? []))),
    ], (array) get_field('bomba_galeria', $id));

    // Especificaciones: acepta el nombre recomendado o el actual ("grupos")
    $grupos = get_field('bomba_especificaciones', $id) ?: get_field('grupos', $id);
    $d['bomba_especificaciones'] = array_map(fn($g) => [
        'titulo' => (string) ($g['variante'] ?? ''),
        'items'  => array_map(fn($i) => [
            'etiqueta' => (string) ($i['etiqueta'] ?? ''),
            'valor'    => (string) ($i['valor'] ?? ''),
        ], (array) ($g['items'] ?? [])),
        'nota'   => (string) ($g['nota'] ?? ''),
    ], (array) $grupos);

    // Secciones de imágenes (Curva, Explotado, Repuestos, Dimensiones...)
    $d['bomba_secciones'] = array_map(fn($s) => [
        'titulo'   => (string) ($s['titulo_seccion'] ?? ''),
        'imagenes' => array_map(fn($i) => [
            'imagen'      => $i['imagen'] ?? null,
            'titulo'      => (string) ($i['titulo'] ?? ''),
            'descripcion' => (string) ($i['descripcion'] ?? ''),
        ], (array) ($s['imagenes'] ?? [])),
    ], (array) get_field('bomba_tabs_rep', $id));

    $d['bomba_kits']         = array_map('cat_kit_resumen', $kits);
    $d['bomba_equivalentes'] = array_map(
        fn($e) => ['slug' => cat_slug($e), 'bomba_titulo' => get_the_title($e)],
        cat_publicados(cat_ids(get_field('bomba_equivalentes', $id)))
    );
    return $d;
}

/* ==================================================================
 * 5. CACHÉ: se invalida entera al guardar cualquier dato del catálogo
 * ================================================================== */
function cat_cache($clave, callable $fn) {
    $ver = (int) get_option('catalogo_cache_ver', 1);
    $k   = 'cat_' . md5(CAT_VERSION . '|' . $ver . '|' . cat_sitio() . '|' . $clave);
    $v   = get_transient($k);
    if ($v !== false) return $v;
    $v = $fn();
    if (!is_wp_error($v)) set_transient($k, $v, CATALOGO_CACHE_TTL);
    return $v;
}

function cat_cache_limpiar() {
    update_option('catalogo_cache_ver', (int) get_option('catalogo_cache_ver', 1) + 1, false);
}

/* ==================================================================
 * 6. ENDPOINTS
 * ================================================================== */
function cat_ruta($ruta, callable $fn, $cachear = true) {
    register_rest_route(CAT_NS, $ruta, [
        'methods'             => 'GET',
        'permission_callback' => 'cat_permiso',
        'callback'            => function (WP_REST_Request $req) use ($ruta, $fn, $cachear) {
            $p = $req->get_query_params();
            unset($p['key']);
            ksort($p);
            $clave = $ruta . wp_json_encode($req->get_url_params()) . wp_json_encode($p);
            $data  = $cachear ? cat_cache($clave, fn() => $fn($req)) : $fn($req);
            if (is_wp_error($data)) return $data;
            $res = rest_ensure_response($data);
            $res->header('Cache-Control', 'private, max-age=300');
            return $res;
        },
    ]);
}

add_action('rest_api_init', function () {

    // Diagnóstico: confirma que la clave funciona y qué ve el sitio.
    cat_ruta('/estado', function () {
        $s = cat_sitio();
        return [
            'sitio'   => get_the_title($s),
            'reglas'  => [
                'marcas'     => array_map('get_the_title', cat_ids(get_field('sitio_marcas', $s))) ?: 'todas',
                'categorias' => array_map(fn($t) => get_term($t)->slug ?? '', cat_ids(get_field('sitio_categorias', $s))) ?: 'todas',
                'excluidas'  => count(cat_ids(get_field('sitio_excluir', $s))),
            ],
            'totales' => [
                'bombas' => count(cat_bombas_visibles($s)),
                'kits'   => count(cat_kits_visibles($s)),
                'marcas' => count(cat_marcas_visibles($s)),
            ],
            'version' => CAT_VERSION,
            'hora'    => gmdate('c'),
        ];
    }, false);

    // Listado de bombas: ?categoria=metalicas&marca=fta-pump
    cat_ruta('/bombas', function (WP_REST_Request $req) {
        $extra = ['fields' => 'ids'];
        if ($c = $req->get_param('categoria')) {
            $extra['tax_query'] = [['taxonomy' => 'bomba_categoria', 'field' => 'slug', 'terms' => sanitize_title($c)]];
        }
        if ($m = $req->get_param('marca')) {
            $marca = get_page_by_path(sanitize_title($m), OBJECT, 'marca');
            $extra['meta_query'] = [['key' => 'bomba_marca', 'value' => $marca ? $marca->ID : -1]];
        }
        return array_map('cat_bomba_resumen', get_posts(cat_query_bombas(cat_sitio(), $extra)));
    });

    // Ficha completa: /bombas/f05m
    cat_ruta('/bombas/(?P<slug>[a-zA-Z0-9_\-]+)', function (WP_REST_Request $req) {
        $ids = get_posts(cat_query_bombas(cat_sitio(), ['name' => sanitize_title($req['slug']), 'fields' => 'ids']));
        return $ids ? cat_bomba_completa($ids[0])
                    : new WP_Error('no_encontrada', 'Bomba no encontrada.', ['status' => 404]);
    });

    // Kits de las bombas visibles: ?buscar=476-194&categoria=humedos
    cat_ruta('/kits', function (WP_REST_Request $req) {
        $kits = cat_kits_visibles(cat_sitio());
        if ($b = $req->get_param('buscar')) {
            $norm = fn($s) => strtolower(preg_replace('/[\s\.\-_]+/', '', $s));
            $q    = $norm($b);
            $kits = array_filter($kits, fn($k) => strpos($norm(get_the_title($k)), $q) !== false);
        }
        if ($c = $req->get_param('categoria')) {
            $kits = array_filter($kits, fn($k) => has_term(sanitize_title($c), 'kit_categoria', $k));
        }
        if ($m = $req->get_param('marca')) {
            $marca = get_page_by_path(sanitize_title($m), OBJECT, 'marca');
            $kits  = array_filter($kits, fn($k) => $marca && in_array($marca->ID, cat_ids(get_field('kit_marcas', $k)), true));
        }
        return array_values(array_map('cat_kit_resumen', $kits));
    });

    // Ficha de kit: /kits/476-194-351
    cat_ruta('/kits/(?P<slug>[a-zA-Z0-9_\-\.]+)', function (WP_REST_Request $req) {
        $kit = get_page_by_path(sanitize_title($req['slug']), OBJECT, 'kit');
        $s   = cat_sitio();
        if (!$kit || !in_array($kit->ID, cat_kits_visibles($s), true)) {
            return new WP_Error('no_encontrado', 'Kit no encontrado.', ['status' => 404]);
        }
        $d = cat_kit_resumen($kit->ID);
        $d['kit_detalles'] = (string) get_field('kit_detalles', $kit->ID);
        $d['kit_marcas']   = array_map('cat_marca_resumen', cat_publicados(cat_ids(get_field('kit_marcas', $kit->ID))));
        $d['kit_bombas']   = array_values(array_map('cat_bomba_resumen',
            array_intersect(cat_ids(get_field('kit_bombas', $kit->ID)), cat_bombas_visibles($s))));
        return $d;
    });

    // Marcas con al menos una bomba visible
    cat_ruta('/marcas', function () {
        return array_map(function ($m) {
            $d = cat_marca_resumen($m);
            $d['marca_descripcion_corta'] = (string) get_field('marca_descripcion_corta', $m);
            $d['bomba_categoria'] = cat_terminos($m, 'bomba_categoria');
            return $d;
        }, cat_marcas_visibles(cat_sitio()));
    });

    // Ficha de marca: /marcas/fta-pump
    cat_ruta('/marcas/(?P<slug>[a-zA-Z0-9_\-]+)', function (WP_REST_Request $req) {
        $marca = get_page_by_path(sanitize_title($req['slug']), OBJECT, 'marca');
        $s     = cat_sitio();
        if (!$marca || !in_array($marca->ID, cat_marcas_visibles($s), true)) {
            return new WP_Error('no_encontrada', 'Marca no encontrada.', ['status' => 404]);
        }
        $id = $marca->ID;
        $d  = cat_marca_resumen($id);
        $d['marca_logo']              = array_values(array_filter(array_column((array) get_field('marca_logo', $id), 'imagen')));
        $d['marca_descripcion_corta'] = (string) get_field('marca_descripcion_corta', $id);
        $d['marca_descripcion_larga'] = (string) get_field('marca_descripcion_larga', $id);
        $d['marca_enlace_fabricante'] = (string) get_field('marca_enlace_fabricante', $id);
        $d['marca_relacion']          = array_map('get_the_title', cat_publicados(cat_ids(get_field('marca_relacion', $id))));
        $d['bomba_categoria']         = cat_terminos($id, 'bomba_categoria');
        $d['bombas'] = array_map('cat_bomba_resumen',
            get_posts(cat_query_bombas($s, ['fields' => 'ids', 'meta_query' => [['key' => 'bomba_marca', 'value' => $id]]])));
        $d['kits'] = array_values(array_map('cat_kit_resumen',
            array_filter(cat_kits_visibles($s), fn($k) => in_array($id, cat_ids(get_field('kit_marcas', $k)), true))));
        return $d;
    });

    // Categorías de bomba y de kit
    cat_ruta('/categorias', function () {
        $fmt = function ($tax, $con_foto) {
            $terms = get_terms(['taxonomy' => $tax, 'hide_empty' => false]);
            if (is_wp_error($terms)) return [];
            return array_map(fn($t) => array_filter([
                'slug'        => $t->slug,
                'titulo'      => $t->name,
                'descripcion' => $t->description,
                'padre'       => $t->parent ? (get_term($t->parent)->slug ?? null) : null,
                'foto'        => $con_foto ? (get_field('bomba_categoria_foto', $t) ?: null) : false,
            ], fn($v) => $v !== false), $terms);
        };
        return ['bomba_categoria' => $fmt('bomba_categoria', true), 'kit_categoria' => $fmt('kit_categoria', false)];
    });

    // Cambios desde una fecha (respaldo si se pierde un aviso): ?desde=2026-11-12T00:00:00Z
    cat_ruta('/cambios', function (WP_REST_Request $req) {
        $desde = strtotime((string) $req->get_param('desde'));
        if (!$desde) return new WP_Error('desde_invalido', 'Indica ?desde= con una fecha ISO.', ['status' => 400]);
        $ids = get_posts([
            'post_type' => CAT_TIPOS, 'posts_per_page' => -1, 'fields' => 'ids',
            'post_status' => ['publish', 'draft', 'pending', 'private', 'future', 'trash'],
            'date_query' => [['column' => 'post_modified_gmt', 'after' => gmdate('Y-m-d H:i:s', $desde)]],
        ]);
        $out = array_map(fn($id) => [
            'tipo' => get_post_type($id), 'id' => (int) $id, 'slug' => cat_slug($id),
            'accion' => get_post_status($id) === 'publish' ? 'actualizado' : 'retirado',
            'updated_at' => get_post_modified_time('c', true, $id),
        ], $ids);
        foreach ((array) get_option('catalogo_borrados', []) as $b) {
            if (strtotime($b['updated_at']) > $desde) $out[] = $b;
        }
        if (get_post_modified_time('U', true, cat_sitio()) > $desde) {
            $out[] = ['tipo' => 'sitio', 'id' => cat_sitio(), 'slug' => '', 'accion' => 'reglas', 'updated_at' => get_post_modified_time('c', true, cat_sitio())];
        }
        return $out;
    }, false);
});

/* ==================================================================
 * 7. AVISOS (WEBHOOKS)
 * ================================================================== */
function cat_payload($post, $accion) {
    return ['tipo' => $post->post_type, 'id' => (int) $post->ID, 'slug' => cat_slug($post->ID),
            'accion' => $accion, 'updated_at' => gmdate('c')];
}

function cat_avisar(array $sitios, array $payload) {
    static $hecho = [];
    $firma = $payload['tipo'] . $payload['id'] . $payload['accion'];
    if (isset($hecho[$firma])) return;
    $hecho[$firma] = true;
    foreach ($sitios as $s) {
        if (get_field('sitio_webhook_url', $s)) {
            wp_schedule_single_event(time(), 'catalogo_webhook', [(int) $s, $payload, 1]);
        }
    }
}

function cat_enviar_webhook($sitio_id, array $payload) {
    $url = get_field('sitio_webhook_url', $sitio_id);
    if (!$url) return 'sin URL de webhook';
    $body = wp_json_encode($payload);
    $res  = wp_remote_post($url, [
        'timeout' => 10,
        'headers' => [
            'Content-Type'     => 'application/json',
            'X-Catalogo-Firma' => hash_hmac('sha256', $body, (string) get_field('sitio_api_key', $sitio_id)),
        ],
        'body' => $body,
    ]);
    $code  = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
    $texto = $code ? "HTTP $code" : 'error: ' . $res->get_error_message();
    update_post_meta($sitio_id, '_catalogo_ultimo_webhook',
        wp_date('Y-m-d H:i') . " · {$payload['tipo']} {$payload['accion']} · $texto");
    return $texto;
}

add_action('catalogo_webhook', function ($sitio_id, $payload, $intento) {
    if (get_post_status($sitio_id) !== 'publish') return;
    $r = cat_enviar_webhook($sitio_id, $payload);
    $ok = strpos($r, 'HTTP 2') === 0;
    if (!$ok && $intento < 3) {
        wp_schedule_single_event(time() + 300 * $intento, 'catalogo_webhook', [$sitio_id, $payload, $intento + 1]);
    }
}, 10, 3);

// Guardar, publicar, despublicar, papelera, restaurar (después de que ACF guarda: prioridad 99)
add_action('save_post', function ($id, $post) {
    if (wp_is_post_revision($id) || wp_is_post_autosave($id) || $post->post_status === 'auto-draft') return;
    if ($post->post_type === 'sitio') {
        cat_cache_limpiar();
        if ($post->post_status === 'publish') cat_avisar([$id], cat_payload($post, 'reglas'));
        return;
    }
    if (!in_array($post->post_type, CAT_TIPOS, true)) return;
    cat_cache_limpiar();
    cat_avisar(cat_sitios_activos(), cat_payload($post, $post->post_status === 'publish' ? 'actualizado' : 'retirado'));
}, 99, 2);

// Borrado definitivo
add_action('before_delete_post', function ($id) {
    $post = get_post($id);
    if (!$post || !in_array($post->post_type, CAT_TIPOS, true)) return;
    $p = cat_payload($post, 'retirado');
    $log = array_slice(array_merge([$p], (array) get_option('catalogo_borrados', [])), 0, 500);
    update_option('catalogo_borrados', $log, false);
    cat_cache_limpiar();
    cat_avisar(cat_sitios_activos(), $p);
});

// Categorías
foreach (['bomba_categoria', 'kit_categoria'] as $tax) {
    foreach (['created_', 'edited_', 'delete_'] as $ev) {
        add_action($ev . $tax, function ($term_id) use ($tax) {
            cat_cache_limpiar();
            cat_avisar(cat_sitios_activos(), ['tipo' => $tax, 'id' => (int) $term_id, 'slug' => '',
                'accion' => 'actualizado', 'updated_at' => gmdate('c')]);
        });
    }
}

/* ==================================================================
 * 8. VALIDACIÓN: el código del kit (título) no se repite
 * ================================================================== */
add_filter('wp_insert_post_data', function ($data, $postarr) {
    if ($data['post_type'] !== 'kit' || in_array($data['post_status'], ['auto-draft', 'trash', 'draft'], true)) return $data;
    $codigo = trim(wp_unslash($data['post_title']));
    if ($codigo === '') return $data;
    global $wpdb;
    $dup = $wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'kit' AND post_status NOT IN ('trash','auto-draft','inherit')
         AND post_title = %s AND ID <> %d LIMIT 1", $codigo, (int) ($postarr['ID'] ?? 0)));
    if ($dup) {
        $data['post_status'] = 'draft';
        cat_aviso_admin('warning', sprintf('El código «%s» ya existe en otro kit. Este kit quedó como borrador.', $codigo));
    }
    return $data;
}, 10, 2);

/* ==================================================================
 * 9. API NATIVA CERRADA para el público
 * ================================================================== */
add_filter('rest_pre_dispatch', function ($res, $server, $req) {
    if (!CATALOGO_CERRAR_API_NATIVA || current_user_can('edit_posts')) return $res;
    if (preg_match('#^/wp/v2/(bomba|marca|kit|sitio|bomba_categoria|kit_categoria)(/|$)#', $req->get_route())) {
        return new WP_Error('rest_forbidden', 'Usa /wp-json/' . CAT_NS . '/', ['status' => 401]);
    }
    return $res;
}, 10, 3);

/* ==================================================================
 * 10. PANEL: caja de pruebas en cada Sitio + avisos
 * ================================================================== */
function cat_aviso_admin($tipo, $msg) {
    set_transient('catalogo_aviso_' . get_current_user_id(), [$tipo, $msg], 60);
}

add_action('admin_notices', function () {
    $k = 'catalogo_aviso_' . get_current_user_id();
    if ($a = get_transient($k)) {
        delete_transient($k);
        printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr($a[0]), esc_html($a[1]));
    }
});

add_action('add_meta_boxes_sitio', function () {
    add_meta_box('catalogo_pruebas', 'Conexión y pruebas', function ($post) {
        $key = get_field('sitio_api_key', $post->ID);
        if (!$key) { echo '<p>Publica el sitio para generar su clave.</p>'; return; }
        $base = rest_url(CAT_NS . '/');
        echo '<p><strong>Base de la API</strong><br><code style="word-break:break-all">' . esc_html($base) . '</code></p>';
        echo '<p><strong>Prueba con curl</strong><br><code style="word-break:break-all">'
           . esc_html('curl -H "X-Catalogo-Key: ' . $key . '" ' . $base . 'estado') . '</code></p>';
        if (CATALOGO_KEY_EN_URL) {
            echo '<p><a href="' . esc_url(add_query_arg('key', $key, $base . 'estado')) . '" target="_blank">Abrir /estado en el navegador</a></p>';
        }
        $ultimo = get_post_meta($post->ID, '_catalogo_ultimo_webhook', true);
        echo '<p><strong>Último aviso</strong><br>' . esc_html($ultimo ?: 'Ninguno todavía') . '</p>';
        if (get_field('sitio_webhook_url', $post->ID)) {
            $url = wp_nonce_url(admin_url('admin-post.php?action=catalogo_probar_webhook&sitio=' . $post->ID), 'catalogo_probar_' . $post->ID);
            echo '<p><a class="button" href="' . esc_url($url) . '">Enviar aviso de prueba</a></p>';
        }
    }, 'sitio', 'side');
});

add_action('admin_post_catalogo_probar_webhook', function () {
    $id = (int) ($_GET['sitio'] ?? 0);
    check_admin_referer('catalogo_probar_' . $id);
    if (!current_user_can('edit_post', $id)) wp_die('Sin permiso.');
    $r = cat_enviar_webhook($id, ['tipo' => 'prueba', 'id' => 0, 'slug' => '', 'accion' => 'prueba', 'updated_at' => gmdate('c')]);
    cat_aviso_admin(strpos($r, 'HTTP 2') === 0 ? 'success' : 'error', 'Aviso de prueba: ' . $r);
    wp_safe_redirect(get_edit_post_link($id, 'url'));
    exit;
});

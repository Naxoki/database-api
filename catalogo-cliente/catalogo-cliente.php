<?php
/**
 * Plugin Name: Catálogo Cliente
 * Description: Conecta este sitio con el catálogo central de bombas. Usa catalogo('bombas/f05m') en las plantillas.
 * Version: 1.1.0
 * Requires PHP: 7.4
 */

// Salir si se abre el archivo fuera de WordPress.
if (!defined('ABSPATH')) exit;

/* ------------------------------------------------------------------
 * Configuración: Ajustes → Catálogo (o constantes en wp-config.php,
 * que tienen prioridad: CATALOGO_URL, CATALOGO_KEY)
 * ------------------------------------------------------------------ */
// Lee un ajuste ('url' o 'key'): primero la constante de wp-config.php, si no, la opción guardada.
function catcli_conf($clave) {
    $const = 'CATALOGO_' . strtoupper($clave);
    if (defined($const)) return constant($const);
    $o = get_option('catalogo_cliente', []);
    return $o[$clave] ?? '';
}

/* ------------------------------------------------------------------
 * Función principal para las plantillas
 *   $bomba  = catalogo('bombas/f05m');
 *   $bombas = catalogo('bombas?categoria=metalicas');
 * ------------------------------------------------------------------ */
// Pide una ruta al catálogo con caché local; si el catálogo falla, entrega la última copia buena.
function catalogo($ruta, $ttl = HOUR_IN_SECONDS) {
    $ruta  = ltrim($ruta, '/');
    // La versión de la caché cambia cuando llega un aviso, lo que invalida todo de una vez.
    $ver   = (int) get_option('catalogo_cliente_ver', 1);
    $k     = 'catcli_' . md5($ver . '|' . $ruta);
    // 1. Copia vigente en transient.
    $copia = get_transient($k);
    if ($copia !== false) return $copia;

    // Sin URL o clave configuradas no se puede consultar.
    $base = trailingslashit(catcli_conf('url'));
    $key  = catcli_conf('key');
    if (!$base || !$key) return null;

    // 2. Pedir al catálogo con la clave en el header.
    $res = wp_remote_get($base . $ruta, [
        'timeout' => 5,
        'headers' => ['X-Catalogo-Key' => $key],
    ]);

    // Si responde 200, guarda la copia y una "última copia buena" de respaldo.
    $respaldo = 'catcli_r_' . md5($ruta);
    if (!is_wp_error($res) && wp_remote_retrieve_response_code($res) === 200) {
        $data = json_decode(wp_remote_retrieve_body($res), true);
        set_transient($k, $data, $ttl);
        update_option($respaldo, $data, false);   // última copia buena
        return $data;
    }
    // El catálogo no respondió: usar la última copia buena
    $data = get_option($respaldo, null);
    if ($data !== null) set_transient($k, $data, 5 * MINUTE_IN_SECONDS);
    return $data;
}

// Invalida toda la caché local subiendo el número de versión.
function catalogo_limpiar_cache() {
    update_option('catalogo_cliente_ver', (int) get_option('catalogo_cliente_ver', 1) + 1, false);
}

/* ------------------------------------------------------------------
 * Webhook: el catálogo avisa aquí cuando algo cambia
 *   URL: https://ESTE-SITIO/wp-json/catalogo-cliente/v1/aviso
 * ------------------------------------------------------------------ */
// Registra la ruta que recibe los avisos del catálogo.
add_action('rest_api_init', function () {
    register_rest_route('catalogo-cliente/v1', '/aviso', [
        'methods'             => 'POST',
        'permission_callback' => '__return_true', // la seguridad es la firma
        'callback'            => function (WP_REST_Request $req) {
            // Comprueba la firma HMAC del aviso con la clave API de este sitio.
            $body  = $req->get_body();
            $firma = hash_hmac('sha256', $body, (string) catcli_conf('key'));
            if (!catcli_conf('key') || !hash_equals($firma, (string) $req->get_header('x-catalogo-firma'))) {
                return new WP_Error('firma_invalida', 'Firma inválida.', ['status' => 401]);
            }
            // Aviso válido: vacía la caché y anota cuál fue el último aviso.
            $aviso = json_decode($body, true) ?: [];
            catalogo_limpiar_cache();
            update_option('catalogo_cliente_ultimo', wp_date('Y-m-d H:i') . ' · ' .
                ($aviso['tipo'] ?? '?') . ' ' . ($aviso['slug'] ?? '') . ' ' . ($aviso['accion'] ?? ''), false);
            return ['ok' => true];
        },
    ]);
});

/* ------------------------------------------------------------------
 * Página de ajustes: Ajustes → Catálogo
 * ------------------------------------------------------------------ */
// Agrega "Catálogo" al menú Ajustes del panel.
add_action('admin_menu', function () {
    add_options_page('Catálogo', 'Catálogo', 'manage_options', 'catalogo-cliente', 'catcli_pagina');
});

// Registra la opción donde se guardan la URL y la clave, limpiándolas al guardar.
add_action('admin_init', function () {
    register_setting('catalogo_cliente', 'catalogo_cliente', [
        'sanitize_callback' => fn($v) => [
            'url'    => esc_url_raw(trim($v['url'] ?? '')),
            'key'    => sanitize_text_field($v['key'] ?? ''),
        ],
    ]);
});

// Acción del botón "Limpiar caché ahora".
add_action('admin_post_catcli_limpiar', function () {
    check_admin_referer('catcli_limpiar');
    if (!current_user_can('manage_options')) wp_die('Sin permiso.');
    catalogo_limpiar_cache();
    wp_safe_redirect(admin_url('options-general.php?page=catalogo-cliente&limpio=1'));
    exit;
});

// Dibuja la página de ajustes: formulario, URL del webhook, estado de la conexión y botón de caché.
function catcli_pagina() {
    $o = get_option('catalogo_cliente', []);
    // Imprime una fila del formulario; se deshabilita si el valor viene de wp-config.php.
    $campo = function ($k, $label, $ph) use ($o) {
        $const = defined('CATALOGO_' . strtoupper($k));
        printf('<tr><th><label>%s</label></th><td><input class="regular-text" name="catalogo_cliente[%s]" value="%s" placeholder="%s" %s>%s</td></tr>',
            esc_html($label), esc_attr($k), esc_attr($o[$k] ?? ''), esc_attr($ph),
            $const ? 'disabled' : '', $const ? ' <em>definido en wp-config.php</em>' : '');
    };
    echo '<div class="wrap"><h1>Catálogo</h1>';
    if (!empty($_GET['limpio'])) echo '<div class="notice notice-success"><p>Caché limpiada.</p></div>';

    // Formulario de URL y clave.
    echo '<form method="post" action="options.php">';
    settings_fields('catalogo_cliente');
    echo '<table class="form-table">';
    $campo('url', 'URL de la API', 'https://dev.epumparts.cl/wp-json/catalogo/v1/');
    $campo('key', 'Clave API', 'Clave de la ficha de este sitio en el catálogo');
    echo '</table>';
    submit_button('Guardar');
    echo '</form>';

    // URL del webhook de este sitio y último aviso recibido.
    echo '<h2>Webhook de este sitio</h2><p>Pega esta URL en el campo <strong>Webhook</strong> de la ficha del sitio en el catálogo:</p>';
    echo '<p><code>' . esc_html(rest_url('catalogo-cliente/v1/aviso')) . '</code></p>';
    echo '<p><strong>Último aviso recibido:</strong> ' . esc_html(get_option('catalogo_cliente_ultimo', 'Ninguno todavía')) . '</p>';

    // Prueba de conexión: consulta /estado y muestra el código HTTP y la respuesta.
    echo '<h2>Estado de la conexión</h2>';
    if (catcli_conf('url') && catcli_conf('key')) {
        $res = wp_remote_get(trailingslashit(catcli_conf('url')) . 'estado',
            ['timeout' => 5, 'headers' => ['X-Catalogo-Key' => catcli_conf('key')]]);
        if (is_wp_error($res)) {
            echo '<p style="color:#b32d2e">Error: ' . esc_html($res->get_error_message()) . '</p>';
        } else {
            $code = wp_remote_retrieve_response_code($res);
            $color = $code === 200 ? '#007017' : '#b32d2e';
            echo '<p style="color:' . $color . '"><strong>HTTP ' . (int) $code . '</strong></p>';
            echo '<pre style="background:#fff;padding:12px;max-height:300px;overflow:auto">'
               . esc_html(wp_json_encode(json_decode(wp_remote_retrieve_body($res)), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
               . '</pre>';
        }
    } else {
        echo '<p>Completa la URL y la clave para probar la conexión.</p>';
    }

    // Botón para vaciar la caché local a mano.
    $url = wp_nonce_url(admin_url('admin-post.php?action=catcli_limpiar'), 'catcli_limpiar');
    echo '<p><a class="button" href="' . esc_url($url) . '">Limpiar caché ahora</a></p></div>';
}

/* ------------------------------------------------------------------
 * Shortcode de prueba: [catalogo_prueba] en cualquier página
 * ------------------------------------------------------------------ */
// Muestra una lista simple de bombas (foto, modelo, título largo y marca) para probar la conexión.
add_shortcode('catalogo_prueba', function () {
    $bombas = catalogo('bombas');
    if (!$bombas) return '<p>No se pudo leer el catálogo. Revisa Ajustes → Catálogo.</p>';
    $html = '<ul>';
    foreach ($bombas as $b) {
        $html .= sprintf('<li><img src="%s" alt="" style="width:60px;vertical-align:middle"> <strong>%s</strong> · %s · %s</li>',
            esc_url($b['bomba_foto'] ?? ''), esc_html($b['bomba_titulo']),
            esc_html($b['bomba_titulo_largo']), esc_html($b['bomba_marca']['marca_titulo'] ?? ''));
    }
    return $html . '</ul>';
});

<?php
/**
 * Plugin Name: Catálogo Cliente
 * Description: Conecta este sitio con el catálogo central de bombas. Usa dbe_catalogo('bombas/f05m') en las plantillas. Un solo archivo: funciona como plugin de WordPress y como include en PHP nativo.
 * Version: 3.0.3
 * Requires PHP: 7.4
 *
 * USO EN WORDPRESS
 *   Instalar como plugin (wp-content/plugins/dbe-catalogo-cliente/dbe-catalogo-cliente.php) y completar
 *   Ajustes → Catálogo (o definir DBE_CATALOGO_URL y DBE_CATALOGO_KEY en wp-config.php).
 *   Webhook: https://ESTE-SITIO/wp-json/dbe-catalogo-cliente/v1/aviso
 *
 * USO EN PHP NATIVO (no WordPress)
 *   1. Copiar este archivo como <sitio>/catalogo/catalogo.php
 *   2. Guardar la Clave API (y la URL si no es la de desarrollo) de una de estas formas:
 *        a) crear <sitio>/catalogo/catalogo-config.php con:  <?php return ['url' => '...', 'key' => '...'];
 *           (necesario para que el WEBHOOK funcione: llega directo a este archivo, sin pasar por functions.php)
 *        b) definir DBE_CATALOGO_URL y DBE_CATALOGO_KEY antes del require_once (solo sirve para la lectura).
 *   3. En functions.php:  require_once __DIR__ . '/catalogo/catalogo.php';
 *   4. Webhook: la URL pública de este archivo (ej. https://eppa.cl/catalogo/catalogo.php)
 *      va en el campo "Webhook" de la ficha del sitio en el catálogo.
 *
 * En ambos casos:  $bomba = dbe_catalogo('bombas/f05m');
 */

// Evita cargar el archivo dos veces (por ejemplo plugin activo + require_once).
if (defined('DBE_CLI_VERSION')) return;
// Versión de este cliente (debe coincidir con "Version:" de arriba).
define('DBE_CLI_VERSION', '3.0.3');
// true si corre dentro de WordPress, false si es PHP nativo.
define('DBE_CLI_WP', defined('ABSPATH'));

// Tiempo de vida de cada copia local, en segundos (sobrescribible antes de cargar el archivo).
if (!defined('DBE_CATALOGO_TTL')) define('DBE_CATALOGO_TTL', 3600);

/* ==================================================================
 * 1. CONFIGURACIÓN (común)
 * ================================================================== */
// Lee un ajuste ('url', 'key' o 'cache_dir'): constante, luego ajustes de WordPress o catalogo-config.php.
function dbe_cli_conf($clave) {
    // Las constantes DBE_CATALOGO_URL / DBE_CATALOGO_KEY / DBE_CATALOGO_CACHE_DIR siempre tienen prioridad.
    $const = 'DBE_CATALOGO_' . strtoupper($clave);
    if (defined($const)) return constant($const);
    // WordPress: ajustes guardados en Ajustes → Catálogo.
    if (DBE_CLI_WP) {
        $ajustes = get_option('dbe_catalogo_cliente', []);
        return $ajustes[$clave] ?? '';
    }
    // PHP nativo: archivo catalogo-config.php junto a este (devuelve un array), leído una sola vez.
    static $config = null;
    if ($config === null) {
        $archivo_config = __DIR__ . '/catalogo-config.php';
        $config = is_file($archivo_config) ? (array) include $archivo_config : [];
    }
    if (isset($config[$clave])) return $config[$clave];
    // Valores por defecto de PHP nativo.
    if ($clave === 'url')       return 'https://dev.epumparts.cl/wp-json/dbe-catalogo/v1/';
    if ($clave === 'cache_dir') return __DIR__ . '/cache-catalogo';
    return '';
}

// Comprueba la firma HMAC-SHA256 de un aviso usando la Clave API del sitio.
function dbe_cli_firma_valida($body, $firma) {
    $key = (string) dbe_cli_conf('key');
    return $key !== '' && hash_equals(hash_hmac('sha256', $body, $key), (string) $firma);
}

/* ==================================================================
 * 2. TRANSPORTE Y CACHÉ (según el entorno)
 *    dbe_cli_pedir()          → pide una URL al catálogo y devuelve [código HTTP, cuerpo]
 *    dbe_cli_copia_vigente()  → copia local no vencida, o false si no hay
 *    dbe_cli_guardar()        → guarda una copia buena (y el respaldo de la última copia buena)
 *    dbe_cli_respaldo()       → última copia buena aunque esté vencida, o null
 *    dbe_cli_olvidar()        → borra la copia y el respaldo de una ruta que el catálogo ya no entrega
 *    dbe_catalogo_limpiar_cache()→ invalida todas las copias
 * ================================================================== */
if (DBE_CLI_WP) {

    // Migración desde la v2.x (una sola vez): copia los ajustes guardados con el nombre antiguo y actualiza el namespace de la URL.
    if (get_option('dbe_catalogo_cliente', null) === null && is_array($dbe_viejo = get_option('catalogo_cliente', null))) {
        if (!empty($dbe_viejo['url'])) $dbe_viejo['url'] = str_replace('/catalogo/v1', '/dbe-catalogo/v1', $dbe_viejo['url']);
        update_option('dbe_catalogo_cliente', $dbe_viejo);
    }
    unset($dbe_viejo);

    // WordPress: pide la URL con wp_remote_get y la clave en el header.
    function dbe_cli_pedir($url, $key) {
        $res = wp_remote_get($url, ['timeout' => 5, 'headers' => ['X-DBE-Catalogo-Key' => $key]]);
        if (is_wp_error($res)) return [0, ''];
        return [(int) wp_remote_retrieve_response_code($res), (string) wp_remote_retrieve_body($res)];
    }

    // WordPress: nombre del transient de una ruta (incluye la versión de caché, que cambia con cada aviso).
    function dbe_cli_clave($ruta) {
        return 'dbe_cli_' . md5((int) get_option('dbe_catalogo_cliente_ver', 1) . '|' . $ruta);
    }

    // WordPress: copia en transient (false si no existe o venció).
    function dbe_cli_copia_vigente($ruta, $ttl) {
        return get_transient(dbe_cli_clave($ruta));
    }

    // WordPress: guarda el transient y la "última copia buena" en una opción sin autocarga.
    function dbe_cli_guardar($ruta, $data, $body, $ttl) {
        set_transient(dbe_cli_clave($ruta), $data, $ttl);
        update_option('dbe_cli_r_' . md5($ruta), $data, false);
    }

    // WordPress: última copia buena; si existe la deja 5 min en transient para no insistir al catálogo.
    function dbe_cli_respaldo($ruta) {
        $data = get_option('dbe_cli_r_' . md5($ruta), null);
        if ($data !== null) set_transient(dbe_cli_clave($ruta), $data, 5 * MINUTE_IN_SECONDS);
        return $data;
    }

    // WordPress: borra el transient y la última copia buena de una ruta.
    function dbe_cli_olvidar($ruta) {
        delete_transient(dbe_cli_clave($ruta));
        delete_option('dbe_cli_r_' . md5($ruta));
    }

    // WordPress: invalida toda la caché subiendo el número de versión.
    function dbe_catalogo_limpiar_cache() {
        update_option('dbe_catalogo_cliente_ver', (int) get_option('dbe_catalogo_cliente_ver', 1) + 1, false);
    }

} else {

    // PHP nativo: pide la URL con cURL y la clave en el header.
    function dbe_cli_pedir($url, $key) {
        if (!function_exists('curl_init')) return [0, ''];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => ['X-DBE-Catalogo-Key: ' . $key],
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, (string) $body];
    }

    // PHP nativo: archivo de caché de una ruta (crea la carpeta, protegida con .htaccess, la primera vez).
    function dbe_cli_archivo($ruta) {
        $dir = (string) dbe_cli_conf('cache_dir');
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
            file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        return $dir . '/' . md5($ruta) . '.json';
    }

    // PHP nativo: copia en archivo si no ha vencido (false si no existe o venció).
    function dbe_cli_copia_vigente($ruta, $ttl) {
        $archivo = dbe_cli_archivo($ruta);
        if (is_file($archivo) && time() - filemtime($archivo) < $ttl) {
            return json_decode(file_get_contents($archivo), true);
        }
        return false;
    }

    // PHP nativo: guarda la respuesta tal cual en el archivo (el archivo es también el respaldo).
    function dbe_cli_guardar($ruta, $data, $body, $ttl) {
        file_put_contents(dbe_cli_archivo($ruta), $body);
    }

    // PHP nativo: última copia del archivo aunque esté vencida (null si no hay).
    function dbe_cli_respaldo($ruta) {
        $archivo = dbe_cli_archivo($ruta);
        return is_file($archivo) ? json_decode(file_get_contents($archivo), true) : null;
    }

    // PHP nativo: borra el archivo de una ruta (es la copia y el respaldo a la vez).
    function dbe_cli_olvidar($ruta) {
        $archivo = dbe_cli_archivo($ruta);
        if (is_file($archivo)) @unlink($archivo);
    }

    // PHP nativo: borra todas las copias locales.
    function dbe_catalogo_limpiar_cache() {
        foreach (glob(((string) dbe_cli_conf('cache_dir')) . '/*.json') ?: [] as $archivo) {
            @unlink($archivo);
        }
    }
}

// true si el catálogo confirma que el contenido no existe o el sitio no puede verlo (404 con el código propio de la API).
// Un 404 distinto (plugin del catálogo desactivado, URL mal escrita) cuenta como falla y sigue usando el respaldo.
function dbe_cli_no_existe($code, $body) {
    if ($code !== 404) return false;
    $error = json_decode($body, true);
    return is_array($error) && in_array($error['code'] ?? '', ['no_encontrada', 'no_encontrado'], true);
}

/* ==================================================================
 * 3. FUNCIÓN PÚBLICA (igual en ambos entornos)
 *    $bomba  = dbe_catalogo('bombas/f05m');
 *    $bombas = dbe_catalogo('bombas?categoria=metalicas');
 * ================================================================== */
if (!function_exists('dbe_catalogo')) {
    // Pide una ruta al catálogo con copia local; si el catálogo falla, entrega la última copia buena.
    // Devuelve null si el contenido no existe o el sitio no puede verlo.
    function dbe_catalogo($ruta, $ttl = DBE_CATALOGO_TTL) {
        $ruta = ltrim($ruta, '/');

        // 1. Copia local vigente.
        $copia = dbe_cli_copia_vigente($ruta, $ttl);
        if ($copia !== false) return $copia;

        // Sin URL o clave configuradas no se puede consultar.
        $base = (string) dbe_cli_conf('url');
        $key  = (string) dbe_cli_conf('key');
        if ($base === '' || $key === '') return null;

        // 2. Pedir al catálogo; si responde 200, guardar la copia y devolver los datos.
        [$code, $body] = dbe_cli_pedir(rtrim($base, '/') . '/' . $ruta, $key);
        if ($code === 200 && $body !== '') {
            $data = json_decode($body, true);
            dbe_cli_guardar($ruta, $data, $body, $ttl);
            return $data;
        }

        // 3. El contenido se retiró o las reglas del sitio lo ocultan: borrar la copia para no seguir mostrándolo.
        if (dbe_cli_no_existe($code, $body)) {
            dbe_cli_olvidar($ruta);
            return null;
        }

        // 4. El catálogo falló o no respondió: usar la última copia buena.
        return dbe_cli_respaldo($ruta);
    }
}

/* ==================================================================
 * 4A. PHP NATIVO: webhook (el catálogo llama a este archivo por POST)
 * ================================================================== */
// Solo actúa si el archivo se abrió directamente por URL (no si fue incluido desde otro).
if (!DBE_CLI_WP && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    // Solo se aceptan avisos por POST; con GET responde 405.
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        exit;
    }
    // Verifica la firma HMAC con la Clave API de este sitio.
    $body = file_get_contents('php://input');
    if (!dbe_cli_firma_valida($body, $_SERVER['HTTP_X_DBE_CATALOGO_FIRMA'] ?? '')) {
        http_response_code(401);
        exit('firma invalida');
    }
    // Cualquier aviso borra la copia local; la siguiente visita pide datos frescos.
    dbe_catalogo_limpiar_cache();
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    exit;
}

/* ==================================================================
 * 4B. WORDPRESS: webhook, ajustes, estado y shortcode (solo en WordPress)
 * ================================================================== */
if (DBE_CLI_WP) {

    /* ------------------------------------------------------------------
     * Webhook: el catálogo avisa aquí cuando algo cambia
     *   URL: https://ESTE-SITIO/wp-json/dbe-catalogo-cliente/v1/aviso
     * ------------------------------------------------------------------ */
    // Registra la ruta que recibe los avisos del catálogo.
    add_action('rest_api_init', function () {
        register_rest_route('dbe-catalogo-cliente/v1', '/aviso', [
            'methods'             => 'POST',
            'permission_callback' => '__return_true', // la seguridad es la firma
            'callback'            => function (WP_REST_Request $req) {
                // Comprueba la firma HMAC del aviso con la clave API de este sitio.
                $body = $req->get_body();
                if (!dbe_cli_firma_valida($body, $req->get_header('x-dbe-catalogo-firma'))) {
                    return new WP_Error('firma_invalida', 'Firma inválida.', ['status' => 401]);
                }
                // Aviso válido: vacía la caché y anota cuál fue el último aviso.
                $aviso = json_decode($body, true) ?: [];
                dbe_catalogo_limpiar_cache();
                update_option('dbe_catalogo_cliente_ultimo', wp_date('Y-m-d H:i') . ' · ' .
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
        add_options_page('Catálogo', 'Catálogo', 'manage_options', 'dbe-catalogo-cliente', 'dbe_cli_pagina');
    });

    // Registra la opción donde se guardan la URL y la clave, limpiándolas al guardar.
    add_action('admin_init', function () {
        register_setting('dbe_catalogo_cliente', 'dbe_catalogo_cliente', [
            'sanitize_callback' => fn($valores) => [
                'url'    => esc_url_raw(trim($valores['url'] ?? '')),
                'key'    => sanitize_text_field($valores['key'] ?? ''),
            ],
        ]);
    });

    // Acción del botón "Limpiar caché ahora".
    add_action('admin_post_dbe_cli_limpiar', function () {
        check_admin_referer('dbe_cli_limpiar');
        if (!current_user_can('manage_options')) wp_die('Sin permiso.');
        dbe_catalogo_limpiar_cache();
        wp_safe_redirect(admin_url('options-general.php?page=dbe-catalogo-cliente&limpio=1'));
        exit;
    });

    // Dibuja la página de ajustes: formulario, URL del webhook, estado de la conexión y botón de caché.
    function dbe_cli_pagina() {
        $ajustes = get_option('dbe_catalogo_cliente', []);
        // Imprime una fila del formulario; se deshabilita si el valor viene de wp-config.php.
        $campo = function ($clave, $label, $placeholder) use ($ajustes) {
            $const = defined('DBE_CATALOGO_' . strtoupper($clave));
            printf('<tr><th><label>%s</label></th><td><input class="regular-text" name="dbe_catalogo_cliente[%s]" value="%s" placeholder="%s" %s>%s</td></tr>',
                esc_html($label), esc_attr($clave), esc_attr($ajustes[$clave] ?? ''), esc_attr($placeholder),
                $const ? 'disabled' : '', $const ? ' <em>definido en wp-config.php</em>' : '');
        };
        echo '<div class="wrap"><h1>Catálogo</h1>';
        if (!empty($_GET['limpio'])) echo '<div class="notice notice-success"><p>Caché limpiada.</p></div>';

        // Formulario de URL y clave.
        echo '<form method="post" action="options.php">';
        settings_fields('dbe_catalogo_cliente');
        echo '<table class="form-table">';
        $campo('url', 'URL de la API', 'https://dev.epumparts.cl/wp-json/dbe-catalogo/v1/');
        $campo('key', 'Clave API', 'Clave de la ficha de este sitio en el catálogo');
        echo '</table>';
        submit_button('Guardar');
        echo '</form>';

        // URL del webhook de este sitio y último aviso recibido.
        echo '<h2>Webhook de este sitio</h2><p>Pega esta URL en el campo <strong>Webhook</strong> de la ficha del sitio en el catálogo:</p>';
        echo '<p><code>' . esc_html(rest_url('dbe-catalogo-cliente/v1/aviso')) . '</code></p>';
        echo '<p><strong>Último aviso recibido:</strong> ' . esc_html(get_option('dbe_catalogo_cliente_ultimo', 'Ninguno todavía')) . '</p>';

        // Prueba de conexión: consulta /estado y muestra el código HTTP y la respuesta.
        echo '<h2>Estado de la conexión</h2>';
        if (dbe_cli_conf('url') && dbe_cli_conf('key')) {
            $res = wp_remote_get(trailingslashit(dbe_cli_conf('url')) . 'estado',
                ['timeout' => 5, 'headers' => ['X-DBE-Catalogo-Key' => dbe_cli_conf('key')]]);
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
        $url = wp_nonce_url(admin_url('admin-post.php?action=dbe_cli_limpiar'), 'dbe_cli_limpiar');
        echo '<p><a class="button" href="' . esc_url($url) . '">Limpiar caché ahora</a></p></div>';
    }

    /* ------------------------------------------------------------------
     * Shortcode de prueba: [dbe_catalogo_prueba] en cualquier página
     * ------------------------------------------------------------------ */
    // Muestra una lista simple de bombas (foto, modelo, título largo y marca) para probar la conexión.
    add_shortcode('dbe_catalogo_prueba', function () {
        $bombas = dbe_catalogo('bombas');
        if (!$bombas) return '<p>No se pudo leer el catálogo. Revisa Ajustes → Catálogo.</p>';
        $html = '<ul>';
        foreach ($bombas as $bomba) {
            $html .= sprintf('<li><img src="%s" alt="" style="width:60px;vertical-align:middle"> <strong>%s</strong> · %s · %s</li>',
                esc_url($bomba['bomba_foto'] ?? ''), esc_html($bomba['bomba_titulo']),
                esc_html($bomba['bomba_titulo_largo']), esc_html($bomba['bomba_marca']['marca_titulo'] ?? ''));
        }
        return $html . '</ul>';
    });
}

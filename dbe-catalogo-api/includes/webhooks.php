<?php
// Avisos (webhooks): cola, envío firmado con HMAC y reintentos por WP-Cron.
if (!defined('ABSPATH')) exit;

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

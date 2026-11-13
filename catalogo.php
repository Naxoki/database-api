<?php
/**
 * catalogo.php — un solo archivo por sitio PHP (no WordPress).
 *
 * 1. Lectura:  inclúyelo desde functions.php y usa catalogo('bombas/f05m').
 * 2. Webhook:  su URL pública (ej. https://eppa.cl/catalogo/catalogo.php)
 *              va en el campo "Webhook" de la ficha del sitio en el catálogo.
 *
 * Solo hay que completar la Clave API de este sitio.
 */

if (!defined('CATALOGO_URL'))       define('CATALOGO_URL', 'https://dev.epumparts.cl/wp-json/catalogo/v1/');
if (!defined('CATALOGO_KEY'))       define('CATALOGO_KEY', 'PEGA_AQUI_LA_CLAVE_API_DEL_SITIO');
if (!defined('CATALOGO_CACHE_DIR')) define('CATALOGO_CACHE_DIR', __DIR__ . '/cache-catalogo');
if (!defined('CATALOGO_TTL'))       define('CATALOGO_TTL', 3600); // segundos

/* ------------------------------------------------------------------
 * Lectura del catálogo con copia local
 * ------------------------------------------------------------------ */
if (!function_exists('catalogo')) {
    function catalogo($ruta, $ttl = CATALOGO_TTL) {
        if (!is_dir(CATALOGO_CACHE_DIR)) {
            mkdir(CATALOGO_CACHE_DIR, 0755, true);
            file_put_contents(CATALOGO_CACHE_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        $archivo = CATALOGO_CACHE_DIR . '/' . md5($ruta) . '.json';

        // 1. Copia local vigente
        if (is_file($archivo) && time() - filemtime($archivo) < $ttl) {
            return json_decode(file_get_contents($archivo), true);
        }

        // 2. Pedir al catálogo
        $ch = curl_init(CATALOGO_URL . ltrim($ruta, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => ['X-Catalogo-Key: ' . CATALOGO_KEY],
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code === 200 && $body) {
            file_put_contents($archivo, $body);
            return json_decode($body, true);
        }

        // 3. Si el catálogo falla, usar la última copia aunque esté vencida
        return is_file($archivo) ? json_decode(file_get_contents($archivo), true) : null;
    }
}

/* ------------------------------------------------------------------
 * Webhook: solo actúa cuando el catálogo llama a este archivo por POST
 * ------------------------------------------------------------------ */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        exit;
    }
    $body  = file_get_contents('php://input');
    $firma = hash_hmac('sha256', $body, CATALOGO_KEY);

    if (!hash_equals($firma, $_SERVER['HTTP_X_CATALOGO_FIRMA'] ?? '')) {
        http_response_code(401);
        exit('firma invalida');
    }

    // Cualquier aviso borra la copia local; la siguiente visita pide datos frescos
    foreach (glob(CATALOGO_CACHE_DIR . '/*.json') ?: [] as $f) {
        @unlink($f);
    }

    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    exit;
}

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

// URL base de la API del catálogo.
if (!defined('CATALOGO_URL'))       define('CATALOGO_URL', 'https://dev.epumparts.cl/wp-json/catalogo/v1/');
// Clave API de este sitio (la de su ficha en el catálogo).
if (!defined('CATALOGO_KEY'))       define('CATALOGO_KEY', 'PEGA_AQUI_LA_CLAVE_API_DEL_SITIO');
// Carpeta donde se guardan las copias locales de las respuestas.
if (!defined('CATALOGO_CACHE_DIR')) define('CATALOGO_CACHE_DIR', __DIR__ . '/cache-catalogo');
// Tiempo de vida de cada copia local, en segundos.
if (!defined('CATALOGO_TTL'))       define('CATALOGO_TTL', 3600); // segundos

/* ------------------------------------------------------------------
 * Lectura del catálogo con copia local
 * ------------------------------------------------------------------ */
if (!function_exists('catalogo')) {
    // Pide una ruta al catálogo con copia local en archivo; si el catálogo falla, usa la última copia.
    function catalogo($ruta, $ttl = CATALOGO_TTL) {
        // Crea la carpeta de caché la primera vez y la protege con .htaccess.
        if (!is_dir(CATALOGO_CACHE_DIR)) {
            mkdir(CATALOGO_CACHE_DIR, 0755, true);
            file_put_contents(CATALOGO_CACHE_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        // Cada ruta tiene su propio archivo (nombre = hash de la ruta).
        $archivo = CATALOGO_CACHE_DIR . '/' . md5($ruta) . '.json';

        // 1. Copia local vigente
        if (is_file($archivo) && time() - filemtime($archivo) < $ttl) {
            return json_decode(file_get_contents($archivo), true);
        }

        // 2. Pedir al catálogo (con la clave en el header)
        $ch = curl_init(CATALOGO_URL . ltrim($ruta, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_HTTPHEADER     => ['X-Catalogo-Key: ' . CATALOGO_KEY],
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        // Si responde 200, guarda la copia y devuelve los datos.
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
// Solo entra aquí si el archivo se abrió directamente por URL (no si fue incluido desde otro).
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    // Solo se aceptan avisos por POST.
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        exit;
    }
    // Verifica la firma HMAC del aviso con la clave de este sitio.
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

    // Responde OK al catálogo.
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    exit;
}

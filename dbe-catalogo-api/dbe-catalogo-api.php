<?php
/**
 * Plugin Name: Catálogo API
 * Description: API del catálogo de bombas para los sitios consumidores: /wp-json/dbe-catalogo/v1/
 * Version: 3.0.0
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
define('DBE_CAT_VERSION', '3.0.0');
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

// Migración desde la v1.x (una sola vez): conserva el registro de borrados que usa /cambios.
if (get_option('dbe_catalogo_borrados', null) === null && is_array($dbe_viejo = get_option('catalogo_borrados', null))) {
    update_option('dbe_catalogo_borrados', $dbe_viejo, false);
}
unset($dbe_viejo);

/* ------------------------------------------------------------------
 * Carga de archivos
 * ------------------------------------------------------------------ */
// En este orden: primero las claves de campos (algunos hooks las usan al registrarse). Las funciones pueden
// estar en cualquier archivo porque los hooks se ejecutan después. Se cargan siempre, también admin/:
// los filtros de ACF se ejecutan en AJAX y al guardar. El orden mantiene el de los hooks de la v2.x.
$dbe_archivos = [
    'includes/campos.php',
    'includes/utilidades.php',
    'includes/idioma.php',
    'includes/sitios.php',
    'includes/autenticacion.php',
    'includes/visibilidad.php',
    'includes/formato/imagenes.php',
    'includes/formato/comun.php',
    'includes/formato/marcas.php',
    'includes/formato/bombas.php',
    'includes/formato/kits.php',
    'includes/cache.php',
    'includes/rest/nucleo.php',
    'includes/rest/estado.php',
    'includes/rest/bombas.php',
    'includes/rest/kits.php',
    'includes/rest/marcas.php',
    'includes/rest/tecnologias.php',
    'includes/rest/categorias.php',
    'includes/rest/cambios.php',
    'includes/webhooks.php',
    'includes/eventos.php',
    'includes/validacion.php',
    'includes/api-nativa.php',
    'admin/avisos.php',
    'admin/caja-pruebas.php',
    'admin/codigo-extra.php',
    'admin/marcas-externas.php',
];
// Si falta un archivo (subida incompleta), no se carga nada: la API queda apagada y los sitios usan su respaldo,
// en vez de romper el sitio con un error fatal. Se avisa en el panel a quien puede administrar plugins.
$dbe_faltan = array_values(array_filter($dbe_archivos, fn($archivo) => !is_file(__DIR__ . '/' . $archivo)));
if ($dbe_faltan) {
    add_action('admin_notices', function () use ($dbe_faltan) {
        if (!current_user_can('activate_plugins')) return;
        printf('<div class="notice notice-error"><p>%s</p></div>', esc_html('Catálogo API: faltan archivos del plugin ('
            . implode(', ', $dbe_faltan) . '). La API está apagada hasta que se suba la carpeta completa.'));
    });
    unset($dbe_archivos, $dbe_faltan);
    return;
}
foreach ($dbe_archivos as $dbe_archivo) require_once __DIR__ . '/' . $dbe_archivo;
unset($dbe_archivos, $dbe_faltan, $dbe_archivo);

<?php
// Panel: caja «Conexión y pruebas» en la ficha de Sitio y aviso de prueba.
if (!defined('ABSPATH')) exit;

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

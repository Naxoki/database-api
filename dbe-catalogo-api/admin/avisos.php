<?php
// Panel: mensajes de una sola vez para el usuario actual.
if (!defined('ABSPATH')) exit;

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

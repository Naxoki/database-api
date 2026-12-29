<?php
// Panel: el código extra del sitio viaja codificado (base64) y solo lo cambia quien tiene unfiltered_html.
if (!defined('ABSPATH')) exit;

define('DBE_CAT_PREFIJO_CODIFICADO', 'b64:');

// Decodifica el valor y solo deja cambiarlo a quien puede escribir HTML sin filtrar (por defecto, el
// administrador): este código se inserta en las páginas de los sitios.
add_filter('acf/update_value/key=' . DBE_CAT_CAMPO_CODIGO_EXTRA, function ($valor, $post_id) {
    $valor    = (string) $valor;
    $anterior = (string) get_post_meta($post_id, 'sitio_codigo_extra', true);
    if (strpos($valor, DBE_CAT_PREFIJO_CODIFICADO) === 0) {
        $decodificado = base64_decode(substr($valor, strlen(DBE_CAT_PREFIJO_CODIFICADO)), true);
        if ($decodificado === false) {
            dbe_cat_aviso_admin('error', 'El código extra llegó dañado y no se guardó; se mantuvo el anterior.');
            return $anterior;
        }
        $valor = $decodificado;
    }
    if ($valor !== $anterior && !current_user_can('unfiltered_html')) {
        dbe_cat_aviso_admin('error', 'No tienes permiso para cambiar el código extra (requiere «unfiltered_html»); se mantuvo el anterior.');
        return $anterior;
    }
    return $valor;
}, 10, 2);

// En la ficha de Sitio: el textarea queda sin "name" (solo para escribir) y un campo oculto con ese
// "name" lleva el texto en base64. Así viaja codificado en todo envío: guardar, validación de ACF y autoguardado.
// Si el navegador no tiene TextEncoder, no se toca nada y el campo viaja como texto normal.
add_action('admin_footer', function () {
    $pantalla = get_current_screen();
    if (!$pantalla || $pantalla->base !== 'post' || $pantalla->post_type !== 'sitio') return;
    ?>
<script>
(function () {
    var nombre = 'acf[<?php echo esc_js(DBE_CAT_CAMPO_CODIGO_EXTRA); ?>]';
    var prefijo = '<?php echo esc_js(DBE_CAT_PREFIJO_CODIFICADO); ?>';
    var area = document.querySelector('textarea[name="' + nombre + '"]');
    if (!area || !window.TextEncoder) return;
    var oculto = document.createElement('input');
    oculto.type = 'hidden';
    oculto.name = nombre;
    area.removeAttribute('name');
    area.parentNode.insertBefore(oculto, area);
    function codificar() {
        var bytes = new TextEncoder().encode(area.value), binario = '';
        for (var indice = 0; indice < bytes.length; indice++) binario += String.fromCharCode(bytes[indice]);
        oculto.value = area.value === '' ? '' : prefijo + btoa(binario);
    }
    area.addEventListener('input', codificar);
    area.addEventListener('change', codificar);
    codificar();
})();
</script>
    <?php
});

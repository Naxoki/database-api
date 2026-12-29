<?php
// Panel: «Marcas externas» solo ofrece y conserva las marcas de «Incluir marcas».
if (!defined('ABSPATH')) exit;

// Marcas incluidas para las opciones: las que están elegidas en pantalla (las envía el JS, aunque aún no se
// guarden) o, si no llegan, las guardadas. Lista vacía = el sitio no ve ninguna.
function dbe_cat_marcas_incluidas_en_panel($sitio_id) {
    if (isset($_POST['dbe_marcas_en_pantalla'])) {
        return dbe_cat_ids(explode(',', (string) wp_unslash($_POST['dbe_marcas_incluidas'] ?? '')));
    }
    return dbe_cat_ids(get_field('sitio_marcas', $sitio_id, false));
}

// Opciones de «Marcas externas»: solo las marcas de «Incluir marcas» (si está vacío, ninguna).
add_filter('acf/fields/relationship/query/key=' . DBE_CAT_CAMPO_MARCAS_EXTERNAS, function ($args, $field, $post_id) {
    $args['post__in'] = dbe_cat_marcas_incluidas_en_panel($post_id) ?: [0];   // [0]: ninguna opción
    return $args;
}, 10, 3);

// Al guardar, «Marcas externas» conserva solo las marcas que siguen en «Incluir marcas».
// (La API ya ignora las externas no permitidas; esto evita que el panel muestre algo que no aplica.)
add_filter('acf/update_value/key=' . DBE_CAT_CAMPO_MARCAS_EXTERNAS, function ($valor, $post_id) {
    $externas = dbe_cat_ids($valor);
    if (isset($_POST['acf'][DBE_CAT_CAMPO_MARCAS])) {
        $marcas_incluidas = dbe_cat_ids(wp_unslash($_POST['acf'][DBE_CAT_CAMPO_MARCAS]));
    } else {
        $marcas_incluidas = dbe_cat_ids(get_field('sitio_marcas', $post_id, false));
    }
    if (!$externas) return $valor;   // nada que limpiar (si «Incluir marcas» está vacío, se quitan todas)
    $quitadas = array_diff($externas, $marcas_incluidas);
    if (!$quitadas) return $valor;
    dbe_cat_aviso_admin('warning', 'Se quitaron de «Marcas externas» las marcas que no están en «Incluir marcas»: '
        . implode(', ', array_map('get_the_title', $quitadas)) . '.');
    return array_map('strval', array_values(array_intersect($externas, $marcas_incluidas)));
}, 10, 2);

// En la ficha de Sitio: cada búsqueda de «Marcas externas» envía las marcas elegidas en pantalla, y la lista
// de opciones se recarga al agregar o quitar una marca en «Incluir marcas», sin tener que guardar.
add_action('admin_footer', function () {
    $pantalla = get_current_screen();
    if (!$pantalla || $pantalla->base !== 'post' || $pantalla->post_type !== 'sitio') return;
    ?>
<script>
(function () {
    if (typeof acf === 'undefined' || !acf.add_filter) return;
    var claveMarcas   = '<?php echo esc_js(DBE_CAT_CAMPO_MARCAS); ?>';
    var claveExternas = '<?php echo esc_js(DBE_CAT_CAMPO_MARCAS_EXTERNAS); ?>';

    function marcasEnPantalla() {
        var entradas = document.querySelectorAll('input[name="acf[' + claveMarcas + '][]"]'), ids = [];
        for (var indice = 0; indice < entradas.length; indice++) if (entradas[indice].value) ids.push(entradas[indice].value);
        return ids.join(',');
    }

    acf.add_filter('relationship_ajax_data', function (datos, campo) {
        if (campo && campo.get && campo.get('key') === claveExternas) {
            datos.dbe_marcas_en_pantalla = 1;
            datos.dbe_marcas_incluidas = marcasEnPantalla();
        }
        return datos;
    });

    acf.addAction('ready', function () {
        var envoltura = document.querySelector('.acf-field[data-key="' + claveMarcas + '"]');
        if (!envoltura || !window.MutationObserver) return;
        var ultima = marcasEnPantalla(), espera = null;
        new MutationObserver(function () {
            clearTimeout(espera);
            espera = setTimeout(function () {
                var actual = marcasEnPantalla();
                if (actual === ultima) return;
                ultima = actual;
                var externas = acf.getField(claveExternas);
                if (!externas || typeof externas.fetch !== 'function') return;
                externas.set('paged', 1);
                if (typeof externas.$list === 'function') externas.$list('choices').html('');
                externas.fetch();
            }, 300);
        }).observe(envoltura, { childList: true, subtree: true });
    });
})();
</script>
    <?php
});

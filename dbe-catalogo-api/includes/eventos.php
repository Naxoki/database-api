<?php
// Eventos que limpian la caché y avisan a los sitios: contenidos, términos, orden manual, adjuntos y texto alternativo.
if (!defined('ABSPATH')) exit;

// Guardar, publicar, despublicar, papelera, restaurar (después de que ACF guarda: prioridad 99)
add_action('save_post', function ($id, $post) {
    // Ignora revisiones, autoguardados y borradores automáticos.
    if (wp_is_post_revision($id) || wp_is_post_autosave($id) || $post->post_status === 'auto-draft') return;
    // Un Sitio publicado avisa solo a sí mismo que cambiaron sus reglas.
    if ($post->post_type === 'sitio') {
        dbe_cat_cache_limpiar();
        if ($post->post_status === 'publish') dbe_cat_avisar([$id], dbe_cat_payload($post, 'reglas'));
        return;
    }
    if (!in_array($post->post_type, DBE_CAT_TIPOS, true)) return;
    // Bomba, marca o kit: limpia la caché y avisa a todos los sitios activos.
    dbe_cat_cache_limpiar();
    dbe_cat_avisar(dbe_cat_sitios_activos(), dbe_cat_payload($post, $post->post_status === 'publish' ? 'actualizado' : 'retirado'));
}, 99, 2);

// Borrado definitivo
add_action('before_delete_post', function ($id) {
    $post = get_post($id);
    if (!$post || !in_array($post->post_type, DBE_CAT_TIPOS, true)) return;
    $aviso = dbe_cat_payload($post, 'retirado');
    // Anota el borrado (máx. 500) para que /cambios pueda informarlo después.
    $log = array_slice(array_merge([$aviso], (array) get_option('dbe_catalogo_borrados', [])), 0, 500);
    update_option('dbe_catalogo_borrados', $log, false);
    dbe_cat_cache_limpiar();
    dbe_cat_avisar(dbe_cat_sitios_activos(), $aviso);
});

// Categorías: al crear, editar o borrar un término, limpia la caché y avisa a los sitios.
foreach (['bomba_categoria', 'kit_categoria', 'marca_tecnologia'] as $taxonomia) {
    foreach (['created_', 'edited_', 'delete_'] as $evento) {
        add_action($evento . $taxonomia, function ($term_id) use ($taxonomia) {
            dbe_cat_cache_limpiar();
            dbe_cat_avisar(dbe_cat_sitios_activos(), ['tipo' => $taxonomia, 'id' => (int) $term_id, 'slug' => '',
                'accion' => 'actualizado', 'updated_at' => gmdate('c')]);
        });
    }
}

// Orden manual (arrastrar y soltar): los plugins de orden guardan menu_order por AJAX directo en la base de datos,
// sin pasar por save_post, así que sin esto la API seguiría entregando el orden viejo hasta que venza la caché.
// Acciones AJAX de Post Types Order / Category Order and Taxonomy Terms Order (update-custom-type-order*,
// update-taxonomy-order) y de Simple Custom Post Order / Intuitive Custom Post Order (update-menu-order*).
// Se registra al inicio (prioridad 1) y se ejecuta al terminar la petición, cuando el orden ya quedó guardado.
foreach (['update-custom-type-order', 'update-custom-type-order-archive', 'update-taxonomy-order',
          'update-menu-order', 'update-menu-order-tags'] as $accion_orden) {
    add_action('wp_ajax_' . $accion_orden, function () {
        if (!has_action('shutdown', 'dbe_cat_orden_cambiado')) add_action('shutdown', 'dbe_cat_orden_cambiado', 1);
    }, 1);
}

// Limpia la caché y avisa a los sitios que cambió el orden (tipo "orden": el aviso no se refiere a un contenido).
function dbe_cat_orden_cambiado() {
    dbe_cat_cache_limpiar();
    dbe_cat_avisar(dbe_cat_sitios_activos(), ['tipo' => 'orden', 'id' => 0, 'slug' => null,
        'accion' => 'actualizado', 'updated_at' => gmdate('c')]);
}

// Imágenes y archivos (adjuntos): borrar o reemplazar uno cambia lo que entrega la API (una URL que deja de existir
// o un ?v= nuevo), pero no pasa por save_post de la bomba, marca o kit. Se limpia la caché y se avisa a los sitios.
function dbe_cat_adjunto_cambiado($adjunto_id, $accion) {
    $adjunto = get_post($adjunto_id);
    if (!$adjunto || $adjunto->post_type !== 'attachment') return;
    dbe_cat_cache_limpiar();
    dbe_cat_avisar(dbe_cat_sitios_activos(), dbe_cat_payload($adjunto, $accion));
}

// Adjuntos creados en esta petición: al subir un archivo nuevo WordPress también guarda sus metadatos,
// y eso no debe avisar (un archivo nuevo no cambia nada hasta que se elige en un campo y se guarda el contenido).
function dbe_cat_adjuntos_nuevos($adjunto_id = null) {
    static $nuevos = [];
    if ($adjunto_id !== null) $nuevos[(int) $adjunto_id] = true;
    return $nuevos;
}
add_action('add_attachment', 'dbe_cat_adjuntos_nuevos');

// Adjuntos que se borran en esta petición: al borrarlos, WordPress también borra sus metadatos (el alt incluido),
// y eso no debe sumar un aviso «actualizado» al «retirado».
function dbe_cat_adjuntos_borrados($adjunto_id = null) {
    static $borrados = [];
    if ($adjunto_id !== null) $borrados[(int) $adjunto_id] = true;
    return $borrados;
}

// Borrado de un adjunto desde la Biblioteca de medios.
add_action('delete_attachment', function ($adjunto_id) {
    dbe_cat_adjuntos_borrados($adjunto_id);
    dbe_cat_adjunto_cambiado($adjunto_id, 'retirado');
});

// Archivo de un adjunto existente reemplazado o editado (editor de imágenes, plugins de reemplazo, regenerar miniaturas).
add_filter('wp_update_attachment_metadata', function ($metadatos, $adjunto_id) {
    if (!isset(dbe_cat_adjuntos_nuevos()[(int) $adjunto_id])) dbe_cat_adjunto_cambiado($adjunto_id, 'actualizado');
    return $metadatos;
}, 10, 2);

// Texto alternativo de una imagen editado (nativo en español o imagen_alt_{idioma} de ACF): cambia lo que entrega
// la API (*_alt) sin pasar por save_post del contenido. update_metadata solo dispara estas acciones si el valor cambió.
// Se ignoran los adjuntos recién subidos (todavía no están en ningún campo) y los que se están borrando.
function dbe_cat_alt_cambiado($meta_id, $adjunto_id, $meta_clave) {
    $claves = ['_wp_attachment_image_alt'];
    foreach (DBE_CAT_IDIOMAS as $idioma) {
        if ($idioma !== DBE_CAT_IDIOMA_BASE) $claves[] = DBE_CAT_CAMPO_ALT . '_' . $idioma;
    }
    if (!in_array($meta_clave, $claves, true)) return;
    if (isset(dbe_cat_adjuntos_nuevos()[(int) $adjunto_id]) || isset(dbe_cat_adjuntos_borrados()[(int) $adjunto_id])) return;
    dbe_cat_adjunto_cambiado($adjunto_id, 'actualizado');
}
add_action('added_post_meta', 'dbe_cat_alt_cambiado', 10, 3);
add_action('updated_post_meta', 'dbe_cat_alt_cambiado', 10, 3);
add_action('deleted_post_meta', fn($meta_ids, $adjunto_id, $meta_clave) => dbe_cat_alt_cambiado(0, $adjunto_id, $meta_clave), 10, 3);

// Plugin «Enable Media Replace»: avisa al terminar el reemplazo (por si no actualiza los metadatos).
add_action('enable-media-replace-upload-done', function ($url_nueva, $url_anterior = '', $adjunto_id = 0) {
    if ($adjunto_id) dbe_cat_adjunto_cambiado($adjunto_id, 'actualizado');
}, 10, 3);

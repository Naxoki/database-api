<?php
// Formato de bombas: foto, resumen y ficha completa.
if (!defined('ABSPATH')) exit;

// Foto de la bomba: la primera imagen de la galería, como {url, alt}.
function dbe_cat_bomba_foto(array $galeria) {
    foreach ($galeria as $fila) {
        if (!empty($fila['bomba_galeria_imagen'])) {
            return ['url' => dbe_cat_url_archivo($fila['bomba_galeria_imagen']) ?: null, 'alt' => dbe_cat_imagen_alt($fila['bomba_galeria_imagen'])];
        }
    }
    return ['url' => null, 'alt' => null];
}

// Resumen de una bomba (el que se entrega en los listados).
function dbe_cat_bomba_resumen($id) {
    $foto = dbe_cat_bomba_foto(dbe_cat_filas(get_field('bomba_galeria', $id)));
    return [
        'id'                 => (int) $id,
        'slug'               => dbe_cat_slug($id),
        'bomba_titulo'       => get_the_title($id),
        'bomba_titulo_corto' => dbe_cat_texto(dbe_cat_campo('bomba_titulo_corto', $id)),
        'bomba_titulo_largo' => dbe_cat_texto(dbe_cat_campo('bomba_titulo_largo', $id)),
        'bomba_foto'         => $foto['url'],
        'bomba_foto_alt'     => $foto['alt'],
        'bomba_marca'        => dbe_cat_marca_resumen((int) get_field('bomba_marca', $id)),
        'bomba_categoria'    => dbe_cat_terminos($id, 'bomba_categoria'),
        'updated_at'         => get_post_modified_time('c', true, $id),
    ];
}

// Ficha completa de una bomba: resumen + galería, especificaciones, secciones, kits y equivalentes.
function dbe_cat_bomba_completa($id) {
    $datos = dbe_cat_bomba_resumen($id);
    $kits  = dbe_cat_publicados(dbe_cat_ids(get_field('bomba_kits', $id)));
    $datos['idioma'] = dbe_cat_idioma();   // idioma aplicado a los textos de esta ficha

    // Datos propios de la ficha: descripción (traducible), nomenclatura y botones extras con enlace.
    // Editores visuales (wysiwyg): ya traen sus etiquetas, así que usan dbe_cat_html() y no agregan <br>.
    $datos['bomba_descripcion']  = dbe_cat_html(dbe_cat_campo('bomba_descripcion', $id));
    $datos['bomba_descripcion_larga'] = dbe_cat_html(dbe_cat_campo('bomba_descripcion_larga', $id));
    $datos['bomba_nomenclatura'] = dbe_cat_texto(get_field('bomba_nomenclatura', $id));
    $datos['bomba_botones_extras'] = dbe_cat_botones_extras($id, 'bomba_botones_extras');

    // Galería de imágenes (textos en el idioma de la petición).
    $datos['bomba_galeria'] = array_map(fn($foto) => [
        'imagen'      => dbe_cat_url_archivo($foto['bomba_galeria_imagen'] ?? '') ?: null,
        'imagen_alt'  => dbe_cat_imagen_alt($foto['bomba_galeria_imagen'] ?? ''),
        'titulo'      => dbe_cat_texto(dbe_cat_fila($foto, 'bomba_galeria_titulo')),
        'descripcion' => dbe_cat_texto(dbe_cat_fila($foto, 'bomba_galeria_descripcion')),
    ], dbe_cat_filas(get_field('bomba_galeria', $id)));

    // Especificaciones (repeater "bomba_grupos"). Cada clave es el nombre ACF sin el prefijo del padre.
    // "tipo" es solo un identificador (especificaciones, capacidades, construccion, dimensiones, adicional).
    $datos['bomba_grupos'] = array_map(fn($grupo) => [
        'variante' => dbe_cat_texto(dbe_cat_fila($grupo, 'bomba_grupos_variante')),
        'tipo'     => dbe_cat_texto($grupo['bomba_grupos_tipo'] ?? '') ?? 'especificaciones',
        'items'    => array_map(fn($item) => [
            'etiqueta'  => dbe_cat_texto(dbe_cat_fila($item, 'bomba_grupos_items_etiqueta')),
            'valor'     => dbe_cat_texto(dbe_cat_fila($item, 'bomba_grupos_items_valor')),
            'destacado' => !empty($item['bomba_grupos_items_destacado']),
        ], dbe_cat_filas($grupo['bomba_grupos_items'] ?? [])),
        'nota'     => dbe_cat_texto(dbe_cat_fila($grupo, 'bomba_grupos_nota')),
    ], dbe_cat_filas(get_field('bomba_grupos', $id)));

    // Secciones de imágenes (Curva, Explotado, Repuestos, Dimensiones...)
    $datos['bomba_secciones'] = array_map(fn($seccion) => [
        'titulo'   => dbe_cat_texto(dbe_cat_fila($seccion, 'bomba_secciones_titulo')),
        'imagenes' => array_map(fn($imagen) => [
            'foto'        => dbe_cat_url_archivo($imagen['bomba_secciones_imagenes_foto'] ?? '') ?: null,
            'foto_alt'    => dbe_cat_imagen_alt($imagen['bomba_secciones_imagenes_foto'] ?? ''),
            'titulo'      => dbe_cat_texto(dbe_cat_fila($imagen, 'bomba_secciones_imagenes_titulo')),
            'descripcion' => dbe_cat_texto(dbe_cat_fila($imagen, 'bomba_secciones_imagenes_descripcion')),
        ], dbe_cat_filas($seccion['bomba_secciones_imagenes'] ?? [])),
    ], dbe_cat_filas(get_field('bomba_secciones', $id)));

    // Documentos descargables (fichas técnicas, manuales...): solo las filas que tienen archivo.
    $datos['bomba_documentos'] = array_values(array_filter(array_map(fn($documento) => [
        'titulo'  => dbe_cat_texto(dbe_cat_fila($documento, 'bomba_documento_titulo')),
        'imagen'  => dbe_cat_url_archivo($documento['bomba_documento_imagen'] ?? '') ?: null,
        'imagen_alt' => dbe_cat_imagen_alt($documento['bomba_documento_imagen'] ?? ''),
        'archivo' => dbe_cat_url_archivo($documento['bomba_documento_archivo'] ?? ''),
    ], dbe_cat_filas(get_field('bomba_documentos', $id))), fn($item) => $item['archivo'] !== ''));

    // Kits relacionados y bombas equivalentes (solo las publicadas).
    $datos['bomba_kits']         = array_map('dbe_cat_kit_resumen', $kits);
    $datos['bomba_equivalentes'] = array_map(
        fn($equivalente_id) => ['slug' => dbe_cat_slug($equivalente_id), 'bomba_titulo' => get_the_title($equivalente_id)],
        dbe_cat_publicados(dbe_cat_ids(get_field('bomba_equivalentes', $id)))
    );
    return $datos;
}

<?php
// Formato de marcas: logos, portadas, color, registro, enlace al fabricante, resumen y forma mínima.
if (!defined('ABSPATH')) exit;

// Logos de una marca como [{imagen, imagen_alt, tipo}] (lee marca_logo_imagen o, si no existe, el nombre anterior "imagen"; tipo = valor del select marca_logo_tipo).
function dbe_cat_marca_logos($id) {
    $logos = [];
    foreach (dbe_cat_filas(get_field('marca_logo', $id)) as $fila) {
        $valor  = $fila['marca_logo_imagen'] ?? ($fila['imagen'] ?? '');
        $imagen = dbe_cat_url_archivo($valor);
        if ($imagen !== '') $logos[] = ['imagen' => $imagen, 'imagen_alt' => dbe_cat_imagen_alt($valor), 'tipo' => dbe_cat_texto($fila['marca_logo_tipo'] ?? '')];
    }
    return $logos;
}

// Color de la marca como "#rrggbb" (selector de color de ACF); null si está vacío o no es un color válido.
function dbe_cat_marca_color($id) {
    return sanitize_hex_color((string) get_field('marca_color', $id)) ?: null;
}

// Registro de la marca como el texto de su opción en el ACF ("®" o "™"); null si no está registrada o no se eligió.
// Se lee la etiqueta del radio marca_registro (field_6b22db2ca2838): si cambia en el ACF, cambia en la API.
function dbe_cat_marca_registro($marca_id) {
    $valor = (string) get_field('marca_registro', $marca_id);
    if ($valor === '' || $valor === 'no_registrada') return null;
    $campo = function_exists('acf_get_field') ? acf_get_field('field_6b22db2ca2838') : null;
    return dbe_cat_texto($campo['choices'][$valor] ?? '');
}

// Portadas de una marca como [{imagen, imagen_alt, tipo}] (repeater marca_portada: marca_portada_imagen y el select marca_portada_tipo).
function dbe_cat_marca_portadas($id) {
    $portadas = [];
    foreach (dbe_cat_filas(get_field('marca_portada', $id)) as $fila) {
        $valor  = $fila['marca_portada_imagen'] ?? '';
        $imagen = dbe_cat_url_archivo($valor);
        if ($imagen !== '') $portadas[] = ['imagen' => $imagen, 'imagen_alt' => dbe_cat_imagen_alt($valor), 'tipo' => dbe_cat_texto($fila['marca_portada_tipo'] ?? '')];
    }
    return $portadas;
}

// Enlace al fabricante de la marca, o null si falta.
function dbe_cat_marca_enlace_fabricante($marca_id) {
    return trim((string) get_field('marca_enlace_fabricante', $marca_id)) ?: null;
}

// Datos básicos de una marca (id, slug, nombre y primer logo).
function dbe_cat_marca_resumen($id) {
    if (!$id) return null;
    $logo = dbe_cat_marca_logos($id)[0] ?? [];
    return [
        'id'           => (int) $id,
        'slug'         => dbe_cat_slug($id),
        'marca_titulo' => get_the_title($id),
        'marca_logo'   => $logo['imagen'] ?? null,
        'marca_logo_alt' => $logo['imagen_alt'] ?? null,
        'marca_registro'          => dbe_cat_marca_registro($id),
        'marca_externa'           => dbe_cat_marca_externa($id),
        'marca_enlace_fabricante' => dbe_cat_marca_enlace_fabricante($id),
    ];
}

// Marca en su forma mínima para enlazarla: [slug, titulo, logo, logo_alt, registro, descripcion, externa, enlace_fabricante]
function dbe_cat_marca_enlace($marca_id) {
    $logo = dbe_cat_marca_logos($marca_id)[0] ?? [];
    return [
        'slug'        => dbe_cat_slug($marca_id),
        'titulo'      => get_the_title($marca_id),
        'logo'        => $logo['imagen'] ?? null,
        'logo_alt'    => $logo['imagen_alt'] ?? null,
        'registro'    => dbe_cat_marca_registro($marca_id),
        'descripcion' => dbe_cat_texto(dbe_cat_campo('marca_descripcion_corta', $marca_id)),
        'externa'     => dbe_cat_marca_externa($marca_id),
        'enlace_fabricante' => dbe_cat_marca_enlace_fabricante($marca_id),
    ];
}

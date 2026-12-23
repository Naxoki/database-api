<?php
/**
 * Template Name: Prueba Catálogo
 *
 * PLANTILLA DE PÁGINA DE PRUEBA: muestra TODOS los campos que entrega la API, con selector de
 * idioma, para comprobar los idiomas permitidos por la ficha del sitio (CPT Sitio).
 *
 * QUÉ HACER PARA QUE FUNCIONE
 * ------------------------------------------------------------------
 * 1. Copiar este archivo a la carpeta del tema: wp-content/themes/TU-TEMA/
 *    Nombrarlo page-SLUG.php (ej. page-prueba-catalogo.php si el slug de la página es
 *    prueba-catalogo) y se aplica solo.
 * 2. Abrir la página: https://www.devneo.cl/prueba-wp/SLUG/
 *
 * REQUISITOS
 * ------------------------------------------------------------------
 * - Plugin «Catálogo Cliente» activo y configurado (Ajustes → Catálogo: URL y clave).
 * - Ficha del sitio publicada en el catálogo, con al menos una bomba visible.
 * - Catálogo servidor con dbe-catalogo-api v2.0.0 o superior (v2.9.0+ para el tipo de logos y portadas).
 *
 * CÓMO PROBAR LOS IDIOMAS
 * ------------------------------------------------------------------
 * - Los botones de arriba piden «Sin parámetro», ?idioma=es o ?idioma=en a cada ruta.
 * - Mira el campo «idioma» de cada respuesta: es el idioma que la API aplicó de verdad.
 *   · Sitio con idiomas es+en: ?idioma=en debe devolver en (con respaldo a es donde falte traducción).
 *   · Sitio solo es: ?idioma=en debe devolver es (sin error).
 *   · Sin parámetro: debe devolver el «Idioma por defecto» de la ficha del sitio.
 * - La tabla «Comparar idiomas» muestra la misma ficha en los tres casos lado a lado.
 * - Cambia de bomba, kit o marca con los enlaces de cada sección (?bomba=, ?kit=, ?marca=).
 * - «Filtrar por categoría» pide /bombas y /kits con ?categoria= usando el slug traducido y el
 *   nativo (dbe-catalogo-api v2.2.0+). Con el mismo filtro, ambos enlaces deben dar la misma lista.
 * - «Filtrar por tecnología» (?tecnologia=) se aplica a /marcas (v2.3.0+) y a /bombas y /kits
 *   (v2.12.0+), con el slug nativo y el traducido: marcas con esa tecnología, sus bombas y los
 *   kits con alguna de esas marcas. Cada marca muestra su campo «marca_tecnologia».
 * - «Ficha de tecnología» pide /tecnologias/{slug} (v2.18.0+; descripción de cada marca, v2.19.0+): muestra la tecnología del filtro
 *   activo (o la primera de /categorias) con las marcas que el sitio ve.
 * - La ficha de marca muestra los logos (marca_logos) y las portadas (marca_portadas) con su
 *   «tipo» (v2.9.0+) y el color (marca_color, v2.5.0+) antes del JSON. Los logos de tipo
 *   «blanco» se muestran sobre fondo oscuro.
 * - El bloque de estado muestra sitio_codigo_extra (v2.9.0+) como texto, sin ejecutarlo.
 * - Kits y Marcas muestran una tabla con las bombas de cada uno (kit_bombas / bombas, v2.11.0+):
 *   deben salir todos los kits y todas las marcas que permite el sitio, aunque no tengan bombas
 *   (se ven con «[]»). Cada bomba enlaza a su ficha. Las fichas de kit y de marca muestran
 *   también sus bombas, kit_marcas, kits y marca_relacion (filtradas por las reglas del sitio).
 * - Las fichas de bomba y de kit muestran sus botones extras (bomba_botones_extras; kit_botones_extras, v2.36.0+,
 *   que reemplaza a kit_boton) y la comparación de idiomas muestra las descripciones de la bomba, que desde la
 *   v2.35.0 son HTML del editor visual.
 * - Textos alternativos (v2.38.0+): cada imagen trae su «_alt» (bomba_foto_alt, imagen_alt, foto_alt, kit_imagen_alt,
 *   marca_logo_alt, logo_alt…) en el idioma pedido: el español es el «Texto alternativo» de WordPress y el inglés el
 *   campo imagen_alt_en de la imagen (con respaldo al español). Se usan en el atributo alt de cada <img> y se muestran
 *   como texto («alt: null» si la imagen no tiene). Cambia el idioma de arriba para ver los dos; «Comparar idiomas»
 *   los muestra lado a lado.
 *
 * Solo para pruebas: borrar la plantilla cuando se termine.
 */

get_header();

// Parámetros de la página: idioma pedido ('' = sin parámetro) y contenido elegido.
$idi   = isset($_GET['idioma']) && in_array($_GET['idioma'], ['es', 'en'], true) ? $_GET['idioma'] : '';
$sel_b = isset($_GET['bomba']) ? sanitize_title($_GET['bomba']) : '';
$sel_k = isset($_GET['kit'])   ? preg_replace('/[^a-zA-Z0-9_\-\.]/', '', $_GET['kit']) : '';
$sel_m = isset($_GET['marca']) ? sanitize_title($_GET['marca']) : '';
$sel_c = isset($_GET['categoria']) ? sanitize_title($_GET['categoria']) : ''; // filtro ?categoria= (slug nativo o traducido)
$sel_t = isset($_GET['tecnologia']) ? sanitize_title($_GET['tecnologia']) : ''; // filtro ?tecnologia= de /marcas, /bombas y /kits (slug nativo o traducido)

// Pide una ruta al catálogo agregando el idioma elegido (o el que se indique en $forzar).
$pedir = function ($ruta, $forzar = null) use ($idi) {
    $idioma = $forzar === null ? $idi : $forzar;
    if ($idioma !== '') $ruta .= (strpos($ruta, '?') === false ? '?' : '&') . 'idioma=' . $idioma;
    return dbe_catalogo($ruta);
};
// Enlace de la página conservando los parámetros actuales (se cambian con $cambios).
$url = function (array $cambios) use ($idi, $sel_b, $sel_k, $sel_m, $sel_c, $sel_t) {
    $parametros = array_filter(array_merge(['idioma' => $idi, 'bomba' => $sel_b, 'kit' => $sel_k, 'marca' => $sel_m, 'categoria' => $sel_c, 'tecnologia' => $sel_t], $cambios), 'strlen');
    return esc_url(add_query_arg($parametros, get_permalink()));
};
// Muestra una lista de botones extras [{titulo, enlace, id}] con su id; $botones === null: la respuesta no trae el campo.
$mostrar_botones = function ($botones) {
    if ($botones === null) return '<em>no viene el campo (el catálogo es anterior)</em>';
    if (!$botones) return '<em>sin botones ([])</em>';
    $html = '';
    foreach ((array) $botones as $boton) {
        $html .= '<a href="' . esc_url($boton['enlace'] ?? '') . '" target="_blank" rel="noopener" style="display:inline-block;margin:0 .4rem .4rem 0;padding:.2rem .7rem;border:1px solid #888;text-decoration:none">'
               . esc_html($boton['titulo'] ?? '(sin título)') . '</a>'
               . '<small>id: ' . ($boton['id'] === null ? '<em>null</em>' : '<code>' . esc_html($boton['id']) . '</code>') . '</small> ';
    }
    return $html;
};
// Muestra el texto alternativo $clave de $datos (v2.38.0+): su valor, null o un aviso si la respuesta no trae el campo.
$mostrar_alt = function ($datos, $clave) {
    if (!is_array($datos) || !array_key_exists($clave, $datos)) return '<small><em>sin «' . esc_html($clave) . '» (catálogo anterior a v2.38.0)</em></small>';
    return '<small>' . esc_html($clave) . ': ' . ($datos[$clave] === null ? '<em>null</em>' : '«' . esc_html($datos[$clave]) . '»') . '</small>';
};
// Muestra cualquier dato como JSON legible.
$json = function ($datos) {
    return '<pre style="max-height:420px;overflow:auto;background:#888888;padding:.6rem;font-size:12px">'
        . esc_html(wp_json_encode($datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
};

// Muestra una lista de resúmenes de bomba (foto, modelo y título corto) con enlace a su ficha.
// $bombas === null: la respuesta no trae el campo (catálogo anterior a v2.11.0).
$mostrar_bombas = function ($bombas) use ($url, $mostrar_alt) {
    if ($bombas === null) return '<em>no viene el campo (el catálogo no es v2.11.0 o superior)</em>';
    if (!$bombas) return '<em>sin bombas visibles ([])</em>';
    $html = '<div style="display:flex;gap:.5rem;flex-wrap:wrap">';
    foreach ((array) $bombas as $bomba) {
        $html .= '<a href="' . $url(['bomba' => $bomba['slug'] ?? '']) . '" style="display:block;width:110px;padding:.3rem;border:1px solid #888;text-align:center;font-size:12px;text-decoration:none">'
               . (!empty($bomba['bomba_foto']) ? '<img src="' . esc_url($bomba['bomba_foto']) . '" alt="' . esc_attr($bomba['bomba_foto_alt'] ?? '') . '" style="max-width:100%;max-height:70px;display:block;margin:0 auto .2rem">' : '<span style="display:block;height:70px;line-height:70px;color:#888">sin foto</span>')
               . '<strong>' . esc_html($bomba['bomba_titulo'] ?? '') . '</strong><br>'
               . esc_html($bomba['bomba_titulo_corto'] ?? '') . '<br>' . $mostrar_alt($bomba, 'bomba_foto_alt') . '</a>';
    }
    return $html . '</div>';
};

$estado = function_exists('dbe_catalogo') ? $pedir('estado') : null;
?>
<main style="max-width:1200px;margin:2rem auto;padding:0 1rem">
<?php if ($estado === null) : ?>
    <p><strong>Sin respuesta del catálogo.</strong> Revisa que «Catálogo Cliente» esté activo y configurado.</p>
<?php else : ?>

    <h1>Prueba del catálogo</h1>

    <p>
        <strong>Idioma pedido:</strong>
        <?php foreach (['' => 'Sin parámetro', 'es' => 'es', 'en' => 'en'] as $codigo => $texto) : ?>
            <a href="<?php echo $url(['idioma' => $codigo]); ?>"
               style="display:inline-block;padding:.2rem .7rem;margin-right:.3rem;border:1px solid #888;<?php echo $codigo === $idi ? 'background:#222;color:#fff' : ''; ?>"><?php echo esc_html($texto); ?></a>
        <?php endforeach; ?>
    </p>

    <h2>Estado (/estado)</h2>
    <p>
        Idiomas del sitio → defecto: <strong><?php echo esc_html($estado['idiomas']['defecto'] ?? '—'); ?></strong>,
        permitidos: <strong><?php echo esc_html(implode(', ', (array) ($estado['idiomas']['permitidos'] ?? []))); ?></strong>,
        aplicado ahora: <strong><?php echo esc_html($estado['idiomas']['actual'] ?? '—'); ?></strong>
        <?php if (!isset($estado['idiomas'])) : ?>(el catálogo no es v1.2.0 o superior)<?php endif; ?>
    </p>
    <p><strong>Código extra del sitio (sitio_codigo_extra):</strong>
        <?php if (!array_key_exists('sitio_codigo_extra', $estado)) : ?>no viene (el catálogo no es v2.9.0 o superior)
        <?php elseif ($estado['sitio_codigo_extra'] === null) : ?>vacío (null)
        <?php else : ?></p><pre style="background:#eee;padding:.6rem;font-size:12px;white-space:pre-wrap"><?php echo esc_html($estado['sitio_codigo_extra']); ?></pre><p><?php endif; ?>
    </p>
    <?php echo $json($estado); ?>

    <h2>Categorías (/categorias)</h2>
    <?php $categorias = (array) $pedir('categorias'); echo $json($categorias); ?>

    <h3>Filtrar por categoría (?categoria=)</h3>
    <p>Cada categoría tiene dos enlaces: con su <code>slug</code> (el del idioma pedido) y con su <code>slug_base</code> (nativo). Los dos deben dar la misma lista.
       Si «Sin parámetro / es», el <code>slug</code> y el <code>slug_base</code> son iguales; con «en» y slug traducido cargado, serán distintos (ej. metalic / metalicas).</p>
    <table style="border-collapse:collapse;font-size:14px">
        <tr><th style="text-align:left;padding:.2rem .6rem">Tipo</th><th style="text-align:left;padding:.2rem .6rem">Título</th><th style="text-align:left;padding:.2rem .6rem">Filtrar bombas / kits</th></tr>
        <?php foreach (['bomba_categoria', 'kit_categoria'] as $tipo) : foreach ((array) ($categorias[$tipo] ?? []) as $categoria) :
            $slugs = array_values(array_unique([$categoria['slug'] ?? '', $categoria['slug_base'] ?? ''])); ?>
            <tr>
                <td style="padding:.2rem .6rem"><?php echo esc_html($tipo); ?></td>
                <td style="padding:.2rem .6rem"><?php echo esc_html($categoria['titulo'] ?? ''); ?></td>
                <td style="padding:.2rem .6rem">
                    <?php foreach ($slugs as $slug) : if ($slug === '') continue; ?>
                        <a href="<?php echo $url(['categoria' => $slug]); ?>" style="margin-right:.6rem;<?php echo $slug === $sel_c ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($slug); ?></a>
                    <?php endforeach; ?>
                </td>
            </tr>
        <?php endforeach; endforeach; ?>
    </table>
    <p>
        <?php if ($sel_c) : ?>Filtro activo: <strong><?php echo esc_html($sel_c); ?></strong> — <a href="<?php echo $url(['categoria' => '']); ?>">quitar filtro</a>
        <?php else : ?>Sin filtro de categoría.<?php endif; ?>
        (Un slug inexistente devuelve lista vacía; se pide a /bombas y a /kits según corresponda a su taxonomía.)
    </p>

    <h3>Filtrar por tecnología (?tecnologia=)</h3>
    <p>La tecnología es de la marca: filtra las marcas que la tienen, sus bombas y los kits con alguna de esas marcas (dbe-catalogo-api v2.12.0+ para bombas y kits).
       Cada tecnología tiene dos enlaces (slug del idioma pedido y <code>slug_base</code>); los dos deben dar las mismas listas.</p>
    <p>
        <?php foreach ((array) ($categorias['marca_tecnologia'] ?? []) as $tecnologia) :
            foreach (array_values(array_unique([$tecnologia['slug'] ?? '', $tecnologia['slug_base'] ?? ''])) as $slug) : if ($slug === '') continue; ?>
            <a href="<?php echo $url(['tecnologia' => $slug]); ?>" style="margin-right:.6rem;<?php echo $slug === $sel_t ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($slug); ?></a>
        <?php endforeach; endforeach; ?>
    </p>
    <p>
        <?php if ($sel_t) : ?>Filtro activo: <strong><?php echo esc_html($sel_t); ?></strong> — <a href="<?php echo $url(['tecnologia' => '']); ?>">quitar filtro</a>
        <?php else : ?>Sin filtro de tecnología.<?php endif; ?>
    </p>

    <?php // Filtros que se aplican a /bombas y /kits (la categoría se resuelve en la taxonomía de cada uno).
    $filtros = http_build_query(array_filter(['categoria' => $sel_c, 'tecnologia' => $sel_t], 'strlen'));
    $filtros = $filtros === '' ? '' : '?' . $filtros;

    /* ---------------------------- BOMBAS ---------------------------- */
    $bombas = (array) $pedir('bombas' . $filtros);
    if (!$sel_b && $bombas) $sel_b = $bombas[0]['slug'];
    ?>
    <h2>Bombas (/bombas<?php echo esc_html($filtros); ?>) —<?php echo count($bombas); ?></h2>
    <p>
        <?php foreach ($bombas as $bomba) : ?>
            <a href="<?php echo $url(['bomba' => $bomba['slug']]); ?>" style="margin-right:.6rem;<?php echo $bomba['slug'] === $sel_b ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($bomba['bomba_titulo']); ?></a>
        <?php endforeach; ?>
    </p>
    <?php echo $json($bombas); ?>

    <?php if ($sel_b) : ?>
        <h3>Ficha de bomba (/bombas/<?php echo esc_html($sel_b); ?>)</h3>
        <?php $ficha = $pedir('bombas/' . $sel_b); ?>
        <h4>Imágenes y textos alternativos (idioma aplicado: <?php echo esc_html($ficha['idioma'] ?? '—'); ?>)</h4>
        <?php $imagen_con_alt = function ($url_imagen, $datos, $clave, $etiqueta) use ($mostrar_alt) {
            echo '<figure style="display:inline-block;margin:0 .6rem .6rem 0;padding:.4rem;border:1px solid #888;text-align:center;font-size:12px;vertical-align:top;max-width:200px">'
               . ($url_imagen ? '<img src="' . esc_url($url_imagen) . '" alt="' . esc_attr($datos[$clave] ?? '') . '" style="max-height:80px;max-width:100%">' : '<em>sin imagen (null)</em>')
               . '<figcaption><strong>' . esc_html($etiqueta) . '</strong><br>' . $mostrar_alt($datos, $clave) . '</figcaption></figure>';
        }; ?>
        <div>
            <?php $imagen_con_alt($ficha['bomba_foto'] ?? null, (array) $ficha, 'bomba_foto_alt', 'Foto (bomba_foto)'); ?>
            <?php foreach ((array) ($ficha['bomba_galeria'] ?? []) as $indice => $foto) $imagen_con_alt($foto['imagen'] ?? null, $foto, 'imagen_alt', 'Galería ' . ($indice + 1)); ?>
            <?php foreach ((array) ($ficha['bomba_secciones'] ?? []) as $seccion) foreach ((array) ($seccion['imagenes'] ?? []) as $imagen) $imagen_con_alt($imagen['foto'] ?? null, $imagen, 'foto_alt', 'Sección: ' . ($seccion['titulo'] ?? '')); ?>
            <?php foreach ((array) ($ficha['bomba_documentos'] ?? []) as $documento) $imagen_con_alt($documento['imagen'] ?? null, $documento, 'imagen_alt', 'Documento: ' . ($documento['titulo'] ?? '')); ?>
        </div>
        <h4>Botones extras (bomba_botones_extras)</h4>
        <p><?php echo $mostrar_botones(is_array($ficha) && array_key_exists('bomba_botones_extras', $ficha) ? $ficha['bomba_botones_extras'] : null); ?></p>
        <?php echo $json($ficha); ?>

        <h3>Comparar idiomas — bomba <?php echo esc_html($sel_b); ?></h3>
        <table style="width:100%;border-collapse:collapse;font-size:13px" border="1" cellpadding="6">
            <tr><th>Sin parámetro</th><th>?idioma=es</th><th>?idioma=en</th></tr>
            <tr style="vertical-align:top">
            <?php foreach (['', 'es', 'en'] as $idioma_pedido) : $ficha_idioma = $pedir('bombas/' . $sel_b, $idioma_pedido); ?>
                <td>
                    <p><strong>idioma aplicado: <?php echo esc_html($ficha_idioma['idioma'] ?? '—'); ?></strong></p>
                    <p>Título corto: <?php echo esc_html($ficha_idioma['bomba_titulo_corto'] ?? ''); ?><br>
                       Título largo: <?php echo esc_html($ficha_idioma['bomba_titulo_largo'] ?? ''); ?></p>
                    <p>Categoría: <?php echo esc_html(implode(', ', array_column((array) ($ficha_idioma['bomba_categoria'] ?? []), 'titulo'))); ?></p>
                    <p>Descripción (HTML):</p>
                    <div><?php echo ($ficha_idioma['bomba_descripcion'] ?? null) === null ? '<em>null</em>' : wp_kses_post($ficha_idioma['bomba_descripcion']); ?></div>
                    <p>Descripción larga (HTML):</p>
                    <div><?php echo ($ficha_idioma['bomba_descripcion_larga'] ?? null) === null ? '<em>null</em>' : wp_kses_post($ficha_idioma['bomba_descripcion_larga']); ?></div>
                    <p>Botones extras:</p>
                    <p><?php echo $mostrar_botones($ficha_idioma['bomba_botones_extras'] ?? []); ?></p>
                    <p>Foto: <?php echo $mostrar_alt($ficha_idioma, 'bomba_foto_alt'); ?></p>
                    <p>Galería:</p>
                    <ul><?php foreach ((array) ($ficha_idioma['bomba_galeria'] ?? []) as $foto) : ?>
                        <li><?php echo wp_kses_post(($foto['titulo'] ?? '') . ' — ' . ($foto['descripcion'] ?? '')); ?><br><?php echo $mostrar_alt($foto, 'imagen_alt'); ?></li>
                    <?php endforeach; ?></ul>
                    <p>Especificaciones:</p>
                    <ul><?php foreach ((array) ($ficha_idioma['bomba_grupos'] ?? []) as $grupo) : ?>
                        <li><strong><?php echo esc_html($grupo['variante'] ?? ''); ?></strong> (<?php echo esc_html($grupo['tipo']); ?>)
                            <ul><?php foreach ((array) $grupo['items'] as $item) : ?><li><?php echo esc_html(($item['etiqueta'] ?? '') . ': ' . ($item['valor'] ?? '')) . ($item['destacado'] ? ' ★' : ''); ?></li><?php endforeach; ?></ul>
                            <?php if (!empty($grupo['nota'])) echo '<em>' . wp_kses_post($grupo['nota']) . '</em>'; ?></li>
                    <?php endforeach; ?></ul>
                    <p>Secciones:</p>
                    <ul><?php foreach ((array) ($ficha_idioma['bomba_secciones'] ?? []) as $seccion) : ?>
                        <li><strong><?php echo esc_html($seccion['titulo'] ?? ''); ?></strong>
                            <ul><?php foreach ((array) $seccion['imagenes'] as $imagen) : ?><li><?php if ($imagen['foto']) echo '<img src="' . esc_url($imagen['foto']) . '" alt="' . esc_attr($imagen['foto_alt'] ?? '') . '" style="max-height:60px;vertical-align:middle"> '; echo wp_kses_post(($imagen['titulo'] ?? '') . ' — ' . ($imagen['descripcion'] ?? '')); ?><br><?php echo $mostrar_alt($imagen, 'foto_alt'); ?></li><?php endforeach; ?></ul></li>
                    <?php endforeach; ?></ul>
                    <p>Documentos:</p>
                    <ul><?php foreach ((array) ($ficha_idioma['bomba_documentos'] ?? []) as $documento) : ?>
                        <li><a href="<?php echo esc_url($documento['archivo']); ?>" target="_blank" rel="noopener"><?php echo esc_html($documento['titulo'] ?: $documento['archivo']); ?></a><br><?php echo $mostrar_alt($documento, 'imagen_alt'); ?></li>
                    <?php endforeach; ?></ul>
                </td>
            <?php endforeach; ?>
            </tr>
        </table>
    <?php endif; ?>

    <?php /* ----------------------------- KITS ----------------------------- */
    $kits = (array) $pedir('kits' . $filtros);
    if (!$sel_k && $kits) $sel_k = $kits[0]['slug'];
    ?>
    <h2>Kits (/kits<?php echo esc_html($filtros); ?>) —<?php echo count($kits); ?></h2>
    <p>
        <?php foreach ($kits as $kit) : ?>
            <a href="<?php echo $url(['kit' => $kit['slug']]); ?>" style="margin-right:.6rem;<?php echo $kit['slug'] === $sel_k ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($kit['kit_codigo']); ?></a>
        <?php endforeach; ?>
    </p>
    <h3>Bombas de cada kit (kit_bombas)</h3>
    <p>Deben salir todos los kits publicados, tengan o no bombas; un kit sin bombas visibles muestra <code>[]</code>.</p>
    <table style="width:100%;border-collapse:collapse;font-size:13px" border="1" cellpadding="6">
        <tr><th style="width:22%">Kit</th><th>Bombas</th></tr>
        <?php foreach ($kits as $kit) : ?>
            <tr style="vertical-align:top">
                <td><a href="<?php echo $url(['kit' => $kit['slug']]); ?>"><strong><?php echo esc_html($kit['kit_codigo']); ?></strong></a><br>
                    <?php echo esc_html($kit['kit_descripcion'] ?? ''); ?><br>
                    <small><?php echo array_key_exists('kit_bombas', $kit) ? count((array) $kit['kit_bombas']) . ' bomba(s)' : ''; ?></small></td>
                <td><?php echo $mostrar_bombas(array_key_exists('kit_bombas', $kit) ? $kit['kit_bombas'] : null); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    <?php echo $json($kits); ?>
    <?php if ($sel_k) : ?>
        <h3>Ficha de kit (/kits/<?php echo esc_html($sel_k); ?>)</h3>
        <?php $ficha_k = (array) $pedir('kits/' . $sel_k); ?>
        <h4>Imagen del kit (kit_imagen)</h4>
        <p><?php if (!empty($ficha_k['kit_imagen'])) : ?><img src="<?php echo esc_url($ficha_k['kit_imagen']); ?>" alt="<?php echo esc_attr($ficha_k['kit_imagen_alt'] ?? ''); ?>" style="max-height:120px;vertical-align:middle"><?php else : ?><em>sin imagen (null)</em><?php endif; ?>
            <br><?php echo $mostrar_alt($ficha_k, 'kit_imagen_alt'); ?></p>
        <h4>Bombas del kit (kit_bombas)</h4>
        <?php echo $mostrar_bombas(array_key_exists('kit_bombas', $ficha_k) ? $ficha_k['kit_bombas'] : null); ?>
        <h4>Marcas del kit (kit_marcas, solo las que el sitio ve)</h4>
        <p><?php echo $ficha_k['kit_marcas'] ?? [] ? esc_html(implode(', ', array_column((array) $ficha_k['kit_marcas'], 'marca_titulo'))) : '<em>sin marcas ([])</em>'; ?></p>
        <h4>Botones extras del kit (kit_botones_extras)</h4>
        <?php if (array_key_exists('kit_boton', $ficha_k)) : ?>
            <p><strong>Aviso:</strong> la API aún entrega <code>kit_boton</code>; el catálogo no es v2.36.0 o superior.</p>
        <?php endif; ?>
        <p><?php echo $mostrar_botones(array_key_exists('kit_botones_extras', $ficha_k) ? $ficha_k['kit_botones_extras'] : null); ?></p>
        <?php echo $json($ficha_k); ?>
    <?php endif; ?>

    <?php /* ---------------------------- MARCAS ---------------------------- */
    $marcas = (array) $pedir('marcas' . ($sel_t ? '?tecnologia=' . rawurlencode($sel_t) : ''));
    if (!$sel_m && $marcas) $sel_m = $marcas[0]['slug'];
    ?>
    <h2>Marcas (/marcas<?php echo $sel_t ? '?tecnologia=' . esc_html($sel_t) : ''; ?>) — <?php echo count($marcas); ?></h2>
    <p>
        <?php foreach ($marcas as $marca) : ?>
            <a href="<?php echo $url(['marca' => $marca['slug']]); ?>" style="margin-right:.6rem;<?php echo $marca['slug'] === $sel_m ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($marca['marca_titulo']); ?></a>
        <?php endforeach; ?>
    </p>
    <h3>Bombas de cada marca (bombas)</h3>
    <p>Deben salir todas las marcas que permite la regla del sitio, tengan o no bombas; una marca sin bombas visibles muestra <code>[]</code>.</p>
    <table style="width:100%;border-collapse:collapse;font-size:13px" border="1" cellpadding="6">
        <tr><th style="width:22%">Marca</th><th>Bombas</th></tr>
        <?php foreach ($marcas as $marca) : ?>
            <tr style="vertical-align:top">
                <td><a href="<?php echo $url(['marca' => $marca['slug']]); ?>"><strong><?php echo esc_html($marca['marca_titulo']); ?></strong></a><br>
                    <small><?php echo array_key_exists('bombas', $marca) ? count((array) $marca['bombas']) . ' bomba(s)' : ''; ?></small></td>
                <td><?php echo $mostrar_bombas(array_key_exists('bombas', $marca) ? $marca['bombas'] : null); ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    <?php echo $json($marcas); ?>
    <?php if ($sel_m) : ?>
        <h3>Ficha de marca (/marcas/<?php echo esc_html($sel_m); ?>)</h3>
        <?php $ficha_m = (array) $pedir('marcas/' . $sel_m);
        // Muestra una lista [{imagen, imagen_alt, tipo}] como fichas con la imagen, su tipo y su texto alternativo.
        $mostrar_imagenes = function ($filas, $alto) use ($mostrar_alt) {
            if (!$filas) { echo '<p><em>Sin filas ([]).</em></p>'; return; }
            echo '<div style="display:flex;gap:1rem;flex-wrap:wrap;margin-bottom:.8rem">';
            foreach ($filas as $fila) {
                $tipo  = $fila['tipo'] ?? null;
                $fondo = strpos((string) $tipo, 'blanco') !== false ? '#333' : '#fff';   // los logos blancos no se ven sobre blanco
                echo '<figure style="margin:0;padding:.4rem;border:1px solid #888;text-align:center;font-size:12px">'
                   . '<img src="' . esc_url($fila['imagen'] ?? '') . '" alt="' . esc_attr($fila['imagen_alt'] ?? '') . '" style="max-height:' . (int) $alto . 'px;max-width:220px;background:' . $fondo . ';padding:4px">'
                   . '<figcaption>' . ($tipo === null ? '<em>sin tipo (null)</em>' : '<code>' . esc_html($tipo) . '</code>') . '<br>' . $mostrar_alt($fila, 'imagen_alt') . '</figcaption></figure>';
            }
            echo '</div>';
        };
        ?>
        <?php if (isset($ficha_m['marca_logos'][0]) && array_key_exists('id_logo', $ficha_m['marca_logos'][0])) : ?>
            <p><strong>Aviso:</strong> la API aún entrega <code>id_logo</code>; el catálogo no es v2.9.0 o superior.</p>
        <?php endif; ?>
        <h4>Logos (marca_logos)</h4>
        <?php $mostrar_imagenes((array) ($ficha_m['marca_logos'] ?? []), 60); ?>
        <h4>Portadas (marca_portadas)</h4>
        <?php $mostrar_imagenes((array) ($ficha_m['marca_portadas'] ?? []), 110); ?>
        <p>Primera portada: <?php echo $mostrar_alt($ficha_m, 'marca_portada_alt'); ?></p>
        <div style="margin-bottom:.8rem">
            <span>
                Color:
                <?php if (!empty($ficha_m['marca_color'])) : ?>
                    <span style="display:inline-block;width:2rem;height:1.2rem;vertical-align:middle;border:1px solid #444;background:<?php echo esc_attr($ficha_m['marca_color']); ?>"></span>
                    <code><?php echo esc_html($ficha_m['marca_color']); ?></code>
                <?php else : ?>sin color (null)<?php endif; ?>
            </span>
        </div>
        <h4>Bombas de la marca (bombas)</h4>
        <?php echo $mostrar_bombas($ficha_m['bombas'] ?? []); ?>
        <h4>Kits de la marca (kits)</h4>
        <p><?php echo $ficha_m['kits'] ?? [] ? esc_html(implode(', ', array_column((array) $ficha_m['kits'], 'kit_codigo'))) : '<em>sin kits ([])</em>'; ?></p>
        <h4>Marcas relacionadas (marca_relacion, solo las que el sitio ve)</h4>
        <p><?php echo $ficha_m['marca_relacion'] ?? [] ? esc_html(implode(', ', array_column((array) $ficha_m['marca_relacion'], 'titulo'))) : '<em>sin relacionadas ([])</em>'; ?></p>
        <?php echo $json($ficha_m); ?>
    <?php endif; ?>

    <?php /* ------------------------- TECNOLOGÍAS ------------------------- */
    $tecnologias = (array) ($categorias['marca_tecnologia'] ?? []);
    $slug_tecnologia = $sel_t ?: ($tecnologias[0]['slug_base'] ?? '');   // la del filtro activo o la primera
    ?>
    <h2>Tecnologías (/categorias → marca_tecnologia) — <?php echo count($tecnologias); ?></h2>
    <p>Al elegir una se activa también el filtro por tecnología de toda la página.</p>
    <p>
        <?php foreach ($tecnologias as $tecnologia) : ?>
            <a href="<?php echo $url(['tecnologia' => $tecnologia['slug_base']]); ?>" style="margin-right:.6rem;<?php echo in_array($slug_tecnologia, [$tecnologia['slug'], $tecnologia['slug_base']], true) ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($tecnologia['titulo'] ?? ''); ?></a>
        <?php endforeach; ?>
    </p>
    <?php if ($slug_tecnologia === '') : ?>
        <p><em>No hay tecnologías cargadas.</em></p>
    <?php else : $ficha_t = $pedir('tecnologias/' . $slug_tecnologia); ?>
        <h3>Ficha de tecnología (/tecnologias/<?php echo esc_html($slug_tecnologia); ?>)</h3>
        <?php if ($ficha_t === null) : ?>
            <p><strong>Sin ficha (null):</strong> la tecnología no existe o el catálogo no es v2.18.0 o superior.</p>
        <?php else : ?>
            <p><strong><?php echo esc_html($ficha_t['titulo'] ?? ''); ?></strong><br>
                <?php echo ($ficha_t['descripcion'] ?? null) === null ? '<em>sin descripción (null)</em>' : wp_kses_post($ficha_t['descripcion']); ?></p>
            <h4>Marcas con esta tecnología (marcas, solo las que el sitio ve)</h4>
            <?php if (empty($ficha_t['marcas'])) : ?>
                <p><em>sin marcas ([])</em></p>
            <?php else : ?>
                <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:.8rem">
                    <?php foreach ($ficha_t['marcas'] as $marca) : ?>
                        <a href="<?php echo $url(['marca' => $marca['slug']]); ?>" style="display:block;width:200px;padding:.4rem;border:1px solid #888;text-align:center;font-size:12px;text-decoration:none">
                            <?php if (!empty($marca['logo'])) : ?><img src="<?php echo esc_url($marca['logo']); ?>" alt="<?php echo esc_attr($marca['logo_alt'] ?? ''); ?>" style="max-width:100%;max-height:50px;display:block;margin:0 auto .2rem">
                            <?php else : ?><span style="display:block;height:50px;line-height:50px;color:#888">sin logo</span><?php endif; ?>
                            <strong><?php echo esc_html($marca['titulo'] ?? ''); ?></strong><br>
                            <?php echo $mostrar_alt($marca, 'logo_alt'); ?><br>
                            <?php echo ($marca['descripcion'] ?? null) === null ? '<em>sin descripción (null)</em>' : wp_kses_post($marca['descripcion']); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php echo $json($ficha_t); ?>
        <?php endif; ?>
    <?php endif; ?>

<?php endif; ?>
</main>
<?php get_footer();

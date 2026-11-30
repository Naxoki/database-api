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
 * - Catálogo servidor con catalogo-api v2.0.0 o superior (v2.9.0+ para el tipo de logos y portadas).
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
 *   nativo (catalogo-api v2.2.0+). Con el mismo filtro, ambos enlaces deben dar la misma lista.
 * - La sección Marcas filtra por tecnología (?tecnologia=, catalogo-api v2.3.0+) con el slug
 *   nativo y el traducido, y cada marca muestra su campo «marca_tecnologia».
 * - La ficha de marca muestra los logos (marca_logos) y las portadas (marca_portadas) con su
 *   «tipo» (v2.9.0+), marca con ★ los que la API eligió como principales (marca_logo del listado
 *   y marca_portada) y muestra el color (marca_color, v2.5.0+) antes del JSON. Los logos de tipo
 *   «blanco» se muestran sobre fondo oscuro.
 * - El bloque de estado muestra sitio_codigo_extra (v2.9.0+) como texto, sin ejecutarlo.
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
$sel_t = isset($_GET['tecnologia']) ? sanitize_title($_GET['tecnologia']) : ''; // filtro ?tecnologia= de /marcas (slug nativo o traducido)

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
// Muestra cualquier dato como JSON legible.
$json = function ($datos) {
    return '<pre style="max-height:420px;overflow:auto;background:#888888;padding:.6rem;font-size:12px">'
        . esc_html(wp_json_encode($datos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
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

    <?php /* ---------------------------- BOMBAS ---------------------------- */
    $bombas = (array) $pedir('bombas' . ($sel_c ? '?categoria=' . rawurlencode($sel_c) : ''));
    if (!$sel_b && $bombas) $sel_b = $bombas[0]['slug'];
    ?>
    <h2>Bombas (/bombas<?php echo $sel_c ? '?categoria=' . esc_html($sel_c) : ''; ?>) — <?php echo count($bombas); ?></h2>
    <p>
        <?php foreach ($bombas as $bomba) : ?>
            <a href="<?php echo $url(['bomba' => $bomba['slug']]); ?>" style="margin-right:.6rem;<?php echo $bomba['slug'] === $sel_b ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($bomba['bomba_titulo']); ?></a>
        <?php endforeach; ?>
    </p>
    <?php echo $json($bombas); ?>

    <?php if ($sel_b) : ?>
        <h3>Ficha de bomba (/bombas/<?php echo esc_html($sel_b); ?>)</h3>
        <?php $ficha = $pedir('bombas/' . $sel_b); echo $json($ficha); ?>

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
                    <p>Galería:</p>
                    <ul><?php foreach ((array) ($ficha_idioma['bomba_galeria'] ?? []) as $foto) : ?>
                        <li><?php echo esc_html(($foto['titulo'] ?? '') . ' — ' . ($foto['descripcion'] ?? '')); ?>
                            <?php if (!empty($foto['boton'])) echo ' [' . esc_html($foto['boton']['titulo']) . ']'; ?></li>
                    <?php endforeach; ?></ul>
                    <p>Especificaciones:</p>
                    <ul><?php foreach ((array) ($ficha_idioma['bomba_especificaciones'] ?? []) as $grupo) : ?>
                        <li><strong><?php echo esc_html($grupo['titulo']); ?></strong>
                            <ul><?php foreach ((array) $grupo['items'] as $item) : ?><li><?php echo esc_html($item['etiqueta'] . ': ' . $item['valor']); ?></li><?php endforeach; ?></ul>
                            <?php if (!empty($grupo['nota'])) echo '<em>' . esc_html($grupo['nota']) . '</em>'; ?></li>
                    <?php endforeach; ?></ul>
                    <p>Secciones:</p>
                    <ul><?php foreach ((array) ($ficha_idioma['bomba_secciones'] ?? []) as $seccion) : ?>
                        <li><strong><?php echo esc_html($seccion['titulo']); ?></strong>
                            <ul><?php foreach ((array) $seccion['imagenes'] as $imagen) : ?><li><?php echo esc_html(($imagen['titulo'] ?? '') . ' — ' . ($imagen['descripcion'] ?? '')); ?></li><?php endforeach; ?></ul></li>
                    <?php endforeach; ?></ul>
                    <p>Documentos:</p>
                    <ul><?php foreach ((array) ($ficha_idioma['bomba_documentos'] ?? []) as $documento) : ?>
                        <li><a href="<?php echo esc_url($documento['archivo']); ?>" target="_blank" rel="noopener"><?php echo esc_html($documento['titulo'] ?: $documento['archivo']); ?></a></li>
                    <?php endforeach; ?></ul>
                </td>
            <?php endforeach; ?>
            </tr>
        </table>
    <?php endif; ?>

    <?php /* ----------------------------- KITS ----------------------------- */
    $kits = (array) $pedir('kits' . ($sel_c ? '?categoria=' . rawurlencode($sel_c) : ''));
    if (!$sel_k && $kits) $sel_k = $kits[0]['slug'];
    ?>
    <h2>Kits (/kits) — <?php echo count($kits); ?></h2>
    <p>
        <?php foreach ($kits as $kit) : ?>
            <a href="<?php echo $url(['kit' => $kit['slug']]); ?>" style="margin-right:.6rem;<?php echo $kit['slug'] === $sel_k ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($kit['kit_codigo']); ?></a>
        <?php endforeach; ?>
    </p>
    <?php echo $json($kits); ?>
    <?php if ($sel_k) : ?>
        <h3>Ficha de kit (/kits/<?php echo esc_html($sel_k); ?>)</h3>
        <?php echo $json($pedir('kits/' . $sel_k)); ?>
    <?php endif; ?>

    <?php /* ---------------------------- MARCAS ---------------------------- */
    $marcas = (array) $pedir('marcas' . ($sel_t ? '?tecnologia=' . rawurlencode($sel_t) : ''));
    if (!$sel_m && $marcas) $sel_m = $marcas[0]['slug'];
    ?>
    <h2>Marcas (/marcas<?php echo $sel_t ? '?tecnologia=' . esc_html($sel_t) : ''; ?>) — <?php echo count($marcas); ?></h2>
    <p>
        <strong>Filtrar por tecnología (?tecnologia=):</strong>
        <?php foreach ((array) ($categorias['marca_tecnologia'] ?? []) as $tecnologia) :
            foreach (array_values(array_unique([$tecnologia['slug'] ?? '', $tecnologia['slug_base'] ?? ''])) as $slug) : if ($slug === '') continue; ?>
            <a href="<?php echo $url(['tecnologia' => $slug]); ?>" style="margin-right:.6rem;<?php echo $slug === $sel_t ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($slug); ?></a>
        <?php endforeach; endforeach; ?>
        <?php if ($sel_t) : ?>— <a href="<?php echo $url(['tecnologia' => '']); ?>">quitar filtro</a><?php endif; ?>
    </p>
    <p>
        <?php foreach ($marcas as $marca) : ?>
            <a href="<?php echo $url(['marca' => $marca['slug']]); ?>" style="margin-right:.6rem;<?php echo $marca['slug'] === $sel_m ? 'font-weight:bold' : ''; ?>"><?php echo esc_html($marca['marca_titulo']); ?></a>
        <?php endforeach; ?>
    </p>
    <?php echo $json($marcas); ?>
    <?php if ($sel_m) : ?>
        <h3>Ficha de marca (/marcas/<?php echo esc_html($sel_m); ?>)</h3>
        <?php $ficha_m = (array) $pedir('marcas/' . $sel_m);
        // Logo principal: el que entrega el resumen de la marca en /marcas (en la ficha, marca_logo es la lista de URL).
        $logo_principal = '';
        foreach ($marcas as $marca) { if ($marca['slug'] === $sel_m) $logo_principal = $marca['marca_logo'] ?? ''; }
        // Muestra una lista [{imagen, tipo}] como fichas con la imagen, el tipo y ★ si es la principal.
        $mostrar_imagenes = function ($filas, $principal, $alto) {
            if (!$filas) { echo '<p><em>Sin filas ([]).</em></p>'; return; }
            echo '<div style="display:flex;gap:1rem;flex-wrap:wrap;margin-bottom:.8rem">';
            foreach ($filas as $fila) {
                $tipo  = $fila['tipo'] ?? null;
                $fondo = strpos((string) $tipo, 'blanco') !== false ? '#333' : '#fff';   // los logos blancos no se ven sobre blanco
                echo '<figure style="margin:0;padding:.4rem;border:1px solid #888;text-align:center;font-size:12px">'
                   . '<img src="' . esc_url($fila['imagen'] ?? '') . '" alt="" style="max-height:' . (int) $alto . 'px;max-width:220px;background:' . $fondo . ';padding:4px">'
                   . '<figcaption>' . ($fila['imagen'] === $principal ? '★ ' : '')
                   . ($tipo === null ? '<em>sin tipo (null)</em>' : '<code>' . esc_html($tipo) . '</code>') . '</figcaption></figure>';
            }
            echo '</div>';
        };
        ?>
        <?php if (isset($ficha_m['marca_logos'][0]) && array_key_exists('id_logo', $ficha_m['marca_logos'][0])) : ?>
            <p><strong>Aviso:</strong> la API aún entrega <code>id_logo</code>; el catálogo no es v2.9.0 o superior.</p>
        <?php endif; ?>
        <h4>Logos (marca_logos) — ★ = marca_logo del listado</h4>
        <?php $mostrar_imagenes((array) ($ficha_m['marca_logos'] ?? []), $logo_principal, 60); ?>
        <h4>Portadas (marca_portadas) — ★ = marca_portada</h4>
        <?php $mostrar_imagenes((array) ($ficha_m['marca_portadas'] ?? []), $ficha_m['marca_portada'] ?? '', 110); ?>
        <div style="margin-bottom:.8rem">
            <span>
                Color:
                <?php if (!empty($ficha_m['marca_color'])) : ?>
                    <span style="display:inline-block;width:2rem;height:1.2rem;vertical-align:middle;border:1px solid #444;background:<?php echo esc_attr($ficha_m['marca_color']); ?>"></span>
                    <code><?php echo esc_html($ficha_m['marca_color']); ?></code>
                <?php else : ?>sin color (null)<?php endif; ?>
            </span>
        </div>
        <?php echo $json($ficha_m); ?>
    <?php endif; ?>

<?php endif; ?>
</main>
<?php get_footer();

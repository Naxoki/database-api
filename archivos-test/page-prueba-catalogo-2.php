<?php
/**
 * Template Name: Prueba Catálogo (ejemplos)
 *
 * EJEMPLOS MÍNIMOS para consumir cada endpoint del catálogo desde un tema de WordPress.
 * Cada bloque es independiente: se puede copiar tal cual a otra plantilla.
 * (Para revisar TODOS los campos y los idiomas, usar page-prueba-catalogo.php.)
 *
 * QUÉ HACER PARA QUE FUNCIONE
 * ------------------------------------------------------------------
 * 1. Plugin «Catálogo Cliente» activo y configurado (Ajustes → Catálogo: URL y clave).
 * 2. Copiar este archivo a wp-content/themes/TU-TEMA/ con el nombre page-SLUG.php
 *    (ej. page-ejemplos-catalogo.php para una página con slug ejemplos-catalogo).
 * 3. Abrir la página. Se puede agregar ?idioma=en a la URL de la página.
 *
 * REGLAS QUE SIGUEN TODOS LOS EJEMPLOS
 * ------------------------------------------------------------------
 * - Se pide con dbe_catalogo('ruta'): la función agrega la clave, la caché y el respaldo.
 * - Los textos pueden venir null: se imprimen con ?? '' (PHP 8.1+ avisa si se pasa null).
 * - Los textos largos (descripciones, notas) pueden traer <br>: se imprimen con wp_kses_post($texto ?? '').
 * - Los campos del editor visual (bomba_descripcion, bomba_descripcion_larga, kit_detalles, marca_descripcion_larga)
 *   ya traen sus etiquetas (<p>, listas…): se imprimen con wp_kses_post() dentro de un <div>, nunca dentro de un <p>.
 * - Los botones extras (bomba_botones_extras, kit_botones_extras) son una lista [{titulo, enlace, id}]: siempre traen
 *   enlace; titulo e id pueden venir null.
 * - Las listas vienen siempre como lista ([] si no hay nada): se recorren con ?? [].
 * - Las URL de imágenes se usan tal cual llegan (con su ?v=).
 * - Cada imagen trae al lado su texto alternativo en el idioma pedido (bomba_foto → bomba_foto_alt, imagen → imagen_alt,
 *   foto → foto_alt, kit_imagen → kit_imagen_alt, marca_logo → marca_logo_alt, logo → logo_alt…; v2.38.0+). Puede
 *   venir null: se imprime con alt="<?php echo esc_attr($x['imagen_alt'] ?? ''); ?>".
 * - El registro de marca (marca_registro; registro en la forma mínima) es «®», «™» o null: se pega al nombre
 *   con ?? '' (aquí en <sup>), así una marca sin registro no muestra nada.
 * - Nunca llamar a la API desde JavaScript: la clave quedaría a la vista.
 *
 * Requiere dbe-catalogo-api v2.38.0+ (paginación {paginacion, items} en /bombas y /kits; registro de marca ® / ™;
 * descripciones de bomba en HTML, v2.35.0; kit_botones_extras en lugar de kit_boton, v2.36.0; textos alternativos
 * de las imágenes, v2.38.0).
 * Solo para pruebas: borrar la plantilla cuando se termine.
 */

get_header();

// Idioma opcional tomado de la URL de la página (?idioma=en). Vacío = idioma por defecto del sitio.
$idioma = isset($_GET['idioma']) && in_array($_GET['idioma'], ['es', 'en'], true) ? $_GET['idioma'] : '';
$con_idioma = function ($ruta) use ($idioma) {
    if ($idioma === '') return $ruta;
    return $ruta . (strpos($ruta, '?') === false ? '?' : '&') . 'idioma=' . $idioma;
};

// Página pedida en la URL de esta página (cada listado usa su propio parámetro: pagina_bombas, pagina_kits).
$pagina_pedida = fn($parametro) => max(1, (int) ($_GET[$parametro] ?? 1));

// Botones extras de una ficha ([{titulo, enlace, id}]): un enlace por botón; el id (si viene) va como atributo id.
$botones_extras = function ($botones) {
    foreach ($botones ?? [] as $boton) {
        $atributo_id = !empty($boton['id']) ? ' id="' . esc_attr($boton['id']) . '"' : '';
        echo '<a' . $atributo_id . ' href="' . esc_url($boton['enlace']) . '" style="display:inline-block;margin:0 .4rem .4rem 0;padding:.3rem .8rem;background:#222;color:#fff;text-decoration:none">'
           . esc_html($boton['titulo'] ?? 'Ver más') . '</a>';
    }
};

// Paginador: « Anterior · 1 2 3 · Siguiente ». Recibe la respuesta paginada de la API
// ({paginacion: {total_items, total_paginas, pagina, por_pagina, anterior, siguiente}, items}) y el parámetro de la URL.
// add_query_arg() conserva los demás parámetros (categoria, buscar, idioma…).
$paginador = function ($respuesta, $parametro) {
    $paginacion = $respuesta['paginacion'] ?? [];
    $paginas    = (int) ($paginacion['total_paginas'] ?? 1);
    if ($paginas <= 1) return;
    $pagina     = (int) ($paginacion['pagina'] ?? 1);
    echo '<nav style="margin:1rem 0;display:flex;gap:.4rem;align-items:center">';
    if ($paginacion['anterior'] ?? null) {
        echo '<a href="' . esc_url(add_query_arg($parametro, (int) $paginacion['anterior'])) . '">« Anterior</a>';
    }
    for ($numero = 1; $numero <= $paginas; $numero++) {
        echo $numero === $pagina
            ? '<strong style="padding:0 .4rem;background:#222;color:#fff">' . $numero . '</strong>'
            : '<a href="' . esc_url(add_query_arg($parametro, $numero)) . '" style="padding:0 .4rem">' . $numero . '</a>';
    }
    if ($paginacion['siguiente'] ?? null) {
        echo '<a href="' . esc_url(add_query_arg($parametro, (int) $paginacion['siguiente'])) . '">Siguiente »</a>';
    }
    echo '</nav>';
};
?>
<main style="max-width:1100px;margin:2rem auto;padding:0 1rem;font-size:15px">

<h1>Ejemplos del catálogo</h1>

<?php if (!function_exists('dbe_catalogo')) : ?>
    <p><strong>Falta el plugin «Catálogo Cliente».</strong></p>
<?php else : ?>

<?php
/* ------------------------------------------------------------------
 * 1. /estado — comprobar la conexión
 * ------------------------------------------------------------------ */
$estado = dbe_catalogo($con_idioma('estado'));
?>
<h2>1. Estado de la conexión</h2>
<?php if (!$estado) : ?>
    <p>Sin respuesta del catálogo. Revisa la URL y la clave.</p>
<?php else : ?>
    <p>
        Sitio: <strong><?php echo esc_html($estado['sitio'] ?? ''); ?></strong> ·
        Bombas: <?php echo (int) ($estado['totales']['bombas'] ?? 0); ?> ·
        Kits: <?php echo (int) ($estado['totales']['kits'] ?? 0); ?> ·
        Marcas: <?php echo (int) ($estado['totales']['marcas'] ?? 0); ?> ·
        Idioma: <?php echo esc_html($estado['idiomas']['actual'] ?? ''); ?>
    </p>

    <h3>Código extra del sitio</h3>
    <?php
    // Se imprime SIN escapar para que el HTML, el CSS y el JS funcionen (con esc_html() se vería como texto).
    // En un tema real va en wp_head o wp_footer: add_action('wp_footer', fn() => print($estado['sitio_codigo_extra'] ?? ''));
    echo $estado['sitio_codigo_extra'] ?? '<p>(vacío)</p>';
    ?>
<?php endif; ?>

<?php
/* ------------------------------------------------------------------
 * 2. /categorias — menú de categorías
 * Se enlaza con slug_base (no cambia con el idioma).
 * ------------------------------------------------------------------ */
$categorias = dbe_catalogo($con_idioma('categorias'));
?>
<h2>2. Menú de categorías de bomba</h2>
<ul>
    <?php foreach ($categorias['bomba_categoria'] ?? [] as $categoria) : ?>
        <li>
            <a href="<?php echo esc_url(add_query_arg(['categoria' => $categoria['slug_base'], 'pagina_bombas' => false])); ?>">
                <?php echo esc_html($categoria['titulo'] ?? ''); ?>
            </a>
        </li>
    <?php endforeach; ?>
</ul>

<?php
/* ------------------------------------------------------------------
 * 3. /bombas — listado de bombas paginado (con filtro opcional ?categoria=)
 * Con por_pagina la API responde un objeto: los elementos vienen en 'items'.
 * ------------------------------------------------------------------ */
$categoria_pedida = isset($_GET['categoria']) ? sanitize_title($_GET['categoria']) : '';
$ruta_bombas      = 'bombas?por_pagina=8&pagina=' . $pagina_pedida('pagina_bombas')
                  . ($categoria_pedida ? '&categoria=' . rawurlencode($categoria_pedida) : '');
$respuesta_bombas = dbe_catalogo($con_idioma($ruta_bombas)) ?? [];
$bombas           = $respuesta_bombas['items'] ?? [];
?>
<h2>3. Listado de bombas <?php echo $categoria_pedida ? '(' . esc_html($categoria_pedida) . ')' : ''; ?></h2>
<p><?php echo (int) ($respuesta_bombas['paginacion']['total_items'] ?? 0); ?> bomba(s) · página <?php echo (int) ($respuesta_bombas['paginacion']['pagina'] ?? 1); ?> de <?php echo (int) ($respuesta_bombas['paginacion']['total_paginas'] ?? 1); ?></p>
<div style="display:flex;flex-wrap:wrap;gap:1rem">
    <?php foreach ($bombas as $bomba) : ?>
        <div style="width:160px;border:1px solid #ccc;padding:.5rem;text-align:center">
            <?php if (!empty($bomba['bomba_foto'])) : ?>
                <img src="<?php echo esc_url($bomba['bomba_foto']); ?>" alt="<?php echo esc_attr($bomba['bomba_foto_alt'] ?? ''); ?>" style="max-width:100%;max-height:110px">
            <?php endif; ?>
            <strong><?php echo esc_html($bomba['bomba_titulo'] ?? ''); ?></strong><br>
            <?php echo esc_html($bomba['bomba_titulo_corto'] ?? ''); ?><br>
            <small><?php echo esc_html(($bomba['bomba_marca']['marca_titulo'] ?? '') . ($bomba['bomba_marca']['marca_registro'] ?? '')); ?></small>
        </div>
    <?php endforeach; ?>
</div>
<?php if (!$bombas) : ?><p>No hay bombas para mostrar.</p><?php endif; ?>
<?php $paginador($respuesta_bombas, 'pagina_bombas'); ?>

<?php
/* ------------------------------------------------------------------
 * 4. /bombas/{slug} — ficha de una bomba
 * Aquí se toma una de la página actual del listado; en un sitio real el slug llega por la URL.
 * ------------------------------------------------------------------ */
$slug_bomba = $bombas[3]['slug'] ?? '';
$ficha      = $slug_bomba ? dbe_catalogo($con_idioma('bombas/' . $slug_bomba)) : null;
?>
<h2>4. Ficha de bomba</h2>
<?php if (!$ficha) : ?>
    <p>No hay bomba para mostrar.</p>
<?php else : ?>
    <h3><?php echo esc_html($ficha['bomba_titulo_largo'] ?? $ficha['bomba_titulo'] ?? ''); ?></h3>
    <div><?php echo wp_kses_post($ficha['bomba_descripcion'] ?? ''); ?></div>
    <?php if (!empty($ficha['bomba_descripcion_larga'])) : ?>
        <div><?php echo wp_kses_post($ficha['bomba_descripcion_larga']); ?></div>
    <?php endif; ?>
    <p><?php $botones_extras($ficha['bomba_botones_extras'] ?? []); ?></p>

    <h4>Galería</h4>
    <div style="display:flex;flex-wrap:wrap;gap:.5rem">
        <?php foreach ($ficha['bomba_galeria'] ?? [] as $foto) : ?>
            <?php if (!empty($foto['imagen'])) : ?>
                <img src="<?php echo esc_url($foto['imagen']); ?>" alt="<?php echo esc_attr($foto['imagen_alt'] ?? ''); ?>" title="<?php echo esc_attr($foto['titulo'] ?? ''); ?>" style="max-height:120px">
            <?php endif; ?>
        <?php endforeach; ?>
    </div>

    <h4>Especificaciones</h4>
    <?php foreach ($ficha['bomba_grupos'] ?? [] as $grupo) : ?>
        <table border="1" cellpadding="4" style="border-collapse:collapse;margin-bottom:.8rem">
            <caption style="text-align:left"><strong><?php echo esc_html($grupo['variante'] ?? ''); ?></strong> <small>(<?php echo esc_html($grupo['tipo']); ?>)</small></caption>
            <?php foreach ($grupo['items'] ?? [] as $item) : ?>
                <tr<?php echo $item['destacado'] ? ' style="background:#fff3c4"' : ''; ?>><th style="text-align:left"><?php echo esc_html($item['etiqueta'] ?? ''); ?></th><td><?php echo esc_html($item['valor'] ?? ''); ?></td></tr>
            <?php endforeach; ?>
        </table>
    <?php endforeach; ?>

    <h4>Documentos</h4>
    <ul>
        <?php foreach ($ficha['bomba_documentos'] ?? [] as $documento) : ?>
            <li>
                <?php if (!empty($documento['imagen'])) : ?>
                    <img src="<?php echo esc_url($documento['imagen']); ?>" alt="<?php echo esc_attr($documento['imagen_alt'] ?? ''); ?>" style="max-height:40px;vertical-align:middle">
                <?php endif; ?>
                <a href="<?php echo esc_url($documento['archivo']); ?>" target="_blank" rel="noopener"><?php echo esc_html($documento['titulo'] ?? 'Descargar'); ?></a>
            </li>
        <?php endforeach; ?>
    </ul>

    <h4>Kits compatibles</h4>
    <ul>
        <?php foreach ($ficha['bomba_kits'] ?? [] as $kit) : ?>
            <li><?php echo esc_html(($kit['kit_codigo'] ?? '') . ' — ' . ($kit['kit_descripcion'] ?? '')); ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php
/* ------------------------------------------------------------------
 * 5. /kits?buscar= — buscador de kits por código, paginado
 * Una búsqueda nueva vuelve a la página 1 (el formulario no envía pagina_kits).
 * ------------------------------------------------------------------ */
$busqueda       = isset($_GET['buscar']) ? sanitize_text_field(wp_unslash($_GET['buscar'])) : '';
$respuesta_kits = $busqueda !== ''
    ? (dbe_catalogo($con_idioma('kits?por_pagina=5&pagina=' . $pagina_pedida('pagina_kits') . '&buscar=' . rawurlencode($busqueda))) ?? [])
    : [];
$kits           = $respuesta_kits['items'] ?? [];
?>
<h2>5. Buscar kit por código</h2>
<form method="get">
    <input type="text" name="buscar" value="<?php echo esc_attr($busqueda); ?>" placeholder="Ej. 476-194">
    <button type="submit">Buscar</button>
</form>
<?php if ($busqueda !== '') : ?>
    <p><?php echo (int) ($respuesta_kits['paginacion']['total_items'] ?? 0); ?> resultado(s) · página <?php echo (int) ($respuesta_kits['paginacion']['pagina'] ?? 1); ?> de <?php echo (int) ($respuesta_kits['paginacion']['total_paginas'] ?? 1); ?></p>
    <ul>
        <?php foreach ($kits as $kit) : ?>
            <li>
                <strong><?php echo esc_html($kit['kit_codigo'] ?? ''); ?></strong>
                — <?php echo esc_html($kit['kit_descripcion'] ?? ''); ?>
                (<?php echo count($kit['kit_bombas'] ?? []); ?> bomba(s):
                <?php echo esc_html(implode(', ', array_column($kit['kit_bombas'] ?? [], 'bomba_titulo'))); ?>)
            </li>
        <?php endforeach; ?>
    </ul>
    <?php $paginador($respuesta_kits, 'pagina_kits'); ?>
<?php endif; ?>

<?php
/* ------------------------------------------------------------------
 * 6. /kits/{slug} — ficha de un kit
 * ------------------------------------------------------------------ */
$slug_kit = $kits[0]['slug'] ?? ($ficha['bomba_kits'][0]['slug'] ?? '');
$ficha_kit = $slug_kit ? dbe_catalogo($con_idioma('kits/' . $slug_kit)) : null;
?>
<h2>6. Ficha de kit</h2>
<?php if (!$ficha_kit) : ?>
    <p>No hay kit para mostrar (busca uno en el ejemplo 5).</p>
<?php else : ?>
    <h3><?php echo esc_html($ficha_kit['kit_codigo'] ?? ''); ?> — <?php echo esc_html($ficha_kit['kit_descripcion'] ?? ''); ?></h3>
    <?php if (!empty($ficha_kit['kit_imagen'])) : ?>
        <img src="<?php echo esc_url($ficha_kit['kit_imagen']); ?>" alt="<?php echo esc_attr($ficha_kit['kit_imagen_alt'] ?? ''); ?>" style="max-height:150px">
    <?php endif; ?>
    <div><?php echo wp_kses_post($ficha_kit['kit_detalles'] ?? ''); ?></div>
    <p><?php $botones_extras($ficha_kit['kit_botones_extras'] ?? []); ?></p>
    <p>Bombas: <?php echo esc_html(implode(', ', array_column($ficha_kit['kit_bombas'] ?? [], 'bomba_titulo'))); ?></p>
<?php endif; ?>

<?php
/* ------------------------------------------------------------------
 * 7. /marcas — marcas con su logo y sus bombas
 * ------------------------------------------------------------------ */
$marcas = dbe_catalogo($con_idioma('marcas')) ?? [];
?>
<h2>7. Marcas</h2>
<?php foreach ($marcas as $marca) : ?>
    <div style="display:flex;gap:1rem;align-items:center;border-bottom:1px solid #ddd;padding:.5rem 0">
        <?php if (!empty($marca['marca_logo'])) : ?>
            <img src="<?php echo esc_url($marca['marca_logo']); ?>" alt="<?php echo esc_attr($marca['marca_logo_alt'] ?? ''); ?>" style="max-height:40px;max-width:120px">
        <?php endif; ?>
        <div>
            <strong style="color:<?php echo esc_attr($marca['marca_color'] ?? 'inherit'); ?>"><?php echo esc_html($marca['marca_titulo'] ?? ''); ?><sup><?php echo esc_html($marca['marca_registro'] ?? ''); ?></sup></strong><br>
            <small>
                <?php echo count($marca['bombas'] ?? []); ?> bomba(s)
                <?php echo esc_html(implode(', ', array_column($marca['bombas'] ?? [], 'bomba_titulo'))); ?>
            </small>
        </div>
    </div>
<?php endforeach; ?>

<?php
/* ------------------------------------------------------------------
 * 8. /marcas/{slug} — ficha de marca: elegir un logo y una portada por su tipo
 * ------------------------------------------------------------------ */
$slug_marca  = $marcas[0]['slug'] ?? '';
$ficha_marca = $slug_marca ? dbe_catalogo($con_idioma('marcas/' . $slug_marca)) : null;

// Devuelve la fila {imagen, imagen_alt, tipo} del primer elemento con ese tipo, o la primera de la lista si ninguno lo tiene.
$imagen_por_tipo = function ($filas, $tipo) {
    foreach ($filas as $fila) {
        if (($fila['tipo'] ?? null) === $tipo) return $fila;
    }
    return $filas[0] ?? null;
};
?>
<h2>8. Ficha de marca</h2>
<?php if (!$ficha_marca) : ?>
    <p>No hay marca para mostrar.</p>
<?php else :
    $logo    = $imagen_por_tipo($ficha_marca['marca_logos'] ?? [], 'principal-color');
    $portada = $imagen_por_tipo($ficha_marca['marca_portadas'] ?? [], 'banner-principal');
    ?>
    <?php if ($portada) : ?>
        <img src="<?php echo esc_url($portada['imagen']); ?>" alt="<?php echo esc_attr($portada['imagen_alt'] ?? ''); ?>" style="width:100%;max-height:220px;object-fit:cover">
    <?php endif; ?>
    <?php if ($logo) : ?>
        <img src="<?php echo esc_url($logo['imagen']); ?>" alt="<?php echo esc_attr($logo['imagen_alt'] ?? ''); ?>" style="max-height:60px">
    <?php endif; ?>
    <h3><?php echo esc_html($ficha_marca['marca_titulo'] ?? ''); ?><sup><?php echo esc_html($ficha_marca['marca_registro'] ?? ''); ?></sup></h3>
    <div><?php echo wp_kses_post($ficha_marca['marca_descripcion_larga'] ?? ''); ?></div>
    <?php if (!empty($ficha_marca['marca_enlace_fabricante'])) : ?>
        <p><a href="<?php echo esc_url($ficha_marca['marca_enlace_fabricante']); ?>" target="_blank" rel="noopener">Sitio del fabricante</a></p>
    <?php endif; ?>
    <p>Bombas: <?php echo esc_html(implode(', ', array_column($ficha_marca['bombas'] ?? [], 'bomba_titulo'))); ?></p>
    <p>Kits: <?php echo esc_html(implode(', ', array_column($ficha_marca['kits'] ?? [], 'kit_codigo'))); ?></p>
<?php endif; ?>

<?php
/* ------------------------------------------------------------------
 * 9. ?tecnologia= — bombas de una tecnología (se toma la primera de /categorias)
 * ------------------------------------------------------------------ */
$tecnologia         = $categorias['marca_tecnologia'][0] ?? null;
$bombas_tecnologia  = $tecnologia ? (dbe_catalogo($con_idioma('bombas?tecnologia=' . rawurlencode($tecnologia['slug_base']))) ?? []) : [];
?>
<h2>9. Bombas por tecnología</h2>
<?php if (!$tecnologia) : ?>
    <p>No hay tecnologías cargadas.</p>
<?php else : ?>
    <p>
        <strong><?php echo esc_html($tecnologia['titulo'] ?? ''); ?></strong>:
        <?php echo esc_html(implode(', ', array_column($bombas_tecnologia, 'bomba_titulo'))) ?: 'sin bombas'; ?>
    </p>
<?php endif; ?>

<?php
/* ------------------------------------------------------------------
 * 10. /tecnologias/{slug} — ficha de tecnología con sus marcas (se toma la primera de /categorias)
 * Devuelve null si la tecnología no existe.
 * ------------------------------------------------------------------ */
$slug_tecnologia  = $categorias['marca_tecnologia'][0]['slug_base'] ?? '';
$ficha_tecnologia = $slug_tecnologia ? dbe_catalogo($con_idioma('tecnologias/' . $slug_tecnologia)) : null;
?>
<h2>10. Ficha de tecnología</h2>
<?php if (!$ficha_tecnologia) : ?>
    <p>No hay tecnología para mostrar.</p>
<?php else : ?>
    <h3><?php echo esc_html($ficha_tecnologia['titulo'] ?? ''); ?></h3>
    <p><?php echo wp_kses_post($ficha_tecnologia['descripcion'] ?? ''); ?></p>
    <ul>
        <?php foreach ($ficha_tecnologia['marcas'] ?? [] as $marca) : ?>
            <li>
                <?php if (!empty($marca['logo'])) : ?>
                    <img src="<?php echo esc_url($marca['logo']); ?>" alt="<?php echo esc_attr($marca['logo_alt'] ?? ''); ?>" style="max-height:30px;max-width:100px;vertical-align:middle">
                <?php endif; ?>
                <a href="<?php echo esc_url(add_query_arg('marca', $marca['slug'])); ?>"><?php echo esc_html($marca['titulo'] ?? ''); ?><sup><?php echo esc_html($marca['registro'] ?? ''); ?></sup></a><br>
                <?php echo wp_kses_post($marca['descripcion'] ?? ''); ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if (empty($ficha_tecnologia['marcas'])) : ?><p>Sin marcas con esta tecnología.</p><?php endif; ?>
<?php endif; ?>

<?php
/* ------------------------------------------------------------------
 * 11. /cambios — qué cambió en los últimos 7 días
 * ------------------------------------------------------------------ */
$desde   = gmdate('Y-m-d\TH:i:s\Z', time() - 7 * DAY_IN_SECONDS);
$cambios = dbe_catalogo('cambios?desde=' . rawurlencode($desde)) ?? [];
?>
<h2>11. Cambios de los últimos 7 días</h2>
<ul>
    <?php foreach ($cambios as $cambio) : ?>
        <li><?php echo esc_html(($cambio['updated_at'] ?? '') . ' · ' . ($cambio['tipo'] ?? '') . ' ' . ($cambio['slug'] ?? '') . ' · ' . ($cambio['accion'] ?? '')); ?></li>
    <?php endforeach; ?>
</ul>
<?php if (!$cambios) : ?><p>Sin cambios.</p><?php endif; ?>

<?php endif; ?>
</main>
<?php get_footer();

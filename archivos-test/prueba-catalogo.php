<?php
/**
 * PÁGINA DE PRUEBA para sitios PHP nativos (ej. test.indnova.cl): muestra TODOS los campos que
 * entrega la API, con selector de idioma, para comprobar los idiomas permitidos por la ficha del
 * sitio (CPT Sitio). Es el equivalente de page-prueba-catalogo.php (que es para WordPress).
 *
 * REQUISITOS DE FUNCIONAMIENTO
 * ------------------------------------------------------------------
 * 1. catalogo-cliente.php (dbe-catalogo-cliente/dbe-catalogo-cliente.php, v3.0.3) copiado en
 *    ./catalogo/catalogo-cliente.php respecto a este archivo (o ajustar el require).
 * 2. ./catalogo/catalogo-config.php con la URL y la clave API de la ficha de este sitio
 *    en el catálogo (hay una plantilla en la carpeta "catalogo" junto a este archivo).
 *    Es obligatorio para que el webhook valide la firma. Alternativa solo para lectura:
 *    definir DBE_CATALOGO_URL y DBE_CATALOGO_KEY antes del require.
 * 3. La ficha del sitio en el catálogo debe estar PUBLICADA y tener reglas que
 *    dejen ver al menos una bomba.
 * 4. PHP 7.4+ con la extensión curl activa, y salida HTTPS a dev.epumparts.cl
 *    (certificado SSL válido).
 * 5. Permiso de escritura en la carpeta ./catalogo/cache-catalogo/ (se crea sola).
 * 6. Catálogo servidor con dbe-catalogo-api v2.0.0 o superior.
 * 7. (Opcional) Webhook: la URL pública de catalogo-cliente.php (ej.
 *    https://SITIO/catalogo/catalogo-cliente.php) en el campo "Webhook" de la ficha.
 *    No funciona en localhost.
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
 * - Si ves datos viejos o campos vacíos: usa «Vaciar caché local» (borra cache-catalogo/).
 *
 * Es solo para pruebas: borrar después.
 */

require __DIR__ . '/catalogo/catalogo-cliente.php';

// Parámetros de la página: idioma pedido ('' = sin parámetro) y contenido elegido.
$idi   = isset($_GET['idioma']) && in_array($_GET['idioma'], ['es', 'en'], true) ? $_GET['idioma'] : '';
$sel_b = isset($_GET['bomba']) ? preg_replace('/[^a-z0-9_\-]/', '', strtolower($_GET['bomba'])) : '';
$sel_k = isset($_GET['kit'])   ? preg_replace('/[^a-zA-Z0-9_\-\.]/', '', $_GET['kit']) : '';
$sel_m = isset($_GET['marca']) ? preg_replace('/[^a-z0-9_\-]/', '', strtolower($_GET['marca'])) : '';

// «Vaciar caché local»: borra la copia local y vuelve a la página sin el parámetro.
if (isset($_GET['vaciar'])) {
    dbe_catalogo_limpiar_cache();
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
    exit;
}

// Escapa un texto para mostrarlo en HTML.
$h = function ($t) { return htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8'); };
// Pide una ruta al catálogo agregando el idioma elegido (o el que se indique en $forzar).
$pedir = function ($ruta, $forzar = null) use ($idi) {
    $i = $forzar === null ? $idi : $forzar;
    if ($i !== '') $ruta .= (strpos($ruta, '?') === false ? '?' : '&') . 'idioma=' . $i;
    return dbe_catalogo($ruta);
};
// Enlace de la página conservando los parámetros actuales (se cambian con $cambios).
$url = function (array $cambios) use ($idi, $sel_b, $sel_k, $sel_m, $h) {
    $p = array_filter(array_merge(['idioma' => $idi, 'bomba' => $sel_b, 'kit' => $sel_k, 'marca' => $sel_m], $cambios), 'strlen');
    return $h(strtok($_SERVER['REQUEST_URI'], '?') . ($p ? '?' . http_build_query($p) : ''));
};
// Muestra el texto alternativo $clave de una imagen (v2.38.0+): su valor, null o un aviso si la respuesta no trae el campo.
$alt = function ($d, $clave) use ($h) {
    if (!is_array($d) || !array_key_exists($clave, $d)) return '<small><em>sin «' . $h($clave) . '» (catálogo anterior a v2.38.0)</em></small>';
    return '<small>' . $h($clave) . ': ' . ($d[$clave] === null ? '<em>null</em>' : '«' . $h($d[$clave]) . '»') . '</small>';
};
// Muestra cualquier dato como JSON legible.
$json = function ($d) use ($h) {
    return '<pre style="max-height:420px;overflow:auto;background:#eee;padding:.6rem;font-size:12px">'
        . $h(json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
};

$estado = $pedir('estado');
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Prueba del catálogo</title>
</head>
<body style="font-family:sans-serif">
<main style="max-width:1200px;margin:2rem auto;padding:0 1rem">
<?php if ($estado === null) : ?>
    <p><strong>Sin respuesta del catálogo.</strong> Revisa ./catalogo/catalogo-config.php (url y key), la extensión curl y que la ficha del sitio esté publicada.</p>
<?php else : ?>

    <h1>Prueba del catálogo</h1>

    <p>
        <strong>Idioma pedido:</strong>
        <?php foreach (['' => 'Sin parámetro', 'es' => 'es', 'en' => 'en'] as $v => $t) : ?>
            <a href="<?php echo $url(['idioma' => $v]); ?>"
               style="display:inline-block;padding:.2rem .7rem;margin-right:.3rem;border:1px solid #888;text-decoration:none;<?php echo $v === $idi ? 'background:#222;color:#fff' : 'color:#222'; ?>"><?php echo $h($t); ?></a>
        <?php endforeach; ?>
        &nbsp;|&nbsp; <a href="?vaciar=1">Vaciar caché local</a>
    </p>

    <h2>Estado (/estado)</h2>
    <p>
        Idiomas del sitio → defecto: <strong><?php echo $h($estado['idiomas']['defecto'] ?? '—'); ?></strong>,
        permitidos: <strong><?php echo $h(implode(', ', (array) ($estado['idiomas']['permitidos'] ?? []))); ?></strong>,
        aplicado ahora: <strong><?php echo $h($estado['idiomas']['actual'] ?? '—'); ?></strong>
        <?php if (!isset($estado['idiomas'])) : ?>(<em>/estado no trae «idiomas»: el catálogo no es v1.2.0 o superior, o es una copia vieja de la caché local</em>)<?php endif; ?>
        · versión del catálogo: <strong><?php echo $h($estado['version'] ?? '—'); ?></strong>
    </p>
    <?php echo $json($estado); ?>

    <h2>Categorías (/categorias)</h2>
    <?php echo $json($pedir('categorias')); ?>

    <?php /* ---------------------------- BOMBAS ---------------------------- */
    $bombas = (array) $pedir('bombas');
    if (!$sel_b && $bombas) $sel_b = $bombas[0]['slug'];
    ?>
    <h2>Bombas (/bombas) — <?php echo count($bombas); ?></h2>
    <p>
        <?php foreach ($bombas as $b) : ?>
            <a href="<?php echo $url(['bomba' => $b['slug']]); ?>" style="margin-right:.6rem;<?php echo $b['slug'] === $sel_b ? 'font-weight:bold' : ''; ?>"><?php echo $h($b['bomba_titulo']); ?></a>
        <?php endforeach; ?>
    </p>
    <?php echo $json($bombas); ?>

    <?php if ($sel_b) : ?>
        <h3>Ficha de bomba (/bombas/<?php echo $h($sel_b); ?>)</h3>
        <?php echo $json($pedir('bombas/' . $sel_b)); ?>

        <h3>Comparar idiomas — bomba <?php echo $h($sel_b); ?></h3>
        <table style="width:100%;border-collapse:collapse;font-size:13px" border="1" cellpadding="6">
            <tr><th>Sin parámetro</th><th>?idioma=es</th><th>?idioma=en</th></tr>
            <tr style="vertical-align:top">
            <?php foreach (['', 'es', 'en'] as $i) : $f = (array) $pedir('bombas/' . $sel_b, $i); ?>
                <td>
                    <p><strong>idioma aplicado: <?php echo $h($f['idioma'] ?? '—'); ?></strong></p>
                    <p>Título corto: <?php echo $h($f['bomba_titulo_corto'] ?? ''); ?><br>
                       Título largo: <?php echo $h($f['bomba_titulo_largo'] ?? ''); ?></p>
                    <p>Categoría: <?php echo $h(implode(', ', array_column((array) ($f['bomba_categoria'] ?? []), 'titulo'))); ?></p>
                    <p>Foto: <?php echo $alt($f, 'bomba_foto_alt'); ?></p>
                    <p>Galería:</p>
                    <ul><?php foreach ((array) ($f['bomba_galeria'] ?? []) as $g) : ?>
                        <li><?php echo str_replace('&lt;br&gt;', '<br>', $h(($g['titulo'] ?? '') . ' — ' . ($g['descripcion'] ?? ''))); ?><br><?php echo $alt($g, 'imagen_alt'); ?></li>
                    <?php endforeach; ?></ul>
                    <p>Especificaciones:</p>
                    <ul><?php foreach ((array) ($f['bomba_grupos'] ?? []) as $e) : ?>
                        <li><strong><?php echo $h($e['variante'] ?? ''); ?></strong> (<?php echo $h($e['tipo']); ?>)
                            <ul><?php foreach ((array) $e['items'] as $it) : ?><li><?php echo $h(($it['etiqueta'] ?? '') . ': ' . ($it['valor'] ?? '')) . ($it['destacado'] ? ' ★' : ''); ?></li><?php endforeach; ?></ul>
                            <?php if (!empty($e['nota'])) echo '<em>' . str_replace('&lt;br&gt;', '<br>', $h($e['nota'])) . '</em>'; ?></li>
                    <?php endforeach; ?></ul>
                    <p>Secciones:</p>
                    <ul><?php foreach ((array) ($f['bomba_secciones'] ?? []) as $s) : ?>
                        <li><strong><?php echo $h($s['titulo'] ?? ''); ?></strong>
                            <ul><?php foreach ((array) $s['imagenes'] as $im) : ?><li><?php echo str_replace('&lt;br&gt;', '<br>', $h(($im['titulo'] ?? '') . ' — ' . ($im['descripcion'] ?? ''))); ?><br><?php echo $alt($im, 'foto_alt'); ?></li><?php endforeach; ?></ul></li>
                    <?php endforeach; ?></ul>
                    <p>Documentos:</p>
                    <ul><?php foreach ((array) ($f['bomba_documentos'] ?? []) as $d) : ?>
                        <li><a href="<?php echo $h($d['archivo']); ?>" target="_blank" rel="noopener"><?php echo $h($d['titulo'] ?: $d['archivo']); ?></a><br><?php echo $alt($d, 'imagen_alt'); ?></li>
                    <?php endforeach; ?></ul>
                </td>
            <?php endforeach; ?>
            </tr>
        </table>
    <?php endif; ?>

    <?php /* ----------------------------- KITS ----------------------------- */
    $kits = (array) $pedir('kits');
    if (!$sel_k && $kits) $sel_k = $kits[0]['slug'];
    ?>
    <h2>Kits (/kits) — <?php echo count($kits); ?></h2>
    <p>
        <?php foreach ($kits as $k) : ?>
            <a href="<?php echo $url(['kit' => $k['slug']]); ?>" style="margin-right:.6rem;<?php echo $k['slug'] === $sel_k ? 'font-weight:bold' : ''; ?>"><?php echo $h($k['kit_codigo']); ?></a>
        <?php endforeach; ?>
    </p>
    <?php echo $json($kits); ?>
    <?php if ($sel_k) : ?>
        <h3>Ficha de kit (/kits/<?php echo $h($sel_k); ?>)</h3>
        <?php echo $json($pedir('kits/' . $sel_k)); ?>
    <?php endif; ?>

    <?php /* ---------------------------- MARCAS ---------------------------- */
    $marcas = (array) $pedir('marcas');
    if (!$sel_m && $marcas) $sel_m = $marcas[0]['slug'];
    ?>
    <h2>Marcas (/marcas) — <?php echo count($marcas); ?></h2>
    <p>
        <?php foreach ($marcas as $m) : ?>
            <a href="<?php echo $url(['marca' => $m['slug']]); ?>" style="margin-right:.6rem;<?php echo $m['slug'] === $sel_m ? 'font-weight:bold' : ''; ?>"><?php echo $h($m['marca_titulo']); ?></a>
        <?php endforeach; ?>
    </p>
    <?php echo $json($marcas); ?>
    <?php if ($sel_m) : ?>
        <h3>Ficha de marca (/marcas/<?php echo $h($sel_m); ?>)</h3>
        <?php echo $json($pedir('marcas/' . $sel_m)); ?>
    <?php endif; ?>

<?php endif; ?>
</main>
</body>
</html>

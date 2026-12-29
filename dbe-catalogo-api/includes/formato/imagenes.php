<?php
// Imágenes y archivos: URL con ?v= de la fecha del archivo y texto alternativo por idioma.
if (!defined('ABSPATH')) exit;

// URL de un campo de imagen o archivo (acepta URL, array de ACF o ID de adjunto), con ?v= de la fecha del archivo.
function dbe_cat_url_archivo($valor) {
    if (is_array($valor))                    $url = (string) ($valor['url'] ?? '');
    elseif (is_numeric($valor) && $valor)    $url = (string) wp_get_attachment_url((int) $valor);
    else                                     $url = (string) $valor;
    return dbe_cat_url_con_version($url);
}

// Agrega ?v=<fecha de modificación del archivo, dmYHis en la zona horaria del sitio> a una URL de wp-content/uploads,
// para que el navegador o un CDN no muestren la copia vieja de un archivo reemplazado (ej. ?v=02122026153045).
// Si la URL no es de uploads o el archivo no existe en el disco, se devuelve tal cual.
function dbe_cat_url_con_version($url) {
    static $subidas = null;
    if ($url === '') return '';
    if ($subidas === null) $subidas = wp_upload_dir(null, false);
    // Se compara sin el protocolo (http/https) para no fallar si la URL guardada usa el otro.
    $base     = preg_replace('#^https?:#i', '', untrailingslashit((string) $subidas['baseurl']));
    $sin_prot = preg_replace('#^https?:#i', '', strtok($url, '?#'));
    if ($base === '' || strpos($sin_prot, $base . '/') !== 0) return $url;
    $relativo = rawurldecode(substr($sin_prot, strlen($base)));
    if (strpos($relativo, '..') !== false) return $url;   // nunca salir de la carpeta de uploads
    $archivo = untrailingslashit((string) $subidas['basedir']) . $relativo;
    $fecha   = is_file($archivo) ? filemtime($archivo) : false;
    if (!$fecha) return $url;
    return $url . (strpos($url, '?') === false ? '?' : '&') . 'v=' . wp_date('dmYHis', $fecha);
}

// ID del adjunto de un campo de imagen (acepta URL, array de ACF o ID); 0 si no es de la Biblioteca de medios.
// Los campos devuelven la URL, así que se busca el adjunto por ella (una vez por URL en cada petición).
function dbe_cat_adjunto_id($valor) {
    static $por_url = [];
    if (is_array($valor))   return (int) ($valor['ID'] ?? ($valor['id'] ?? 0));
    if (is_numeric($valor)) return (int) $valor;
    $url = preg_replace('/[?#].*$/', '', trim((string) $valor));
    if ($url === '') return 0;
    if (!isset($por_url[$url])) $por_url[$url] = (int) attachment_url_to_postid($url);
    return $por_url[$url];
}

// Texto alternativo de una imagen en el idioma de la petición: el español es el «Texto alternativo» nativo de
// WordPress (_wp_attachment_image_alt) y los demás idiomas, el campo ACF imagen_alt_{idioma} del adjunto
// (grupo «Opciones imagenes»), con respaldo al español. null si no hay texto o la imagen no es un adjunto.
function dbe_cat_imagen_alt($valor) {
    $adjunto_id = dbe_cat_adjunto_id($valor);
    if (!$adjunto_id) return null;
    $idioma = dbe_cat_idioma();
    $alt    = $idioma !== DBE_CAT_IDIOMA_BASE ? get_field(DBE_CAT_CAMPO_ALT . '_' . $idioma, $adjunto_id) : '';
    if (dbe_cat_vacio($alt)) $alt = get_post_meta($adjunto_id, '_wp_attachment_image_alt', true);
    return dbe_cat_texto($alt);
}

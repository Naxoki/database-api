<?php
// Núcleo REST: registro de rutas con clave, idioma y caché, y paginación de listados.
if (!defined('ABSPATH')) exit;

// Paginación opcional de un listado (/bombas, /kits): ?por_pagina=12&pagina=2.
// Sin ?por_pagina= devuelve la lista completa, como siempre. Con él, devuelve
// {paginacion: {total_items, total_paginas, pagina, por_pagina, anterior, siguiente}, items}
// y arma los resúmenes solo de los IDs de la página pedida.
// anterior / siguiente: número de página o null si no hay. Una página fuera de rango trae items: [],
// los totales reales, y anterior apunta a la última página real (para poder volver).
function dbe_cat_paginar(WP_REST_Request $req, array $ids, callable $armar) {
    $ids = array_values($ids);
    $por_pagina_pedida = $req->get_param('por_pagina');
    if ($por_pagina_pedida === null || $por_pagina_pedida === '') return array_map($armar, $ids);
    $por_pagina = min(DBE_CAT_POR_PAGINA_MAX, max(1, (int) $por_pagina_pedida));
    $pagina     = max(1, (int) $req->get_param('pagina'));
    $total      = count($ids);
    $paginas    = max(1, (int) ceil($total / $por_pagina));
    return [
        'paginacion' => [
            'total_items'   => $total,
            'total_paginas' => $paginas,
            'pagina'        => $pagina,
            'por_pagina'    => $por_pagina,
            'anterior'      => $pagina > 1 ? min($pagina - 1, $paginas) : null,
            'siguiente'     => $pagina < $paginas ? $pagina + 1 : null,
        ],
        'items'      => array_map($armar, array_slice($ids, ($pagina - 1) * $por_pagina, $por_pagina)),
    ];
}

// Registra una ruta GET protegida por clave, con caché opcional y cabecera Cache-Control.
function dbe_cat_ruta($ruta, callable $fn, $cachear = true) {
    register_rest_route(DBE_CAT_NS, $ruta, [
        'methods'             => 'GET',
        'permission_callback' => 'dbe_cat_permiso',
        'callback'            => function (WP_REST_Request $req) use ($ruta, $fn, $cachear) {
            // Resuelve el idioma de la petición (?idioma= o el del sitio) antes de armar la respuesta.
            $idioma = dbe_cat_idioma(dbe_cat_resolver_idioma(dbe_cat_sitio(), $req->get_param('idioma')));
            // La clave de caché incluye la ruta, el idioma ya resuelto y los demás parámetros (sin ?key= ni ?idioma=).
            $parametros = $req->get_query_params();
            unset($parametros['key'], $parametros['idioma']);
            ksort($parametros);
            $clave = $ruta . '|' . $idioma . '|' . wp_json_encode($req->get_url_params()) . wp_json_encode($parametros);
            // Un error fatal al armar la respuesta se devuelve como JSON (500) con el detalle, en vez de la página de error de WordPress.
            try {
                $data = $cachear ? dbe_cat_cache($clave, fn() => $fn($req)) : $fn($req);
            } catch (Throwable $error) {
                error_log('[dbe-catalogo] ' . $ruta . ': ' . $error->getMessage() . ' en ' . $error->getFile() . ':' . $error->getLine());
                return new WP_Error('error_interno', get_class($error) . ': ' . $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')', ['status' => 500]);
            }
            if (is_wp_error($data)) return $data;
            $res = rest_ensure_response($data);
            $res->header('Cache-Control', 'private, max-age=300');
            $res->header('Content-Language', $idioma);
            return $res;
        },
    ]);
}

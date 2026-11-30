<?php
/**
 * Configuración del cliente en un sitio PHP nativo (plantilla).
 *
 * REQUISITOS
 * - Va junto a catalogo-cliente.php: <sitio>/catalogo/catalogo-config.php
 * - Reemplazar 'key' por la Clave API de la ficha de ESTE sitio en el catálogo.
 * - No subir este archivo con la clave real al repositorio ni compartirlo.
 * - Es necesario para el webhook: el catálogo llama directo a catalogo-cliente.php y solo
 *   desde aquí puede leer la clave con la que valida la firma.
 */
return [
    'url' => 'https://dev.epumparts.cl/wp-json/dbe-catalogo/v1/',   // opcional: es el valor por defecto
    'key' => 'cH2JNTCTcPP8StW2HC6riRMmfTvjC1fP',
];

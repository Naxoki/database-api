<?php
// Claves y nombres de campos ACF que usa el código (las claves field_… no cambian aunque se renombre el campo).
if (!defined('ABSPATH')) exit;

// Campo ACF del texto alternativo de las imágenes (grupo «Opciones imagenes»): imagen_alt_{idioma}, salvo el español (nativo).
define('DBE_CAT_CAMPO_ALT', 'imagen_alt');
define('DBE_CAT_CAMPO_CODIGO_EXTRA', 'field_6b09d0e442371');   // clave ACF de sitio_codigo_extra
define('DBE_CAT_CAMPO_MARCAS', 'field_sitio_marcas');                   // clave ACF de sitio_marcas («Incluir marcas»)
define('DBE_CAT_CAMPO_MARCAS_EXTERNAS', 'field_6b1c5a5c7ff7a');         // clave ACF de sitio_marcas_externas

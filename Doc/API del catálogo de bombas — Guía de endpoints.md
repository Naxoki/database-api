# API del catálogo de bombas — Guía de endpoints

La API entrega el catálogo central de bombas, marcas y kits a cada sitio cliente, en JSON y solo lectura, autenticada con la Clave API del sitio. Esta guía describe cada endpoint de dbe-catalogo-api v2.30.1 para quien implemente un sitio consumidor.

## Inicio rápido

Toda llamada es un `GET` a la URL base más la ruta, con la Clave API del sitio en un header. La clave la entrega quien administra el catálogo (ficha del sitio, campo *Clave API*).

| Dato | Valor |
| --- | --- |
| URL base (desarrollo) | `https://dev.epumparts.cl/wp-json/dbe-catalogo/v1/` |
| Método | `GET` (todas las rutas son de solo lectura) |
| Autenticación | Header `X-DBE-Catalogo-Key: <Clave API del sitio>` |
| Formato | JSON, UTF-8 |
| Idioma | `?idioma=es` o `?idioma=en` en cualquier ruta (opcional) |

Prueba con curl:

```bash
curl -H "X-DBE-Catalogo-Key: TU_CLAVE" \
  "https://dev.epumparts.cl/wp-json/dbe-catalogo/v1/estado"
```

Si responde con el nombre del sitio y sus `totales`, la clave funciona.

**Desde un sitio con el cliente oficial** (`dbe-catalogo-cliente.php`) no se arma la petición a mano: la función `dbe_catalogo($ruta)` agrega la clave, la caché y una copia de respaldo si la API no responde. Funciona igual en WordPress y en PHP nativo.

```php
$estado = dbe_catalogo('estado');
$bombas = dbe_catalogo('bombas?categoria=metalicas&idioma=en');
$ficha  = dbe_catalogo('bombas/f05m');
```

- **WordPress:** instalar `dbe-catalogo-cliente.php` como plugin y configurar URL y clave en *Ajustes → Catálogo*~~ (o las constantes `DBE_CATALOGO_URL` y `DBE_CATALOGO_KEY` en `wp-config.php`)~~.
- **PHP nativo:** copiar el archivo como `<sitio>/catalogo/catalogo.php`, crear junto a él `catalogo-config.php` que devuelva `['url' => …, 'key' => …]` e incluirlo con `require_once` desde `functions.php`.

**La API se llama siempre desde el servidor, nunca desde JavaScript:** la clave quedaría a la vista de cualquier visitante.

## Reglas comunes a todas las rutas

**Idioma.** Cualquier ruta acepta `?idioma=es` o `?idioma=en`.

- Si falta, o el sitio no tiene permitido ese idioma, se usa el idioma por defecto del sitio, sin error.
- Si un texto no tiene traducción, se entrega en español.
- Los nombres de los campos no cambian con el idioma (no llevan sufijo `_es` ni `_en`).
- La respuesta trae el header `Content-Language`, y las fichas traen el campo `idioma` con el idioma aplicado.
- No se traducen modelos de bomba, códigos de kit, nombres de marca, imágenes ni enlaces.

**Forma fija.** Cada campo trae siempre la misma clave y el mismo tipo, haya datos o no:

| Si no hay datos | Se entrega |
| --- | --- |
| Lista | `[]` |
| Texto | `null`&#32; |
| Valor único opcional (imagen, botón, color, enlace) | `null` |
| Contador | `0` |

**Texto alternativo de las imágenes.** Cada imagen trae al lado una clave con su nombre y el sufijo `_alt` (`bomba_foto` → `bomba_foto_alt`, `imagen` → `imagen_alt`, `foto` → `foto_alt`, `logo` → `logo_alt`), con el texto alternativo en el idioma pedido. El español es el «Texto alternativo» de la imagen en la Biblioteca de medios del catálogo y el inglés, su campo «Texto alternativo (EN)»; si falta el inglés, se entrega el español. Es `null` si la imagen no tiene texto alternativo o no hay imagen. Desde v2.38.0.

```php
<img src="<?php echo esc_url($bomba['bomba_foto']); ?>" alt="<?php echo esc_attr($bomba['bomba_foto_alt'] ?? ''); ?>">
```

Al imprimir textos, protégelos con `?? ''`: en PHP 8.1+ pasar `null` a `esc_html()`, `strlen()` o `trim()` genera avisos.

```php
echo esc_html($bomba['bomba_titulo_corto'] ?? '');
```

**Visibilidad por sitio.** Cada sitio ve solo lo que permiten las reglas de su ficha; las reglas mandan siempre. Una lista vacía en una regla significa "todas", salvo en la de marcas: sin marcas elegidas, el sitio no ve ninguna marca ni bomba.

- **Bombas:** las que cumplen las tres reglas a la vez: su marca y su categoría están permitidas y, si la ficha tiene bombas incluidas, es una de ellas.
- **Marcas:** solo las publicadas que se eligieron en la regla de marcas, tengan o no bombas. Si no hay ninguna elegida, no sale ninguna (ni sus bombas).
- **Kits:** todos los publicados, tengan o no bombas.
- Las bombas que aparecen dentro de una marca o un kit son siempre solo las visibles para el sitio.
- Lo que el sitio no ve responde 404 en su ficha y no aparece en ningún listado.

**Saltos de línea y escapado.** Las descripciones y notas traen `<br>` donde hay un salto de línea; nunca `\r` ni `\n`. `kit_detalles`, `marca_descripcion_larga`, `bomba_descripcion` y `bomba_descripcion_larga` traen HTML del editor visual (con `<p>`, listas…): imprímelos dentro de un `<div>`, no de un `<p>`. Solo `sitio_codigo_extra` conserva sus saltos. La API no escapa los textos: hazlo al imprimirlos.

```php
// WordPress: permite <br> y el HTML básico de una entrada; bloquea <script>
echo wp_kses_post($foto['descripcion'] ?? '');

// PHP nativo
echo str_replace('&lt;br&gt;', '<br>', htmlspecialchars($foto['descripcion'] ?? '', ENT_QUOTES, 'UTF-8'));

// En un atributo (alt, meta descripción): el <br> pasa a ser un espacio
echo esc_attr(str_replace('<br>', ' ', $foto['descripcion'] ?? ''));

// HTML del editor visual (WordPress)
echo wp_kses_post($kit['kit_detalles'] ?? '');
```

**URL de imágenes y archivos.** Las URL de archivos subidos llevan `?v=<número>`, por ejemplo `…/2026/11/logo-1.png?v=30112026100000`. El número es la fecha de modificación del archivo (día, mes, año, hora, minuto y segundo) y cambia solo si cambia el archivo. Usa la URL completa tal cual llega, sin quitar el `?v=`.

**Identificadores.** Bombas, kits y marcas se piden por su `slug` (modelo de bomba, código de kit, nombre de marca). Las categorías traen `slug` (en el idioma pedido) y `slug_base` (fijo): usa `slug_base` para identificarlas y `slug` para mostrar o armar URL.

**Caché.** La API guarda en caché sus respuestas y la renueva sola cuando cambia cualquier dato del catálogo. El sitio puede cachear también: los avisos (webhooks) le dicen cuándo limpiar.

### Paginación (`/bombas` y `/kits`)

Sin `por_pagina`, `/bombas` y `/kits` devuelven la lista completa, como siempre. Con `por_pagina`, devuelven un objeto con los datos para armar el paginador en `paginacion` y la página en `items`. Se combina con los filtros: `total_items` cuenta solo lo que cumple los filtros.

Ejemplo: `/kits?categoria=humedos&por_pagina=20&pagina=2`

```json
{
  "paginacion": {
    "total_items": 45,
    "total_paginas": 3,
    "pagina": 2,
    "por_pagina": 20,
    "anterior": 1,
    "siguiente": 3
  },
  "items": [ { "id": 77, "slug": "476-194-351", "kit_codigo": "476-194-351" } ]
}
```

| Campo | Tipo | Contenido |
| --- | --- | --- |
| `items` | lista | Elementos de la página, con la misma forma que en la lista completa; `[]` si la página no existe |
| `paginacion` | objeto | Datos del paginador (campos siguientes) |
| `paginacion.total_items` | número | Total de elementos que cumplen los filtros |
| `paginacion.total_paginas` | número | Cantidad de páginas (mínimo 1, aunque no haya elementos) |
| `paginacion.pagina` | número | Página entregada (la pedida; mínimo 1) |
| `paginacion.por_pagina` | número | Elementos por página aplicados (entre 1 y 100; un valor mayor se reduce a 100) |
| `paginacion.anterior` | número o `null` | Página anterior; `null` en la primera. Si la página pedida no existe, apunta a la última real |
| `paginacion.siguiente` | número o `null` | Página siguiente; `null` en la última |

En PHP: `$respuesta['items']` y `$respuesta['paginacion']['siguiente']`.

Cada página se guarda en caché por separado, en la API y en el cliente. Si la API no responde, el cliente solo tiene respaldo de las páginas que ya se pidieron antes.

## Resumen de endpoints

Los listados entregan un resumen de cada elemento; la ficha (`/{slug}`) entrega el detalle completo. Todas aceptan además `?idioma=`.

| Ruta | Parámetros | Devuelve | Caché |
| --- | --- | --- | --- |
| `/estado` | — | Diagnóstico del sitio: reglas, totales, idiomas | No |
| `/bombas` | `categoria`, `marca`, `tecnologia` | Lista de bombas (resumen) | Sí |
| `/bombas/{slug}` | — | Ficha completa de una bomba | Sí |
| `/kits` | `buscar`, `categoria`, `marca`, `tecnologia` | Lista de kits (resumen + sus bombas) | Sí |
| `/kits/{slug}` | — | Ficha completa de un kit | Sí |
| `/marcas` | `tecnologia` | Lista de marcas (resumen + sus bombas) | Sí |
| `/marcas/{slug}` | — | Ficha completa de una marca | Sí |
| `/tecnologias/{slug}` | — | Ficha de una tecnología con sus marcas | Sí |
| `/categorias` | — | Categorías de bomba y de kit, y tecnologías de marca | Sí |
| `/cambios` | `desde` (obligatorio) | Qué cambió desde una fecha | No |

Los filtros se combinan entre sí: deben cumplirse todos. Un filtro con un valor que no existe devuelve una lista vacía `[]`, no un error.

## GET /estado

Confirma que la clave funciona y muestra qué ve el sitio. No usa caché: úsalo para diagnosticar.

Ejemplo: `/estado?idioma=en`

```json
{
  "sitio": "Sitio ejemplo",
  "reglas": { "marcas_incluidas": ["Marca X"], "categorias": ["metalicas"], "bombas_incluidas": [], "marcas_externas": [] },
  "totales": { "bombas": 41, "kits": 104, "marcas": 9 },
  "idiomas": { "defecto": "es", "permitidos": ["es", "en"], "actual": "en" },
  "sitio_codigo_extra": null,
  "version": "2.12.0",
  "hora": "2026-11-30T15:04:05+00:00"
}
```

| Campo | Tipo | Contenido |
| --- | --- | --- |
| `sitio` | texto | Nombre de la ficha del sitio |
| `reglas.marcas_incluidas` | lista de textos | Nombres de las únicas marcas que ve el sitio; `[]` = ninguna (el sitio no ve marcas ni bombas) |
| `reglas.marcas_externas` | lista de textos | Nombres de las marcas externas del sitio (solo las que además ve); `[]` = ninguna |
| `reglas.categorias` | lista de textos | Slugs de las categorías permitidas; `[]` = todas |
| `reglas.bombas_incluidas` | lista de textos | Modelos de las únicas bombas que ve el sitio; `[]` = todas |
| `totales` | objeto | Cantidad de `bombas`, `kits` y `marcas` que ve el sitio |
| `idiomas` | objeto | `defecto`, `permitidos` y `actual` (el aplicado en esta petición) |
| `sitio_codigo_extra` | texto o `null` | Código propio del sitio para insertar en sus páginas (HTML, JavaScript, CSS). Sale tal cual se guardó, con sus saltos de línea y sin `<br>`: imprímelo sin escapar (`echo $estado['sitio_codigo_extra'] ?? '';`). El PHP que contenga no se ejecuta |
| `version` | texto | Versión de la API |
| `hora` | texto | Fecha y hora del servidor, ISO 8601 en UTC |

## GET /bombas

Lista de las bombas que el sitio ve, en el orden manual del catálogo (arrastrar y soltar) y, a igual orden, por modelo.

Ejemplo: `/bombas?categoria=metalicas&marca=fta-pump&idioma=en`

| Parámetro | Valor | Efecto |
| --- | --- | --- |
| `categoria` | Slug de categoría de bomba (`metalicas`, `no-metalicas`, `estilo-aro`, `fda-metalicas`) o su slug traducido | Solo las bombas de esa categoría |
| `marca` | Slug de la marca (ej. `fta-pump`) | Solo las bombas de esa marca |
| `tecnologia` | Slug de tecnología de marca (nativo o traducido) | Solo las bombas cuya marca tiene esa tecnología |
| `por_pagina` | Número (1 a 100) | Activa la paginación: la respuesta pasa a ser un objeto (ver «Paginación») |
| `pagina` | Número (desde 1; por defecto 1) | Página pedida; solo cuenta junto con `por_pagina` |

Cada elemento de la lista (**resumen de bomba**, la misma forma que aparece dentro de marcas y kits):

```json
{
  "id": 123,
  "slug": "f05m",
  "bomba_titulo": "F05M",
  "bomba_titulo_corto": "F05 Metálica",
  "bomba_titulo_largo": "Bomba de Diafragma F05 Metálica de ½” / 12.7 mm",
  "bomba_foto": "https://…/f05m.png?v=30112026100000",
  "bomba_foto_alt": "Bomba de diafragma F05 metálica",
  "bomba_marca": { "id": 45, "slug": "fta-pump", "marca_titulo": "FTA Pump", "marca_logo": "https://…/logo.png?v=…", "marca_logo_alt": "Logo FTA Pump", "marca_registro": "®", "marca_externa": false, "marca_enlace_fabricante": null },
  "bomba_categoria": [ { "slug": "metalicas", "slug_base": "metalicas", "titulo": "Metálicas" } ],
  "updated_at": "2026-11-30T12:00:00+00:00"
}
```

| Campo | Tipo | Contenido |
| --- | --- | --- |
| `id` | número | ID interno |
| `slug` | texto | Identificador para pedir la ficha |
| `bomba_titulo` | texto | Modelo (no se traduce) |
| `bomba_titulo_corto` / `bomba_titulo_largo` | texto o `null` | Títulos para mostrar |
| `bomba_foto` | URL o `null` | Primera imagen de la galería |
| `bomba_foto_alt` | texto o `null` | Texto alternativo de `bomba_foto` |
| `bomba_marca` | objeto o `null` | Resumen de marca: `id`, `slug`, `marca_titulo`, `marca_logo` (URL del primer logo o `null`), `marca_logo_alt`, `marca_registro`, `marca_externa`, `marca_enlace_fabricante` (ver `/marcas`) |
| `bomba_categoria` | lista | `[{slug, slug_base, titulo}]` |
| `updated_at` | texto | Última modificación, ISO 8601 |

## GET /bombas/{slug}

Ficha completa de una bomba. Ejemplo: `/bombas/f05m?idioma=en`. Responde 404 si no existe o el sitio no la ve.

Trae todos los campos del resumen más:

| Campo | Tipo | Contenido |
| --- | --- | --- |
| `idioma` | texto | Idioma aplicado |
| `bomba_descripcion` | HTML o `null` | Descripción (editor visual) |
| `bomba_descripcion_larga` | HTML o `null` | Descripción extendida (editor visual) |
| `bomba_nomenclatura` | texto o `null` | Nomenclatura del modelo (no se traduce) |
| `bomba_botones_extras` | lista | `[{titulo, enlace, id}]`: botones adicionales; solo los que tienen enlace |
| `bomba_galeria` | lista | `[{imagen, imagen_alt, titulo, descripcion}]`. La primera imagen es la foto principal |
| `bomba_grupos` | lista | `[{variante, tipo, items: [{etiqueta, valor, destacado}], nota}]`: grupos de especificaciones técnicas. `variante` es el título del grupo. `tipo` (siempre texto) es un identificador: `especificaciones`, `capacidades`, `construccion`, `dimensiones` o `adicional`, para agrupar o separar en pestañas. `destacado` (siempre booleano) marca los ítems que conviene resaltar |
| `bomba_secciones` | lista | `[{titulo, imagenes: [{foto, foto_alt, titulo, descripcion}]}]`: secciones de imágenes (curvas, despiece, dimensiones…). `foto` es una URL o `null` |
| `bomba_documentos` | lista | `[{titulo, imagen, imagen_alt, archivo}]`: descargables; `imagen` es la portada o `null`; solo los que tienen archivo |
| `bomba_kits` | lista | Resúmenes de kit (ver `/kits`, sin `kit_bombas`) |
| `bomba_equivalentes` | lista | `[{slug, bomba_titulo}]`: bombas equivalentes |

## GET /kits

Todos los kits publicados, tengan o no bombas, en el orden manual del catálogo y, a igual orden, por código. Cada uno trae sus bombas visibles.

Ejemplo: `/kits?buscar=476194&categoria=humedos`

| Parámetro | Valor | Efecto |
| --- | --- | --- |
| `buscar` | Texto | Busca solo por código, ignorando espacios, puntos, guiones y mayúsculas (`476194` encuentra `476-194-351`) |
| `categoria` | Slug de categoría de kit (`humedos`, `secos`, `partes`) o su slug traducido | Solo los kits de esa categoría |
| `marca` | Slug de la marca | Solo los kits que incluyen esa marca; vacío si el sitio no ve la marca |
| `tecnologia` | Slug de tecnología de marca (nativo o traducido) | Solo los kits con al menos una marca de esa tecnología |
| `por_pagina` | Número (1 a 100) | Activa la paginación: la respuesta pasa a ser un objeto (ver «Paginación») |
| `pagina` | Número (desde 1; por defecto 1) | Página pedida; solo cuenta junto con `por_pagina` |

Cada elemento:

| Campo | Tipo | Contenido |
| --- | --- | --- |
| `id` | número | ID interno |
| `slug` | texto | Identificador para pedir la ficha (puede llevar puntos) |
| `kit_codigo` | texto | Código del kit (no se traduce) |
| `kit_descripcion` | texto o `null` | Nombre descriptivo, ej. "Kit de reparación FDA Santopreno" |
| `kit_imagen` | URL o `null` | Imagen del kit |
| `kit_imagen_alt` | texto o `null` | Texto alternativo de `kit_imagen` |
| `kit_categoria` | lista | `[{slug, slug_base, titulo}]` |
| `updated_at` | texto | Última modificación, ISO 8601 |
| `kit_bombas` | lista | Resúmenes de las bombas del kit que el sitio ve; `[]` si no tiene |

El resumen de kit que aparece dentro de otras respuestas (ficha de bomba, ficha de marca) es el mismo pero **sin** `kit_bombas`.

## GET /kits/{slug}

Ficha completa de un kit. Ejemplo: `/kits/476-194-351`. Responde 404 si no existe.

Trae los campos del resumen (incluido `kit_bombas`) más:

| Campo | Tipo | Contenido |
| --- | --- | --- |
| `idioma` | texto | Idioma aplicado |
| `kit_detalles` | HTML o `null` | Contenido del kit |
| `kit_botones_extras` | lista | `[{titulo, enlace, id}]`: botones adicionales; solo los que tienen enlace (desde v2.36.0; reemplaza a `kit_boton`) |
| `kit_marcas` | lista | Resúmenes de las marcas del kit que el sitio ve: `{id, slug, marca_titulo, marca_logo, marca_logo_alt, marca_registro, marca_externa, marca_enlace_fabricante}` |

## GET /marcas

Todas las marcas que permite la regla del sitio, tengan o no bombas, en el orden manual del catálogo y, a igual orden, por nombre. Cada una trae sus bombas visibles.

Ejemplo: `/marcas?tecnologia=diafragma&idioma=en`

| Parámetro | Valor | Efecto |
| --- | --- | --- |
| `tecnologia` | Slug de tecnología de marca (nativo o traducido) | Solo las marcas con esa tecnología |

Cada elemento:

| Campo | Tipo | Contenido |
| --- | --- | --- |
| `id` | número | ID interno |
| `slug` | texto | Identificador para pedir la ficha |
| `marca_titulo` | texto | Nombre de la marca (no se traduce) |
| `marca_logo` | URL o `null` | Primer logo |
| `marca_logo_alt` | texto o `null` | Texto alternativo de `marca_logo` |
| `marca_registro` | texto o `null` | Símbolo de registro para mostrar junto al nombre: `®` (marca registrada) o `™` (trademark); `null` si no está registrada o no se eligió. No se traduce |
| `marca_externa` | booleano | `true` si el sitio la marcó como «marca externa»: no tiene productos en este sitio y debe abrir un enlace externo (por ejemplo `marca_enlace_fabricante`) en vez de su ficha. Siempre `false` o `true` |
| `marca_enlace_fabricante` | URL o `null` | Sitio del fabricante |
| `marca_portada` | URL o `null` | Primera portada |
| `marca_portada_alt` | texto o `null` | Texto alternativo de `marca_portada` |
| `marca_color` | texto o `null` | Color de la marca, `#rrggbb` |
| `marca_descripcion_corta` | texto o `null` | Descripción breve |
| `bomba_categoria` | lista | `[{slug, slug_base, titulo}]` |
| `marca_tecnologia` | lista | `[{slug, slug_base, titulo, descripcion}]`; `descripcion` es texto o `null` |
| `bombas` | lista | Resúmenes de las bombas de la marca que el sitio ve; `[]` si no tiene |

## GET /marcas/{slug}

Ficha completa de una marca. Ejemplo: `/marcas/fta-pump`. Responde 404 si no existe o el sitio no la ve.

**Ojo:** en la ficha, `marca_logo` es una **lista** de URL (todos los logos), mientras que en el resumen es una sola URL; lo mismo `marca_logo_alt`. Para elegir un logo concreto usa `marca_logos`, que trae el tipo y el texto alternativo de cada uno.

| Campo | Tipo | Contenido |
| --- | --- | --- |
| `id`, `slug`, `marca_titulo`, `marca_registro`, `marca_externa` |  | Igual que en el resumen |
| `idioma` | texto | Idioma aplicado |
| `marca_logo` | lista de URL | Todos los logos, en orden |
| `marca_logo_alt` | lista | Texto alternativo de cada logo (texto o `null`), en el mismo orden que `marca_logo` |
| `marca_logos` | lista | `[{imagen, imagen_alt, tipo}]`; `tipo`: `principal-color`, `principal-color-glow`, `principal-blanco`, `principal-negro`, y lo mismo con `secundario-` e `icono-`, o `null` |
| `marca_portada` | URL o `null` | Primera portada |
| `marca_portada_alt` | texto o `null` | Texto alternativo de `marca_portada` |
| `marca_portadas` | lista | `[{imagen, imagen_alt, tipo}]`; `tipo`: `bombas-sin-logo`, `bombas-con-logo`, `banner-principal`, `banner-secundario`, `foto-principal`, `foto-secundario`, o `null` |
| `marca_color` | texto o `null` | `#rrggbb` |
| `marca_descripcion_corta` | texto o `null` | Descripción breve |
| `marca_descripcion_larga` | HTML o `null` | Descripción completa |
| `marca_enlace_fabricante` | URL o `null` | Sitio del fabricante |
| `marca_relacion` | lista | `[{slug, titulo, logo, logo_alt, registro, descripcion, externa, enlace_fabricante}]`: marcas relacionadas que el sitio ve; `logo` es la URL del primer logo o `null` (`logo_alt`, su texto alternativo); `descripcion` es la descripción corta de la marca o `null` |
| `bomba_categoria` | lista | `[{slug, slug_base, titulo}]` |
| `marca_tecnologia` | lista | `[{slug, slug_base, titulo, descripcion}]`; `descripcion` es texto o `null` |
| `bombas` | lista | Resúmenes de las bombas de la marca que el sitio ve |
| `kits` | lista | Resúmenes de los kits de la marca (sin `kit_bombas`) |

Los logos y portadas vienen en el orden en que se cargaron; el sitio elige cuál usar según su `tipo`.

## GET /tecnologias/{slug}

Ficha de una tecnología con las marcas que la usan. Ejemplo: `/tecnologias/diafragma`. Acepta el slug nativo o el traducido. Responde 404 si la tecnología no existe.

```json
{
  "idioma": "es",
  "slug": "diafragma",
  "slug_base": "diafragma",
  "titulo": "Diafragma",
  "descripcion": "…",
  "marcas": [
    { "slug": "marca-x", "titulo": "Marca X", "logo": "https://…/logo.png?v=30112026100000", "registro": "™", "descripcion": "…", "externa": false, "enlace_fabricante": "https://…" },
    { "slug": "marca-y", "titulo": "Marca Y", "logo": null, "registro": null, "descripcion": null, "externa": true, "enlace_fabricante": null }
  ]
}
```

| Campo | Tipo | Contenido |
| --- | --- | --- |
| `idioma` | texto | Idioma aplicado |
| `slug` | texto | Slug en el idioma pedido (si no hay traducción, el nativo) |
| `slug_base` | texto | Slug nativo, fijo entre idiomas |
| `titulo` | texto | Nombre de la tecnología |
| `descripcion` | texto o `null` | Descripción |
| `marcas` | lista | `[{slug, titulo, logo, logo_alt, registro, descripcion, externa, enlace_fabricante}]`: marcas con esa tecnología que el sitio ve, en el orden de `/marcas`; `[]` si no hay. `logo` es la URL del primer logo o `null` (`logo_alt`, su texto alternativo); `descripcion` es la descripción corta de la marca o `null` |

Solo cuenta la tecnología exacta: no incluye las marcas asignadas únicamente a una tecnología hija. Para obtener la lista de tecnologías usa `/categorias`; para recibir las marcas con más datos, `/marcas?tecnologia=`.

## GET /categorias

Categorías de bomba, categorías de kit y tecnologías de marca, con sus textos en el idioma pedido. Sirve para armar menús y filtros. Ejemplo: `/categorias?idioma=en`

```json
{
  "idioma": "en",
  "bomba_categoria": [
    { "slug": "metalic", "slug_base": "metalicas", "titulo": "Metallic", "descripcion": "…", "descripcion_larga": null, "padre": null, "foto": null }
  ],
  "kit_categoria": [ { "slug": "wet", "slug_base": "humedos", "titulo": "Wet", "descripcion": null, "descripcion_larga": null, "padre": null } ],
  "marca_tecnologia": [ { "slug": "diaphragm", "slug_base": "diafragma", "titulo": "Diaphragm", "descripcion": null, "padre": null } ]
}
```

| Campo | Contenido | Dónde |
| --- | --- | --- |
| `slug` | Slug en el idioma pedido (si no hay traducción, el nativo) | Todas |
| `slug_base` | Slug nativo, fijo entre idiomas | Todas |
| `titulo`, `descripcion` | Textos en el idioma pedido; `null` si faltan | Todas |
| `descripcion_larga` | Texto o `null` | Solo categorías de bomba y de kit |
| `padre` | Slug de la categoría padre o `null` | Todas |
| `foto` | URL o `null` | Solo categorías de bomba |
| `foto_alt` | texto o `null` | Texto alternativo de `foto`; solo categorías de bomba |

El valor de `slug` o de `slug_base` es el que se pasa en `?categoria=` y `?tecnologia=`; la API acepta los dos.

## GET /cambios

Lista lo que cambió desde una fecha. Es el respaldo por si el sitio pierde un aviso (webhook): por ejemplo, al volver de una caída, pide `/cambios` desde la última vez que sincronizó. No usa caché.

Ejemplo: `/cambios?desde=2026-11-12T00:00:00Z`. El parámetro `desde` es obligatorio (fecha ISO 8601); sin él, o con una fecha inválida, responde 400.

```json
[
  { "tipo": "bomba", "id": 123, "slug": "f05m", "accion": "actualizado", "updated_at": "2026-11-30T12:00:00+00:00" },
  { "tipo": "kit", "id": 88, "slug": "476-194-351", "accion": "retirado", "updated_at": "2026-11-29T09:30:00+00:00" }
]
```

| Campo | Valores |
| --- | --- |
| `tipo` | `bomba`, `marca`, `kit` o `sitio` |
| `id`, `slug` | El contenido que cambió (`slug` es `null` cuando `tipo` es `sitio`) |
| `accion` | `actualizado`; `retirado` (despublicado, en papelera o borrado); `reglas` (cambió la ficha del propio sitio) |
| `updated_at` | Fecha del cambio, ISO 8601 |

La lista no viene filtrada por las reglas del sitio y no trae los datos del contenido: úsala para saber qué volver a pedir o qué limpiar de la caché.

## Avisos (webhooks)

Cuando cambia algo en el catálogo, la API avisa al sitio con un `POST` a su URL de aviso (campo *Webhook URL* de la ficha del sitio). No es una ruta de la API: es una URL del sitio que la API llama.

**Cuándo se envía:** al guardar, despublicar o borrar una bomba, marca, kit o categoría, y al borrar o reemplazar el archivo de una imagen o documento. Subir un archivo nuevo no avisa.

**Qué llega** (cuerpo JSON):

```json
{ "tipo": "bomba", "id": 123, "slug": "f05m", "accion": "actualizado", "updated_at": "2026-11-30T12:00:00+00:00" }
```

- `tipo`: `bomba`, `marca`, `kit`, `attachment` (imagen o archivo: se borró, se reemplazó o cambió su texto alternativo), o la taxonomía de la categoría que cambió (`bomba_categoria`, `kit_categoria`, `marca_tecnologia`; en ese caso `slug` llega vacío).
- `accion`: `actualizado` o `retirado`.
- El botón *Enviar aviso de prueba* de la ficha del sitio manda `tipo` y `accion` con el valor `prueba`: sirve para comprobar que la URL y la firma funcionan.

**Cómo verificarlo:** el header `X-DBE-Catalogo-Firma` trae el HMAC-SHA256 del cuerpo, tal cual llegó, con la Clave API del sitio. Rechaza el aviso si la firma no coincide.

```php
$cuerpo = file_get_contents('php://input');
$firma  = $_SERVER['HTTP_X_DBE_CATALOGO_FIRMA'] ?? '';
$valida = hash_equals(hash_hmac('sha256', $cuerpo, $clave_api), $firma);
if (!$valida) { http_response_code(401); exit; }
// Firma válida: limpiar la caché del catálogo y responder 200.
```

**Qué hacer al recibirlo:** lo más simple y seguro es limpiar toda la caché del catálogo y responder `200`. Si no llega una respuesta `2xx`, la API reintenta dos veces más, a los 5 y a los 10 minutos.

**Con el cliente oficial no hay que programar nada:** ya trae el receptor, verifica la firma y limpia la caché.

- **WordPress:** `https://<sitio>/wp-json/dbe-catalogo-cliente/v1/aviso`
- **PHP nativo:** `POST` directo a `https://<sitio>/catalogo/catalogo.php`. Solo lee la clave de `catalogo-config.php`, porque el aviso llega directo al archivo sin pasar por `functions.php`.

Esa es la URL que hay que cargar en la ficha del sitio.

## Errores

Los errores llegan en JSON con `code`, `message` y `data.status`:

```json
{ "code": "clave_invalida", "message": "Clave inválida o sitio desactivado.", "data": { "status": 401 } }
```

| HTTP | `code` | Causa |
| --- | --- | --- |
| 400 | `desde_invalido` | `/cambios` sin `?desde=` o con una fecha inválida |
| 401 | `sin_clave` | Falta el header `X-DBE-Catalogo-Key` |
| 401 | `clave_invalida` | Clave incorrecta, o la ficha del sitio está en borrador |
| 404 | `no_encontrada` / `no_encontrado` | La bomba, kit o marca no existe o el sitio no la ve |
| 500 | `error_interno` | Error del servidor; avisar a quien administra el catálogo |

Un filtro con un valor inexistente no es un error: devuelve `[]`.

El cliente oficial, si la API falla o no responde, entrega la última copia buena que tenga guardada. Si la API responde que el contenido no existe o el sitio no puede verlo (404 `no_encontrada` o `no_encontrado`), borra esa copia y devuelve `null`.

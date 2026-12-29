<?php
// Validación: código de kit único y slug traducido de categorías sin repetir.
if (!defined('ABSPATH')) exit;

// Si el código de un kit ya existe en otro kit, lo deja como borrador y avisa en el panel.
add_filter('wp_insert_post_data', function ($data, $postarr) {
    if ($data['post_type'] !== 'kit' || in_array($data['post_status'], ['auto-draft', 'trash', 'draft'], true)) return $data;
    $codigo = trim(wp_unslash($data['post_title']));
    if ($codigo === '') return $data;
    global $wpdb;
    // Busca otro kit (distinto de este) con el mismo título.
    $duplicado = $wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'kit' AND post_status NOT IN ('trash','auto-draft','inherit')
         AND post_title = %s AND ID <> %d LIMIT 1", $codigo, (int) ($postarr['ID'] ?? 0)));
    if ($duplicado) {
        $data['post_status'] = 'draft';
        dbe_cat_aviso_admin('warning', sprintf('El código «%s» ya existe en otro kit. Este kit quedó como borrador.', $codigo));
    }
    return $data;
}, 10, 2);

// El slug traducido de una categoría no puede repetirse ni chocar con el slug nativo de otra de la misma taxonomía.
add_filter('acf/validate_value', function ($valido, $valor, $campo) {
    if ($valido !== true || !preg_match('/^(bomba_categoria|kit_categoria|marca_tecnologia)_slug_[a-z]{2}$/', (string) ($campo['name'] ?? ''), $coincidencias)) return $valido;
    $taxonomia = $coincidencias[1];
    $slug = sanitize_title((string) $valor);
    if ($slug === '') return $valido;
    $propio = isset($_POST['tag_ID']) ? (int) $_POST['tag_ID'] : 0; // término que se está editando
    $nativo = get_term_by('slug', $slug, $taxonomia);
    if ($nativo && (int) $nativo->term_id !== $propio) return 'Ese slug ya lo usa otra categoría.';
    $otro = get_terms(['taxonomy' => $taxonomia, 'hide_empty' => false, 'exclude' => $propio ? [$propio] : [], 'number' => 1,
        'meta_query' => [['key' => $campo['name'], 'value' => $slug]]]);
    if ($otro && !is_wp_error($otro)) return 'Ese slug ya lo usa otra categoría.';
    return $valido;
}, 10, 3);

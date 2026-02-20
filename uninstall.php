<?php

if (!defined('WP_UNINSTALL_PLUGIN')) exit;

global $wpdb;

$manga_post_ids = $wpdb->get_col(
    "SELECT wp_post_id FROM {$wpdb->prefix}mcu_manga WHERE wp_post_id > 0"
);
$chapter_post_ids = $wpdb->get_col(
    "SELECT wp_post_id FROM {$wpdb->prefix}mcu_chapters WHERE wp_post_id > 0"
);
foreach (array_merge($manga_post_ids, $chapter_post_ids) as $post_id) {
    wp_delete_post((int)$post_id, true);
}

$options = [
    'mcu_webp_conversion', 'mcu_image_quality', 'mcu_max_width',
    'mcu_max_height', 'mcu_pdf_split', 'mcu_pdf_compress',
    'mcu_reader_compat', 'mcu_reader_type', 'mcu_storage_path',
    'mcu_db_version',
];
foreach ($options as $o) delete_option($o);

foreach (['mcu_manga','mcu_chapters','mcu_pages'] as $t) {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$t}");
}

$dir = wp_upload_dir()['basedir'] . '/manga-chapters';
if (file_exists($dir)) {
    $it = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
    $ri = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($ri as $f) {
        $f->isDir() ? rmdir($f->getRealPath()) : unlink($f->getRealPath());
    }
    rmdir($dir);
}

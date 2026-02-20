<?php
/**
 * Plugin Name: Manga Chapter Uploader
 * Plugin URI: https://rizkialfrb.my.canva.site/
 * Description: Upload manga chapters with PDF/ZIP, auto-convert to WebP, split PDF, compress images. Compatible with MangaReader (Themesia), Madara, WP-Manga, MangaPress.
 * Version: 2.1.2
 * Author: rizki
 * Author URI: https://rizkialfrb.my.canva.site/
 * Text Domain: manga-chapter-uploader
 */

if (!defined('ABSPATH')) exit;

define('MCU_VERSION', '2.1.2');
define('MCU_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('MCU_PLUGIN_URL', plugin_dir_url(__FILE__));

function mcu_get_upload_dir() {

    return wp_upload_dir()['basedir'] . '/manga-chapters/';
}
function mcu_get_upload_url() {
    return wp_upload_dir()['baseurl'] . '/manga-chapters/';
}

register_activation_hook(__FILE__, 'mcu_activate_plugin');
function mcu_activate_plugin() {
    $upload_dir = mcu_get_upload_dir();
    if (!file_exists($upload_dir)) {
        wp_mkdir_p($upload_dir);
        file_put_contents($upload_dir . 'index.php', '<?php // Silence is golden');
        $htaccess = "<FilesMatch \"\.(webp|jpg|jpeg|png|gif)$\">\nOrder Allow,Deny\nAllow from all\n</FilesMatch>";
        file_put_contents($upload_dir . '.htaccess', $htaccess);
    }
    mcu_create_tables();

    if (!get_option('mcu_reader_type')) {
        update_option('mcu_reader_type', 'mangareader');
    }

    update_option('mcu_db_version', MCU_VERSION);

    flush_rewrite_rules(false);
    set_transient('mcu_activation_notice', true, 30);
}

add_action('admin_notices', 'mcu_activation_notice');
function mcu_activation_notice() {
    if (!get_transient('mcu_activation_notice')) return;
    delete_transient('mcu_activation_notice');
    ?>
    <div class="notice notice-success is-dismissible">
        <p><strong>Manga Chapter Uploader activated!</strong></p>
        <p>
            Go to <a href="<?= admin_url('admin.php?page=manga-chapter-uploader') ?>">Manga Uploader</a> to get started.<br>
            Default mode: <strong>Standard WordPress Pages</strong> (works with any theme).
        </p>
    </div>
    <?php
}

require_once MCU_PLUGIN_DIR . 'includes/class-pdf-handler.php';
require_once MCU_PLUGIN_DIR . 'includes/class-image-handler.php';
require_once MCU_PLUGIN_DIR . 'includes/class-zip-handler.php';
require_once MCU_PLUGIN_DIR . 'includes/class-reader-compat.php';

add_action('plugins_loaded', 'mcu_init');
function mcu_init() {
    load_plugin_textdomain('manga-chapter-uploader', false, dirname(plugin_basename(__FILE__)) . '/languages');

    $installed_version = get_option('mcu_db_version', '0');
    if (version_compare($installed_version, MCU_VERSION, '<')) {
        mcu_create_tables();
        update_option('mcu_db_version', MCU_VERSION);
    }

    $compat = new MCU_Reader_Compat();
    $compat->register_shortcodes();
    add_action('rest_api_init', [$compat, 'register_rest_routes']);
}

// CSS frontend: gambar manga rata kiri-kanan, khusus mode MangaReader/Themesia (post_content)
add_action('wp_head', 'mcu_frontend_css');
function mcu_frontend_css() {
    if (!is_singular()) return;
    ?>
    <style id="mcu-frontend-css">
    /* Mode MangaReader: gambar di post_content langsung */
    .entry-content img[alt^="Page"],
    .post-content img[alt^="Page"],
    article .entry-content img {
        display: block;
        width: 100%;
        max-width: 800px;
        height: auto;
        margin: 0 auto;
    }
    .entry-content,
    .post-content {
        padding-left: 0 !important;
        padding-right: 0 !important;
    }
    </style>
    <?php
}

add_filter('wp_get_nav_menu_items', 'mcu_exclude_from_menu', 10, 3);
function mcu_exclude_from_menu($items, $menu, $args) {
    foreach ($items as $key => $item) {
        if ($item->object == 'page') {
            if (get_post_meta($item->object_id, '_mcu_manga_page', true) ||
                get_post_meta($item->object_id, '_mcu_manga_chapter', true)) {
                unset($items[$key]);
            }
        }
    }
    return $items;
}

add_filter('wp_list_pages_excludes', 'mcu_exclude_from_list_pages');
function mcu_exclude_from_list_pages($exclude_array) {
    global $wpdb;

    static $manga_pages = null;
    if ($manga_pages === null) {
        $manga_pages = $wpdb->get_col(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key IN ('_mcu_manga_page', '_mcu_manga_chapter') AND meta_value = '1'"
        );
    }
    if ($manga_pages) {
        $exclude_array = array_merge($exclude_array, $manga_pages);
    }
    return $exclude_array;
}

add_action('admin_notices', 'mcu_server_requirements_notice');
function mcu_server_requirements_notice() {
    $screen = get_current_screen();
    if (!$screen || strpos($screen->id, 'manga') === false) return;

    $issues = [];
    if (!extension_loaded('imagick'))    $issues[] = '❌ <strong>Imagick</strong> PHP extension missing — required for PDF processing.';
    if (!extension_loaded('gd'))         $issues[] = '⚠️ <strong>GD Library</strong> not found — used as fallback for image processing.';
    if (!extension_loaded('zip'))        $issues[] = '❌ <strong>ZipArchive</strong> PHP extension missing — required for ZIP uploads.';
    if (ini_get('max_execution_time') < 120 && ini_get('max_execution_time') != 0) {
        $issues[] = '⚠️ <strong>max_execution_time</strong> is ' . ini_get('max_execution_time') . 's — recommend 120s+ for PDF processing.';
    }
    if (wp_max_upload_size() < 32 * MB_IN_BYTES) {
        $issues[] = '⚠️ <strong>Max upload size</strong> is ' . size_format(wp_max_upload_size()) . ' — recommend 32MB+ for manga chapters.';
    }

    if ($issues) {
        echo '<div class="notice notice-warning"><p><strong>Manga Chapter Uploader:</strong></p><ul>';
        foreach ($issues as $issue) echo '<li>' . $issue . '</li>';
        echo '</ul></div>';
    }
}

add_action('admin_menu', 'mcu_add_admin_menu');
function mcu_add_admin_menu() {
    add_menu_page(
        'Manga Chapter Uploader', 'Manga Uploader', 'manage_options',
        'manga-chapter-uploader', 'mcu_dashboard_page',
        'dashicons-book-alt', 30
    );
    add_submenu_page(
        'manga-chapter-uploader', 'Dashboard', 'Dashboard',
        'manage_options', 'manga-chapter-uploader', 'mcu_dashboard_page'
    );
    add_submenu_page(
        'manga-chapter-uploader', 'Manage Manga', 'Manage Manga',
        'manage_options', 'mcu-manage-manga', 'mcu_manage_manga_page'
    );
    add_submenu_page(
        'manga-chapter-uploader', 'Upload Chapter', 'Upload Chapter',
        'manage_options', 'mcu-upload-chapter', 'mcu_upload_page'
    );
    add_submenu_page(
        'manga-chapter-uploader', 'Bulk Upload', 'Bulk Upload',
        'manage_options', 'mcu-bulk-upload', 'mcu_bulk_upload_page'
    );
    add_submenu_page(
        'manga-chapter-uploader', 'Settings', 'Settings',
        'manage_options', 'mcu-settings', 'mcu_settings_page'
    );
}

add_action('admin_enqueue_scripts', 'mcu_admin_scripts');
function mcu_admin_scripts($hook) {
    if (strpos($hook, 'mcu-') === false && strpos($hook, 'manga-chapter-uploader') === false) return;

    wp_enqueue_script('mcu-admin-js', MCU_PLUGIN_URL . 'assets/js/admin-script.js',
        ['jquery'], MCU_VERSION, true);

    wp_enqueue_style('mcu-admin-css', MCU_PLUGIN_URL . 'assets/css/admin-style.css', [], MCU_VERSION);

    wp_localize_script('mcu-admin-js', 'mcu_ajax', [
        'ajax_url'         => admin_url('admin-ajax.php'),
        'nonce'            => wp_create_nonce('mcu_ajax_nonce'),
        'manage_manga_url' => admin_url('admin.php?page=mcu-manage-manga'),
    ]);
}

function mcu_dashboard_page() {
    global $wpdb;
    $total_manga    = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mcu_manga");
    $total_chapters = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mcu_chapters");
    $total_pages    = (int) $wpdb->get_var("SELECT SUM(page_count) FROM {$wpdb->prefix}mcu_chapters");
    $storage        = mcu_get_folder_size(mcu_get_upload_dir());
    ?>
    <div class="wrap mcu-dashboard">
        <h1>Manga Chapter Uploader</h1>
        <div class="mcu-stats-grid">
            <div class="stat-box"><h3>Total Manga</h3><p class="stat-number"><?= intval($total_manga) ?></p></div>
            <div class="stat-box"><h3>Total Chapters</h3><p class="stat-number"><?= intval($total_chapters) ?></p></div>
            <div class="stat-box"><h3>Total Pages</h3><p class="stat-number"><?= intval($total_pages) ?></p></div>
            <div class="stat-box"><h3>Storage Used</h3><p class="stat-number"><?= esc_html($storage) ?></p></div>
        </div>
        <div class="mcu-quick-links">
            <a href="<?= esc_url(admin_url('admin.php?page=mcu-manage-manga')) ?>" class="button button-primary">+ Add Manga</a>
            <a href="<?= esc_url(admin_url('admin.php?page=mcu-upload-chapter')) ?>" class="button button-primary">Upload Chapter</a>
            <a href="<?= esc_url(admin_url('admin.php?page=mcu-bulk-upload')) ?>" class="button">Bulk Upload</a>
        </div>
        <div class="mcu-recent-uploads">
            <h2>Recent Uploads</h2>
            <?php
            $recent = $wpdb->get_results("
                SELECT c.*, m.title as manga_title
                FROM {$wpdb->prefix}mcu_chapters c
                JOIN {$wpdb->prefix}mcu_manga m ON c.manga_id = m.id
                ORDER BY c.uploaded_at DESC LIMIT 10
            ");
            if ($recent): ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead><tr><th>Manga</th><th>Chapter</th><th>Pages</th><th>Uploaded</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $c): ?>
                        <tr>
                            <td><?= esc_html($c->manga_title) ?></td>
                            <td><?= esc_html($c->chapter_number) ?></td>
                            <td><?= intval($c->page_count) ?></td>
                            <td><?= esc_html(human_time_diff(strtotime($c->uploaded_at))) ?> ago</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p>No chapters uploaded yet. <a href="<?= esc_url(admin_url('admin.php?page=mcu-manage-manga')) ?>">Add your first manga</a>.</p>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

function mcu_manage_manga_page() {
    global $wpdb;
    $manga_table = $wpdb->prefix . 'mcu_manga';

    if (isset($_POST['mcu_add_manga']) && check_admin_referer('mcu_add_manga_action', 'mcu_manga_nonce')) {
        $title = sanitize_text_field($_POST['manga_title']);
        $slug  = sanitize_title($title);
        if (!empty($title)) {

            $base_slug = $slug;
            $counter   = 1;
            while ($wpdb->get_var($wpdb->prepare("SELECT id FROM $manga_table WHERE slug = %s", $slug))) {
                $counter++;
                $slug = $base_slug . '-' . $counter;
            }
            $inserted = $wpdb->insert($manga_table, ['title' => $title, 'slug' => $slug], ['%s', '%s']);
            if ($inserted) {
                echo '<div class="notice notice-success"><p>Manga "<strong>' . esc_html($title) . '</strong>" added successfully!</p></div>';
            } else {
                echo '<div class="notice notice-error"><p>Failed to add manga. Please try again.</p></div>';
            }
        }
    }

    if (isset($_GET['delete_manga']) && check_admin_referer('delete_manga_' . intval($_GET['delete_manga']))) {
        $manga_id_to_delete = intval($_GET['delete_manga']);

        $manga_row = $wpdb->get_row($wpdb->prepare("SELECT wp_post_id FROM $manga_table WHERE id=%d", $manga_id_to_delete));
        if ($manga_row && $manga_row->wp_post_id) {
            wp_delete_post($manga_row->wp_post_id, true);
        }

        $chapters = $wpdb->get_results($wpdb->prepare(
            "SELECT id, wp_post_id, folder_path FROM {$wpdb->prefix}mcu_chapters WHERE manga_id=%d", $manga_id_to_delete
        ));
        foreach ($chapters as $ch) {
            if ($ch->wp_post_id) wp_delete_post($ch->wp_post_id, true);
            if ($ch->folder_path) {
                $full_path = mcu_get_upload_dir() . ltrim($ch->folder_path, '/');
                if (is_dir($full_path)) {
                    $files = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($full_path, FilesystemIterator::SKIP_DOTS),
                        RecursiveIteratorIterator::CHILD_FIRST
                    );
                    foreach ($files as $f) $f->isDir() ? rmdir($f->getRealPath()) : unlink($f->getRealPath());
                    rmdir($full_path);
                }
            }
            $wpdb->delete($wpdb->prefix . 'mcu_pages', ['chapter_id' => $ch->id], ['%d']);
        }

        $manga_folder = mcu_get_upload_dir() . 'manga-' . $manga_id_to_delete;
        if (is_dir($manga_folder)) {
            $files_rm = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($manga_folder, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files_rm as $f) $f->isDir() ? rmdir($f->getRealPath()) : unlink($f->getRealPath());
            rmdir($manga_folder);
        }

        $wpdb->delete($wpdb->prefix . 'mcu_chapters', ['manga_id' => $manga_id_to_delete], ['%d']);
        $wpdb->delete($manga_table, ['id' => $manga_id_to_delete], ['%d']);

        echo '<div class="notice notice-success"><p>Manga dan semua chapter-nya berhasil dihapus.</p></div>';
    }

    $manga_list = $wpdb->get_results("SELECT * FROM $manga_table ORDER BY title ASC");
    ?>
    <div class="wrap mcu-manage-manga">
        <h1>Manage Manga</h1>
        <div class="mcu-two-col">
            <div class="mcu-col-form">
                <div class="mcu-card">
                    <h2>Add New Manga</h2>
                    <form method="post">
                        <?php wp_nonce_field('mcu_add_manga_action', 'mcu_manga_nonce'); ?>
                        <table class="form-table">
                            <tr>
                                <th><label for="manga_title">Title *</label></th>
                                <td><input type="text" name="manga_title" id="manga_title" class="regular-text" required placeholder="Enter manga title" style="width:100%;max-width:100%;box-sizing:border-box;"></td>
                            </tr>
                        </table>
                        <p><input type="submit" name="mcu_add_manga" class="button button-primary" value="Add Manga"></p>
                    </form>
                </div>
            </div>
            <div class="mcu-col-list">
                <div class="mcu-card">
                    <h2>Manga List (<?= count($manga_list) ?>)</h2>
                    <?php if ($manga_list): ?>
                        <table class="wp-list-table widefat fixed striped">
                            <thead><tr><th>Title</th><th>Chapters</th><th>Page URL</th><th>Actions</th></tr></thead>
                            <tbody>
                            <?php foreach ($manga_list as $m):
                                $chapter_count = (int)$wpdb->get_var($wpdb->prepare(
                                    "SELECT COUNT(*) FROM {$wpdb->prefix}mcu_chapters WHERE manga_id=%d", $m->id
                                ));
                                $delete_url = wp_nonce_url(
                                    admin_url('admin.php?page=mcu-manage-manga&delete_manga=' . intval($m->id)),
                                    'delete_manga_' . intval($m->id)
                                );
                                $page_url = '';
                                if ($m->wp_post_id) {
                                    $page_url = get_permalink($m->wp_post_id);
                                }
                            ?>
                                <tr>
                                    <td><strong><?= esc_html($m->title) ?></strong></td>
                                    <td><?= intval($chapter_count) ?></td>
                                    <td>
                                        <?php if ($page_url): ?>
                                            <a href="<?= esc_url($page_url) ?>" target="_blank" title="View page">
                                                <span class="dashicons dashicons-admin-links" style="color:#0073aa;"></span>
                                                View Page
                                            </a>
                                        <?php else: ?>
                                            <span style="color:#999;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="<?= esc_url(admin_url('admin.php?page=mcu-upload-chapter&manga_id=' . intval($m->id))) ?>" class="button button-small">Upload Chapter</a>
                                        <a href="<?= esc_url($delete_url) ?>" class="button button-small button-link-delete" onclick="return confirm('Delete this manga and all its data?')">Delete</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <p>No manga added yet.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function mcu_upload_page() {
    global $wpdb;
    $manga_list = $wpdb->get_results("SELECT id, title FROM {$wpdb->prefix}mcu_manga ORDER BY title ASC");
    $preselect  = isset($_GET['manga_id']) ? intval($_GET['manga_id']) : 0;
    $max_size   = size_format(wp_max_upload_size());
    ?>
    <div class="wrap mcu-upload-page">
        <h1>Upload Chapter</h1>
        <?php if (empty($manga_list)): ?>
            <div class="notice notice-warning">
                <p>You need to <a href="<?= esc_url(admin_url('admin.php?page=mcu-manage-manga')) ?>"><strong>add a manga first</strong></a>.</p>
            </div>
        <?php else: ?>
        <div class="mcu-card" style="max-width:700px;">
            <table class="form-table">
                <tr>
                    <th><label for="mcu-manga-select">Select Manga *</label></th>
                    <td>
                        <select id="mcu-manga-select">
                            <option value="">— Select Manga —</option>
                            <?php foreach ($manga_list as $m): ?>
                                <option value="<?= intval($m->id) ?>" <?= ($preselect == $m->id) ? 'selected' : '' ?>>
                                    <?= esc_html($m->title) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <a href="<?= esc_url(admin_url('admin.php?page=mcu-manage-manga')) ?>" class="button" style="margin-left:8px;">+ Add New Manga</a>
                    </td>
                </tr>
                <tr>
                    <th><label for="mcu-chapter-number">Chapter Number *</label></th>
                    <td><input type="text" id="mcu-chapter-number" class="regular-text" placeholder="e.g. 1, 1.5, 2"></td>
                </tr>
                <tr>
                    <th><label for="mcu-chapter-title">Chapter Title</label></th>
                    <td><input type="text" id="mcu-chapter-title" class="regular-text" placeholder="Optional"></td>
                </tr>
                <tr>
                    <th>Upload Type</th>
                    <td>
                        <label><input type="radio" name="mcu_upload_type" value="pdf" checked> PDF File</label>
                        &nbsp;&nbsp;
                        <label><input type="radio" name="mcu_upload_type" value="zip"> ZIP Archive</label>
                    </td>
                </tr>
                <tr>
                    <th><label for="mcu-chapter-file">File *</label></th>
                    <td>
                        <input type="file" id="mcu-chapter-file" accept=".pdf,.zip">
                        <p class="description">Max size: <?= esc_html($max_size) ?></p>
                    </td>
                </tr>
            </table>

            <div class="mcu-options-box">
                <h3>Processing Options</h3>
                <label><input type="checkbox" id="mcu-opt-webp" checked> Convert images to WebP</label><br>
                <label><input type="checkbox" id="mcu-opt-compress" checked> Compress images</label><br>
                <label><input type="checkbox" id="mcu-opt-split" checked> Auto-split PDF into pages</label><br>
                <div style="margin-top:10px;">
                    <label>Image Quality:
                        <input type="range" id="mcu-quality" min="50" max="100" value="85">
                        <span id="mcu-quality-val">85%</span>
                    </label>
                </div>
            </div>

            <p style="margin-top:20px;">
                <button type="button" id="mcu-upload-btn" class="button button-primary button-large"
                    onclick="mcuDoUpload()">Upload Chapter</button>
                <span id="mcu-spin" style="display:none;margin-left:12px;">
                    <span class="spinner is-active" style="float:none;vertical-align:middle;"></span>
                    <span id="mcu-spin-txt">Uploading...</span>
                </span>
            </p>

            <div id="mcu-result" style="margin-top:16px;"></div>
        </div>
        <?php endif; ?>
    </div>

    <script>
    function mcuDoUpload() {
        var mangaId  = (document.getElementById('mcu-manga-select') || {}).value;
        var chNum    = ((document.getElementById('mcu-chapter-number') || {}).value || '').trim();
        var chTitle  = ((document.getElementById('mcu-chapter-title') || {}).value || '').trim();
        var fileEl   = document.getElementById('mcu-chapter-file');
        var typeEl   = document.querySelector('input[name="mcu_upload_type"]:checked');
        var qualEl   = document.getElementById('mcu-quality');
        var resEl    = document.getElementById('mcu-result');

        function show(color, html) {
            resEl.innerHTML = '<div style="padding:12px 16px;border-left:4px solid '+color+';background:#fff;box-shadow:0 1px 1px rgba(0,0,0,.08);">'+html+'</div>';
        }

        if (!mangaId)           { show('#f0a500','&#9888; Please select a manga.'); return; }
        if (!chNum)             { show('#f0a500','&#9888; Please enter chapter number.'); return; }
        if (!fileEl || !fileEl.files[0]) { show('#f0a500','&#9888; Please choose a file.'); return; }

        var fd = new FormData();
        fd.append('action',          'mcu_upload_chapter');
        fd.append('nonce',           mcu_ajax.nonce);
        fd.append('manga_id',        mangaId);
        fd.append('chapter_number',  chNum);
        fd.append('chapter_title',   chTitle);
        fd.append('upload_type',     typeEl ? typeEl.value : 'pdf');
        fd.append('chapter_file',    fileEl.files[0], fileEl.files[0].name);
        fd.append('auto_webp',       document.getElementById('mcu-opt-webp')     && document.getElementById('mcu-opt-webp').checked     ? '1':'0');
        fd.append('compress_images', document.getElementById('mcu-opt-compress') && document.getElementById('mcu-opt-compress').checked ? '1':'0');
        fd.append('split_pdf',       document.getElementById('mcu-opt-split')    && document.getElementById('mcu-opt-split').checked    ? '1':'0');
        fd.append('image_quality',   qualEl ? qualEl.value : '85');

        document.getElementById('mcu-upload-btn').disabled = true;
        document.getElementById('mcu-spin').style.display  = 'inline';
        show('#0073aa','&#9203; Uploading, please wait...');

        var xhr = new XMLHttpRequest();
        xhr.open('POST', mcu_ajax.ajax_url, true);
        xhr.timeout = 300000;

        xhr.upload.onprogress = function(e) {
            if (!e.lengthComputable) return;
            var pct = Math.round(e.loaded/e.total*100);
            document.getElementById('mcu-spin-txt').textContent =
                pct < 100 ? 'Uploading '+pct+'%...' : 'Processing on server...';
        };

        xhr.onload = function() {
            document.getElementById('mcu-upload-btn').disabled = false;
            document.getElementById('mcu-spin').style.display  = 'none';
            var resp;
            try { resp = JSON.parse(xhr.responseText); }
            catch(e) {
                show('#dc3232','&#10007; Server error. Response:<br><pre style="font-size:11px;max-height:120px;overflow:auto">'+
                    xhr.responseText.substring(0,500)+'</pre>');
                return;
            }
            if (resp && resp.success) {
                var msg = '&#10003; <strong>'+resp.data.message+'</strong><br>Chapter ID: '+resp.data.chapter_id+' | Pages: '+resp.data.page_count;
                if (resp.data.page_url) {
                    msg += '<br><a href="'+resp.data.page_url+'" target="_blank" style="color:#fff;text-decoration:underline;">&#128279; View Chapter Page</a>';
                }
                show('#46b450', msg);
                fileEl.value = '';
            } else {
                show('#dc3232','&#10007; '+(resp && resp.data ? resp.data : 'Upload failed. Check PHP error log.'));
            }
        };
        xhr.onerror   = function() { document.getElementById('mcu-upload-btn').disabled=false; document.getElementById('mcu-spin').style.display='none'; show('#dc3232','&#10007; Network error.'); };
        xhr.ontimeout = function() { document.getElementById('mcu-upload-btn').disabled=false; document.getElementById('mcu-spin').style.display='none'; show('#dc3232','&#10007; Timeout.'); };
        xhr.send(fd);
    }
    </script>
    <?php
}

function mcu_bulk_upload_page() {
    global $wpdb;
    $manga_list = $wpdb->get_results("SELECT id, title FROM {$wpdb->prefix}mcu_manga ORDER BY title ASC");
    ?>
    <div class="wrap mcu-bulk-page">
        <h1>Bulk Upload Chapters</h1>
        <?php if (empty($manga_list)): ?>
            <div class="notice notice-warning">
                <p><a href="<?= esc_url(admin_url('admin.php?page=mcu-manage-manga')) ?>">Add a manga first</a> before bulk uploading.</p>
            </div>
        <?php else: ?>
        <div class="mcu-card" style="max-width:700px;">
            <table class="form-table">
                <tr>
                    <th><label for="bulk-manga">Select Manga *</label></th>
                    <td>
                        <select id="bulk-manga">
                            <option value="">— Select Manga —</option>
                            <?php foreach ($manga_list as $m): ?>
                                <option value="<?= intval($m->id) ?>"><?= esc_html($m->title) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><label for="bulk-files">Files (PDF/ZIP) *</label></th>
                    <td>
                        <input type="file" id="bulk-files" multiple accept=".pdf,.zip">
                        <p class="description">Name files like: <code>chapter-1.pdf</code>, <code>chapter-2.zip</code></p>
                    </td>
                </tr>
            </table>

            <div class="mcu-options-box">
                <h3>Options</h3>
                <label><input type="checkbox" id="bulk-extract" checked> Auto-extract chapter numbers from filenames</label><br>
                <label><input type="checkbox" id="bulk-skip" checked> Skip duplicate chapters</label><br>
                <label><input type="checkbox" id="bulk-webp" checked> Convert to WebP</label>
            </div>

            <p style="margin-top:20px;">
                <button type="button" id="bulk-btn" class="button button-primary button-large"
                    onclick="mcuDoBulk()">Start Bulk Upload</button>
                <span id="bulk-spin" style="display:none;margin-left:12px;">
                    <span class="spinner is-active" style="float:none;vertical-align:middle;"></span>
                    <span id="bulk-spin-txt">Uploading...</span>
                </span>
            </p>
            <div id="bulk-result" style="margin-top:16px;"></div>
        </div>
        <?php endif; ?>
    </div>

    <script>
    function mcuDoBulk() {
        var mangaId  = (document.getElementById('bulk-manga') || {}).value;
        var filesEl  = document.getElementById('bulk-files');
        var resEl    = document.getElementById('bulk-result');

        function show(html) { resEl.innerHTML = html; }

        if (!mangaId)                            { show('<p style="color:#c00">&#9888; Please select a manga.</p>'); return; }
        if (!filesEl || !filesEl.files.length)  { show('<p style="color:#c00">&#9888; Please select files.</p>'); return; }

        var fd = new FormData();
        fd.append('action',               'mcu_bulk_upload');
        fd.append('nonce',                mcu_ajax.nonce);
        fd.append('manga_id',             mangaId);
        fd.append('auto_webp',            document.getElementById('bulk-webp')    && document.getElementById('bulk-webp').checked    ? '1':'0');
        fd.append('skip_duplicates',      document.getElementById('bulk-skip')    && document.getElementById('bulk-skip').checked    ? '1':'0');
        fd.append('auto_extract_chapter', document.getElementById('bulk-extract') && document.getElementById('bulk-extract').checked ? '1':'0');

        for (var i=0; i<filesEl.files.length; i++) {
            fd.append('bulk_files[]', filesEl.files[i], filesEl.files[i].name);
        }

        document.getElementById('bulk-btn').disabled              = true;
        document.getElementById('bulk-btn').textContent           = 'Uploading...';
        document.getElementById('bulk-spin').style.display        = 'inline';
        show('<p>&#9203; Uploading '+filesEl.files.length+' file(s)...</p>');

        var xhr = new XMLHttpRequest();
        xhr.open('POST', mcu_ajax.ajax_url, true);
        xhr.timeout = 600000;

        xhr.upload.onprogress = function(e) {
            if (!e.lengthComputable) return;
            document.getElementById('bulk-spin-txt').textContent = 'Uploading '+Math.round(e.loaded/e.total*100)+'%...';
        };

        function bulkDone() {
            document.getElementById('bulk-btn').disabled    = false;
            document.getElementById('bulk-btn').textContent = 'Start Bulk Upload';
            document.getElementById('bulk-spin').style.display = 'none';
        }

        xhr.onload = function() {
            bulkDone();
            var resp;
            try { resp = JSON.parse(xhr.responseText); }
            catch(e) { show('<p style="color:red">&#10007; Server error:<br><pre>'+xhr.responseText.substring(0,400)+'</pre></p>'); return; }

            if (resp && resp.success && Array.isArray(resp.data)) {
                var ok=0, fail=0, rows='';
                resp.data.forEach(function(item){
                    if(item.success) ok++; else fail++;
                    var fn = item.filename.replace(/&/g,'&amp;').replace(/</g,'&lt;');
                    var msg = (item.message||'').replace(/&/g,'&amp;').replace(/</g,'&lt;');
                    rows += '<tr><td>'+fn+'</td>'
                        +'<td>'+(item.success?'<span style="color:green">&#10003; OK</span>':'<span style="color:red">&#10007; Failed</span>')+'</td>'
                        +'<td>'+msg+'</td></tr>';
                });
                show('<p><strong style="color:green">'+ok+' uploaded</strong>'+(fail?' &nbsp;<strong style="color:red">'+fail+' failed</strong>':'')+'</p>'
                    +'<table class="wp-list-table widefat fixed striped"><thead><tr><th>File</th><th>Status</th><th>Message</th></tr></thead>'
                    +'<tbody>'+rows+'</tbody></table>');
            } else {
                show('<p style="color:red">&#10007; '+(resp&&resp.data?resp.data:'Unknown error')+'</p>');
            }
        };
        xhr.onerror   = function() { bulkDone(); show('<p style="color:red">&#10007; Network error.</p>'); };
        xhr.ontimeout = function() { bulkDone(); show('<p style="color:red">&#10007; Timeout.</p>'); };
        xhr.send(fd);
    }
    </script>
    <?php
}

function mcu_settings_page() {
    if (isset($_POST['mcu_save_settings']) && check_admin_referer('mcu_settings_action', 'mcu_settings_nonce')) {
        update_option('mcu_webp_conversion',  isset($_POST['mcu_webp_conversion']) ? 1 : 0);
        update_option('mcu_image_quality',    intval($_POST['mcu_image_quality']));
        update_option('mcu_max_width',        intval($_POST['mcu_max_width']));
        update_option('mcu_max_height',       intval($_POST['mcu_max_height']));
        update_option('mcu_pdf_split',        isset($_POST['mcu_pdf_split']) ? 1 : 0);
        update_option('mcu_reader_type',      sanitize_text_field($_POST['mcu_reader_type']));
        echo '<div class="notice notice-success"><p>Settings saved.</p></div>';
    }
    ?>
    <div class="wrap mcu-settings-page">
        <h1>Settings</h1>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;max-width:1000px;">

        <div class="mcu-card">
            <h2>Plugin Settings</h2>
            <form method="post">
                <?php wp_nonce_field('mcu_settings_action', 'mcu_settings_nonce'); ?>
                <table class="form-table">
                    <tr>
                        <th>WebP Conversion</th>
                        <td><label><input type="checkbox" name="mcu_webp_conversion" value="1" <?php checked(get_option('mcu_webp_conversion', 1)); ?>> Convert images to WebP</label></td>
                    </tr>
                    <tr>
                        <th><label for="mcu_image_quality">Image Quality</label></th>
                        <td><input type="number" name="mcu_image_quality" id="mcu_image_quality" min="1" max="100" style="width:80px" value="<?= intval(get_option('mcu_image_quality', 85)) ?>"> <span class="description">% (1–100)</span></td>
                    </tr>
                    <tr>
                        <th>Max Image Width</th>
                        <td>
                            <input type="number" name="mcu_max_width" style="width:80px" value="<?= intval(get_option('mcu_max_width', 1200)) ?>"> px width &nbsp;
                            <input type="number" name="mcu_max_height" style="width:80px" value="<?= intval(get_option('mcu_max_height', 1800)) ?>"> px height
                        </td>
                    </tr>
                    <tr>
                        <th>PDF Split</th>
                        <td><label><input type="checkbox" name="mcu_pdf_split" value="1" <?php checked(get_option('mcu_pdf_split', 1)); ?>> Auto-split PDF into pages</label></td>
                    </tr>
                    <tr>
                        <th><label for="mcu_reader_type">Reader Theme</label></th>
                        <td>
                            <select name="mcu_reader_type" id="mcu_reader_type">
                                <option value="mangareader" <?php selected(get_option('mcu_reader_type','standard'), 'mangareader'); ?>>⭐ MangaReader / Themesia (ero_seri + ero_chapter)</option>
                                <option value="standard"   <?php selected(get_option('mcu_reader_type','standard'), 'standard'); ?>>Standard WordPress Pages (any theme)</option>
                                <option value="madara"     <?php selected(get_option('mcu_reader_type','standard'), 'madara'); ?>>Madara / wp-manga</option>
                                <option value="wp-manga"   <?php selected(get_option('mcu_reader_type','standard'), 'wp-manga'); ?>>WP-Manga plugin</option>
                                <option value="mangapress" <?php selected(get_option('mcu_reader_type','standard'), 'mangapress'); ?>>MangaPress / Manga+Press</option>
                                <option value="generic"    <?php selected(get_option('mcu_reader_type','standard'), 'generic'); ?>>Generic (shortcode + REST only)</option>
                            </select>
                            <p class="description">
                                <strong>MangaReader / Themesia</strong>: Membuat <code>post</code> dengan meta <code>ero_seri</code> &amp; <code>ero_chapter</code>, gambar di <code>post_content</code>. Cocok untuk tema Themesia/MangaReader.<br>
                                <strong>Standard</strong>: Auto-creates WordPress pages for each chapter (works with any theme).<br>
                                Other options: Syncs to specific manga theme post types.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th>Database</th>
                        <td>
                            <button type="button" class="button" id="btn-optimize-tables">Optimize Tables</button>
                            <button type="button" class="button" id="btn-cleanup-temp">Cleanup Temp Files</button>
                            <span id="db-action-result" style="margin-left:10px;color:#0073aa;font-style:italic;"></span>
                        </td>
                    </tr>
                </table>
                <p><input type="submit" name="mcu_save_settings" class="button button-primary" value="Save Settings"></p>
            </form>
        </div>

        <div>
            <div class="mcu-card">
                <h2>Server Requirements</h2>
                <table class="widefat">
                    <tbody>
                        <tr>
                            <td>PHP version</td>
                            <td><?= phpversion() ?> <?= version_compare(phpversion(), '7.4', '>=') ? '✅' : '❌ Need 7.4+' ?></td>
                        </tr>
                        <tr>
                            <td>Imagick</td>
                            <td><?= extension_loaded('imagick') ? '✅ Installed' : '❌ Missing (required for PDF)' ?></td>
                        </tr>
                        <tr>
                            <td>GD Library</td>
                            <td><?= extension_loaded('gd') ? '✅ Installed' : '⚠️ Missing (fallback)' ?></td>
                        </tr>
                        <tr>
                            <td>ZipArchive</td>
                            <td><?= extension_loaded('zip') ? '✅ Installed' : '❌ Missing (required for ZIP)' ?></td>
                        </tr>
                        <tr>
                            <td>Max upload size</td>
                            <td><?= size_format(wp_max_upload_size()) ?> <?= wp_max_upload_size() >= 32 * MB_IN_BYTES ? '✅' : '⚠️ Recommend 32MB+' ?></td>
                        </tr>
                        <tr>
                            <td>max_execution_time</td>
                            <td><?= ini_get('max_execution_time') ?>s <?= (ini_get('max_execution_time') == 0 || ini_get('max_execution_time') >= 120) ? '✅' : '⚠️ Recommend 120+' ?></td>
                        </tr>
                        <tr>
                            <td>memory_limit</td>
                            <td><?= ini_get('memory_limit') ?></td>
                        </tr>
                        <tr>
                            <td>Upload folder</td>
                            <td><?= is_writable(mcu_get_upload_dir()) ? '✅ Writable' : '❌ Not writable: ' . esc_html(mcu_get_upload_dir()) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="mcu-card" style="margin-top:20px;">
                <h2>Shortcode Usage</h2>
                <p>Embed a manga reader anywhere with:</p>
                <pre style="background:#f1f1f1;padding:10px;font-size:12px;">[mcu_reader manga="manga-slug" chapter="1"]
[mcu_reader manga="manga-slug" chapter="1" style="page"]
[mcu_reader id="42"]</pre>
                <p style="margin-top:8px;"><code>style="scroll"</code> — vertical scroll (default)<br>
                <code>style="page"</code> — page-by-page with prev/next + keyboard arrows</p>

                <h3 style="margin-top:16px;">REST API</h3>
                <pre style="background:#f1f1f1;padding:10px;font-size:12px;">GET /wp-json/mcu/v1/manga
GET /wp-json/mcu/v1/manga/{id}/chapters
GET /wp-json/mcu/v1/chapters/{id}/pages</pre>
            </div>
        </div>

        </div><!-- end grid -->
    </div>
    <?php
}

add_action('wp_ajax_mcu_add_manga', 'mcu_ajax_add_manga');
function mcu_ajax_add_manga() {
    check_ajax_referer('mcu_ajax_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_die('Unauthorized');

    $title = sanitize_text_field($_POST['title'] ?? '');
    if (empty($title)) { wp_send_json_error('Title is required'); }

    global $wpdb;

    $base_slug = sanitize_title($title);
    $slug      = $base_slug;
    $counter   = 1;
    while ($wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}mcu_manga WHERE slug = %s", $slug))) {
        $counter++;
        $slug = $base_slug . '-' . $counter;
    }
    $result = $wpdb->insert($wpdb->prefix . 'mcu_manga', ['title' => $title, 'slug' => $slug], ['%s', '%s']);

    if ($result) {
        wp_send_json_success(['id' => $wpdb->insert_id, 'title' => $title, 'slug' => $slug]);
    } else {
        wp_send_json_error('Failed to add manga. Please try again.');
    }
}

add_action('wp_ajax_mcu_upload_chapter', 'mcu_ajax_upload_chapter');
function mcu_ajax_upload_chapter() {
    @set_time_limit(300);
    @ini_set('memory_limit', '256M');

    check_ajax_referer('mcu_ajax_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_die('Unauthorized');

    $manga_id       = intval($_POST['manga_id'] ?? 0);
    $chapter_number = sanitize_text_field($_POST['chapter_number'] ?? '');
    $chapter_title  = sanitize_text_field($_POST['chapter_title'] ?? '');
    $upload_type    = sanitize_text_field($_POST['upload_type'] ?? 'pdf');

    if (!$manga_id)       wp_send_json_error('Please select a manga first.');
    if (!$chapter_number) wp_send_json_error('Chapter number is required.');

    if (!preg_match('/^\d+(\.\d+)?$/', $chapter_number)) {
        wp_send_json_error('Chapter number harus berupa angka (contoh: 1, 2, 1.5).');
    }

    global $wpdb;
    $manga = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$wpdb->prefix}mcu_manga WHERE id=%d", $manga_id));
    if (!$manga) wp_send_json_error('Selected manga does not exist.');

    $duplicate = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}mcu_chapters WHERE manga_id=%d AND chapter_number=%s",
        $manga_id, $chapter_number
    ));
    if ($duplicate) wp_send_json_error("Chapter {$chapter_number} sudah ada untuk manga ini.");

    if (empty($_FILES['chapter_file'])) wp_send_json_error('No file uploaded.');
    $file = $_FILES['chapter_file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors = [
            UPLOAD_ERR_INI_SIZE   => 'File exceeds server upload_max_filesize (' . ini_get('upload_max_filesize') . ')',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds form MAX_FILE_SIZE',
            UPLOAD_ERR_PARTIAL    => 'File only partially uploaded',
            UPLOAD_ERR_NO_FILE    => 'No file uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temp directory',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
        ];
        wp_send_json_error($errors[$file['error']] ?? 'Upload error code: ' . $file['error']);
    }

    $allowed_mimes = [
        'pdf' => ['application/pdf'],
        'zip' => ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/octet-stream'],
    ];
    $finfo     = new finfo(FILEINFO_MIME_TYPE);
    $real_mime = $finfo->file($file['tmp_name']);
    if (!in_array($real_mime, $allowed_mimes[$upload_type] ?? [], true)) {
        $expected_mimes = implode(' atau ', $allowed_mimes[$upload_type] ?? []);
        wp_send_json_error("Invalid file type. Expected: {$expected_mimes}, but got: {$real_mime}. Renaming your file won't bypass this check.");
    }

    $options = [
        'webp'       => !empty($_POST['auto_webp']),
        'compress'   => !empty($_POST['compress_images']),
        'split'      => !empty($_POST['split_pdf']),
        'quality'    => intval($_POST['image_quality'] ?? 85),
        'max_width'  => intval(get_option('mcu_max_width', 1200)),
        'max_height' => intval(get_option('mcu_max_height', 1800)),
    ];

    if ($upload_type === 'pdf') {
        $handler = new MCU_PDF_Handler();
        $result  = $handler->process_pdf($file, $manga_id, $chapter_number, $chapter_title, $options);
    } else {
        $handler = new MCU_ZIP_Handler();
        $result  = $handler->process_zip($file, $manga_id, $chapter_number, $chapter_title, $options);
    }

    if ($result['success']) {
        $compat = new MCU_Reader_Compat();
        $compat->sync_chapter($result['chapter_id'], $manga_id);

        $reader_type = get_option('mcu_reader_type', 'standard');
        if ($reader_type === 'standard') {
            $chapter = $wpdb->get_row($wpdb->prepare(
                "SELECT wp_post_id FROM {$wpdb->prefix}mcu_chapters WHERE id = %d", $result['chapter_id']
            ));
            if ($chapter && $chapter->wp_post_id) {
                $result['page_url'] = get_permalink($chapter->wp_post_id);
            }
        }

        wp_send_json_success($result);
    } else {
        wp_send_json_error($result['message']);
    }
}

add_action('wp_ajax_mcu_bulk_upload', 'mcu_ajax_bulk_upload');
function mcu_ajax_bulk_upload() {
    @set_time_limit(600);
    @ini_set('memory_limit', '256M');

    check_ajax_referer('mcu_ajax_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_die('Unauthorized');

    global $wpdb;

    $manga_id = intval($_POST['manga_id'] ?? 0);
    if (!$manga_id) wp_send_json_error('Select a manga first.');

    if (empty($_FILES['bulk_files'])) wp_send_json_error('No files uploaded.');

    $options = [
        'webp'             => !empty($_POST['auto_webp']),
        'compress'         => true,
        'quality'          => intval(get_option('mcu_image_quality', 85)),
        'max_width'        => intval(get_option('mcu_max_width', 1200)),
        'max_height'       => intval(get_option('mcu_max_height', 1800)),
        'skip_duplicates'  => !empty($_POST['skip_duplicates']),
    ];

    $files = [];
    $f     = $_FILES['bulk_files'];
    for ($i = 0, $c = count($f['name']); $i < $c; $i++) {
        $files[] = [
            'name'     => $f['name'][$i],
            'type'     => $f['type'][$i],
            'tmp_name' => $f['tmp_name'][$i],
            'error'    => $f['error'][$i],
            'size'     => $f['size'][$i],
        ];
    }

    usort($files, function($a, $b) { return strnatcmp($a['name'], $b['name']); });

    $pdf_handler = new MCU_PDF_Handler();
    $zip_handler = new MCU_ZIP_Handler();
    $compat      = new MCU_Reader_Compat();
    $results     = [];
    $file_counter = 0;

    foreach ($files as $file) {
        $file_counter++;
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $results[] = ['filename' => $file['name'], 'success' => false,
                'message' => 'Upload error code ' . $file['error'] . ' — file may exceed upload_max_filesize'];
            continue;
        }

        $ext    = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $ch_num = null;
        if (!empty($_POST['auto_extract_chapter'])) {
            $ch_num = mcu_extract_chapter_number(pathinfo($file['name'], PATHINFO_FILENAME));
        }

        if ($ch_num === null) {
            $ch_num = (string)$file_counter;
        }

        if ($options['skip_duplicates']) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}mcu_chapters WHERE manga_id=%d AND chapter_number=%s",
                $manga_id, $ch_num
            ));
            if ($exists) {
                $results[] = ['filename' => $file['name'], 'success' => false, 'message' => 'Skipped (chapter ' . $ch_num . ' already exists)'];
                continue;
            }
        }

        if ($ext === 'pdf') {
            $r = $pdf_handler->process_pdf($file, $manga_id, $ch_num, '', $options);
        } elseif ($ext === 'zip') {
            $r = $zip_handler->process_zip($file, $manga_id, $ch_num, '', $options);
        } else {
            $r = ['success' => false, 'message' => 'Unsupported format (only PDF and ZIP allowed)'];
        }

        if ($r['success']) {
            $compat->sync_chapter($r['chapter_id'], $manga_id);
        }

        $results[] = ['filename' => $file['name'], 'success' => $r['success'], 'message' => $r['message']];
    }

    wp_send_json_success($results);
}

add_action('wp_ajax_mcu_optimize_tables', 'mcu_ajax_optimize_tables');
function mcu_ajax_optimize_tables() {
    check_ajax_referer('mcu_ajax_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_die();
    global $wpdb;
    foreach (['mcu_manga','mcu_chapters','mcu_pages'] as $t) {
        $wpdb->query("OPTIMIZE TABLE {$wpdb->prefix}{$t}");
    }
    wp_send_json_success('Tables optimized.');
}

add_action('wp_ajax_mcu_cleanup_temp', 'mcu_ajax_cleanup_temp');
function mcu_ajax_cleanup_temp() {
    check_ajax_referer('mcu_ajax_nonce', 'nonce');
    if (!current_user_can('manage_options')) wp_die();
    $deleted = 0;

    $upload_dir = mcu_get_upload_dir();
    if (is_dir($upload_dir)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($upload_dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && strpos($file->getFilename(), 'temp_upload.') === 0) {
                if (unlink($file->getRealPath())) $deleted++;
            }
        }
    }
    wp_send_json_success("Cleaned up {$deleted} temp file(s).");
}

function mcu_extract_chapter_number($filename) {
    $patterns = [
        '/chapter[-_\s]*(\d+(?:\.\d+)?)/i',
        '/ch[-_\s]*(\d+(?:\.\d+)?)/i',
        '/c[-_\s]*(\d+(?:\.\d+)?)/i',
        '/(\d+(?:\.\d+)?)/',
    ];
    foreach ($patterns as $p) {
        if (preg_match($p, $filename, $m)) return $m[1];
    }

    return null;
}

function mcu_get_folder_size($path) {
    $size = 0;
    if (!file_exists($path)) return '0 B';
    try {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
            $size += $file->getSize();
        }
    } catch (Exception $e) {}
    $units = ['B','KB','MB','GB'];
    $i = 0;
    while ($size >= 1024 && $i < 3) { $size /= 1024; $i++; }
    return round($size, 2) . ' ' . $units[$i];
}

function mcu_create_tables() {
    global $wpdb;
    $cc = $wpdb->get_charset_collate();

    $sqls = [
        "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mcu_manga (
            id int(11) NOT NULL AUTO_INCREMENT,
            title varchar(255) NOT NULL,
            slug varchar(255) NOT NULL,
            description text,
            cover_image varchar(255),
            wp_post_id bigint(20) DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY slug (slug)
        ) $cc;",

        "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mcu_chapters (
            id int(11) NOT NULL AUTO_INCREMENT,
            manga_id int(11) NOT NULL,
            chapter_number varchar(50) NOT NULL,
            title varchar(255),
            page_count int(11) DEFAULT 0,
            folder_path varchar(500),
            wp_post_id bigint(20) DEFAULT 0,
            uploaded_at datetime DEFAULT CURRENT_TIMESTAMP,
            views int(11) DEFAULT 0,
            PRIMARY KEY (id),
            KEY manga_id (manga_id),
            UNIQUE KEY manga_chapter (manga_id, chapter_number)
        ) $cc;",

        "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}mcu_pages (
            id int(11) NOT NULL AUTO_INCREMENT,
            chapter_id int(11) NOT NULL,
            page_number int(11) NOT NULL,
            image_url varchar(500) NOT NULL,
            image_webp varchar(500),
            file_size int(11),
            width int(11),
            height int(11),
            PRIMARY KEY (id),
            KEY chapter_id (chapter_id)
        ) $cc;",
    ];

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    foreach ($sqls as $sql) dbDelta($sql);

    $cols = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}mcu_manga");
    if (!in_array('wp_post_id', $cols)) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}mcu_manga ADD COLUMN wp_post_id bigint(20) DEFAULT 0");
    }
    $cols2 = $wpdb->get_col("SHOW COLUMNS FROM {$wpdb->prefix}mcu_chapters");
    if (!in_array('wp_post_id', $cols2)) {
        $wpdb->query("ALTER TABLE {$wpdb->prefix}mcu_chapters ADD COLUMN wp_post_id bigint(20) DEFAULT 0");
    }
}

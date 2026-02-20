<?php

class MCU_Reader_Compat {

    private $reader_type;

    public function __construct() {
        $this->reader_type = get_option('mcu_reader_type', 'standard');
    }

    public function sync_chapter($chapter_id, $manga_id) {
        switch ($this->reader_type) {
            case 'mangareader': $this->sync_mangareader($chapter_id, $manga_id);    break;
            case 'madara':      $this->sync_madara($chapter_id, $manga_id);         break;
            case 'wp-manga':    $this->sync_wp_manga($chapter_id, $manga_id);       break;
            case 'mangapress':  $this->sync_mangapress($chapter_id, $manga_id);     break;
            case 'standard':    $this->sync_standard_pages($chapter_id, $manga_id); break;

            case 'generic':
            default:
                break;
        }
    }

    private function sync_mangareader($chapter_id, $manga_id) {
        global $wpdb;

        $chapter = $wpdb->get_row($wpdb->prepare(
            "SELECT c.*, m.title as manga_title, m.slug as manga_slug
             FROM {$wpdb->prefix}mcu_chapters c
             JOIN {$wpdb->prefix}mcu_manga m ON c.manga_id = m.id
             WHERE c.id = %d", $chapter_id
        ));
        if (!$chapter) return;

        $pages = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}mcu_pages WHERE chapter_id = %d ORDER BY page_number ASC",
            $chapter_id
        ));

        $manga_post_id = $this->get_or_create_mangareader_manga($manga_id, $chapter->manga_title, $chapter->manga_slug);
        if (!$manga_post_id) return;

        $base_url   = mcu_get_upload_url();
        $img_tags   = [];
        foreach ($pages as $page) {
            $img_url  = $base_url . ltrim($page->image_webp ?: $page->image_url, '/');
            $img_tags[] = '<img src="' . esc_url($img_url) . '" alt="Page ' . intval($page->page_number) . '">';
        }
        $post_content = implode("\n", $img_tags);

        $chapter_title_suffix = !empty($chapter->title) ? ' - ' . $chapter->title : '';
        $post_title = $chapter->manga_title . ' Chapter ' . $chapter->chapter_number . $chapter_title_suffix;

        $existing = get_posts([
            'post_type'      => 'post',
            'post_status'    => 'any',
            'meta_query'     => [
                ['key' => 'ero_seri',    'value' => $manga_post_id, 'compare' => '='],
                ['key' => 'ero_chapter', 'value' => $chapter->chapter_number, 'compare' => '='],
            ],
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]);

        if ($existing) {

            $chapter_post_id = $existing[0];
            wp_update_post([
                'ID'           => $chapter_post_id,
                'post_title'   => $post_title,
                'post_content' => $post_content,
                'post_status'  => 'publish',
            ]);
        } else {

            $chapter_post_id = wp_insert_post([
                'post_title'   => $post_title,
                'post_content' => $post_content,
                'post_status'  => 'publish',
                'post_type'    => 'post',
                'post_author'  => get_current_user_id() ?: 1,
            ]);
        }

        if (is_wp_error($chapter_post_id) || !$chapter_post_id) return;

        update_post_meta($chapter_post_id, 'ero_seri',         $manga_post_id);
        update_post_meta($chapter_post_id, 'ero_chapter',      $chapter->chapter_number);
        update_post_meta($chapter_post_id, 'ero_chaptertitle', $chapter->title ?? '');

        update_post_meta($chapter_post_id, '_chapter_order', (float) $chapter->chapter_number);

        $manga_category = $this->get_manga_category_id($chapter->manga_title);
        if ($manga_category) {
            wp_set_post_categories($chapter_post_id, [$manga_category]);
        }

        $wpdb->update(
            $wpdb->prefix . 'mcu_chapters',
            ['wp_post_id' => $chapter_post_id],
            ['id'         => $chapter_id],
            ['%d'], ['%d']
        );

        $this->push_mangareader_latest_update($manga_post_id, $chapter_post_id);
    }

    
    private function get_or_create_mangareader_manga($manga_id, $title, $slug) {
        global $wpdb;

        $stored = $wpdb->get_var($wpdb->prepare(
            "SELECT wp_post_id FROM {$wpdb->prefix}mcu_manga WHERE id = %d", $manga_id
        ));
        if ($stored && (int) $stored > 0) {

            $post = get_post((int) $stored);
            if ($post && $post->post_type === 'manga') {
                return (int) $stored;
            }
        }

        $existing = get_page_by_path($slug, OBJECT, 'manga');
        if ($existing) {
            $wpdb->update(
                $wpdb->prefix . 'mcu_manga',
                ['wp_post_id' => $existing->ID],
                ['id' => $manga_id],
                ['%d'], ['%d']
            );
            return $existing->ID;
        }

        $by_title = get_posts([
            'post_type'      => 'manga',
            'title'          => $title,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]);
        if ($by_title) {
            $wpdb->update(
                $wpdb->prefix . 'mcu_manga',
                ['wp_post_id' => $by_title[0]],
                ['id' => $manga_id],
                ['%d'], ['%d']
            );
            return $by_title[0];
        }

        $post_id = wp_insert_post([
            'post_title'  => $title,
            'post_name'   => $slug,
            'post_status' => 'publish',
            'post_type'   => 'manga',
            'post_author' => get_current_user_id() ?: 1,
        ]);

        if (is_wp_error($post_id) || !$post_id) return 0;

        $wpdb->update(
            $wpdb->prefix . 'mcu_manga',
            ['wp_post_id' => $post_id],
            ['id' => $manga_id],
            ['%d'], ['%d']
        );
        return $post_id;
    }

    
    private function get_manga_category_id($manga_title) {
        $term = get_term_by('name', $manga_title, 'category');
        return $term ? (int) $term->term_id : 0;
    }

    
    private function push_mangareader_latest_update($manga_post_id, $chapter_post_id = 0) {
        global $wpdb;

        $current_time     = current_time('mysql');
        $current_time_gmt = current_time('mysql', 1);

        $wpdb->update(
            $wpdb->posts,
            [
                'post_modified'     => $current_time,
                'post_modified_gmt' => $current_time_gmt,
                'post_date'         => $current_time,
                'post_date_gmt'     => $current_time_gmt,
            ],
            ['ID' => $manga_post_id],
            ['%s', '%s', '%s', '%s'],
            ['%d']
        );

        update_post_meta($manga_post_id, '_latest_update',      current_time('timestamp'));
        update_post_meta($manga_post_id, 'ts_edit_post_push_cb', $current_time);

        if ($chapter_post_id) {
            $chapter_number = get_post_meta($chapter_post_id, 'ero_chapter', true);
            if ($chapter_number) {
                update_post_meta($manga_post_id, '_latest_chapter',    $chapter_number);
                update_post_meta($manga_post_id, '_latest_chapter_id', $chapter_post_id);
            }
        }

        $chapter_count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta}
             WHERE meta_key = 'ero_seri' AND meta_value = %s",
            $manga_post_id
        ));
        if ($chapter_count > 0) {
            update_post_meta($manga_post_id, '_chapter_count', $chapter_count);
        }

        clean_post_cache($manga_post_id);
        wp_cache_delete($manga_post_id, 'posts');
        wp_cache_delete($manga_post_id, 'post_meta');

        delete_transient('manga_latest_updates');
        delete_transient('homepage_manga_list');
        delete_transient('latest_manga');

        $manga_post = get_post($manga_post_id);
        if ($manga_post) {
            do_action('save_post',       $manga_post_id, $manga_post, true);
            do_action('save_post_manga', $manga_post_id, $manga_post, true);
        }
    }

    private function sync_standard_pages($chapter_id, $manga_id) {
        global $wpdb;

        $chapter = $wpdb->get_row($wpdb->prepare(
            "SELECT c.*, m.title as manga_title, m.slug as manga_slug
             FROM {$wpdb->prefix}mcu_chapters c
             JOIN {$wpdb->prefix}mcu_manga m ON c.manga_id = m.id
             WHERE c.id = %d", $chapter_id
        ));
        if (!$chapter) return;

        $manga_page_id = $this->get_or_create_manga_page($manga_id, $chapter->manga_title, $chapter->manga_slug);
        if (!$manga_page_id) return;

        $chapter_title = 'Chapter ' . $chapter->chapter_number;
        if (!empty($chapter->title)) {
            $chapter_title .= ': ' . $chapter->title;
        }

        $chapter_slug = 'chapter-' . sanitize_title($chapter->chapter_number);

        $existing = get_posts([
            'post_type'      => 'page',
            'post_parent'    => $manga_page_id,
            'name'           => $chapter_slug,
            'posts_per_page' => 1,
        ]);

        if ($existing) {
            $page_id = $existing[0]->ID;
        } else {
            $content = sprintf(
                '<!-- wp:shortcode -->%s<!-- /wp:shortcode -->',
                '[mcu_reader id="' . $chapter_id . '"]'
            );

            $page_id = wp_insert_post([
                'post_title'   => $chapter_title,
                'post_name'    => $chapter_slug,
                'post_content' => $content,
                'post_status'  => 'publish',
                'post_type'    => 'page',
                'post_parent'  => $manga_page_id,
                'menu_order'   => (int) round((float) $chapter->chapter_number * 100),
            ]);

            if (!is_wp_error($page_id) && $page_id) {
                update_post_meta($page_id, '_mcu_manga_chapter', 1);
            }
        }

        if (is_wp_error($page_id) || !$page_id) return;

        $wpdb->update(
            $wpdb->prefix . 'mcu_chapters',
            ['wp_post_id' => $page_id],
            ['id'         => $chapter_id],
            ['%d'], ['%d']
        );

        $total_chapters = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}mcu_chapters WHERE manga_id = %d", $manga_id
        ));
        update_post_meta($manga_page_id, '_mcu_total_chapters', $total_chapters);
        update_post_meta($manga_page_id, '_mcu_last_updated', current_time('mysql'));
    }

    private function get_or_create_manga_page($manga_id, $title, $slug) {
        global $wpdb;

        $stored = $wpdb->get_var($wpdb->prepare(
            "SELECT wp_post_id FROM {$wpdb->prefix}mcu_manga WHERE id = %d", $manga_id
        ));

        if ($stored && (int) $stored > 0) {
            $this->update_manga_page_content((int) $stored, $manga_id);
            return (int) $stored;
        }

        $existing = get_page_by_path($slug, OBJECT, 'page');
        if ($existing) {
            $wpdb->update($wpdb->prefix . 'mcu_manga', ['wp_post_id' => $existing->ID], ['id' => $manga_id], ['%d'], ['%d']);
            $this->update_manga_page_content($existing->ID, $manga_id);
            return $existing->ID;
        }

        $manga = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mcu_manga WHERE id = %d", $manga_id));
        $description = $manga ? $manga->description : '';

        $content = $this->generate_manga_page_content($manga_id, $description);

        $page_id = wp_insert_post([
            'post_title'   => $title,
            'post_name'    => $slug,
            'post_content' => $content,
            'post_status'  => 'publish',
            'post_type'    => 'page',
        ]);

        if (is_wp_error($page_id) || !$page_id) return 0;

        update_post_meta($page_id, '_mcu_manga_page', 1);
        $wpdb->update($wpdb->prefix . 'mcu_manga', ['wp_post_id' => $page_id], ['id' => $manga_id], ['%d'], ['%d']);
        return $page_id;
    }

    private function update_manga_page_content($page_id, $manga_id) {
        global $wpdb;
        $manga = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}mcu_manga WHERE id = %d", $manga_id));
        if (!$manga) return;

        $content = $this->generate_manga_page_content($manga_id, $manga->description);
        wp_update_post([
            'ID'           => $page_id,
            'post_content' => $content,
        ]);
    }

    
    private function generate_manga_page_content($manga_id, $description = '') {
        global $wpdb;

        $chapters = $wpdb->get_results($wpdb->prepare(
            "SELECT c.*, c.wp_post_id
             FROM {$wpdb->prefix}mcu_chapters c
             WHERE c.manga_id = %d
             ORDER BY CAST(c.chapter_number AS DECIMAL(10,2)) ASC",
            $manga_id
        ));

        $content = '';

        if ($description) {
            $content .= '<!-- wp:paragraph --><p>' . esc_html($description) . '</p><!-- /wp:paragraph -->' . "\n\n";
        }

        $content .= '<!-- wp:heading --><h2 class="wp-block-heading">Chapters</h2><!-- /wp:heading -->' . "\n\n";

        if ($chapters) {

            $content .= '<!-- wp:list -->' . "\n" . '<ul class="wp-block-list">' . "\n";
            foreach ($chapters as $ch) {
                $ch_title = 'Chapter ' . $ch->chapter_number;
                if (!empty($ch->title)) $ch_title .= ': ' . $ch->title;

                if ($ch->wp_post_id) {
                    $ch_url = get_permalink($ch->wp_post_id);
                    $inner  = '<a href="' . esc_url($ch_url) . '">' . esc_html($ch_title) . '</a> (' . intval($ch->page_count) . ' pages)';
                } else {
                    $inner = esc_html($ch_title) . ' (' . intval($ch->page_count) . ' pages)';
                }

                $content .= '<!-- wp:list-item --><li>' . $inner . '</li><!-- /wp:list-item -->' . "\n";
            }
            $content .= '</ul>' . "\n" . '<!-- /wp:list -->';
        } else {
            $content .= '<!-- wp:paragraph --><p><em>No chapters uploaded yet.</em></p><!-- /wp:paragraph -->';
        }

        return $content;
    }

    private function sync_madara($chapter_id, $manga_id) {
        global $wpdb;

        $chapter = $wpdb->get_row($wpdb->prepare(
            "SELECT c.*, m.title as manga_title, m.slug as manga_slug
             FROM {$wpdb->prefix}mcu_chapters c
             JOIN {$wpdb->prefix}mcu_manga m ON c.manga_id = m.id
             WHERE c.id = %d", $chapter_id
        ));
        if (!$chapter) return;

        $pages = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}mcu_pages WHERE chapter_id = %d ORDER BY page_number ASC",
            $chapter_id
        ));

        $manga_post_id = $this->get_or_create_madara_manga($manga_id, $chapter->manga_title, $chapter->manga_slug);
        if (!$manga_post_id) return;

        $chapter_post_title = 'Chapter ' . $chapter->chapter_number;
        if (!empty($chapter->title)) {
            $chapter_post_title .= ': ' . $chapter->title;
        }

        $existing = get_posts([
            'post_type'   => 'chapter',
            'post_parent' => $manga_post_id,
            'meta_key'    => '_wp_manga_chapter_slug',
            'meta_value'  => 'chapter-' . sanitize_title($chapter->chapter_number),
            'numberposts' => 1,
        ]);

        if ($existing) {
            $chapter_post_id = $existing[0]->ID;
            $is_new_chapter  = false;
        } else {
            $chapter_post_id = wp_insert_post([
                'post_title'   => $chapter_post_title,
                'post_status'  => 'publish',
                'post_type'    => 'chapter',
                'post_parent'  => $manga_post_id,
                'menu_order'   => (int) round((float) $chapter->chapter_number * 100),
            ]);
            $is_new_chapter = true;
        }

        if (is_wp_error($chapter_post_id) || !$chapter_post_id) return;

        $images_data = [];
        foreach ($pages as $page) {
            $img_url = mcu_get_upload_url() . ($page->image_webp ?: $page->image_url);
            $images_data[] = [
                'chapter_img_id'   => $page->page_number,
                'chapter_img_page' => $page->page_number,
                'chapter_img_src'  => $img_url,
                'chapter_img_hash' => md5($img_url),
                'chapter_img_type' => 1,
            ];
        }

        update_post_meta($chapter_post_id, 'chapter_img_list',        $images_data);
        update_post_meta($chapter_post_id, '_wp_manga_chapter_number', $chapter->chapter_number);
        update_post_meta($chapter_post_id, '_wp_manga_chapter_slug',   'chapter-' . sanitize_title($chapter->chapter_number));
        update_post_meta($chapter_post_id, 'wp_manga_chapter_img_obj', $images_data);

        update_post_meta($manga_post_id, '_wp_manga_chapter_date', current_time('mysql'));

        if ($is_new_chapter) {
            update_post_meta($manga_post_id, '_wp_manga_chapter_count',
                (int) get_post_meta($manga_post_id, '_wp_manga_chapter_count', true) + 1);
        }

        $wpdb->update(
            $wpdb->prefix . 'mcu_chapters',
            ['wp_post_id' => $chapter_post_id],
            ['id'         => $chapter_id],
            ['%d'], ['%d']
        );
    }

    private function get_or_create_madara_manga($manga_id, $title, $slug) {
        global $wpdb;

        $stored = $wpdb->get_var($wpdb->prepare(
            "SELECT wp_post_id FROM {$wpdb->prefix}mcu_manga WHERE id = %d", $manga_id
        ));
        if ($stored && (int) $stored > 0) return (int) $stored;

        $existing_post = get_page_by_path($slug, OBJECT, 'wp-manga');
        if ($existing_post) {
            $wpdb->update($wpdb->prefix . 'mcu_manga', ['wp_post_id' => $existing_post->ID], ['id' => $manga_id], ['%d'], ['%d']);
            return $existing_post->ID;
        }

        $post_id = wp_insert_post([
            'post_title'  => $title,
            'post_name'   => $slug,
            'post_status' => 'publish',
            'post_type'   => 'wp-manga',
        ]);

        if (is_wp_error($post_id) || !$post_id) return 0;

        $wpdb->update($wpdb->prefix . 'mcu_manga', ['wp_post_id' => $post_id], ['id' => $manga_id], ['%d'], ['%d']);
        return $post_id;
    }

    private function sync_wp_manga($chapter_id, $manga_id) {
        $this->sync_madara($chapter_id, $manga_id);
    }

    private function sync_mangapress($chapter_id, $manga_id) {
        global $wpdb;

        $chapter = $wpdb->get_row($wpdb->prepare(
            "SELECT c.*, m.title as manga_title, m.slug as manga_slug
             FROM {$wpdb->prefix}mcu_chapters c
             JOIN {$wpdb->prefix}mcu_manga m ON c.manga_id = m.id
             WHERE c.id = %d", $chapter_id
        ));
        if (!$chapter) return;

        $pages = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}mcu_pages WHERE chapter_id = %d ORDER BY page_number ASC",
            $chapter_id
        ));

        $series_id = $this->get_or_create_mangapress_series($manga_id, $chapter->manga_title, $chapter->manga_slug);
        if (!$series_id) return;

        $first_page_done = false;

        foreach ($pages as $page) {
            $img_rel  = $page->image_webp ?: $page->image_url;
            $img_path = mcu_get_upload_dir() . ltrim($img_rel, '/');
            $img_url  = mcu_get_upload_url() . $img_rel;

            $existing_comic = get_posts([
                'post_type'      => 'mangapress_comic',
                'meta_query'     => [
                    ['key' => '_mangapress_chapter', 'value' => $chapter->chapter_number],
                    ['key' => '_mangapress_page',    'value' => $page->page_number],
                    ['key' => '_mangapress_comic_series', 'value' => $series_id],
                ],
                'posts_per_page' => 1,
                'fields'         => 'ids',
            ]);
            if ($existing_comic) {
                $comic_post_id = $existing_comic[0];
            } else {
                $comic_post_id = wp_insert_post([
                    'post_title'  => $chapter->manga_title . ' - Ch.' . $chapter->chapter_number . ' - Page ' . $page->page_number,
                    'post_status' => 'publish',
                    'post_type'   => 'mangapress_comic',
                ]);
            }

            if (!is_wp_error($comic_post_id)) {
                update_post_meta($comic_post_id, '_mangapress_comic_series',  $series_id);
                update_post_meta($comic_post_id, '_mangapress_chapter',       $chapter->chapter_number);
                update_post_meta($comic_post_id, '_mangapress_page',          $page->page_number);
                update_post_meta($comic_post_id, '_mangapress_comic_img_src', $img_url);

                if (file_exists($img_path) && !$first_page_done) {
                    $this->set_featured_image_from_local($comic_post_id, $img_path, basename($img_path));
                    $first_page_done = true;
                }
            }
        }
    }

    private function get_or_create_mangapress_series($manga_id, $title, $slug) {
        global $wpdb;

        $stored = $wpdb->get_var($wpdb->prepare(
            "SELECT wp_post_id FROM {$wpdb->prefix}mcu_manga WHERE id = %d", $manga_id
        ));
        if ($stored && (int) $stored > 0) return (int) $stored;

        $existing = get_page_by_path($slug, OBJECT, 'mangapress_series');
        if ($existing) {
            $wpdb->update($wpdb->prefix . 'mcu_manga', ['wp_post_id' => $existing->ID], ['id' => $manga_id], ['%d'], ['%d']);
            return $existing->ID;
        }

        $post_id = wp_insert_post([
            'post_title'  => $title,
            'post_name'   => $slug,
            'post_status' => 'publish',
            'post_type'   => 'mangapress_series',
        ]);

        if (is_wp_error($post_id)) return 0;
        $wpdb->update($wpdb->prefix . 'mcu_manga', ['wp_post_id' => $post_id], ['id' => $manga_id], ['%d'], ['%d']);
        return $post_id;
    }

    public function register_rest_routes() {
        register_rest_route('mcu/v1', '/manga', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_manga_list'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route('mcu/v1', '/manga/(?P<id>\d+)/chapters', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_chapters'],
            'permission_callback' => '__return_true',
        ]);
        register_rest_route('mcu/v1', '/chapters/(?P<id>\d+)/pages', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_pages'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function rest_get_manga_list($request) {
        global $wpdb;

        $per_page = min(100, max(1, (int)($request->get_param('per_page') ?: 20)));
        $page     = max(1, (int)($request->get_param('page') ?: 1));
        $offset   = ($page - 1) * $per_page;

        $manga = $wpdb->get_results($wpdb->prepare(
            "SELECT id, title, slug, description, created_at FROM {$wpdb->prefix}mcu_manga ORDER BY title ASC LIMIT %d OFFSET %d",
            $per_page, $offset
        ));
        foreach ($manga as &$m) {
            $m->chapter_count = (int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}mcu_chapters WHERE manga_id=%d", $m->id
            ));
        }
        $total = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}mcu_manga");
        $response = rest_ensure_response($manga);
        $response->header('X-WP-Total', $total);
        $response->header('X-WP-TotalPages', ceil($total / $per_page));
        return $response;
    }

    public function rest_get_chapters($request) {
        global $wpdb;
        $manga_id = (int)$request['id'];
        $chapters = $wpdb->get_results($wpdb->prepare(
            "SELECT id, chapter_number, title, page_count, uploaded_at, views
             FROM {$wpdb->prefix}mcu_chapters WHERE manga_id = %d ORDER BY CAST(chapter_number AS DECIMAL(10,2)) ASC",
            $manga_id
        ));
        if (!$chapters) return new WP_Error('not_found', 'No chapters found', ['status' => 404]);
        return rest_ensure_response($chapters);
    }

    public function rest_get_pages($request) {
        global $wpdb;
        $chapter_id = (int)$request['id'];

        $chapter = $wpdb->get_row($wpdb->prepare(
            "SELECT c.*, m.title as manga_title, m.slug as manga_slug
             FROM {$wpdb->prefix}mcu_chapters c
             JOIN {$wpdb->prefix}mcu_manga m ON c.manga_id = m.id
             WHERE c.id = %d", $chapter_id
        ));
        if (!$chapter) return new WP_Error('not_found', 'Chapter not found', ['status' => 404]);

        $pages = $wpdb->get_results($wpdb->prepare(
            "SELECT page_number, image_url, image_webp, width, height
             FROM {$wpdb->prefix}mcu_pages WHERE chapter_id = %d ORDER BY page_number ASC",
            $chapter_id
        ));

        $base_url  = mcu_get_upload_url();
        $upload_dir = mcu_get_upload_dir();
        $pages_out = [];
        foreach ($pages as $p) {

            $jpg_abs  = $upload_dir . ltrim($p->image_url, '/');
            $jpg_url  = file_exists($jpg_abs) ? $base_url . $p->image_url : null;

            $pages_out[] = [
                'page'     => $p->page_number,
                'url'      => $base_url . ($p->image_webp ?: $p->image_url),
                'url_jpg'  => $jpg_url,
                'url_webp' => $p->image_webp ? $base_url . $p->image_webp : null,
                'width'    => (int)$p->width,
                'height'   => (int)$p->height,
            ];
        }

        if (!is_user_logged_in() || !current_user_can('manage_options')) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}mcu_chapters SET views = views + 1 WHERE id = %d", $chapter_id
            ));
        }

        return rest_ensure_response([
            'manga_title'    => $chapter->manga_title,
            'manga_slug'     => $chapter->manga_slug,
            'chapter_number' => $chapter->chapter_number,
            'chapter_title'  => $chapter->title,
            'total_pages'    => count($pages_out),
            'pages'          => $pages_out,
        ]);
    }

    public function register_shortcodes() {
        add_shortcode('mcu_reader',  [$this, 'shortcode_reader']);
        add_shortcode('mcu_chapter', [$this, 'shortcode_reader']);
    }

    public function shortcode_reader($atts) {
        $atts = shortcode_atts([
            'manga'   => '',
            'chapter' => '',
            'id'      => 0,
            'style'   => 'scroll',
        ], $atts);

        global $wpdb;

        if ($atts['id']) {
            $chapter = $wpdb->get_row($wpdb->prepare(
                "SELECT c.*, m.id as manga_id, m.slug as manga_slug
                 FROM {$wpdb->prefix}mcu_chapters c
                 JOIN {$wpdb->prefix}mcu_manga m ON c.manga_id = m.id
                 WHERE c.id = %d", (int)$atts['id']
            ));
        } elseif ($atts['manga'] && $atts['chapter']) {
            $chapter = $wpdb->get_row($wpdb->prepare(
                "SELECT c.*, m.id as manga_id, m.slug as manga_slug
                 FROM {$wpdb->prefix}mcu_chapters c
                 JOIN {$wpdb->prefix}mcu_manga m ON c.manga_id = m.id
                 WHERE m.slug = %s AND c.chapter_number = %s",
                $atts['manga'], $atts['chapter']
            ));
        } else {
            return '<p class="mcu-error">Please specify manga and chapter attributes.</p>';
        }

        if (!$chapter) return '<p class="mcu-error">Chapter not found.</p>';

        $prev_ch = $wpdb->get_row($wpdb->prepare(
            "SELECT id, chapter_number, wp_post_id
             FROM {$wpdb->prefix}mcu_chapters
             WHERE manga_id = %d AND CAST(chapter_number AS DECIMAL(10,2)) < CAST(%s AS DECIMAL(10,2))
             ORDER BY CAST(chapter_number AS DECIMAL(10,2)) DESC LIMIT 1",
            $chapter->manga_id, $chapter->chapter_number
        ));

        $next_ch = $wpdb->get_row($wpdb->prepare(
            "SELECT id, chapter_number, wp_post_id
             FROM {$wpdb->prefix}mcu_chapters
             WHERE manga_id = %d AND CAST(chapter_number AS DECIMAL(10,2)) > CAST(%s AS DECIMAL(10,2))
             ORDER BY CAST(chapter_number AS DECIMAL(10,2)) ASC LIMIT 1",
            $chapter->manga_id, $chapter->chapter_number
        ));

        $pages = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}mcu_pages WHERE chapter_id = %d ORDER BY page_number ASC",
            $chapter->id
        ));

        if (!$pages) return '<p class="mcu-error">No pages found for this chapter.</p>';

        $base_url = mcu_get_upload_url();
        $style    = $atts['style'] === 'page' ? 'page' : 'scroll';

        $current_page_url = get_permalink() ?: home_url('/');
        $prev_url = '';
        $next_url = '';
        if ($prev_ch) {
            if ($prev_ch->wp_post_id) {
                $prev_url = get_permalink($prev_ch->wp_post_id);
            } else {

                $prev_url = add_query_arg(['mcu_manga' => $chapter->manga_slug, 'mcu_chapter' => $prev_ch->chapter_number], $current_page_url);
            }
        }
        if ($next_ch) {
            if ($next_ch->wp_post_id) {
                $next_url = get_permalink($next_ch->wp_post_id);
            } else {
                $next_url = add_query_arg(['mcu_manga' => $chapter->manga_slug, 'mcu_chapter' => $next_ch->chapter_number], $current_page_url);
            }
        }

        ob_start();
        ?>
        <div class="mcu-reader" data-style="<?= esc_attr($style) ?>" data-chapter="<?= esc_attr($chapter->id) ?>">

            <!-- Chapter Navigation Top -->
            <div class="mcu-chapter-nav" style="margin:0 auto 20px;max-width:800px;display:flex;justify-content:space-between;align-items:center;padding:12px;background:#f5f5f5;border-radius:4px;">
                <div>
                    <?php if ($prev_ch && $prev_url): ?>
                        <a href="<?= esc_url($prev_url) ?>" class="mcu-btn" style="display:inline-block;padding:8px 16px;background:#0073aa;color:#fff;text-decoration:none;border-radius:4px;">
                            &#8249; Chapter <?= esc_html($prev_ch->chapter_number) ?>
                        </a>
                    <?php else: ?>
                        <span class="mcu-btn" style="display:inline-block;padding:8px 16px;background:#ddd;color:#999;border-radius:4px;cursor:not-allowed;">
                            &#8249; <?= $prev_ch ? 'Chapter ' . esc_html($prev_ch->chapter_number) : 'No Previous' ?>
                        </span>
                    <?php endif; ?>
                </div>

                <div style="text-align:center;flex:1;margin:0 16px;">
                    <strong style="font-size:16px;">Chapter <?= esc_html($chapter->chapter_number) ?></strong>
                    <?php if ($chapter->title): ?>
                        <br><span style="color:#666;font-size:14px;"><?= esc_html($chapter->title) ?></span>
                    <?php endif; ?>
                </div>

                <div>
                    <?php if ($next_ch && $next_url): ?>
                        <a href="<?= esc_url($next_url) ?>" class="mcu-btn" style="display:inline-block;padding:8px 16px;background:#0073aa;color:#fff;text-decoration:none;border-radius:4px;">
                            Chapter <?= esc_html($next_ch->chapter_number) ?> &#8250;
                        </a>
                    <?php else: ?>
                        <span class="mcu-btn" style="display:inline-block;padding:8px 16px;background:#ddd;color:#999;border-radius:4px;cursor:not-allowed;">
                            <?= $next_ch ? 'Chapter ' . esc_html($next_ch->chapter_number) : 'No Next' ?> &#8250;
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($style === 'page'): ?>
                <!-- Page-by-page reader -->
                <div class="mcu-reader-nav mcu-reader-nav-top">
                    <button class="mcu-btn mcu-prev" disabled>&#8249; Prev Page</button>
                    <span class="mcu-page-indicator">1 / <?= count($pages) ?></span>
                    <button class="mcu-btn mcu-next">Next Page &#8250;</button>
                </div>
                <div class="mcu-pages-wrapper">
                    <?php foreach ($pages as $page_idx => $p): ?>
                        <div class="mcu-page" data-page="<?= intval($p->page_number) ?>" <?= $page_idx > 0 ? 'style="display:none"' : '' ?>>
                            <img src="<?= esc_url($base_url . ($p->image_webp ?: $p->image_url)) ?>"
                                 alt="Page <?= intval($p->page_number) ?>"
                                 width="<?= intval($p->width) ?>" height="<?= intval($p->height) ?>"
                                 loading="<?= $page_idx === 0 ? 'eager' : 'lazy' ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="mcu-reader-nav mcu-reader-nav-bottom">
                    <button class="mcu-btn mcu-prev" disabled>&#8249; Prev Page</button>
                    <span class="mcu-page-indicator">1 / <?= count($pages) ?></span>
                    <button class="mcu-btn mcu-next">Next Page &#8250;</button>
                </div>
            <?php else: ?>
                <!-- Scroll reader (default) -->
                <div class="mcu-scroll-wrapper">
                    <?php foreach ($pages as $scroll_idx => $p): ?>
                        <div class="mcu-page">
                            <img src="<?= esc_url($base_url . ($p->image_webp ?: $p->image_url)) ?>"
                                 alt="Page <?= intval($p->page_number) ?>"
                                 width="<?= intval($p->width) ?>" height="<?= intval($p->height) ?>"
                                 loading="<?= $scroll_idx === 0 ? 'eager' : 'lazy' ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Chapter Navigation Bottom -->
            <div class="mcu-chapter-nav" style="margin:20px auto 0;max-width:800px;display:flex;justify-content:space-between;align-items:center;padding:12px;background:#f5f5f5;border-radius:4px;">
                <div>
                    <?php if ($prev_ch && $prev_url): ?>
                        <a href="<?= esc_url($prev_url) ?>" class="mcu-btn" style="display:inline-block;padding:8px 16px;background:#0073aa;color:#fff;text-decoration:none;border-radius:4px;">
                            &#8249; Chapter <?= esc_html($prev_ch->chapter_number) ?>
                        </a>
                    <?php else: ?>
                        <span class="mcu-btn" style="display:inline-block;padding:8px 16px;background:#ddd;color:#999;border-radius:4px;cursor:not-allowed;">
                            &#8249; <?= $prev_ch ? 'Chapter ' . esc_html($prev_ch->chapter_number) : 'No Previous' ?>
                        </span>
                    <?php endif; ?>
                </div>

                <div>
                    <?php if ($next_ch && $next_url): ?>
                        <a href="<?= esc_url($next_url) ?>" class="mcu-btn" style="display:inline-block;padding:8px 16px;background:#0073aa;color:#fff;text-decoration:none;border-radius:4px;">
                            Chapter <?= esc_html($next_ch->chapter_number) ?> &#8250;
                        </a>
                    <?php else: ?>
                        <span class="mcu-btn" style="display:inline-block;padding:8px 16px;background:#ddd;color:#999;border-radius:4px;cursor:not-allowed;">
                            <?= $next_ch ? 'Chapter ' . esc_html($next_ch->chapter_number) : 'No Next' ?> &#8250;
                        </span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <style>
        /* Keluar dari padding/margin tema agar gambar rata kiri-kanan */
        .mcu-reader {
            margin-left: calc(-50vw + 50%);
            margin-right: calc(-50vw + 50%);
            width: 100vw;
            max-width: 100vw;
            text-align: center;
            font-family: sans-serif;
            box-sizing: border-box;
            overflow-x: hidden;
        }
        /* Navigasi tetap terbatas lebar agar nyaman */
        .mcu-reader .mcu-chapter-nav,
        .mcu-reader .mcu-reader-nav {
            max-width: 800px;
            margin-left: auto;
            margin-right: auto;
            box-sizing: border-box;
        }
        .mcu-scroll-wrapper .mcu-page { margin: 0; padding: 0; line-height: 0; }
        /* Gambar penuh lebar, tanpa sisa putih kiri-kanan */
        .mcu-reader img { width: 100%; max-width: 800px; height: auto; display: block; margin: 0 auto; }
        .mcu-reader-nav { margin: 12px 0; display: flex; justify-content: center; align-items: center; gap: 16px; }
        .mcu-btn { padding: 8px 20px; background: #222; color: #fff; border: none; border-radius: 4px; cursor: pointer; font-size: 15px; }
        .mcu-btn:disabled { opacity: .4; cursor: not-allowed; }
        .mcu-btn:not(:disabled):hover { background: #0073aa; }
        .mcu-page-indicator { font-size: 14px; min-width: 80px; }
        </style>

        <?php if ($style === 'page'): ?>
        <script>
        (function(){
            var readers = document.querySelectorAll('.mcu-reader[data-style="page"]');
            readers.forEach(function(reader){
                var pages = reader.querySelectorAll('.mcu-page');
                var navs  = reader.querySelectorAll('.mcu-reader-nav');
                var cur   = 0;
                function show(n){
                    pages[cur].style.display = 'none';
                    cur = n;
                    pages[cur].style.display = '';
                    navs.forEach(function(nav){
                        nav.querySelector('.mcu-prev').disabled = cur === 0;
                        nav.querySelector('.mcu-next').disabled = cur === pages.length - 1;
                        nav.querySelector('.mcu-page-indicator').textContent = (cur+1) + ' / ' + pages.length;
                    });
                    window.scrollTo(0, reader.getBoundingClientRect().top + window.scrollY - 20);
                }
                navs.forEach(function(nav){
                    nav.querySelector('.mcu-prev').addEventListener('click', function(){ if(cur>0) show(cur-1); });
                    nav.querySelector('.mcu-next').addEventListener('click', function(){ if(cur<pages.length-1) show(cur+1); });
                });
                document.addEventListener('keydown', function(e){
                    var tag = document.activeElement ? document.activeElement.tagName : '';
                    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
                    if(e.key==='ArrowLeft'  && cur>0)             show(cur-1);
                    if(e.key==='ArrowRight' && cur<pages.length-1) show(cur+1);
                });
            });
        })();
        </script>
        <?php endif; ?>

        <?php
        return ob_get_clean();
    }

    
    private function set_featured_image_from_local($post_id, $local_path, $filename) {
        if (!file_exists($local_path)) return;

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmp = wp_tempnam($filename);
        if (!copy($local_path, $tmp)) return;

        $file_array = [
            'name'     => $filename,
            'tmp_name' => $tmp,
        ];

        $attach_id = media_handle_sideload($file_array, $post_id);
        if (is_wp_error($attach_id)) {
            @unlink($tmp);
            return;
        }

        set_post_thumbnail($post_id, $attach_id);
    }
}

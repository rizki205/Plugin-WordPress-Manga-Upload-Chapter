<?php

class MCU_ZIP_Handler {

    
    public function process_zip($file, $manga_id, $chapter_number, $chapter_title = '', $options = []) {
        $result = ['success' => false, 'message' => '', 'chapter_id' => 0, 'page_count' => 0];

        if (!class_exists('ZipArchive')) {
            $result['message'] = 'ZipArchive PHP extension is required. Please install it on your server.';
            return $result;
        }

        try {
            $chapter_folder = $this->create_chapter_folder($manga_id, $chapter_number);
            if (!$chapter_folder) {
                throw new Exception('Failed to create chapter directory. Check write permissions.');
            }

            $temp_zip = $chapter_folder . '/temp_upload.zip';
            if (!move_uploaded_file($file['tmp_name'], $temp_zip)) {
                throw new Exception('Failed to save uploaded ZIP file.');
            }

            $zip = new ZipArchive();
            if ($zip->open($temp_zip) !== true) {
                throw new Exception('Could not open ZIP file. It may be corrupted.');
            }

            $image_files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $filename  = $zip->getNameIndex($i);
                $ext       = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                $basename  = basename($filename);

                if (empty($basename) || strpos($basename, '.') === 0) continue;
                if (in_array($ext, ['jpg','jpeg','png','gif','webp','bmp','tiff'])) {
                    $image_files[$i] = $basename;
                }
            }

            if (empty($image_files)) {
                $zip->close();
                throw new Exception('No image files found in ZIP archive.');
            }

            natsort($image_files);

            $page_count   = 0;
            $image_handler = new MCU_Image_Handler();
            $pages_data   = [];

            foreach ($image_files as $zip_index => $basename) {
                $page_number  = $page_count + 1;
                $page_padded  = str_pad($page_number, 3, '0', STR_PAD_LEFT);
                $ext          = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
                $out_filename = "page-{$page_padded}.{$ext}";
                $out_path     = $chapter_folder . '/' . $out_filename;

                $content = $zip->getFromIndex($zip_index);
                if ($content === false) continue;

                if (file_put_contents($out_path, $content) === false) continue;

                $finfo     = new finfo(FILEINFO_MIME_TYPE);
                $real_mime = $finfo->file($out_path);
                $allowed_image_mimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/tiff'];
                if (!in_array($real_mime, $allowed_image_mimes, true)) {
                    @unlink($out_path);
                    error_log('[MCU] ZIP: file ditolak karena MIME type tidak valid: ' . $real_mime . ' (' . $basename . ')');
                    continue;
                }

                $processed = $image_handler->process_image($out_path, $options);

                $upload_dir = mcu_get_upload_dir();
                $final_image_path = $out_path;
                $webp_rel = null;

                if (!empty($processed['webp'])) {
                    $webp_rel = str_replace($upload_dir, '', $processed['webp']);

                    if (file_exists($out_path)) @unlink($out_path);

                    $final_image_path = $processed['webp'];
                }

                $primary_image_rel = (!empty($webp_rel) && !file_exists($out_path))
                    ? $webp_rel
                    : str_replace($upload_dir, '', $out_path);

                $pages_data[] = [
                    'page_number' => $page_number,
                    'image_url'   => $primary_image_rel,
                    'image_webp'  => $webp_rel,
                    'file_size'   => file_exists($final_image_path) ? filesize($final_image_path) : 0,
                    'width'       => $processed['info']['width'] ?? 0,
                    'height'      => $processed['info']['height'] ?? 0,
                ];

                $page_count++;
            }

            $zip->close();

            if ($page_count === 0) {
                throw new Exception('No images could be extracted from ZIP.');
            }

            $chapter_id = $this->save_chapter_to_db($manga_id, $chapter_number, $chapter_title, $chapter_folder, $page_count);
            if (!$chapter_id) {
                throw new Exception('Failed to save to database. Chapter number may already exist.');
            }

            global $wpdb;
            foreach ($pages_data as $pg) {
                $wpdb->insert($wpdb->prefix . 'mcu_pages', [
                    'chapter_id'  => $chapter_id,
                    'page_number' => $pg['page_number'],
                    'image_url'   => $pg['image_url'],
                    'image_webp'  => $pg['image_webp'],
                    'file_size'   => $pg['file_size'],
                    'width'       => $pg['width'],
                    'height'      => $pg['height'],
                ], ['%d','%d','%s','%s','%d','%d','%d']);
            }

            $result['success']    = true;
            $result['message']    = "ZIP processed successfully. {$page_count} pages extracted.";
            $result['chapter_id'] = $chapter_id;
            $result['page_count'] = $page_count;

        } catch (Exception $e) {
            $result['message'] = $e->getMessage();
            error_log('[MCU] ZIP process error: ' . $e->getMessage());
        } finally {

            if (isset($temp_zip) && file_exists($temp_zip)) {
                @unlink($temp_zip);
            }
        }

        return $result;
    }

    private function create_chapter_folder($manga_id, $chapter_number) {
        $folder = mcu_get_upload_dir() . "manga-{$manga_id}/chapter-" . sanitize_title($chapter_number);

        if (is_dir($folder)) {
            global $wpdb;
            $exists_in_db = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}mcu_chapters WHERE manga_id=%d AND chapter_number=%s",
                $manga_id, $chapter_number
            ));
            if (!$exists_in_db) {
                $stale = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($stale as $f) {
                    $f->isDir() ? rmdir($f->getRealPath()) : unlink($f->getRealPath());
                }
            }
        }

        if (!file_exists($folder) && !wp_mkdir_p($folder)) return false;
        return $folder;
    }

    private function save_chapter_to_db($manga_id, $chapter_number, $chapter_title, $folder_path, $page_count) {
        global $wpdb;
        $rel_path = str_replace(mcu_get_upload_dir(), '', $folder_path);
        $result = $wpdb->insert($wpdb->prefix . 'mcu_chapters', [
            'manga_id'       => $manga_id,
            'chapter_number' => $chapter_number,
            'title'          => $chapter_title,
            'page_count'     => $page_count,
            'folder_path'    => $rel_path,
        ], ['%d','%s','%s','%d','%s']);
        return $result ? $wpdb->insert_id : 0;
    }
}

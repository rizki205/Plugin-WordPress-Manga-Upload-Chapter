<?php

class MCU_PDF_Handler {

    
    public function process_pdf($file, $manga_id, $chapter_number, $chapter_title = '', $options = []) {
        $result = ['success' => false, 'message' => '', 'chapter_id' => 0, 'page_count' => 0];

        try {

            $chapter_folder = $this->create_chapter_folder($manga_id, $chapter_number);
            if (!$chapter_folder) {
                throw new Exception('Failed to create chapter directory. Check write permissions on uploads folder.');
            }

            $temp_pdf = $chapter_folder . '/temp_upload.pdf';
            if (!move_uploaded_file($file['tmp_name'], $temp_pdf)) {
                throw new Exception('Failed to save uploaded file. Check server permissions.');
            }

            if (extension_loaded('imagick')) {
                $do_split = isset($options['split']) ? (bool) $options['split'] : true;
                if ($do_split) {
                    $page_count = $this->pdf_to_images_imagick($temp_pdf, $chapter_folder, $options);
                } else {

                    $page_count = $this->pdf_to_images_imagick($temp_pdf, $chapter_folder, array_merge($options, ['max_pages' => 1]));
                    error_log('[MCU] PDF split disabled — only the first page of the PDF was saved. Enable "Auto-split PDF" to extract all pages.');
                }
            } else {
                throw new Exception('Imagick PHP extension is required to process PDF files. Please install it on your server.');
            }

            if ($page_count === 0) {
                throw new Exception('No pages could be extracted from the PDF. The file may be corrupted or password-protected.');
            }

            $chapter_id = $this->save_chapter_to_db($manga_id, $chapter_number, $chapter_title, $chapter_folder, $page_count);
            if (!$chapter_id) {
                throw new Exception('Failed to save chapter to database. Chapter with this number may already exist.');
            }

            $this->process_and_save_pages($chapter_id, $chapter_folder, $options);

            global $wpdb;
            $actual_count = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}mcu_pages WHERE chapter_id = %d", $chapter_id
            ));
            if ($actual_count !== $page_count) {
                $wpdb->update(
                    $wpdb->prefix . 'mcu_chapters',
                    ['page_count' => $actual_count],
                    ['id'         => $chapter_id],
                    ['%d'], ['%d']
                );
                $page_count = $actual_count;
            }

            if (file_exists($temp_pdf)) @unlink($temp_pdf);

            $result['success']    = true;
            $result['message']    = "Chapter {$chapter_number} uploaded successfully! {$page_count} pages extracted.";
            $result['chapter_id'] = $chapter_id;
            $result['page_count'] = $page_count;

        } catch (Exception $e) {
            $result['message'] = $e->getMessage();
            error_log('[MCU] PDF process error: ' . $e->getMessage());
        }

        return $result;
    }

    
    private function pdf_to_images_imagick($pdf_path, $output_folder, $options) {
        $quality   = $options['quality'] ?? 85;
        $max_width = $options['max_width'] ?? 1200;
        $max_height = $options['max_height'] ?? 0;
        $max_pages = $options['max_pages'] ?? 0;

        try {
            $imagick = new Imagick();
            $imagick->setResolution(150, 150);

            $imagick->setBackgroundColor(new ImagickPixel('white'));
            $imagick->readImage($pdf_path);

            $page_count = $imagick->getNumberImages();
            if ($page_count === 0) return 0;

            if ($max_pages > 0) $page_count = min($page_count, $max_pages);

            for ($i = 0; $i < $page_count; $i++) {
                $imagick->setIteratorIndex($i);
                $page = $imagick->getImage();

                $page->setImageBackgroundColor(new ImagickPixel('white'));
                $page = $page->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                $page->setImageFormat('jpg');
                $page->setImageCompressionQuality($quality);

                if ($max_width > 0 || $max_height > 0) {
                    $w = $page->getImageWidth();
                    $h = $page->getImageHeight();
                    $needs_resize = ($max_width > 0 && $w > $max_width) || ($max_height > 0 && $h > $max_height);
                    if ($needs_resize) {

                        $page->resizeImage(
                            $max_width > 0 ? $max_width : 0,
                            $max_height > 0 ? $max_height : 0,
                            Imagick::FILTER_LANCZOS, 1, true
                        );
                    }
                }

                $page_num  = str_pad($i + 1, 3, '0', STR_PAD_LEFT);
                $out_path  = $output_folder . "/page-{$page_num}.jpg";
                $page->writeImage($out_path);
                $page->destroy();
            }

            $imagick->clear();
            $imagick->destroy();
            return $page_count;

        } catch (ImagickException $e) {
            error_log('[MCU] Imagick PDF error: ' . $e->getMessage());
            return 0;
        }
    }

    
    private function process_and_save_pages($chapter_id, $folder, $options) {
        global $wpdb;
        $pages_table = $wpdb->prefix . 'mcu_pages';
        $upload_dir  = mcu_get_upload_dir();
        $image_handler = new MCU_Image_Handler();

        $stale_webp = glob($folder . '/page-*.webp');
        if ($stale_webp) {
            foreach ($stale_webp as $f) @unlink($f);
        }

        $images = [];
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $ext) {
            $found = glob($folder . '/page-*.' . $ext);
            if ($found) $images = array_merge($images, $found);
        }
        if (!$images) return;

        natsort($images);
        $images = array_values($images);

        foreach ($images as $idx => $image_path) {
            $page_number = $idx + 1;

            $processed = $image_handler->process_image($image_path, $options);

            $rel_path  = str_replace($upload_dir, '', $image_path);
            $webp_path = null;

            $file_size = file_exists($image_path) ? filesize($image_path) : 0;

            if (!empty($processed['webp'])) {
                $webp_path = str_replace($upload_dir, '', $processed['webp']);

                $file_size = file_exists($processed['webp']) ? filesize($processed['webp']) : $file_size;
                if (file_exists($image_path)) @unlink($image_path);
            }

            $primary_rel = (!empty($webp_path) && !file_exists($image_path))
                ? $webp_path
                : $rel_path;

            $wpdb->insert($pages_table, [
                'chapter_id'  => $chapter_id,
                'page_number' => $page_number,
                'image_url'   => $primary_rel,
                'image_webp'  => $webp_path,
                'file_size'   => $file_size,
                'width'       => $processed['info']['width'] ?? 0,
                'height'      => $processed['info']['height'] ?? 0,
            ], ['%d','%d','%s','%s','%d','%d','%d']);
        }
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
        $chapters_table = $wpdb->prefix . 'mcu_chapters';
        $rel_path = str_replace(mcu_get_upload_dir(), '', $folder_path);

        $result = $wpdb->insert($chapters_table, [
            'manga_id'       => $manga_id,
            'chapter_number' => $chapter_number,
            'title'          => $chapter_title,
            'page_count'     => $page_count,
            'folder_path'    => $rel_path,
        ], ['%d','%s','%s','%d','%s']);

        return $result ? $wpdb->insert_id : 0;
    }
}

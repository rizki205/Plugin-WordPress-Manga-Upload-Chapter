<?php

class MCU_Image_Handler {

    private $has_imagick;
    private $has_gd;

    public function __construct() {
        $this->has_imagick = extension_loaded('imagick');
        $this->has_gd      = extension_loaded('gd') && function_exists('imagecreatefromjpeg');
    }

    
    public function process_image($image_path, $options = []) {
        $defaults = [
            'webp'           => true,
            'compress'       => true,
            'quality'        => 85,
            'max_width'      => 1200,
            'max_height'     => 1800,
            'strip_metadata' => true,
        ];
        $options = array_merge($defaults, $options);

        if (!file_exists($image_path)) {
            return ['success' => false, 'error' => 'File not found', 'info' => ['width'=>0,'height'=>0]];
        }

        $info     = $this->get_image_info($image_path);
        $webp_out = null;

        $over_width  = $options['max_width']  > 0 && $info['width']  > $options['max_width'];
        $over_height = $options['max_height'] > 0 && $info['height'] > $options['max_height'];
        if ($over_width || $over_height) {
            $this->resize_image($image_path, $options['max_width'], $options['max_height']);
            $info = $this->get_image_info($image_path);
        }

        if ($options['strip_metadata'] && $this->has_imagick) {
            $this->strip_metadata_imagick($image_path);
        }

        if ($options['compress']) {
            $this->compress_image($image_path, $options['quality']);
        }

        if ($options['webp']) {
            $ext = strtolower(pathinfo($image_path, PATHINFO_EXTENSION));
            if ($ext !== 'webp') {
                $webp_out = $this->convert_to_webp($image_path, $options['quality']);
            }

        }

        return [
            'success' => true,
            'original'=> $image_path,
            'webp'    => $webp_out,
            'size'    => file_exists($image_path) ? filesize($image_path) : 0,
            'info'    => $info,
        ];
    }

    public function get_image_info($image_path) {
        if ($this->has_imagick) {
            try {
                $im = new Imagick($image_path);
                $info = [
                    'width'  => $im->getImageWidth(),
                    'height' => $im->getImageHeight(),
                    'format' => strtolower($im->getImageFormat()),
                    'size'   => filesize($image_path),
                ];
                $im->destroy();
                return $info;
            } catch (Exception $e) {}
        }
        if ($this->has_gd) {
            $d = @getimagesize($image_path);
            if ($d) return ['width'=>$d[0], 'height'=>$d[1], 'format'=>image_type_to_extension($d[2],false), 'size'=>filesize($image_path)];
        }
        return ['width'=>0,'height'=>0,'format'=>'unknown','size'=>0];
    }

    private function resize_image($path, $max_w, $max_h = 0) {
        if ($this->has_imagick) {
            $this->resize_imagick($path, $max_w, $max_h);
        } elseif ($this->has_gd) {
            $this->resize_gd($path, $max_w, $max_h);
        }
    }

    private function resize_imagick($path, $max_w, $max_h) {
        try {
            $im = new Imagick($path);
            $w  = $im->getImageWidth();
            $h  = $im->getImageHeight();
            if ($max_h > 0) {
                $ratio = min($max_w / $w, $max_h / $h);
            } else {
                $ratio = $max_w / $w;
            }
            $nw = max(1, (int)round($w * $ratio));
            $nh = max(1, (int)round($h * $ratio));
            $im->resizeImage($nw, $nh, Imagick::FILTER_LANCZOS, 1);
            $im->writeImage($path);
            $im->destroy();
        } catch (Exception $e) { error_log('[MCU] Imagick resize: ' . $e->getMessage()); }
    }

    private function resize_gd($path, $max_w, $max_h) {
        try {
            $info = @getimagesize($path);
            if (!$info) return;
            [$w, $h, $type] = [$info[0], $info[1], $info[2]];
            $ratio = $max_h > 0 ? min($max_w/$w, $max_h/$h) : $max_w/$w;
            $nw = max(1,(int)round($w*$ratio));
            $nh = max(1,(int)round($h*$ratio));
            $src = $this->gd_create($path, $type);
            if (!$src) return;
            $dst = imagecreatetruecolor($nw, $nh);
            if ($type === IMAGETYPE_PNG || $type === IMAGETYPE_GIF) {
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
            }
            imagecopyresampled($dst, $src, 0,0,0,0, $nw,$nh,$w,$h);
            $this->gd_save($dst, $path, $type, 90);
            imagedestroy($src);
            imagedestroy($dst);
        } catch (Exception $e) { error_log('[MCU] GD resize: ' . $e->getMessage()); }
    }

    private function compress_image($path, $quality) {
        if ($this->has_imagick) {
            try {
                $im = new Imagick($path);
                $im->setImageCompressionQuality($quality);
                $im->writeImage($path);
                $im->destroy();
            } catch (Exception $e) { error_log('[MCU] Imagick compress: ' . $e->getMessage()); }
        } elseif ($this->has_gd) {
            $info = @getimagesize($path);
            if (!$info) return;
            $src = $this->gd_create($path, $info[2]);
            if ($src) {
                $this->gd_save($src, $path, $info[2], $quality);
                imagedestroy($src);
            }
        }
    }

    private function strip_metadata_imagick($path) {
        try {
            $im = new Imagick($path);
            $im->stripImage();
            $im->writeImage($path);
            $im->destroy();
        } catch (Exception $e) {}
    }

    public function convert_to_webp($path, $quality = 85) {

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'webp') {

            return null;
        }
        $webp = preg_replace('/\.(jpg|jpeg|png|gif|bmp|tiff)$/i', '.webp', $path);

        if ($webp === $path) {
            $webp = $path . '.webp';
        }
        if ($this->has_imagick) {
            return $this->webp_imagick($path, $webp, $quality);
        } elseif ($this->has_gd && function_exists('imagewebp')) {
            return $this->webp_gd($path, $webp, $quality);
        }
        return null;
    }

    private function webp_imagick($src, $dst, $quality) {
        try {
            $im = new Imagick($src);
            $im->setImageFormat('webp');
            $im->setOption('webp:method', '6');
            $im->setImageCompressionQuality($quality);
            $im->writeImage($dst);
            $im->destroy();
            return file_exists($dst) ? $dst : null;
        } catch (Exception $e) {
            error_log('[MCU] Imagick WebP: ' . $e->getMessage());
            return null;
        }
    }

    private function webp_gd($src, $dst, $quality) {
        try {
            $info = @getimagesize($src);
            if (!$info) return null;
            $im = $this->gd_create($src, $info[2]);
            if (!$im) return null;
            if (!imageistruecolor($im)) {
                $tc = imagecreatetruecolor($info[0], $info[1]);
                imagecopy($tc, $im, 0,0,0,0,$info[0],$info[1]);
                imagedestroy($im);
                $im = $tc;
            }
            imagewebp($im, $dst, $quality);
            imagedestroy($im);
            return file_exists($dst) ? $dst : null;
        } catch (Exception $e) {
            error_log('[MCU] GD WebP: ' . $e->getMessage());
            return null;
        }
    }

    private function gd_create($path, $type) {
        switch ($type) {
            case IMAGETYPE_JPEG: return @imagecreatefromjpeg($path);
            case IMAGETYPE_PNG:  return @imagecreatefrompng($path);
            case IMAGETYPE_GIF:  return @imagecreatefromgif($path);
            case IMAGETYPE_BMP:  return function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : null;

            case IMAGETYPE_WEBP: return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null;
            default: return null;
        }
    }

    private function gd_save($im, $path, $type, $quality = 90) {
        switch ($type) {
            case IMAGETYPE_JPEG: imagejpeg($im, $path, $quality); break;
            case IMAGETYPE_PNG:  imagepng($im, $path, (int)round((100-$quality)/10)); break;
            case IMAGETYPE_GIF:  imagegif($im, $path); break;
        }
    }
}

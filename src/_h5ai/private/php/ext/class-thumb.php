<?php

class Thumb {
    public const CACHE = 'thumbs-v2';
    public const MAX_IMAGE_BYTES = 12 * 1024 * 1024;
    public const MAX_IMAGE_PIXELS = 16000000;
    private const MAX_ARCHIVE_BYTES = 256 * 1024 * 1024;
    private const MAX_DOCUMENT_BYTES = 32 * 1024 * 1024;
    private const MAX_ARCHIVE_ENTRIES = 4096;
    private const IMAGE_EXTENSIONS = ['jpg', 'jpe', 'jpeg', 'jp2', 'jpx', 'tiff', 'tif', 'webp', 'ico', 'png', 'bmp', 'gif'];
    private const VIDEO_FORMATS = 'avi,asf,flv,matroska,webm,mov,mpeg,mpegts,ogg,rm,swf';
    private const GROUPS = [
        'img' => ['img', 'img-bmp', 'img-gif', 'img-ico', 'img-jpg', 'img-png', 'img-raw', 'img-svg', 'img-tiff'],
        'mov' => ['vid-avi', 'vid-flv', 'vid-mkv', 'vid-mov', 'vid-mp4', 'vid-mpg', 'vid-rm', 'vid-swf', 'vid-ts', 'vid-webm', 'vid-wmv'],
        'doc' => ['x-pdf', 'x-ps'],
        'ar' => ['ar-zip', 'ar-rar', 'ar-cbr']
    ];

    private $context;
    private $setup;
    private $source;
    private $db;

    public function __construct($context, $source, $db) {
        $this->context = $context;
        $this->setup = $context->get_setup();
        $this->source = $source;
        $this->db = $db;
    }

    public function thumb($width, $height, $deadline) {
        $stat = @stat($this->source);
        if (!$stat || microtime(true) >= $deadline) {
            return [null, null];
        }

        $settings = $this->context->query_option('thumbnails', []);
        $key = hash('sha256', serialize([$this->source, $stat['size'], $stat['mtime'], $stat['ctime'], $width, $height, $settings]));
        $directory = $this->setup->get('CACHE_PUB_PATH') . '/' . self::CACHE;
        $name = $key . '.jpg';
        $file = $directory . '/' . $name;
        $href = $this->setup->get('CACHE_PUB_HREF') . self::CACHE . '/' . $name;
        $cached = $this->db->select($key);
        if ($cached !== null && is_file($file)) {
            return [$href, $cached['type']];
        }
        if ($cached !== null && !$cached['made']) {
            return [null, $cached['type']];
        }

        [$type, $group, $mime] = $this->detect_type();
        if ($group === null || !$this->type_allowed($type, $group, $settings)) {
            $this->db->insert($key, $type, false);
            return [null, $type];
        }
        if (is_file($file)) {
            return [$href, $type];
        }

        $input = match ($group) {
            'img' => $stat['size'] <= self::MAX_IMAGE_BYTES ? @fopen($this->source, 'rb') : false,
            'ar' => $stat['size'] <= self::MAX_ARCHIVE_BYTES ? $this->open_archive_image($type, $deadline) : false,
            'doc' => $stat['size'] <= self::MAX_DOCUMENT_BYTES ? $this->convert_document($mime, $deadline) : false,
            'mov' => $this->capture_video($type, $deadline)
        };
        $image = new Image($group === 'img' ? $this->source : null);
        $decoded = false;
        if (is_resource($input)) {
            try {
                if ($group === 'img' && !empty($settings['exif']) && function_exists('exif_thumbnail')) {
                    $embedded = @exif_thumbnail($input);
                    if (is_string($embedded) && strlen($embedded) <= self::MAX_IMAGE_BYTES) {
                        $decoded = $image->set_source_bytes($embedded);
                    }
                }
                $decoded = $decoded || (microtime(true) < $deadline && $image->set_source_data($input));
            } finally {
                fclose($input);
            }
        }
        if (!$decoded) {
            $this->db->insert($key, $type, false);
            return [null, $type];
        }
        if ($group === 'img' && !empty($settings['exif'])) {
            $image->normalize_exif_orientation();
        }

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return [null, $type];
        }
        $image->thumb($width, $height);
        $temp = tempnam($directory, '.thumb-');
        if ($temp === false) {
            return [null, $type];
        }
        try {
            if (!$image->save_dest_jpeg($temp) || !@rename($temp, $file)) {
                return [is_file($file) ? $href : null, $type];
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
        $this->db->insert($key, $type, true);
        return [$href, $type];
    }

    private function detect_type() {
        $mime = $this->setup->get('HAS_PHP_FILEINFO') ? Util::get_mimetype($this->source) : false;
        if ($mime === false || $mime === 'application/octet-stream') {
            $image = @getimagesize($this->source);
            $mime = $image['mime'] ?? '';
        }
        $types = $this->context->get_types();
        foreach ($types as $type => $definition) {
            foreach ($definition['mime'] ?? [] as $signature) {
                if (!str_contains($mime, $signature)) {
                    continue;
                }
                foreach (self::GROUPS as $group => $members) {
                    if (in_array($type, $members, true)) {
                        return [$type, $group, $mime];
                    }
                }
            }
        }
        return [null, null, $mime];
    }

    private function type_allowed($type, $group, $settings) {
        $blocked = (array) ($settings['blocklist'] ?? []);
        $enabled_types = (array) ($settings[$group] ?? self::GROUPS[$group]);
        return !in_array($type, $blocked, true) && in_array($type, $enabled_types, true);
    }

    private function copy_archive_image($input) {
        if (!is_resource($input)) {
            return false;
        }
        $output = tmpfile();
        try {
            if ($output === false) {
                return false;
            }
            $bytes = stream_copy_to_stream($input, $output, self::MAX_IMAGE_BYTES + 1);
            if ($bytes === false || $bytes === 0 || $bytes > self::MAX_IMAGE_BYTES) {
                fclose($output);
                return false;
            }
            rewind($output);
            return $output;
        } finally {
            fclose($input);
        }
    }

    private function is_archive_image($name, $size) {
        return $size > 0 && $size <= self::MAX_IMAGE_BYTES
            && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true);
    }

    private function open_archive_image($type, $deadline) {
        if ($type === 'ar-rar' && $this->setup->get('HAS_PHP_RAR')) {
            $rar = @RarArchive::open($this->source);
            if (!$rar) {
                return false;
            }
            try {
                $count = 0;
                foreach ($rar as $entry) {
                    if (++$count > self::MAX_ARCHIVE_ENTRIES || microtime(true) >= $deadline) {
                        break;
                    }
                    if (!$entry->isDirectory() && $this->is_archive_image($entry->getName(), $entry->getUnpackedSize())) {
                        return $this->copy_archive_image($entry->getStream());
                    }
                }
                return false;
            } finally {
                $rar->close();
            }
        }

        if (!$this->setup->get('HAS_PHP_ZIP') || $type === 'ar-rar') {
            return false;
        }
        $zip = new ZipArchive();
        if (@$zip->open($this->source, ZipArchive::RDONLY) !== true) {
            return false;
        }
        try {
            $limit = min($zip->numFiles, self::MAX_ARCHIVE_ENTRIES);
            for ($i = 0; $i < $limit && microtime(true) < $deadline; $i++) {
                $entry = $zip->statIndex($i);
                if ($entry && $this->is_archive_image($entry['name'], $entry['size'])) {
                    return $this->copy_archive_image($zip->getStreamIndex($i));
                }
            }
            return false;
        } finally {
            $zip->close();
        }
    }

    private function convert_document($mime, $deadline) {
        if ($mime !== 'application/pdf' && $mime !== 'application/postscript') {
            return false;
        }
        $format = $mime === 'application/pdf' ? 'PDF' : 'PS';
        if ($this->setup->get('HAS_CMD_GM')) {
            $cmd = ['gm', 'convert'];
        } elseif ($this->setup->get('HAS_CMD_CONVERT')) {
            $cmd = ['convert'];
        } else {
            return false;
        }
        $cmd = array_merge($cmd, ['-limit', 'memory', '64MiB', '-limit', 'map', '128MiB',
            '-limit', 'disk', '256MiB', '-density', '96', $format . ':-[0]', '-thumbnail', '512x512>', '-strip', 'JPEG:-']);
        return Util::capture_process($cmd, $this->source, $deadline, self::MAX_IMAGE_BYTES);
    }

    private function capture_video($type, $deadline) {
        if ($this->setup->get('HAS_CMD_FFMPEG') && $this->setup->get('HAS_CMD_FFPROBE')) {
            $probe = 'ffprobe';
            $convert = 'ffmpeg';
        } elseif ($this->setup->get('HAS_CMD_AVCONV') && $this->setup->get('HAS_CMD_AVPROBE')) {
            $probe = 'avprobe';
            $convert = 'avconv';
        } else {
            return false;
        }
        $formats = ['-protocol_whitelist', 'file,pipe', '-format_whitelist', self::VIDEO_FORMATS];
        $cmd = array_merge([$probe, '-v', 'error'], $formats, [
            '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $this->source
        ]);
        $result = Util::capture_process($cmd, null, min($deadline, microtime(true) + 3), 4096);
        $duration = null;
        if (is_resource($result)) {
            $duration = trim(stream_get_contents($result));
            fclose($result);
        }
        $seek = $this->video_seek($duration);
        $seek_args = ['-ss', $seek];
        $source = ['-i', $this->source];
        $input = $type === 'vid-swf' ? array_merge($source, $seek_args) : array_merge($seek_args, $source);
        $cmd = array_merge([$convert, '-v', 'error', '-nostdin', '-threads', '1', '-max_pixels', (string) self::MAX_IMAGE_PIXELS],
            $formats, $input, ['-an', '-vframes', '1', '-vf', 'scale=512:512:force_original_aspect_ratio=decrease',
                '-c:v', 'mjpeg', '-f', 'image2pipe', 'pipe:1']);
        return Util::capture_process($cmd, null, min($deadline, microtime(true) + 5), self::MAX_IMAGE_BYTES);
    }

    private function video_seek($duration) {
        if (!is_numeric($duration) || !is_finite((float) $duration) || (float) $duration <= 0) {
            return '0';
        }
        $fraction = (float) $duration < 20 ? 0.5
            : max(0, min(99, (float) $this->context->query_option('thumbnails.seek', 50))) / 100;
        return sprintf('%.3F', (float) $duration * $fraction);
    }
}
class Image {
    private $source_file;
    private $source;
    private $width;
    private $height;
    private $dest;

    public function __construct($filename = null) {
        $this->source_file = null;
        $this->source = null;
        $this->width = null;
        $this->height = null;

        $this->dest = null;

        $this->source_file = $filename;
    }

    public function __destruct() {
        $this->release_source();
        $this->release_dest();
    }

    public function set_source_data($fp) {
        rewind($fp);
        $bytes = stream_get_contents($fp, Thumb::MAX_IMAGE_BYTES + 1);
        return is_string($bytes) && $this->set_source_bytes($bytes);
    }

    public function set_source_bytes($bytes) {
        if ($bytes === '' || strlen($bytes) > Thumb::MAX_IMAGE_BYTES) {
            return false;
        }
        $size = @getimagesizefromstring($bytes);
        if (!$size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > Thumb::MAX_IMAGE_PIXELS) {
            return false;
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) {
            return false;
        }
        $this->release_dest();
        $this->source = $source;
        $this->width = imagesx($source);
        $this->height = imagesy($source);
        return true;
    }

    public function save_dest_jpeg($filename, $quality = 80) {
        if ($this->dest === null || !@imagejpeg($this->dest, $filename, $quality)) {
            return false;
        }
        @chmod($filename, 0644);
        return filesize($filename) > 0;
    }

    public function release_dest() {
        if (!is_null($this->dest)) {
            $this->dest = null;
        }
    }

    public function release_source() {
        if (!is_null($this->source)) {
            $this->source_file = null;
            $this->source = null;
            $this->width = null;
            $this->height = null;
        }
    }

    public function thumb($width, $height) {
        if (is_null($this->source)) {
            return;
        }

        $src_r = 1.0 * $this->width / $this->height;

        if ($height == 0) {
            if ($src_r >= 1) {
                $height = 1.0 * $width / $src_r;
            } else {
                $height = $width;
                $width = 1.0 * $height * $src_r;
            }
            if ($width > $this->width) {
                $width = $this->width;
                $height = $this->height;
            }
        }

        $ratio = 1.0 * $width / $height;

        if ($src_r <= $ratio) {
            $src_w = $this->width;
            $src_h = $src_w / $ratio;
            $src_x = 0;
        } else {
            $src_h = $this->height;
            $src_w = $src_h * $ratio;
            $src_x = 0.5 * ($this->width - $src_w);
        }

        $width = intval($width);
        $height = intval($height);
        $src_x = intval($src_x);
        $src_w = intval($src_w);
        $src_h = intval($src_h);

        $this->dest = imagecreatetruecolor($width, $height);
        $icol = imagecolorallocate($this->dest, 255, 255, 255);
        imagefill($this->dest, 0, 0, $icol);
        imagecopyresampled($this->dest, $this->source, 0, 0, $src_x, 0, $width, $height, $src_w, $src_h);
    }

    public function rotate($angle) {
        if (is_null($this->source) || ($angle !== 90 && $angle !== 180 && $angle !== 270)) {
            return;
        }

        $rotated = imagerotate($this->source, $angle, 0);
        if ($rotated === false) {
            return;
        }
        $this->source = $rotated;
        if ( $angle === 90 || $angle === 270 ) {
            list($this->width, $this->height) = [$this->height, $this->width];
        }
    }

    public function normalize_exif_orientation($exif_source_file = null) {
        if (is_null($this->source) || !function_exists('exif_read_data')) {
            return;
        }

        if ($exif_source_file === null) {
            $exif_source_file = $this->source_file;
        }

        $exif = @exif_read_data($exif_source_file);
        switch ($exif['Orientation'] ?? null) {
            case 3:
                $this->rotate(180);
                break;
            case 6:
                $this->rotate(270);
                break;
            case 8:
                $this->rotate(90);
                break;
        }
    }
}

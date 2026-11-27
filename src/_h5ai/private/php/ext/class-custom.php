<?php

class Custom {
    private static $EXTENSIONS = ['html', 'md'];
    private const MAX_FRAGMENT_BYTES = 512 * 1024;
    private $context;

    public function __construct($context) {
        $this->context = $context;
    }

    private function read_custom_file($path, $name, &$content, &$type) {
        $file_prefix = $this->context->get_setup()->get('FILE_PREFIX');

        foreach (Custom::$EXTENSIONS as $ext) {
            $file = $path . '/' . $file_prefix . '.' . $name . '.' . $ext;
            if (is_file($file) && !is_link($file)) {
                $candidate = @file_get_contents($file, false, null, 0, self::MAX_FRAGMENT_BYTES + 1);
                if ($candidate !== false && strlen($candidate) <= self::MAX_FRAGMENT_BYTES) {
                    $content = $candidate;
                    $type = $ext;
                    return;
                }
            }
        }
    }

    public function get_customizations($href) {
        $path = $this->context->to_path($href);
        if (!$this->context->query_option('custom.enabled', false) || !$this->context->is_managed_path($path)) {
            return [
                'header' => ['content' => null, 'type' => null],
                'footer' => ['content' => null, 'type' => null]
            ];
        }

        $root_path = $this->context->get_setup()->get('ROOT_PATH');

        $header = null;
        $header_type = null;
        $footer = null;
        $footer_type = null;

        $this->read_custom_file($path, 'header', $header, $header_type);
        $this->read_custom_file($path, 'footer', $footer, $footer_type);

        while (($header === null || $footer === null) && $this->context->is_shared_path($path)) {
            if ($header === null) {
                $this->read_custom_file($path, 'headers', $header, $header_type);
            }
            if ($footer === null) {
                $this->read_custom_file($path, 'footers', $footer, $footer_type);
            }
            if ($path === $root_path) {
                break;
            }
            $path = Util::normalize_path(dirname($path));
        }

        return [
            'header' => ['content' => $header, 'type' => $header_type],
            'footer' => ['content' => $footer, 'type' => $footer_type]
        ];
    }
}

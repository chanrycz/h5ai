<?php

class Context {
    private static $DEFAULT_PASSHASH = 'cf83e1357eefb8bdf1542850d66d8007d620e4050b5715dc83f4a921d36ce9ce47d0d13c5d85f2b0ff8318d2877eec2f63b931bd47417a81a538327af927da3e';
    private static $AS_ADMIN_SESSION_KEY = 'AS_ADMIN';
    private static $L10N_ISO_CODES = array(
        'af', 'bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'he',
        'hi', 'hr', 'hu', 'id', 'it', 'ja','ko', 'lv', 'nb', 'nl', 'pl',
        'pt-br', 'pt-pt', 'ro', 'ru', 'sk', 'sl', 'sr', 'sv', 'tr', 'uk',
        'zh-cn', 'zh-tw'
    );

    private $session;
    private $request;
    private $setup;
    private $options;
    private $passhash;
    private $types;
    private $shared_paths = [];
    private $managed_paths = [];

    public function __construct($session, $request, $setup) {
        $this->session = $session;
        $this->request = $request;
        $this->setup = $setup;

        $this->options = Json::load($this->setup->get('CONF_PATH') . '/options.json') ?? [];

        $configured = $this->query_option('passhash', '');
        $this->passhash = is_string($configured) ? trim($configured) : '';
        if (strcasecmp($this->passhash, Context::$DEFAULT_PASSHASH) === 0) {
            $this->passhash = '';
        }
        $this->options['hasCustomPasshash'] = $this->passhash !== '';
        unset($this->options['passhash']);
    }

    public function get_session() {
        return $this->session;
    }

    public function get_request() {
        return $this->request;
    }

    public function get_setup() {
        return $this->setup;
    }

    public function get_options() {
        return $this->options;
    }

    public function query_option($keypath = '', $default = null) {
        return Util::array_query($this->options, $keypath, $default);
    }

    public function get_types() {
        if (!isset($this->types)) {
            $this->types = Json::load($this->setup->get('CONF_PATH') . '/types.json');
        }
        return $this->types;
    }

    public function login_admin($pass) {
        $valid = is_string($pass) && $pass !== '' && strlen($pass) <= 1024 && $this->passhash !== '';
        if ($valid) {
            $valid = preg_match('/\A[0-9a-f]{128}\z/i', $this->passhash)
                ? hash_equals(strtolower($this->passhash), hash('sha512', $pass))
                : password_verify($pass, $this->passhash);
        }
        if ($valid) {
            session_regenerate_id(true);
        }
        $this->session->set(Context::$AS_ADMIN_SESSION_KEY, $valid ? hash('sha256', $this->passhash) : null);
        return $valid;
    }

    public function logout_admin() {
        $this->session->set(Context::$AS_ADMIN_SESSION_KEY, null);
        session_regenerate_id(true);
        return false;
    }

    public function is_admin() {
        return $this->passhash !== '' && hash('sha256', $this->passhash) === $this->session->get(Context::$AS_ADMIN_SESSION_KEY);
    }

    public function is_api_request() {
        return strtolower($this->setup->get('REQUEST_METHOD')) === 'post';
    }

    public function is_info_request() {
        return Util::starts_with($this->setup->get('REQUEST_HREF') . '/', $this->setup->get('PUBLIC_HREF'));
    }

    public function is_text_browser() {
        return preg_match('/curl|links|lynx|w3m/i', $this->setup->get('HTTP_USER_AGENT')) === 1;
    }

    public function is_fallback_mode() {
        return $this->query_option('view.fallbackMode', false) || $this->is_text_browser();
    }

    public function to_href($path, $trailing_slash = true) {
        $rel_path = substr($path, strlen($this->setup->get('ROOT_PATH')));
        $parts = explode('/', $rel_path);
        $encoded_parts = [];
        foreach ($parts as $part) {
            if ($part != '') {
                $encoded_parts[] = rawurlencode($part);
            }
        }

        return Util::normalize_path($this->setup->get('ROOT_HREF') . implode('/', $encoded_parts), $trailing_slash);
    }

    public function to_path($href) {
        $root_href = $this->setup->get('ROOT_HREF');
        if (!is_string($href) || !Util::starts_with($href, $root_href) || strpbrk($href, '?#') !== false) {
            return null;
        }
        $parts = explode('/', rtrim(substr($href, strlen($root_href)), '/'));
        foreach ($parts as &$part) {
            $part = rawurldecode($part);
            if ($part === '.' || $part === '..' || preg_match('~[\x00-\x1f\x7f/\\\\]~', $part)
                || (DIRECTORY_SEPARATOR === '\\' && preg_match('/[:]|[. ]$/', $part))) {
                return null;
            }
        }
        return Util::normalize_path($this->setup->get('ROOT_PATH') . '/' . implode('/', $parts));
    }

    public function is_shared_path($path) {
        if ($path === null || $path === '') {
            return false;
        }
        if (array_key_exists($path, $this->shared_paths)) {
            return $this->shared_paths[$path];
        }
        $root = $this->setup->get('ROOT_PATH');
        if ($path === $root) {
            return true;
        }
        $name = basename($path);
        $parent = Util::normalize_path(dirname($path));
        $valid = Util::path_within($path, $root) && $this->is_shared_path($parent)
            && !($parent === $root && strcasecmp($name, $this->setup->get('FILE_PREFIX')) === 0)
            && !$this->is_hidden($name) && !$this->is_hidden($this->to_href($parent) . $name)
            && !is_link($path);
        if ($valid) {
            $resolved = realpath($path);
            $valid = $resolved !== false && Util::same_path(Util::normalize_path($resolved), $path);
        }
        return $this->shared_paths[$path] = $valid;
    }

    public function is_shared_file($path) {
        return $this->is_shared_path($path) && is_file($path) && Util::can_read($path)
            && $this->is_managed_path(Util::normalize_path(dirname($path)));
    }

    public function is_hidden($name) {
        // always hide
        if ($name === '.' || $name === '..') {
            return true;
        }

        foreach ($this->query_option('view.hidden', []) as $re) {
            $re = Util::wrap_pattern($re);
            if (preg_match($re, $name)) {
                return true;
            }
        }

        return false;
    }

    public function read_dir($path) {
        $names = [];
        if ($this->is_shared_path($path) && is_dir($path)) {
            foreach (@scandir($path, SCANDIR_SORT_NONE) ?: [] as $name) {
                if (
                    preg_match('~[\x00-\x1f\x7f\\\\]~', $name)
                    || $this->is_hidden($name)
                    || !$this->is_shared_path(Util::normalize_path($path . '/' . $name))
                    || ($this->query_option('view.hideIf403', false) && !Util::can_read($path . '/' . $name))
                ) {
                    continue;
                }
                $names[] = $name;
            }
        }
        return $names;
    }

    public function is_managed_href($href) {
        return $this->is_managed_path($this->to_path($href));
    }

    public function is_managed_path($path) {
        if (!$this->is_shared_path($path) || !is_dir($path)) {
            return false;
        }
        $root = $this->setup->get('ROOT_PATH');
        for ($directory = $path; ; $directory = Util::normalize_path(dirname($directory))) {
            if ($directory === $root && $directory !== $path) {
                break;
            }
            if (!array_key_exists($directory, $this->managed_paths)) {
                $managed = $directory === $root || !is_dir($directory . '/_h5ai/private/conf');
                foreach ($this->query_option('view.unmanaged', []) as $name) {
                    if (file_exists($directory . '/' . $name)) {
                        $managed = false;
                        break;
                    }
                }
                $this->managed_paths[$directory] = $managed;
            }
            if (!$this->managed_paths[$directory]) {
                return false;
            }
            if ($directory === $root) {
                break;
            }
        }
        return true;
    }

    public function get_current_path() {
        $current_href = rtrim($this->setup->get('REQUEST_HREF'), '/') . '/';
        $current_path = $this->to_path($current_href);
        if ($current_path !== null && !is_dir($current_path)) {
            $current_path = Util::normalize_path(dirname($current_path), false);
        }

        return $current_path;
    }

    public function get_items($href, $what) {
        if (!$this->is_managed_href($href)) {
            return [];
        }

        $cache = [];
        $folder = Item::get($this, $this->to_path($href), $cache);

        // add content of subfolders
        if ($what >= 3 && $folder !== null) {
            foreach ($folder->get_content($cache) as $item) {
                $item->get_content($cache);
            }
            $folder = $folder->get_parent($cache);
        }

        // add content of this folder and all parent folders
        while ($what >= 2 && $folder !== null) {
            $folder->get_content($cache);
            $folder = $folder->get_parent($cache);
        }

        // only add the requested folder (less fstat overhead)
        if ($what == 1 && $folder !== null) {
            $folder->get_content($cache);
        }

        uasort($cache, ['Item', 'cmp']);
        $result = [];
        foreach ($cache as $p => $item) {
            $result[] = $item->to_json_object();
        }

        return $result;
    }

    public function get_langs() {
        $langs = [];
        $l10n_path = $this->setup->get('CONF_PATH') . '/l10n';
        if (is_dir($l10n_path)) {
            if ($dir = opendir($l10n_path)) {
                while (($file = readdir($dir)) !== false) {
                    if (Util::ends_with($file, '.json')) {
                        $translations = Json::load($l10n_path . '/' . $file);
                        $langs[basename($file, '.json')] = $translations['lang'];
                    }
                }
                closedir($dir);
            }
        }
        ksort($langs);
        return $langs;
    }

    public function get_l10n($iso_codes) {
        $results = [];

        foreach ($iso_codes as $iso_code) {
            if (!in_array($iso_code, Context::$L10N_ISO_CODES, true)) {
                continue;
            }

            $file = $this->setup->get('CONF_PATH') . '/l10n/' . $iso_code . '.json';
            $results[$iso_code] = Json::load($file);
            $results[$iso_code]['isoCode'] = $iso_code;
        }

        return $results;
    }

    public function get_thumbs($requests) {
        Util::json_fail(Util::ERR_ILLIGAL_PARAM, 'too many thumbnails in one request', count($requests) > 32);
        $hrefs = [];
        $filetypes = [];
        $results = [];
        $height = max(16, min(480, (int) $this->query_option('thumbnails.size', 240)));
        $width = (int) floor($height * (4 / 3));
        $deadline = microtime(true) + 8;
        $db = null;

        foreach ($requests as $req) {
            $type = is_array($req) ? ($req['type'] ?? null) : null;
            $path = is_array($req) ? $this->to_path($req['href'] ?? null) : null;
            $href = $detected = null;
            if ($type !== 'blocked' && $path !== null && microtime(true) < $deadline && $this->is_shared_file($path)) {
                if (!array_key_exists($path, $results)) {
                    $db ??= new CacheDB($this->setup);
                    $results[$path] = (new Thumb($this, $path, $db))->thumb($width, $height, $deadline);
                }
                [$href, $detected] = $results[$path];
            }
            $hrefs[] = $href;
            $filetypes[] = $detected === $type ? null : $detected;
        }
        return [$hrefs, $filetypes];
    }

    private function prefix_x_head_href($href) {
        if (preg_match('@^(https?://|/)@i', $href)) {
            return $href;
        }

        return $this->setup->get('PUBLIC_HREF') . 'ext/' . $href;
    }

    private function get_fonts_html() {
        $fonts = $this->query_option('view.fonts', []);
        $fonts_mono = $this->query_option('view.fontsMono', []);

        $html = '<style class="x-head">';

        if (sizeof($fonts) > 0) {
            $html .= '#root,input,select{font-family:"' . implode('","', $fonts) . '"!important}';
        }

        if (sizeof($fonts_mono) > 0) {
            $html .= 'pre,code{font-family:"' . implode('","', $fonts_mono) . '"!important}';
        }

        $html .= '</style>';

        return $html;
    }

    public function get_x_head_html() {
        $scripts = $this->query_option('resources.scripts', []);
        $styles = $this->query_option('resources.styles', []);

        $html = '';

        foreach ($styles as $href) {
            $html .= '<link rel="stylesheet" href="' . $this->prefix_x_head_href($href) . '" class="x-head">';
        }

        foreach ($scripts as $href) {
            $html .= '<script src="' . $this->prefix_x_head_href($href) . '" class="x-head"></script>';
        }

        $html .= $this->get_fonts_html();

        return $html;
    }
}

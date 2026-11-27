<?php

class Bootstrap {
    private static $autopaths = ['core', 'ext'];

    public static function run() {
        spl_autoload_register(['Bootstrap', 'autoload']);
        putenv('LANG=en_US.UTF-8');
        setlocale(LC_CTYPE, 'en_US.UTF-8');
        date_default_timezone_set(@date_default_timezone_get());
        session_start([
            'use_strict_mode' => true,
            'cookie_httponly' => true,
            'cookie_samesite' => 'Lax',
            'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
        ]);

        $session = new Session($_SESSION);
        $max_request_bytes = 1024 * 1024;
        $request_body = file_get_contents('php://input', false, null, 0, $max_request_bytes + 1);
        if (strlen($request_body) > $max_request_bytes) {
            http_response_code(413);
            Util::json_fail(Util::ERR_ILLIGAL_PARAM, 'request body too large');
        }
        $request = new Request(array_merge($_GET, $_POST), $request_body);
        $setup = new Setup();
        $context = new Context($session, $request, $setup);
        if ($context->is_api_request() && $context->is_admin() && $request->query_boolean('refresh', false)) {
            $setup->add_sys_cmd_checks(true);
        }
        if (!$context->is_api_request() || !in_array($request->query('action', ''), ['login', 'logout'], true)) {
            session_write_close();
        }

        if ($context->is_api_request()) {
            (new Api($context))->apply();
        } elseif ($context->is_info_request()) {
            $public_href = htmlspecialchars($setup->get('PUBLIC_HREF'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $x_head_tags = $context->get_x_head_html();
            $fallback_mode = false;
            require __DIR__ . '/pages/info.php';
        } else {
            $public_href = htmlspecialchars($setup->get('PUBLIC_HREF'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $x_head_tags = $context->get_x_head_html();
            $fallback_mode = $context->is_fallback_mode();
            $fallback_html = (new Fallback($context))->get_html();
            require __DIR__ . '/pages/index.php';
        }
    }

    public static function autoload($class_name) {
        $filename = 'class-' . strtolower($class_name) . '.php';

        foreach (Bootstrap::$autopaths as $path) {
            $file = __DIR__  . '/' . $path . '/' . $filename;
            if (file_exists($file)) {
                require_once $file;
                return true;
            }
        }
    }
}

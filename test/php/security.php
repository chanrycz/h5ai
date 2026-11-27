<?php

error_reporting(E_ALL);
ini_set('log_errors', '0');
set_error_handler(static function ($level, $message, $file, $line) {
    if (error_reporting() & $level) {
        throw new ErrorException($message, 0, $level, $file, $line);
    }
    return false;
});

require __DIR__ . '/../../src/_h5ai/private/php/class-bootstrap.php';
spl_autoload_register(['Bootstrap', 'autoload']);

function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function remove_fixture($path) {
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path, SCANDIR_SORT_NONE) as $name) {
            if ($name !== '.' && $name !== '..') {
                remove_fixture($path . '/' . $name);
            }
        }
        rmdir($path);
    } else {
        unlink($path);
    }
}

function archive_result($context, $type, $base, $items) {
    ob_start();
    try {
        $ok = (new Archive($context))->output($type, $base, $items);
        return [$ok, ob_get_contents()];
    } finally {
        ob_end_clean();
    }
}

function command_available($name) {
    $output = Util::capture_process([$name, '--version'], null, microtime(true) + 3, 8192);
    if (!is_resource($output)) {
        return false;
    }
    fclose($output);
    return true;
}

$dir = Util::normalize_path(sys_get_temp_dir()) . '/h5ai-test-' . bin2hex(random_bytes(8));
mkdir($dir);
try {
    $root = $dir . '/shared';
    foreach (['share', 'sibling', '_h5ai/private', '_h5ai/public'] as $subdir) {
        mkdir($root . '/' . $subdir, 0755, true);
    }
    $root = Util::normalize_path(realpath($root));
    file_put_contents($root . '/share/logo & guide.txt', 'Welcome to the share.');
    file_put_contents($root . '/share/.local.txt', 'Hidden content.');
    file_put_contents($root . '/sibling/info.txt', 'Sibling content.');
    file_put_contents($root . '/_h5ai/private/options.txt', 'Application content.');
    file_put_contents($root . '/_h5ai.headers.md', '# Shared header');
    file_put_contents($root . '/share/_h5ai.footer.html', '<b>Local footer</b>');

    $options = Json::load(__DIR__ . '/../../src/_h5ai/private/conf/options.json');
    $options['passhash'] = hash('sha512', '');
    Json::save($dir . '/options.json', $options);
    copy(__DIR__ . '/../../src/_h5ai/private/conf/types.json', $dir . '/types.json');
    $tarAvailable = command_available('tar');
    $ffmpeg = Util::capture_process(['ffmpeg', '-version'], null, microtime(true) + 3, 8192);
    $videoAvailable = is_resource($ffmpeg);
    if ($videoAvailable) {
        fclose($ffmpeg);
    }
    $setup = new class($root, $dir, $tarAvailable, $videoAvailable) {
        public function __construct(private $root, private $dir, private $tarAvailable, private $videoAvailable) {}
        public function get($key) {
            return match ($key) {
                'ROOT_HREF' => '/downloads/',
                'ROOT_PATH' => $this->root,
                'FILE_PREFIX' => '_h5ai',
                'CONF_PATH', 'CACHE_PRV_PATH' => $this->dir,
                'CACHE_PUB_PATH' => $this->root . '/_h5ai/public',
                'PUBLIC_HREF', 'CACHE_PUB_HREF' => '/downloads/_h5ai/public/',
                'HAS_WRITABLE_CACHE_PRV', 'HAS_PHP_FILEINFO' => true,
                'HAS_PHP_ZIP' => extension_loaded('zip'),
                'HAS_PHP_RAR' => extension_loaded('rar'),
                'HAS_CMD_TAR' => $this->tarAvailable,
                'HAS_CMD_FFMPEG', 'HAS_CMD_FFPROBE' => $this->videoAvailable,
                default => false
            };
        }
    };
    session_save_path($dir);
    session_start(['use_cookies' => false]);
    $session = new Session($_SESSION);
    $context = new Context($session, new Request([], ''), $setup);
    check(!$context->login_admin('') && !$context->is_admin(), 'Legacy empty diagnostics passwords must be disabled');
    check($context->to_path('/elsewhere/share/') === null, 'An href outside the mounted share does not resolve');
    check($context->to_path('/downloads/share/logo%20%26%20guide.txt') === $root . '/share/logo & guide.txt',
        'Ordinary escaped names resolve within the share');
    check(!$context->is_shared_file($root . '/share/.local.txt'), 'Hidden files are excluded');
    check(!$context->is_shared_file($root . '/_h5ai/private/options.txt'), 'Application files are excluded');
    $link = $root . '/share/link.txt';
    $linkCreated = @symlink($root . '/sibling/info.txt', $link);
    if ($linkCreated) {
        check(!$context->is_shared_file($link), 'PHP-mediated access does not follow symbolic links');
    }
    $fallback = (new Fallback($context))->get_html($root . '/share');
    check(str_contains($fallback, 'logo &amp; guide.txt') && !str_contains($fallback, '.local.txt'),
        'Fallback HTML must escape visible names and skip hidden entries');
    $fragments = (new Custom($context))->get_customizations('/downloads/share/');
    check($fragments['header']['content'] === '# Shared header' && $fragments['footer']['type'] === 'html',
        'Custom headers and footers are inherited within the share');
    check((new Custom($context))->get_customizations('/elsewhere/')['header']['content'] === null,
        'Custom fragments are unavailable outside the share');

    [$ok, $archive] = archive_result($context, 'php-tar', '/downloads/share/', ['/downloads/share/logo%20%26%20guide.txt']);
    check($ok && str_starts_with($archive, "logo & guide.txt\0") && str_contains($archive, 'Welcome to the share.'),
        'The selected file remains downloadable in a PHP tar archive');
    [$ok, $archive] = archive_result($context, 'php-tar', '/downloads/share/', '');
    check($ok && str_contains($archive, 'Welcome to the share.') && !str_contains($archive, 'Hidden content.'),
        'A whole-folder download skips hidden files');
    [$ok, $archive] = archive_result($context, 'php-tar', '/downloads/share/', ['/downloads/sibling/info.txt']);
    check(!$ok && $archive === '', 'A selection must belong to the archive base');
    if ($tarAvailable) {
        [$ok, $archive] = archive_result($context, 'shell-tar', '/downloads/share/', ['/downloads/share/logo%20%26%20guide.txt']);
        check($ok && str_contains($archive, 'Welcome to the share.'), 'Shell tar preserves ordinary names and selected contents');
    }

    $options['passhash'] = password_hash('fixture password', PASSWORD_DEFAULT);
    Json::save($dir . '/options.json', $options);
    $context = new Context($session, new Request([], ''), $setup);
    check(!$context->login_admin('incorrect') && $context->login_admin('fixture password') && $context->is_admin(),
        'Configured diagnostic access still works');
    check(!$context->logout_admin() && !$context->is_admin(), 'Logout clears diagnostic access');
    session_write_close();

    if (extension_loaded('gd') && extension_loaded('fileinfo')) {
        $image = imagecreatetruecolor(8, 8);
        imagepng($image, $root . '/share/cover.jpg');
        [$urls, $types] = $context->get_thumbs([
            ['href' => '/downloads/share/cover.jpg', 'type' => 'img-jpg'],
            ['href' => '/downloads/_h5ai/private/options.txt', 'type' => 'file']
        ]);
        check(is_string($urls[0]) && str_contains($urls[0], '/thumbs-v2/') && $types[0] === 'img-png',
            'Valid thumbnails preserve wrong-extension detection and use the new cache');
        check($urls[1] === null, 'Private application paths cannot generate thumbnails');
        if (extension_loaded('zip')) {
            $zip = new ZipArchive();
            check($zip->open($root . '/share/comic.zip', ZipArchive::CREATE) === true, 'Open the fixture ZIP');
            $zip->addFile($root . '/share/cover.jpg', 'cover.png');
            $zip->close();
            [$urls] = $context->get_thumbs([['href' => '/downloads/share/comic.zip', 'type' => 'ar-zip']]);
            check(is_string($urls[0]), 'ZIP cover thumbnails are preserved');
        }
        if ($videoAvailable) {
            $video = $root . '/share/short.mp4';
            $encoded = Util::capture_process(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i',
                'color=c=blue:s=32x32:r=10:d=0.5', '-c:v', 'mpeg4', '-y', $video],
                null, microtime(true) + 5, 8192);
            check(is_resource($encoded) && is_file($video), 'Generate the short video fixture');
            fclose($encoded);
            [$urls] = $context->get_thumbs([['href' => '/downloads/share/short.mp4', 'type' => 'vid-mp4']]);
            check(is_string($urls[0]), 'Short video thumbnails are preserved');
        }
    }
    echo 'PHP security and compatibility checks passed.' . PHP_EOL;
    echo 'Optional fixtures: tar=' . (int) $tarAvailable . ', FFmpeg=' . (int) $videoAvailable
        . ', ZIP=' . (int) extension_loaded('zip') . ', SQLite=' . (int) extension_loaded('sqlite3') . PHP_EOL;
    if (!$linkCreated) {
        echo 'The host did not allow a symlink fixture.' . PHP_EOL;
    }
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $temp = Util::normalize_path(realpath(sys_get_temp_dir()));
    $resolved = Util::normalize_path(realpath($dir));
    if (dirname($resolved) === $temp && str_starts_with(basename($resolved), 'h5ai-test-')) {
        remove_fixture($resolved);
    }
}

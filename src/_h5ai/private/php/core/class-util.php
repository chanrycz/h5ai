<?php

class Util {
    const ERR_MISSING_PARAM = 'ERR_MISSING_PARAM';
    const ERR_ILLIGAL_PARAM = 'ERR_ILLIGAL_PARAM';
    const ERR_FAILED = 'ERR_FAILED';
    const ERR_DISABLED = 'ERR_DISABLED';
    const ERR_UNSUPPORTED = 'ERR_UNSUPPORTED';
    const NO_DEFAULT = 'NO_*@+#?!_DEFAULT';
    const RE_DELIMITER = '@';

    public static function normalize_path($path, $trailing_slash = false) {
        $path = preg_replace('#[\\\\/]+#', '/', $path);
        return preg_match('#^(\w:)?/$#', $path) ? $path : (rtrim($path, '/') . ($trailing_slash ? '/' : ''));
    }

    public static function json_exit($obj = []) {
        header('Content-type: application/json;charset=utf-8');
        echo json_encode($obj, JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function json_fail($err, $msg = '', $cond = true) {
        if ($cond) {
            Util::json_exit(['err' => $err, 'msg' => $msg]);
        }
    }

    public static function array_query($array, $keypath = '', $default = Util::NO_DEFAULT) {
        $value = $array;

        $keys = array_filter(explode('.', $keypath));
        foreach ($keys as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }

        return $value;
    }

    public static function starts_with($sequence, $head) {
        return substr($sequence, 0, strlen($head)) === $head;
    }

    public static function same_path($left, $right) {
        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($left, $right) === 0 : $left === $right;
    }

    public static function path_within($path, $directory) {
        $prefix = rtrim($directory, '/') . '/';
        return Util::same_path(substr($path, 0, strlen($prefix)), $prefix);
    }

    public static function can_read($path) {
        if (is_readable($path)) {
            return true;
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }
        if (is_dir($path)) {
            $directory = @opendir($path);
            if ($directory !== false) {
                closedir($directory);
                return true;
            }
            return false;
        }
        $file = is_file($path) ? @fopen($path, 'rb') : false;
        if ($file !== false) {
            fclose($file);
            return true;
        }
        return false;
    }

    public static function ends_with($sequence, $tail) {
        $len = strlen($tail);
        return $len === 0 ? true : substr($sequence, -$len) === $tail;
    }

    public static function wrap_pattern($pattern) {
        return Util::RE_DELIMITER . str_replace(Util::RE_DELIMITER, '\\' . Util::RE_DELIMITER, $pattern) . Util::RE_DELIMITER;
    }

    public static function exec_cmdv($cmdv, $capture = false, $redirect = false) {
        $cmd = implode(' ', array_map('escapeshellarg', $cmdv));

        if ($redirect) {
            // Redirect stderr to stdout (notably for ffmpeg)
            $cmd .= ' 2>&1'; // This cannot be shellarg-escaped
        }

        if ($capture){
            $lines = [];
            $rc = null;
            exec($cmd, $lines, $rc);
            return [$lines, $rc];
        }
        return exec($cmd);
    }

    public static function exec_0($cmd) {
        if (!function_exists('exec')) {
            return false;
        }
        $lines = [];
        $rc = null;
        try {
            @exec($cmd . (PHP_OS_FAMILY === 'Windows' ? ' 2>NUL' : ' 2>/dev/null'), $lines, $rc);
            return $rc === 0;
        } catch (Exception $e) {}
        return false;
    }

    public static function capture_process($args, $input, $deadline, $limit) {
        if (!function_exists('proc_open') || microtime(true) >= $deadline) {
            return false;
        }
        $output = tmpfile();
        if ($output === false) {
            return false;
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($args, [['file', $input ?? $null, 'rb'], $output, ['file', $null, 'ab']], $pipes);
        if ($process === false) {
            fclose($output);
            return false;
        }
        do {
            $status = proc_get_status($process);
            if (microtime(true) >= $deadline || fstat($output)['size'] > $limit) {
                if ($status['running']) {
                    proc_terminate($process, 9);
                }
                proc_close($process);
                fclose($output);
                return false;
            }
            if ($status['running']) {
                usleep(20000);
            }
        } while ($status['running']);
        proc_close($process);
        if ($status['exitcode'] !== 0) {
            fclose($output);
            return false;
        }
        rewind($output);
        return $output;
    }

    public static function filesize($context, $path) {
        $withFoldersize = $context->query_option('foldersize.enabled', false);
        $withDu = $context->get_setup()->get('HAS_CMD_DU') && $context->query_option('foldersize.type', null) === 'shell-du';
        return Filesize::getCachedSize($path, $withFoldersize, $withDu);
    }

    public static function get_mimetype($source_path) {
        //return mime_content_type($filename);
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        return $finfo->file($source_path);
    }

    public static function log($log_msg, $filename = __DIR__."/../../cache/debug.log") {
        file_put_contents($filename, date('Y-m-d H:i:s')." ". $log_msg . PHP_EOL, FILE_APPEND);
    }
}

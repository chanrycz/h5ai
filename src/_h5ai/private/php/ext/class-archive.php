<?php

class Archive {
    private const MAX_ENTRIES = 100000;
    private const SEGMENT_SIZE = 1024 * 1024;

    private $context;
    private $base_path;
    private $entries = [];

    public function __construct($context) {
        $this->context = $context;
    }

    public function output($type, $base_href, $hrefs) {
        $this->base_path = $this->context->to_path($base_href);
        if (!$this->context->is_managed_path($this->base_path)) {
            return false;
        }

        if ($hrefs === '' || $hrefs === []) {
            if (!$this->add_entry($this->base_path, true)) {
                return false;
            }
        } else {
            foreach (is_array($hrefs) ? $hrefs : [$hrefs] as $href) {
                $path = $this->context->to_path($href);
                if ($path === null || !Util::path_within($path, $this->base_path) || !$this->add_entry($path, false)) {
                    return false;
                }
            }
        }

        if ($type === 'php-tar') {
            return $this->php_tar();
        }
        if ($type === 'shell-tar' || $type === 'shell-zip') {
            return $this->shell_archive($type);
        }
        return false;
    }

    private function add_entry($path, $root) {
        if (isset($this->entries[$path])) {
            return true;
        }
        if (count($this->entries) >= self::MAX_ENTRIES || !$this->context->is_shared_path($path)) {
            return false;
        }

        $directory = is_dir($path);
        if ($directory ? !$this->context->is_managed_path($path) : !$this->context->is_shared_file($path)) {
            return false;
        }

        $prefix = rtrim($this->base_path, '/') . '/';
        $name = $root ? '.' : substr($path, strlen($prefix));
        $this->entries[$path] = [$name, $directory];
        if ($directory) {
            foreach ($this->context->read_dir($path) as $child) {
                $target = Util::normalize_path($path . '/' . $child);
                if (is_dir($target) ? !$this->context->is_managed_path($target) : !$this->context->is_shared_file($target)) {
                    continue;
                }
                if (!$this->add_entry($target, false)) {
                    return false;
                }
            }
        }
        return true;
    }

    private function shell_archive($type) {
        $tar = $type === 'shell-tar';
        $setup = $this->context->get_setup();
        if (!$setup->get($tar ? 'HAS_CMD_TAR' : 'HAS_CMD_ZIP') || !function_exists('proc_open')) {
            return false;
        }
        $list = tmpfile();
        if ($list === false) {
            return false;
        }
        foreach ($this->entries as [$name, $directory]) {
            if (!$tar && $name === '.' && $directory) {
                continue;
            }
            fwrite($list, './' . $name . ($tar ? "\0" : "\n"));
        }
        rewind($list);
        $command = $tar ? ['tar', '--no-recursion', '-c', '--null', '-T', '-'] : ['zip', '-q', '-', '-@'];
        $process = proc_open($command, [$list, ['pipe', 'w'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a']],
            $pipes, $this->base_path);
        fclose($list);
        if (!is_resource($process)) {
            return false;
        }
        fpassthru($pipes[1]);
        fclose($pipes[1]);
        return proc_close($process) === 0;
    }

    private function php_tar() {
        foreach ($this->entries as $path => [$name, $directory]) {
            if ($directory) {
                $this->write_tar_header($name, 0, @filemtime($path) ?: 0, true);
                continue;
            }
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                return false;
            }
            try {
                $stat = fstat($handle);
                if (!$stat || ($stat['mode'] & 0170000) !== 0100000) {
                    return false;
                }
                $remaining = $stat['size'];
                $this->write_tar_header($name, $remaining, $stat['mtime'], false);
                while ($remaining > 0) {
                    $data = fread($handle, min($remaining, self::SEGMENT_SIZE));
                    if ($data === false || $data === '') {
                        return false;
                    }
                    echo $data;
                    $remaining -= strlen($data);
                }
                echo str_repeat("\0", (512 - $stat['size'] % 512) % 512);
            } finally {
                fclose($handle);
            }
        }
        echo str_repeat("\0", 1024);
        return true;
    }

    private function write_tar_header($name, $size, $mtime, $directory) {
        if ($directory) {
            $name .= '/';
        }
        $attributes = '';
        if (strlen($name) > 100 || preg_match('/[^\x20-\x7e]/', $name)) {
            $attributes .= $this->pax_record('path', $name);
            $name = 'entry';
        }
        if ($size > 077777777777) {
            $attributes .= $this->pax_record('size', (string) $size);
            $size = 0;
        }
        if ($attributes !== '') {
            echo $this->tar_header('PaxHeader', strlen($attributes), $mtime, 'x');
            echo str_pad($attributes, (int) (ceil(strlen($attributes) / 512) * 512), "\0");
        }
        echo $this->tar_header($name, $size, $mtime, $directory ? '5' : '0');
    }

    private function pax_record($key, $value) {
        $record = ' ' . $key . '=' . $value . "\n";
        $length = strlen($record);
        while ($length !== strlen($record) + strlen((string) $length)) {
            $length = strlen($record) + strlen((string) $length);
        }
        return $length . $record;
    }

    private function tar_header($name, $size, $mtime, $type) {
        $header = str_pad($name, 100, "\0")
            . "0000755\0" . "0000000\0" . "0000000\0"
            . sprintf("%011o\0%011o\0", $size, max(0, min($mtime, 077777777777)))
            . '        ' . $type . str_repeat("\0", 100) . "ustar\0" . '00' . str_repeat("\0", 247);
        $checksum = array_sum(unpack('C*', $header));
        return substr_replace($header, sprintf("%06o\0 ", $checksum), 148, 8);
    }
}

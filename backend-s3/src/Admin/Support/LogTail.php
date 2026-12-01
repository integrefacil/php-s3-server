<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Support;

final class LogTail
{
    /**
     * Read the last N lines of a log file without loading the whole file.
     *
     * @return list<string>
     */
    public static function lines(string $file, int $lines = 20, int $maxBytes = 65536): array
    {
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }

        $size = (int)filesize($file);
        if ($size <= 0) {
            return [];
        }

        $fp = @fopen($file, 'rb');
        if ($fp === false) {
            return [];
        }

        $read = min($size, $maxBytes);
        fseek($fp, -$read, SEEK_END);
        $data = (string)fread($fp, $read);
        fclose($fp);

        $all = preg_split('/\R/', $data) ?: [];
        if ($read < $size && $all !== []) {
            array_shift($all);
        }

        $result = [];
        foreach (array_slice($all, -$lines) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $result[] = $line;
            }
        }

        return $result;
    }
}

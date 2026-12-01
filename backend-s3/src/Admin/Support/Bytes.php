<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Support;

final class Bytes
{
    public static function format(int|float $bytes, int $precision = 1): string
    {
        $bytes = max(0, $bytes);

        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, $precision) . ' GiB';
        }

        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, $precision) . ' MiB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, $precision) . ' KiB';
        }

        return (string)(int)$bytes . ' B';
    }
}

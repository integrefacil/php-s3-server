<?php
declare(strict_types=1);

namespace S3Gateway\Admin;

/**
 * Expected HTTP failure raised by admin controllers.
 */
final class HttpError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $publicMessage,
        string $internalMessage = ''
    ) {
        parent::__construct($internalMessage !== '' ? $internalMessage : $publicMessage);
    }
}

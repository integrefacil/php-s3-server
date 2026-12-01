<?php
declare(strict_types=1);

namespace S3Gateway\Storage;

use S3Gateway\Config;
use S3Gateway\Exception\S3Exception;

/**
 * Prevents uploads from filling the data filesystem.
 *
 * PHP does not expose statvfs(), so only bytes are checked here; inode
 * exhaustion is handled by the logical MAX_OBJECTS cap. This is a non-standard
 * extension: AWS S3 and Cloudflare R2 manage their own capacity.
 */
final class DiskGuard
{
    /** How many bytes may be written between two free-space checks. */
    private const int CHECK_INTERVAL = 4 * 1024 * 1024;

    private readonly string $dataDir;
    private readonly int $minFreeBytes;
    private readonly \Closure $freeSpace;
    private int $bytesSinceCheck = 0;

    public function __construct(
        ?string $dataDir = null,
        ?int $minFreeBytes = null,
        ?callable $freeSpace = null
    ) {
        $this->dataDir = $dataDir ?? Config::dataDir();
        $this->minFreeBytes = $minFreeBytes ?? Config::minFreeSpace();
        $this->freeSpace = $freeSpace !== null
            ? $freeSpace(...)
            : static function (string $path): int|false {
                $free = @disk_free_space($path);

                return $free === false ? false : (int)$free;
            };
    }

    public function isEnabled(): bool
    {
        return $this->minFreeBytes > 0;
    }

    public function freeBytes(): ?int
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $free = ($this->freeSpace)($this->dataDir);

        return is_int($free) ? $free : null;
    }

    /**
     * Reject a write that would leave less than MIN_FREE_SPACE available.
     * $incomingBytes is the expected body/part size when known.
     */
    public function assertCanWrite(int $incomingBytes = 0): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $free = $this->freeBytes();
        if ($free === null) {
            return;
        }

        if ($free - max(0, $incomingBytes) < $this->minFreeBytes) {
            throw S3Exception::insufficientStorage($free, $this->minFreeBytes);
        }
    }

    /**
     * Account bytes as they are streamed and re-check periodically. This keeps
     * a chunked request without Content-Length from filling the disk.
     */
    public function tick(int $bytes): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $this->bytesSinceCheck += $bytes;
        if ($this->bytesSinceCheck < self::CHECK_INTERVAL) {
            return;
        }

        $this->bytesSinceCheck = 0;
        $this->assertCanWrite();
    }
}

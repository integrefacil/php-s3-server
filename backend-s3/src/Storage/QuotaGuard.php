<?php
declare(strict_types=1);

namespace S3Gateway\Storage;

use S3Gateway\Config;
use S3Gateway\Exception\S3Exception;

/**
 * Per-key storage and object quotas.
 *
 * A key's usage is the sum of the counters of the buckets it is allowed to
 * access (see UsageStore). Keys that share a bucket share the same usage.
 *
 * This is a non-standard extension: AWS S3 and Cloudflare R2 have no per-key
 * quota; capacity is controlled by billing/account limits instead.
 */
final readonly class QuotaGuard
{
    public function __construct(private UsageStore $usage)
    {
    }

    /**
     * @return array{bytes:int,objects:int,pending_bytes:int,pending_parts:int}
     */
    public function usage(string $accessKeyId): array
    {
        return $this->usage->getTotals(Config::getAllowedBuckets($accessKeyId));
    }

    /**
     * Maximum bytes one request may write, combining MAX_UPLOAD_SIZE,
     * MAX_OBJECT_SIZE, the per-key file_max_size and the remaining quota.
     *
     * Returns 0 when no limit applies (the stream API treats 0 as unlimited).
     * Throws when the remaining quota is already exhausted.
     *
     * @param int $replacedBytes Bytes of an existing object/part being replaced.
     */
    public function maxUploadBytes(string $accessKeyId, int $replacedBytes = 0): int
    {
        return $this->maxBytes($accessKeyId, $replacedBytes, true, true);
    }

    /**
     * Object-size budget for server-side operations (COPY), which do not read
     * a request body and therefore are not bound by MAX_UPLOAD_SIZE.
     */
    public function maxObjectBytes(string $accessKeyId, int $replacedBytes = 0): int
    {
        return $this->maxBytes($accessKeyId, $replacedBytes, false, true);
    }

    /**
     * Reject a declared size (Content-Length or COPY source) with the most
     * precise error: QuotaExceeded when the quota is the binding limit,
     * EntityTooLarge otherwise.
     */
    public function assertDeclaredSize(
        string $accessKeyId,
        int $declaredBytes,
        int $replacedBytes = 0,
        bool $requestScoped = true
    ): void {
        if ($declaredBytes <= 0) {
            return;
        }

        $max = $requestScoped
            ? $this->maxUploadBytes($accessKeyId, $replacedBytes)
            : $this->maxObjectBytes($accessKeyId, $replacedBytes);

        if ($max <= 0 || $declaredBytes <= $max) {
            return;
        }

        $quota = Config::getStorageQuota($accessKeyId);
        if ($quota > 0) {
            $usage = $this->usage($accessKeyId);
            $remaining = $quota - ($usage['bytes'] + $usage['pending_bytes']) + max(0, $replacedBytes);
            if ($remaining > 0 && $declaredBytes > $remaining) {
                throw S3Exception::quotaExceeded(
                    "Storage quota exceeded. Requested: {$declaredBytes}, available: {$remaining}, limit: {$quota}"
                );
            }
        }

        throw S3Exception::entityTooLarge($declaredBytes, $max);
    }

    private function maxBytes(
        string $accessKeyId,
        int $replacedBytes,
        bool $includeRequestLimit,
        bool $includeObjectLimit
    ): int {
        $limits = [];

        if ($includeRequestLimit) {
            $requestLimit = Config::maxUploadSize();
            if ($requestLimit > 0) {
                $limits[] = $requestLimit;
            }
        }

        if ($includeObjectLimit) {
            $objectLimit = Config::maxObjectSize();
            if ($objectLimit > 0) {
                $limits[] = $objectLimit;
            }
        }

        $fileLimit = Config::getFileMaxSize($accessKeyId);
        if ($fileLimit > 0) {
            $limits[] = $fileLimit;
        }

        $quota = Config::getStorageQuota($accessKeyId);
        if ($quota > 0) {
            $usage = $this->usage($accessKeyId);
            $used = $usage['bytes'] + $usage['pending_bytes'];
            $remaining = $quota - $used + max(0, $replacedBytes);
            if ($remaining <= 0) {
                throw S3Exception::quotaExceeded(
                    "Storage quota exceeded. Used: {$used}, limit: {$quota}"
                );
            }
            $limits[] = $remaining;
        }

        return $limits === [] ? 0 : min($limits);
    }

    /**
     * Reject a write whose final size is known up front (copy, multipart
     * complete). $removePendingBytes credits parts that will be consumed.
     */
    public function assertBytes(
        string $accessKeyId,
        int $addBytes,
        int $replacedBytes = 0,
        int $removePendingBytes = 0
    ): void {
        $quota = Config::getStorageQuota($accessKeyId);
        if ($quota <= 0) {
            return;
        }

        $usage = $this->usage($accessKeyId);
        $projected = $usage['bytes'] + $usage['pending_bytes']
            - max(0, $removePendingBytes)
            - max(0, $replacedBytes)
            + max(0, $addBytes);

        if ($projected > $quota) {
            throw S3Exception::quotaExceeded(
                "Storage quota exceeded. Projected: {$projected}, limit: {$quota}"
            );
        }
    }

    /**
     * Reject a write that would exceed the key's object (inode) cap.
     * $delta +1 for a new object/part, 0 when replacing. $removePendingParts
     * credits parts that are about to be assembled into one object.
     */
    public function assertObjects(
        string $accessKeyId,
        int $delta,
        int $removePendingParts = 0
    ): void {
        $limit = Config::getMaxObjects($accessKeyId);
        if ($limit <= 0) {
            return;
        }

        $usage = $this->usage($accessKeyId);
        $projected = $usage['objects'] + $usage['pending_parts']
            - max(0, $removePendingParts)
            + $delta;

        if ($projected > $limit) {
            throw S3Exception::quotaExceeded(
                "Object quota exceeded. Projected: {$projected}, limit: {$limit}"
            );
        }
    }
}

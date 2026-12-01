<?php
declare(strict_types=1);

namespace S3Gateway\Exception;

class S3Exception extends \Exception
{
    /** @var array<string,string> Extra response headers (e.g. Content-Range on 416). */
    private array $headers = [];

    public function __construct(
        private readonly string $s3Code,
        string $message,
        int $httpStatus,
        private readonly string $resource = ''
    ) {
        parent::__construct($message, $httpStatus);
    }

    public function getS3Code(): string
    {
        return $this->s3Code;
    }

    public function getResource(): string
    {
        return $this->resource;
    }

    /** @return array<string,string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function getHttpStatus(): int
    {
        return $this->code;
    }

    public static function accessDenied(string $message = 'Access Denied'): self
    {
        return new self('AccessDenied', $message, 401);
    }

    public static function invalidAccessKeyId(): self
    {
        return new self('InvalidAccessKeyId', 'The AWS Access Key Id you provided does not exist in our records.', 403);
    }

    public static function signatureDoesNotMatch(): self
    {
        return new self('SignatureDoesNotMatch', 'The request signature we calculated does not match the signature you provided.', 403);
    }

    public static function noSuchBucket(string $resource = ''): self
    {
        return new self('NoSuchBucket', 'The specified bucket does not exist', 404, $resource);
    }

    public static function noSuchKey(string $resource = ''): self
    {
        return new self('NoSuchKey', 'The specified key does not exist.', 404, $resource);
    }

    public static function bucketAlreadyExists(string $bucket): self
    {
        return new self('BucketAlreadyExists', 'The requested bucket name is not available.', 409, '/' . $bucket);
    }

    public static function bucketNotEmpty(string $bucket): self
    {
        return new self('BucketNotEmpty', 'The bucket you tried to delete is not empty.', 409, '/' . $bucket);
    }

    public static function invalidBucketName(): self
    {
        return new self('InvalidBucketName', 'The specified bucket is not valid.', 400);
    }

    public static function invalidRequest(string $message = 'Invalid request', string $resource = ''): self
    {
        return new self('InvalidRequest', $message, 400, $resource);
    }

    public static function invalidXML(string $resource = ''): self
    {
        return new self('MalformedXML', 'The XML you provided was not well-formed.', 400, $resource);
    }

    public static function internalError(string $message = 'Internal Error', string $resource = ''): self
    {
        return new self('InternalError', $message, 500, $resource);
    }

    public static function methodNotAllowed(): self
    {
        return new self('MethodNotAllowed', 'The specified method is not allowed against this resource.', 405);
    }

    public static function noSuchUpload(string $resource = ''): self
    {
        return new self('NoSuchUpload', 'The specified multipart upload does not exist.', 404, $resource);
    }

    public static function invalidPart(string $message = 'Invalid part', string $resource = ''): self
    {
        return new self('InvalidPart', $message, 400, $resource);
    }

    public static function entityTooLarge(int $actualSize, int $maxSize): self
    {
        return new self('EntityTooLarge', "Your proposed upload exceeds the maximum allowed size. Actual: {$actualSize}, Max: {$maxSize}", 400);
    }

    /**
     * Non-standard extension: per-key storage/inode quota exhausted.
     * AWS S3 and Cloudflare R2 do not return this code.
     */
    public static function quotaExceeded(string $message, string $resource = ''): self
    {
        return new self('QuotaExceeded', $message, 403, $resource);
    }

    /**
     * Non-standard extension: the data filesystem would drop below the
     * configured free-space reserve. AWS S3/R2 manage capacity themselves.
     */
    public static function insufficientStorage(int $freeBytes, int $reserveBytes): self
    {
        return new self(
            'InsufficientStorage',
            "Not enough free disk space. Free: {$freeBytes}, reserve: {$reserveBytes}",
            507
        );
    }

    public static function rangeNotSatisfiable(string $resource = '', int $totalSize = 0): self
    {
        $exception = new self('InvalidRange', 'The requested range cannot be satisfied.', 416, $resource);

        // RFC 7233 requires the 416 response to advertise the full size.
        if ($totalSize > 0) {
            $exception->withHeader('Content-Range', "bytes */{$totalSize}");
        }

        return $exception;
    }

    public static function contentSha256Mismatch(): self
    {
        return new self(
            'XAmzContentSHA256Mismatch',
            "The provided 'x-amz-content-sha256' header does not match what was computed.",
            400
        );
    }

    public static function badDigest(): self
    {
        return new self(
            'BadDigest',
            'The Content-MD5 you specified did not match what we received.',
            400
        );
    }

    public static function invalidDigest(): self
    {
        return new self(
            'InvalidDigest',
            'The Content-MD5 you specified is not valid.',
            400
        );
    }

    public static function incompleteBody(string $message = 'You did not provide the number of bytes specified by the Content-Length HTTP header.'): self
    {
        return new self('IncompleteBody', $message, 400);
    }

    public static function expiredToken(string $message = 'The provided token has expired.'): self
    {
        return new self('ExpiredToken', $message, 400);
    }
}

<?php
declare(strict_types=1);

namespace S3Gateway\Http;

use S3Gateway\Config;
use S3Gateway\Exception\S3Exception;
use S3Gateway\Logger;

class Request
{
    private readonly string $method;
    private readonly string $uri;
    private readonly string $queryString;
    private array $headers = [];
    /** @var array<string,string> lowercased header name => value, for O(1) lookup */
    private array $lowerHeaders = [];
    /** @var string|null null = body not yet read; lazy to avoid loading php://input on size-check-then-reject paths */
    private ?string $body = null;
    private string $bucket = '';
    private string $key = '';
    private array $queryParams = [];

    /** Stream chunk size for php://input reads. */
    private const int STREAM_CHUNK_SIZE = 65536;

    /** Headers that must never appear in debug logs. */
    private const array SENSITIVE_HEADERS = ['authorization', 'x-amz-security-token', 'cookie'];

    public function __construct()
    {
        $originalMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $this->method = $this->detectMethod($originalMethod);
        $this->uri = $this->parseUri();
        $this->queryString = $_SERVER['QUERY_STRING'] ?? '';
        $this->headers = $this->parseHeaders();
        // body is read lazily on first getBody() call so that early size checks
        // can reject oversized requests without first loading them into memory.
        $this->parsePath();
        $this->parseQueryParams();
    }

    /**
     * Detect the actual HTTP method, handling HEAD->GET conversion by web servers
     */
    private function detectMethod(string $originalMethod): string
    {
        if ($originalMethod === 'HEAD') {
            return 'HEAD';
        }

        if ($originalMethod !== 'GET') {
            return $originalMethod;
        }

        // Check X-HTTP-Method-Override header
        if (isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
            $override = strtoupper($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
            if ($override === 'HEAD') {
                return 'HEAD';
            }
        }

        return $originalMethod;
    }

    private function parseUri(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $pos = strpos($uri, '?');
        if ($pos !== false) {
            $uri = substr($uri, 0, $pos);
        }
        return $uri;
    }

    private function parseHeaders(): array
    {
        $headers = [];
        $lower = [];
        $add = function (string $name, ?string $value) use (&$headers, &$lower): void {
            if ($value === null) {
                return;
            }
            // Clean line folding from proxy headers (e.g. Cloudflare)
            $value = str_replace(["\r\n", "\r", "\n"], ' ', $value);
            $value = preg_replace('/\s+/', ' ', $value);
            $value = trim($value);
            $upper = strtoupper($name);
            $headers[$upper] = $value;
            $lower[strtolower($name)] = $value;
        };

        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headerName = str_replace('_', '-', substr($key, 5));
                $add($headerName, $value);
            }
        }

        if (isset($_SERVER['CONTENT_TYPE'])) {
            $add('Content-Type', $_SERVER['CONTENT_TYPE']);
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $add('Content-Length', $_SERVER['CONTENT_LENGTH']);
        }
        if (isset($_SERVER['HTTP_RANGE'])) {
            $add('Range', $_SERVER['HTTP_RANGE']);
        }

        // Trust X-Forwarded-Host only when explicitly enabled behind a reverse proxy.
        // Default false: prevents Host forgery when directly exposed.
        if (Config::trustProxyHeaders() && isset($lower['x-forwarded-host'])) {
            $add('Host', $lower['x-forwarded-host']);
        }

        $this->lowerHeaders = $lower;

        if (Config::appDebug()) {
            Logger::debug("[Request] Method: {$this->method}, URI: {$this->uri}");
            foreach ($headers as $name => $value) {
                // Never log credentials: secrets would end up in the log file.
                if (in_array(strtolower($name), self::SENSITIVE_HEADERS, true)) {
                    Logger::debug("[Request] Header: {$name}: [redacted]");
                    continue;
                }
                Logger::debug("[Request] Header: {$name}: {$value}");
            }
        }

        return $headers;
    }

    private function readBody(): string
    {
        if ($this->method === 'HEAD') {
            return '';
        }

        $body = file_get_contents('php://input');

        if ($body === false || $body === '') {
            return '';
        }

        // Only aws-chunked (Content-Encoding) is decoded manually: no SAPI
        // de-chunks it. HTTP Transfer-Encoding: chunked is already de-chunked
        // by the web server before PHP sees it, so decoding it again would
        // corrupt the body (behavior differs across Apache/FPM/nginx).
        $contentEncoding = $this->getHeader('Content-Encoding');

        if ($contentEncoding !== null && stripos($contentEncoding, 'aws-chunked') !== false) {
            return $this->decodeAwsChunked($body);
        }

        return $body;
    }

    /**
     * Read the (decoded) body with a hard byte cap, throwing EntityTooLarge
     * when exceeded. Used by XML endpoints so a chunked request cannot force
     * unbounded buffering into memory.
     */
    public function readBodyLimited(int $maxBytes): string
    {
        $body = $this->body ?? $this->readBody();

        if ($maxBytes > 0 && strlen($body) > $maxBytes) {
            throw S3Exception::entityTooLarge(strlen($body), $maxBytes);
        }

        return $this->body = $body;
    }

    /**
     * Stream the request body into $sink in chunks, enforcing $maxBytes while
     * streaming (0 = no limit). Handles aws-chunked (Content-Encoding)
     * framing transparently; HTTP chunked is assumed already de-chunked by
     * the SAPI. Returns the total decoded byte count.
     *
     * $inputStream is a test seam: when provided, it is used instead of
     * php://input.
     */
    public function streamBody(callable $sink, int $maxBytes = 0, $inputStream = null): int
    {
        if ($this->method === 'HEAD') {
            return 0;
        }

        // If authentication already buffered the body (SigV4 without an
        // x-amz-content-sha256 header reads it to hash the payload), feed
        // from the cache: php://input is a one-shot stream and cannot be
        // re-read without losing the request data.
        if ($this->body !== null) {
            $total = 0;
            $length = strlen($this->body);
            $pos = 0;
            while ($pos < $length) {
                $chunk = substr($this->body, $pos, self::STREAM_CHUNK_SIZE);
                $pos += strlen($chunk);
                $total += strlen($chunk);
                if ($maxBytes > 0 && $total > $maxBytes) {
                    throw S3Exception::entityTooLarge($total, $maxBytes);
                }
                $sink($chunk);
            }
            $this->assertCompleteBody($total);
            return $total;
        }

        $input = $inputStream ?? @fopen('php://input', 'rb');
        if ($input === false) {
            $this->assertCompleteBody(0);
            return 0;
        }

        try {
            $contentEncoding = $this->getHeader('Content-Encoding');
            if ($contentEncoding !== null && stripos($contentEncoding, 'aws-chunked') !== false) {
                $total = $this->streamAwsChunked($input, $sink, $maxBytes);
                $this->assertCompleteBody($total);
                return $total;
            }

            $total = 0;
            while (!feof($input)) {
                $chunk = fread($input, self::STREAM_CHUNK_SIZE);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $total += strlen($chunk);
                if ($maxBytes > 0 && $total > $maxBytes) {
                    throw S3Exception::entityTooLarge($total, $maxBytes);
                }
                $sink($chunk);
            }

            $this->assertCompleteBody($total);
            return $total;
        } finally {
            fclose($input);
        }
    }

    /**
     * Reject truncated/mismatched request bodies before they are committed to
     * disk. For aws-chunked requests the authoritative length is
     * x-amz-decoded-content-length (Content-Length is the encoded size);
     * otherwise it is Content-Length. Skipped when the header is absent.
     */
    private function assertCompleteBody(int $total): void
    {
        $contentEncoding = $this->getHeader('Content-Encoding');
        $awsChunked = $contentEncoding !== null && stripos($contentEncoding, 'aws-chunked') !== false;

        $expected = $this->getHeader($awsChunked ? 'x-amz-decoded-content-length' : 'content-length');
        if ($expected === null || $expected === '') {
            return;
        }

        $expected = (int)$expected;
        if ($total !== $expected) {
            throw S3Exception::incompleteBody(
                "Expected {$expected} bytes, but received {$total}."
            );
        }
    }

    /**
     * Streaming aws-chunked decoder: "hex-size;ext\r\n<data>\r\n" frames,
     * terminating on a zero-size frame. Trailers after the final frame are
     * ignored (chunk signatures are not verified — documented limitation).
     *
     * A malformed frame or a truncated stream throws (IncompleteBody /
     * InvalidRequest) instead of silently storing a partial object.
     */
    private function streamAwsChunked($input, callable $sink, int $maxBytes): int
    {
        $total = 0;
        $buffer = '';

        while (true) {
            $header = $this->readLineFrom($input, $buffer);
            if ($header === null) {
                // EOF before a terminating 0 frame -> truncated stream.
                throw S3Exception::incompleteBody('Truncated aws-chunked body: missing terminating frame.');
            }

            $header = trim($header);
            if ($header === '') {
                continue;
            }

            $semicolonPos = strpos($header, ';');
            $sizeHex = trim($semicolonPos !== false ? substr($header, 0, $semicolonPos) : $header);

            if ($sizeHex === '' || !ctype_xdigit($sizeHex)) {
                throw S3Exception::invalidRequest("Malformed aws-chunked chunk size: {$sizeHex}");
            }

            $size = hexdec($sizeHex);

            if ($size === 0) {
                break; // Final frame; trailers ignored.
            }

            $remaining = $size;
            while ($remaining > 0) {
                if ($buffer === '') {
                    $read = fread($input, min($remaining, self::STREAM_CHUNK_SIZE));
                    if ($read === false || $read === '') {
                        throw S3Exception::incompleteBody('Truncated aws-chunked body: unexpected EOF mid-chunk.');
                    }
                    $buffer = $read;
                }

                $take = min($remaining, strlen($buffer));
                $data = substr($buffer, 0, $take);
                $buffer = substr($buffer, $take);
                $remaining -= $take;
                $total += $take;

                if ($maxBytes > 0 && $total > $maxBytes) {
                    throw S3Exception::entityTooLarge($total, $maxBytes);
                }

                $sink($data);
            }

            // Consume the CRLF after the chunk data.
            $this->readLineFrom($input, $buffer);
        }

        return $total;
    }

    /**
     * Read one CRLF-terminated line from $input, using (and refilling) the
     * shared $buffer. Returns null on EOF without a line.
     */
    private function readLineFrom($input, string &$buffer): ?string
    {
        while (true) {
            $pos = strpos($buffer, "\r\n");
            if ($pos !== false) {
                $line = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);
                return $line;
            }

            $read = fread($input, self::STREAM_CHUNK_SIZE);
            if ($read === false || $read === '') {
                if ($buffer !== '') {
                    $line = $buffer;
                    $buffer = '';
                    return $line;
                }
                return null;
            }

            $buffer .= $read;
        }
    }

    /**
     * Decode AWS chunked encoding: hex(size);chunk-signature=signature\r\n data\r\n
     *
     * Buffered variant (used when the body was already read into memory).
     * Malformed frames or a truncated body throw instead of returning a
     * silently-shortened payload.
     */
    private function decodeAwsChunked(string $body): string
    {
        $decoded = '';
        $pos = 0;
        $len = strlen($body);

        while ($pos < $len) {
            $lineEnd = strpos($body, "\r\n", $pos);
            if ($lineEnd === false) {
                throw S3Exception::incompleteBody('Truncated aws-chunked body: missing frame terminator.');
            }

            $chunkHeader = substr($body, $pos, $lineEnd - $pos);
            $semicolonPos = strpos($chunkHeader, ';');
            $sizeHex = trim($semicolonPos !== false
                ? substr($chunkHeader, 0, $semicolonPos)
                : $chunkHeader);

            if ($sizeHex === '' || !ctype_xdigit($sizeHex)) {
                throw S3Exception::invalidRequest("Malformed aws-chunked chunk size: {$sizeHex}");
            }

            $size = hexdec($sizeHex);
            if ($size === 0) {
                break;
            }

            $dataStart = $lineEnd + 2;
            if ($dataStart + $size > $len) {
                throw S3Exception::incompleteBody('Truncated aws-chunked body: chunk extends past end of body.');
            }

            $decoded .= substr($body, $dataStart, $size);
            $pos = $dataStart + $size + 2;
        }

        return $decoded;
    }

    private function parsePath(): void
    {
        $path = trim($this->uri, '/');
        $parts = explode('/', $path, 2);

        $this->bucket = $parts[0] ?? '';

        if (isset($parts[1])) {
            $this->key = $parts[1];
        }
    }

    private function parseQueryParams(): void
    {
        parse_str($this->queryString, $this->queryParams);
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getUri(): string
    {
        return $this->uri;
    }

    public function getQueryString(): string
    {
        return $this->queryString;
    }

    public function getHeader(string $name): ?string
    {
        // O(1) case-insensitive lookup via the prebuilt lowercased map.
        return $this->lowerHeaders[strtolower($name)] ?? null;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getBody(): string
    {
        // Lazy read: php://input is only opened on first getBody() call, so
        // HEAD/GET/list requests never touch the request body, and an early
        // size-check in Router can reject oversized PUTs before they load.
        return $this->body ??= $this->readBody();
    }

    public function getBucket(): string
    {
        return $this->bucket;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getQueryParam(string $name): ?string
    {
        return $this->queryParams[$name] ?? null;
    }

    public function hasQueryParam(string $name): bool
    {
        return isset($this->queryParams[$name]);
    }

    public function isPreflight(): bool
    {
        return $this->method === 'OPTIONS';
    }
}

<?php
declare(strict_types=1);

namespace S3Gateway\Auth;

/**
 * Generates SigV4 query-string presigned GET URLs.
 *
 * The panel uses this to hand downloads to the browser without proxying object
 * bytes through PHP. The signature mirrors what Authenticator verifies.
 */
final readonly class Presigner
{
    private const string REGION = 'us-east-1';
    private const string SERVICE = 's3';

    public function __construct(
        private string $host,
        private bool $secure
    ) {
    }

    public function getUrl(
        string $accessKeyId,
        #[\SensitiveParameter] string $secretKey,
        string $bucket,
        string $key,
        int $ttl = 900,
        ?string $disposition = null
    ): string {
        $ttl = max(1, min(604800, $ttl));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $date = $now->format('Ymd');
        $scope = "{$date}/" . self::REGION . '/' . self::SERVICE . '/aws4_request';

        $canonicalUri = $this->canonicalUri($bucket, $key);

        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => "{$accessKeyId}/{$scope}",
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string)$ttl,
            'X-Amz-SignedHeaders' => 'host',
        ];

        if ($disposition !== null && $disposition !== '') {
            $query['response-content-disposition'] = $disposition;
        }

        ksort($query, SORT_STRING);

        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode((string)$name) . '=' . rawurlencode((string)$value);
        }
        $canonicalQuery = implode('&', $pairs);

        $canonicalRequest = implode("\n", [
            'GET',
            $canonicalUri,
            $canonicalQuery,
            'host:' . $this->host,
            '',
            'host',
            'UNSIGNED-PAYLOAD',
        ]);

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $signature = hash_hmac(
            'sha256',
            $stringToSign,
            $this->signingKey($secretKey, $date)
        );

        $scheme = $this->secure ? 'https' : 'http';

        return "{$scheme}://{$this->host}{$canonicalUri}?{$canonicalQuery}&X-Amz-Signature={$signature}";
    }

    private function canonicalUri(string $bucket, string $key): string
    {
        $segments = explode('/', $key);
        $encoded = array_map(
            static fn(string $segment): string => rawurlencode(rawurldecode($segment)),
            $segments
        );

        return '/' . rawurlencode($bucket) . '/' . implode('/', $encoded);
    }

    private function signingKey(#[\SensitiveParameter] string $secretKey, string $date): string
    {
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', self::REGION, $kDate, true);
        $kService = hash_hmac('sha256', self::SERVICE, $kRegion, true);

        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }
}

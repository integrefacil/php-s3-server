<?php
declare(strict_types=1);

namespace S3Gateway\Tests\S3;

use PHPUnit\Framework\TestCase;
use S3Gateway\Exception\S3Exception;
use S3Gateway\S3\ContentMd5;

class ContentMd5Test extends TestCase
{
    public function testAcceptsMatchingDigest(): void
    {
        $body = 'hello world';
        $header = base64_encode(md5($body, true));

        ContentMd5::verify($header, md5($body));

        $this->addToAssertionCount(1);
    }

    public function testIgnoresMissingHeader(): void
    {
        ContentMd5::verify(null, md5('anything'));

        $this->addToAssertionCount(1);
    }

    public function testRejectsMismatchedDigest(): void
    {
        $header = base64_encode(md5('other body', true));

        try {
            ContentMd5::verify($header, md5('actual body'));
            $this->fail('Expected BadDigest exception');
        } catch (S3Exception $e) {
            $this->assertEquals('BadDigest', $e->getS3Code());
            $this->assertEquals(400, $e->getHttpStatus());
        }
    }

    public function testRejectsMalformedDigest(): void
    {
        foreach (['not-base64!', '', base64_encode('too short')] as $header) {
            try {
                ContentMd5::verify($header, md5('actual body'));
                $this->fail('Expected InvalidDigest exception for: ' . $header);
            } catch (S3Exception $e) {
                $this->assertEquals('InvalidDigest', $e->getS3Code());
                $this->assertEquals(400, $e->getHttpStatus());
            }
        }
    }
}

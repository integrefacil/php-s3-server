<?php
declare(strict_types=1);

namespace S3Gateway\Tests\Admin;

use PHPUnit\Framework\TestCase;
use S3Gateway\Admin\Security\Totp;

final class TotpTest extends TestCase
{
    /** Base32 of the RFC 6238 SHA-1 test secret ("12345678901234567890"). */
    private const string RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testRfc6238Vector(): void
    {
        $totp = new Totp();

        // RFC 6238 SHA-1, 6-digit truncation of 94287082 at T=59.
        $this->assertSame('287082', $totp->codeAt(self::RFC_SECRET, 59));
        $this->assertTrue($totp->verify(self::RFC_SECRET, '287082', 0, 59));
        $this->assertFalse($totp->verify(self::RFC_SECRET, '287083', 0, 59));
    }

    public function testWindowAcceptsNeighbouringStep(): void
    {
        $totp = new Totp();
        // T=0 is counter 0, while T=59 is counter 1.
        $previous = $totp->codeAt(self::RFC_SECRET, 0);

        $this->assertTrue($totp->verify(self::RFC_SECRET, $previous, 1, 59));
        $this->assertFalse($totp->verify(self::RFC_SECRET, $previous, 0, 59));
    }

    public function testGeneratedSecretVerifiesItsOwnCode(): void
    {
        $totp = new Totp();
        $secret = $totp->generateSecret();
        $code = $totp->codeAt($secret, 1700000000);

        $this->assertSame(32, strlen($secret));
        $this->assertTrue($totp->verify($secret, $code, 0, 1700000000));
    }

    public function testRejectsMalformedCodes(): void
    {
        $totp = new Totp();

        $this->assertFalse($totp->verify(self::RFC_SECRET, 'abcdef', 0, 59));
        $this->assertFalse($totp->verify(self::RFC_SECRET, '12345', 0, 59));
        $this->assertFalse($totp->verify('not-base32!', '123456', 0, 59));
    }

    public function testOtpauthUriContainsParameters(): void
    {
        $uri = new Totp()->otpauthUri('S3 Gateway', 'admin', self::RFC_SECRET);

        $this->assertStringStartsWith('otpauth://totp/S3%20Gateway:admin?', $uri);
        $this->assertStringContainsString('secret=' . self::RFC_SECRET, $uri);
        $this->assertStringContainsString('period=30', $uri);
    }
}

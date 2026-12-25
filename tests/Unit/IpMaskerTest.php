<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Statio\Domain\IpMasker;

final class IpMaskerTest extends TestCase
{
    private IpMasker $masker;

    protected function setUp(): void
    {
        $this->masker = new IpMasker();
    }

    public function testIpv4LastOctetZeroed(): void
    {
        $this->assertSame('192.168.1.0', $this->masker->maskIp('192.168.1.42'));
        $this->assertSame('10.0.0.0',    $this->masker->maskIp('10.0.0.1'));
        $this->assertSame('203.0.113.0', $this->masker->maskIp('203.0.113.50'));
    }

    public function testIpv6TruncatedTo48(): void
    {
        $masked = $this->masker->maskIp('2001:db8:abcd:1234:5678:9abc:def0:1234');
        $this->assertIsString($masked);
        $this->assertStringStartsWith('2001:db8:abcd', $masked);
        $this->assertStringNotContainsString('5678', $masked);
    }

    public function testNullAndInvalidReturnNull(): void
    {
        $this->assertNull($this->masker->maskIp(null));
        $this->assertNull($this->masker->maskIp(''));
        $this->assertNull($this->masker->maskIp('not-an-ip'));
        $this->assertNull($this->masker->maskIp('999.999.999.999'));
    }
}

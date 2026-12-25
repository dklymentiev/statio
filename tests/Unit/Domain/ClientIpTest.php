<?php

declare(strict_types=1);

namespace Statio\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\ClientIp;

/** Whose address is believed. */
#[CoversClass(ClientIp::class)]
final class ClientIpTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $server;

    protected function setUp(): void { $this->server = $_SERVER; }
    protected function tearDown(): void { $_SERVER = $this->server; }

    /** @return iterable<string, array{0:string, 1:?string, 2:array<string,string>}> expected, who connected, headers */
    public static function requests(): iterable
    {
        $cf = 'HTTP_CF_CONNECTING_IP'; $xff = 'HTTP_X_FORWARDED_FOR'; $real = 'HTTP_X_REAL_IP';
        yield 'nobody' => ['0.0.0.0', null, []];
        yield 'straight to us' => ['203.0.113.5', '203.0.113.5', []];
        yield 'straight to us with forged headers' => ['203.0.113.5', '203.0.113.5', [$cf => '8.8.8.8', $xff => '8.8.8.8', $real => '8.8.8.8']];
        yield 'as on production: the proxy has put the address back' => ['198.51.100.7', '172.19.0.1', [$cf => '198.51.100.7', $xff => '198.51.100.7, 198.51.100.7', $real => '198.51.100.7']];
        yield 'past Cloudflare to the proxy, with a forged address' => ['203.0.113.5', '172.19.0.1', [$cf => '8.8.8.8', $xff => '203.0.113.5', $real => '203.0.113.5']];
        yield 'the same with a forged chain' => ['203.0.113.5', '172.19.0.1', [$cf => '8.8.8.8', $xff => '8.8.8.8, 162.158.1.1, 203.0.113.5', $real => '203.0.113.5']];
        yield 'the proxy sees Cloudflare only' => ['198.51.100.7', '127.0.0.1', [$cf => '198.51.100.7', $xff => '9.9.9.9, 198.51.100.7, 172.64.0.9', $real => '172.64.0.9']];
        yield 'Cloudflare connects itself' => ['198.51.100.7', '104.27.255.254', [$cf => '198.51.100.7']];
        yield 'over IPv6' => ['2001:db8::7', '2606:4700:10::1', [$cf => '2001:db8::7']];
        yield 'next to a Cloudflare network' => ['172.72.0.1', '172.72.0.1', [$cf => '8.8.8.8']];
        yield 'a visitor who has a Cloudflare address' => ['104.28.201.5', '172.19.0.1', [$cf => '104.28.201.5', $xff => '104.28.201.5, 104.28.201.5', $real => '104.28.201.5']];
        yield 'a tunnel that names only Cloudflare\'s header' => ['198.51.100.7', '127.0.0.1', [$cf => '198.51.100.7']];
        yield 'a proxy with X-Real-IP only' => ['198.51.100.7', '10.0.0.2', [$real => '198.51.100.7']];
        yield 'rubbish in the headers' => ['10.0.0.2', '10.0.0.2', [$cf => 'x', $xff => 'unknown, <b>', $real => '']];
    }

    /** @param array<string,string> $headers */
    #[DataProvider('requests')]
    public function testAddress(string $expected, ?string $peer, array $headers): void
    {
        foreach (['REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $key) unset($_SERVER[$key]);
        $_SERVER = $headers + ($peer === null ? [] : ['REMOTE_ADDR' => $peer]) + $_SERVER;
        self::assertSame($expected, ClientIp::resolve());
    }
}

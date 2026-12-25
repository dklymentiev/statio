<?php

declare(strict_types=1);

namespace Statio\Tests\Unit\Domain;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\Network;

#[CoversClass(Network::class)]
final class NetworkTest extends TestCase
{
    /** @return iterable<string, array{0:?string, 1:int, 2:string}> the kind, number and name as DB-IP files them */
    public static function networks(): iterable
    {
        foreach ([
            [Network::HOME, 7922, 'Comcast Cable Communications, LLC'], [Network::HOME, 7018, 'AT&T Enterprises, LLC'],
            [Network::MOBILE, 6167, 'Verizon Business'], [Network::HOME, 701, 'Verizon Business'],
            [Network::MOBILE, 21928, 'T-Mobile USA, Inc.'], [Network::MOBILE, 55836, 'Reliance Jio Infocomm Limited'],
            [Network::RELAY, 13335, 'Cloudflare, Inc.'], [Network::RELAY, 54113, 'Fastly, Inc.'], [Network::CLOUD, 394192, 'Fastly, Inc.'],
            [Network::RELAY, 36183, 'Akamai Technologies, Inc.'], [Network::RELAY, 212238, 'Datacamp Limited'],
            [Network::CLOUD, 132203, 'Shenzhen Tencent Computer Systems Company Limited'], [Network::CLOUD, 45102, 'Alibaba (US) Technology Co., Ltd.'],
            [Network::CLOUD, 14618, 'Amazon.com, Inc.'], [Network::CLOUD, 396982, 'Google LLC'], [Network::CLOUD, 8075, 'Microsoft Corporation'],
            [Network::CLOUD, 14061, 'DigitalOcean, LLC'], [Network::CLOUD, 24940, 'Hetzner Online GmbH'], [Network::CLOUD, 32934, 'Facebook, Inc.'],
            [Network::HOME, 20115, 'Charter Communications'], [Network::HOME, 3320, 'Deutsche Telekom AG'], [Network::HOME, 4837, 'CHINA UNICOM China169 Backbone'],
            [Network::HOME, 18881, 'TELEFÔNICA BRASIL S.A'], [Network::ORGANIZATION, 22616, 'ZSCALER, INC.'],
            [Network::ORGANIZATION, 64500, 'University of Example'], [Network::ORGANIZATION, 64501, 'First Example Bank'],
            [null, 64502, 'EXAMPLE-3'],
        ] as [$type, $asn, $name]) {
            yield "{$asn} {$name}" => [$type, $asn, $name];
        }
    }

    #[DataProvider('networks')]
    public function testType(?string $type, int $asn, string $name): void
    {
        self::assertSame($type, Network::type($asn, $name));
    }

    public function testWithoutTheFileNothingIsKnownAndNothingBreaks(): void
    {
        foreach (['/nowhere.mmdb', __FILE__] as $path) {
            $network = new Network($path);
            self::assertFalse($network->isAvailable());
            self::assertSame(['asn' => null, 'name' => null, 'type' => null], $network->lookup('8.8.8.0'));
        }
    }
}

<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Statio\Domain\TokenGenerator;
use Statio\Services\CollectService;

/** The published contracts name what the pixel sends and what the server reads. */
#[CoversNothing]
final class SchemasTest extends TestCase
{
    /** @return iterable<string, array{0:string}> */
    public static function kinds(): iterable
    {
        foreach (['collect', 'event', 'behavior'] as $name) yield $name => [$name];
    }

    #[DataProvider('kinds')]
    public function testThePixelKeepsTheContract(string $name): void
    {
        $pixel = file_get_contents(__DIR__ . '/../../widget/pixel.js');
        preg_match('#send\("/api/' . $name . '", \{(.*?)\n\s*\}\);#s', $pixel, $m);
        self::assertNotEmpty($m, 'where the pixel sends it');
        preg_match_all('/^\s*(\w+):/m', $m[1], $sent);
        $known = $this->fields($name);
        self::assertSame([], array_diff([...$sent[1], 'site_guid', 'visitor_token', 'session_token', 'ts'], $known));
    }

    public function testEveryNumberTheServerKeepsIsInTheContract(): void
    {
        $kept = array_keys((new \ReflectionClassConstant(CollectService::class, 'BEHAVIOR_LIMITS'))->getValue());
        self::assertSame([], array_diff($kept, $this->fields('behavior')));
    }

    public function testEveryContractTakesTheIdsWeMake(): void
    {
        foreach (glob(__DIR__ . '/../../schemas/*.json') as $file) {
            $guid = json_decode(file_get_contents($file), true)['properties']['site_guid']['pattern'] ?? null;
            // One id in a few has a "-" or a "_" in it.
            for ($i = 0; $guid !== null && $i < 50; $i++) self::assertMatchesRegularExpression("/{$guid}/", (new TokenGenerator())->generateSiteGuid(), basename($file));
        }
    }

    /** @return list<string> */
    private function fields(string $name): array
    {
        return array_keys(json_decode(file_get_contents(__DIR__ . "/../../schemas/{$name}-request.schema.json"), true, 32, JSON_THROW_ON_ERROR)['properties']);
    }
}

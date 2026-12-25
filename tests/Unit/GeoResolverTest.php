<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Statio\Domain\GeoResolver;

/**
 * The behaviour worth pinning here is the failure behaviour.
 *
 * Correct lookups are proven operationally -- `geo-resolve.php --status` reports
 * coverage per site against the real database, and a 125 MB fixture has no
 * business in a git repository. What a test can prove, and what actually
 * protects the product, is that a resolver with no usable database degrades to
 * nulls instead of throwing: the job runs on a schedule against live rows, and
 * an exception there is a stuck queue.
 *
 * The real-database cases below run only when a database happens to be present,
 * so they help in development without making CI depend on a download.
 */
final class GeoResolverTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/statio-geo-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir);
    }

    public function testMissingDatabaseIsUnavailableAndNeverThrows(): void
    {
        $resolver = new GeoResolver($this->tmpDir . '/does-not-exist.mmdb');

        $this->assertFalse($resolver->isAvailable());
        $this->assertStringContainsString('not found', (string) $resolver->failure());
        $this->assertSame(
            ['country' => null, 'region' => null, 'city' => null],
            $resolver->lookup('8.8.8.0'),
        );
    }

    public function testCorruptDatabaseIsUnavailableAndNeverThrows(): void
    {
        $path = $this->tmpDir . '/corrupt.mmdb';
        file_put_contents($path, random_bytes(4096));

        $resolver = new GeoResolver($path);

        $this->assertFalse($resolver->isAvailable());
        $this->assertStringContainsString('unreadable', (string) $resolver->failure());
        $this->assertSame(
            ['country' => null, 'region' => null, 'city' => null],
            $resolver->lookup('8.8.8.0'),
        );
    }

    public function testEmptyAndMalformedInputReturnNulls(): void
    {
        $resolver = new GeoResolver($this->tmpDir . '/does-not-exist.mmdb');
        $empty    = ['country' => null, 'region' => null, 'city' => null];

        $this->assertSame($empty, $resolver->lookup(null));
        $this->assertSame($empty, $resolver->lookup(''));
        $this->assertSame($empty, $resolver->lookup('not an address'));
    }

    public function testAgeIsNullWhenThereIsNoFile(): void
    {
        $resolver = new GeoResolver($this->tmpDir . '/does-not-exist.mmdb');
        $this->assertNull($resolver->ageInDays());
    }

    public function testResolvesTruncatedNetworksWhenADatabaseIsPresent(): void
    {
        $path = getenv('GEOIP_DB_PATH') ?: dirname(__DIR__, 2) . '/data/geo/dbip-city-lite.mmdb';
        if (!is_readable($path)) {
            $this->markTestSkipped('no geo database at ' . $path . ' (run scripts/geo-update-db.sh)');
        }

        $resolver = new GeoResolver($path);
        $this->assertTrue($resolver->isAvailable(), (string) $resolver->failure());

        // The whole design rests on the TRUNCATED address still resolving, for
        // both families. If this ever stops holding, the job is looking up
        // something it should not have.
        $v4 = $resolver->lookup('8.8.8.0');
        $this->assertSame('US', $v4['country']);
        $this->assertNotNull($v4['city']);

        $v6 = $resolver->lookup('2600:1900::');
        $this->assertNotNull($v6['country']);

        $this->assertIsInt($resolver->ageInDays());
    }
}

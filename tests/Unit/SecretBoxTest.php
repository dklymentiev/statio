<?php

declare(strict_types=1);

namespace Statio\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Statio\Domain\SecretBox;

final class SecretBoxTest extends TestCase
{
    private const APP_KEY_A = '0123456789abcdef' . '0123456789abcdef' . '0123456789abcdef' . '0123456789abcdef';
    private const APP_KEY_B = 'fedcba9876543210' . 'fedcba9876543210' . 'fedcba9876543210' . 'fedcba9876543210';

    public function testRoundtrip(): void
    {
        $box = new SecretBox(self::APP_KEY_A);
        $pt  = 'JBSWY3DPEHPK3PXP'; // a typical TOTP base32 secret
        $env = $box->encrypt($pt);
        $this->assertNotSame($pt, $env);
        $this->assertSame($pt, $box->decrypt($env));
    }

    public function testEachEncryptionUsesFreshNonce(): void
    {
        $box = new SecretBox(self::APP_KEY_A);
        $a = $box->encrypt('same plaintext');
        $b = $box->encrypt('same plaintext');
        $this->assertNotSame($a, $b, 'fresh nonce must produce different envelopes');
        $this->assertSame('same plaintext', $box->decrypt($a));
        $this->assertSame('same plaintext', $box->decrypt($b));
    }

    public function testWrongKeyRejected(): void
    {
        $boxA = new SecretBox(self::APP_KEY_A);
        $boxB = new SecretBox(self::APP_KEY_B);
        $env  = $boxA->encrypt('top secret');
        $this->expectException(\RuntimeException::class);
        $boxB->decrypt($env);
    }

    public function testTamperedCiphertextRejected(): void
    {
        $box = new SecretBox(self::APP_KEY_A);
        $env = $box->encrypt('top secret');
        $bin = base64_decode($env, true);
        // flip a bit deep inside the ciphertext (after version+nonce, before tag)
        $bin[20] = chr(ord($bin[20]) ^ 0x01);
        $tampered = base64_encode($bin);
        $this->expectException(\RuntimeException::class);
        $box->decrypt($tampered);
    }

    public function testTamperedTagRejected(): void
    {
        $box = new SecretBox(self::APP_KEY_A);
        $env = $box->encrypt('top secret');
        $bin = base64_decode($env, true);
        // flip last byte (within auth tag)
        $bin[strlen($bin) - 1] = chr(ord($bin[strlen($bin) - 1]) ^ 0x01);
        $this->expectException(\RuntimeException::class);
        $box->decrypt(base64_encode($bin));
    }

    public function testUnknownVersionByteRejected(): void
    {
        $box = new SecretBox(self::APP_KEY_A);
        $env = $box->encrypt('top secret');
        $bin = base64_decode($env, true);
        $bin[0] = chr(0xFF);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/version/');
        $box->decrypt(base64_encode($bin));
    }

    public function testShortEnvelopeRejected(): void
    {
        $box = new SecretBox(self::APP_KEY_A);
        $this->expectException(\RuntimeException::class);
        $box->decrypt(base64_encode("\x01short"));
    }

    public function testInvalidBase64Rejected(): void
    {
        $box = new SecretBox(self::APP_KEY_A);
        $this->expectException(\RuntimeException::class);
        $box->decrypt('!!!not base64!!!');
    }

    public function testShortAppKeyRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SecretBox('too-short-key');
    }

    public function testEmptyPlaintextWorks(): void
    {
        $box = new SecretBox(self::APP_KEY_A);
        $env = $box->encrypt('');
        $this->assertSame('', $box->decrypt($env));
    }
}

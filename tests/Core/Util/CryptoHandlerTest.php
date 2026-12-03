<?php

declare(strict_types=1);

namespace Twint\Tests\Core\Util;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Twint\Core\Util\CryptoHandler;

/**
 * @internal
 */
class CryptoHandlerTest extends TestCase
{
    private const PAIRING_ID = 'f5d8eb33-6759-4800-8174-e2b86f0f1526';

    private const SECRET = 'unit-test-app-secret';

    private CryptoHandler $crypto;

    protected function setUp(): void
    {
        $this->crypto = new CryptoHandler(self::SECRET);
    }

    public function testHashUnHashRoundTrip(): void
    {
        self::assertSame(self::PAIRING_ID, $this->crypto->unHash($this->crypto->hash(self::PAIRING_ID)));
    }

    public function testTokenIsUrlAndPathSafe(): void
    {
        self::assertMatchesRegularExpression(
            '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/',
            $this->crypto->hash(self::PAIRING_ID)
        );
    }

    public function testTamperedPayloadIsRejected(): void
    {
        [$payload, $signature] = explode('.', $this->crypto->hash(self::PAIRING_ID));

        $this->expectException(InvalidArgumentException::class);
        $this->crypto->unHash($this->flipFirstChar($payload) . '.' . $signature);
    }

    public function testTamperedSignatureIsRejected(): void
    {
        [$payload, $signature] = explode('.', $this->crypto->hash(self::PAIRING_ID));

        $this->expectException(InvalidArgumentException::class);
        $this->crypto->unHash($payload . '.' . $this->flipFirstChar($signature));
    }

    public function testLegacyEncodedTokenIsRejected(): void
    {
        // Old format: base64(hex(id)), no signature.
        $this->expectException(InvalidArgumentException::class);
        $this->crypto->unHash(base64_encode(bin2hex(self::PAIRING_ID)));
    }

    public function testTokenSignedWithAnotherSecretIsRejected(): void
    {
        $token = (new CryptoHandler('another-secret'))->hash(self::PAIRING_ID);

        $this->expectException(InvalidArgumentException::class);
        $this->crypto->unHash($token);
    }

    public function testSignatureIsNotComputedWithTheSecretItself(): void
    {
        [, $signature] = explode('.', $this->crypto->hash(self::PAIRING_ID));

        // The secret also keys the HMAC of encrypt()/decrypt(); tokens use a derived subkey.
        $withSecret = hash_hmac('sha256', self::PAIRING_ID, self::SECRET, true);
        self::assertNotSame(rtrim(strtr(base64_encode($withSecret), '+/', '-_'), '='), $signature);
    }

    private function flipFirstChar(string $value): string
    {
        return ($value[0] === 'A' ? 'B' : 'A') . substr($value, 1);
    }
}

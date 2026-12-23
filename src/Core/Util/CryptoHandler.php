<?php

declare(strict_types=1);

namespace Twint\Core\Util;

use InvalidArgumentException;

class CryptoHandler
{
    public const CIPHERING = 'AES-128-CBC';

    private const SIGNING_KEY_CONTEXT = 'twint-shopware/signed-token';

    public function __construct(
        private readonly string $key
    ) {
    }

    /**
     * Encrypts the given data using OpenSSL.
     *
     * @param string $data The data to be encrypted.
     * @throws InvalidArgumentException If the encryption fails.
     * @return string The encrypted data, base64 encoded.
     */
    public function encrypt(string $data): string
    {
        $ivLen = openssl_cipher_iv_length(self::CIPHERING);
        if ($ivLen === false) {
            throw new InvalidArgumentException('Invalid cipher algorithm.');
        }

        $iv = openssl_random_pseudo_bytes($ivLen);
        if ($iv === '' || $iv === '0') {
            throw new InvalidArgumentException('Failed to generate initialization vector.');
        }

        $ciphertextRaw = openssl_encrypt($data, self::CIPHERING, $this->key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertextRaw === false) {
            throw new InvalidArgumentException('Encryption failed.');
        }

        $hmac = hash_hmac('sha256', $ciphertextRaw, $this->key, true);

        return base64_encode($iv . $hmac . $ciphertextRaw);
    }

    /**
     * Decrypts the given encoded data.
     *
     * @param string $encodedData The encoded data to be decrypted.
     * @throws InvalidArgumentException If the input data is invalid or cannot be decrypted.
     * @return string The decrypted data.
     */
    public function decrypt(string $encodedData): string
    {
        $c = base64_decode($encodedData, true);
        if ($c === false) {
            throw new InvalidArgumentException('Invalid base64 encoded data.');
        }

        $ivLen = openssl_cipher_iv_length(self::CIPHERING);
        if ($ivLen === false) {
            throw new InvalidArgumentException('Invalid cipher algorithm.');
        }

        $iv = substr($c, 0, $ivLen);

        // Assuming $sha2len is a constant, replace it with the actual value
        $hmacLen = 32; // Replace 32 with the actual length of the HMAC
        $ciphertextOffset = $ivLen + $hmacLen;

        $ciphertextRaw = substr($c, $ciphertextOffset);
        if ($ciphertextRaw === '' || $ciphertextRaw === '0') {
            throw new InvalidArgumentException('Invalid ciphertext data.');
        }

        $decryptedData = openssl_decrypt($ciphertextRaw, self::CIPHERING, $this->key, OPENSSL_RAW_DATA, $iv);
        if ($decryptedData === false) {
            throw new InvalidArgumentException('Failed to decrypt the data.');
        }

        $expectedHmac = hash_hmac('sha256', $ciphertextRaw, $this->key, true);

        $hmac = substr($c, $ivLen, $hmacLen);
        if (!hash_equals($hmac, $expectedHmac)) {
            throw new InvalidArgumentException('HMAC verification failed. The data may have been tampered with.');
        }

        return $decryptedData;
    }

    /**
     * Signs the given value and returns a URL-safe, tamper-evident token.
     *
     * The token is `base64url(data).base64url(HMAC-SHA256(data, signing key))`. The value stays
     * recoverable (ownership is checked where the token is used); the signature stops forging a
     * token for a value the caller never received. It contains no "/" so it fits one path segment.
     *
     * @param string $data The input string to be signed.
     * @return string The signed, URL-safe token.
     */
    public function hash(string $data): string
    {
        $signature = hash_hmac('sha256', $data, $this->signingKey(), true);

        return $this->base64UrlEncode($data) . '.' . $this->base64UrlEncode($signature);
    }

    /**
     * Verifies a token produced by hash() and returns the original value.
     *
     * @param string $encodedData The signed token.
     * @throws InvalidArgumentException If the token is malformed or the signature does not match.
     * @return string The original value.
     */
    public function unHash(string $encodedData): string
    {
        $parts = explode('.', $encodedData);
        if (count($parts) !== 2) {
            throw new InvalidArgumentException('Invalid signed token.');
        }

        [$payload, $signature] = $parts;
        $data = $this->base64UrlDecode($payload);

        $expected = hash_hmac('sha256', $data, $this->signingKey(), true);
        if (!hash_equals($expected, $this->base64UrlDecode($signature))) {
            throw new InvalidArgumentException('Signature verification failed.');
        }

        return $data;
    }

    /**
     * Subkey used only for signing tokens, derived from the app secret, so a token signature can
     * never stand in for the HMAC that encrypt()/decrypt() compute with the secret itself.
     */
    private function signingKey(): string
    {
        return hash_hmac('sha256', self::SIGNING_KEY_CONTEXT, $this->key, true);
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder !== 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid base64url token.');
        }

        return $decoded;
    }
}

<?php
declare(strict_types=1);

namespace Hip\Crypto;

use RuntimeException;

/**
 * Field-level encryption at rest (libsodium secretbox: XSalsa20-Poly1305, authenticated).
 * Stored form: "v1:" + base64(nonce . ciphertext). The prefix leaves room for key rotation later.
 * Losing APP_KEY makes the data unreadable: back it up separately from database backups.
 */
final class Cipher
{
    private function __construct(private string $key) {}

    public static function fromBase64(string $b64): self
    {
        $key = base64_decode($b64, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException('APP_KEY must be base64 of 32 random bytes: php -r \'echo base64_encode(random_bytes(32));\'');
        }

        return new self($key);
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function decrypt(string $stored): string
    {
        $raw = str_starts_with($stored, 'v1:') ? base64_decode(substr($stored, 3), true) : false;
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Unreadable encrypted value.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key,
        );
        if ($plain === false) {
            throw new RuntimeException('Decryption failed (wrong APP_KEY or tampered data).');
        }

        return $plain;
    }
}

<?php

declare(strict_types=1);

namespace App\Encryption;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Encrypts secret parameter values at rest (libsodium secretbox).
 *
 * Stored format: 24-byte nonce followed by the secretbox ciphertext
 * (MAC included), as raw bytes in `encrypted_value`.
 */
final class SecretValueEncryptor
{
    private readonly string $key;

    public function __construct(
        #[Autowire('%env(APP_ENCRYPTION_KEY)%')]
        string $keyMaterial,
    ) {
        if ('' === $keyMaterial) {
            throw new \LogicException('APP_ENCRYPTION_KEY is not set: cannot encrypt secret parameter values.');
        }
        $this->key = hash('sha256', $keyMaterial, true);
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return $nonce.\sodium_crypto_secretbox($plaintext, $nonce, $this->key);
    }

    public function decrypt(string $ciphertext): string
    {
        $nonce = substr($ciphertext, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($ciphertext, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plaintext = \sodium_crypto_secretbox_open($box, $nonce, $this->key);
        if (false === $plaintext) {
            throw new \LogicException('Unable to decrypt secret parameter value.');
        }

        return $plaintext;
    }
}

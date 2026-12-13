<?php

declare(strict_types=1);

namespace App\Sentinel\Core;

use InvalidArgumentException;
use RuntimeException;

/**
 * AES-256-GCM field encryption (server side, NOT end-to-end).
 *
 * The context string binds a ciphertext to its location (tenant, column and
 * record id) so a value encrypted for one row cannot be replayed into another.
 */
final class CryptoVault
{
    private const ALG = 'aes-256-gcm';

    /** @param  array<string, string>  $keys  version => raw 32-byte key */
    public function __construct(private array $keys, private string $current)
    {
        foreach ($keys as $key) {
            if (strlen($key) !== 32) {
                throw new InvalidArgumentException('Vault keys must be exactly 32 bytes.');
            }
        }
        if (! isset($keys[$current])) {
            throw new InvalidArgumentException('Current vault key version is not in the keyring.');
        }
    }

    /** @return array{ciphertext:string, iv:string, authTag:string, algorithm:string, keyVersion:string} */
    public function encrypt(string $plain, string $context): array
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(
            $plain,
            self::ALG,
            $this->keys[$this->current],
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $context,
            16,
        );

        if ($cipher === false) {
            throw new RuntimeException('Encryption failed.');
        }

        return [
            'ciphertext' => base64_encode($cipher),
            'iv' => base64_encode($iv),
            'authTag' => base64_encode($tag),
            'algorithm' => self::ALG,
            'keyVersion' => $this->current,
        ];
    }

    /** @param  array<string, mixed>  $envelope */
    public function decrypt(array $envelope, string $context): string
    {
        $key = $this->keys[$envelope['keyVersion'] ?? ''] ?? null;
        $iv = base64_decode((string) ($envelope['iv'] ?? ''), true);
        $tag = base64_decode((string) ($envelope['authTag'] ?? ''), true);
        $cipher = base64_decode((string) ($envelope['ciphertext'] ?? ''), true);

        if ($key === null || ($envelope['algorithm'] ?? '') !== self::ALG
            || $iv === false || strlen($iv) !== 12
            || $tag === false || strlen($tag) !== 16
            || $cipher === false) {
            throw new RuntimeException('Invalid encryption envelope.');
        }

        $plain = openssl_decrypt($cipher, self::ALG, $key, OPENSSL_RAW_DATA, $iv, $tag, $context);
        if ($plain === false) {
            throw new RuntimeException('Authentication failed.');
        }

        return $plain;
    }
}

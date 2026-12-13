<?php

namespace Plugins\contactinbox\Models;

use RuntimeException;

/** Encrypt personal data separately from the queryable delivery queue. */
final class Vault
{
    private string $key;

    public function __construct(string $path, bool $initialize)
    {
        if (!extension_loaded('sodium')) { throw new RuntimeException('Contact Inbox requires sodium.'); }
        if ($initialize && !file_exists($path)) {
            // The caller holds the database write lock during initialization.
            $mask = umask(0077);
            try {
                $handle = @fopen($path, 'xb');
            } finally {
                umask($mask);
            }
            if (!$handle) { throw new RuntimeException('Cannot create the inbox key.'); }
            try {
                $new = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
                if (fwrite($handle, $new) !== strlen($new) || !fflush($handle) || !fsync($handle)) {
                    throw new RuntimeException('Cannot persist the inbox key.');
                }
            } finally {
                fclose($handle);
            }
        }
        $key = @file_get_contents($path);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new RuntimeException('Missing or invalid inbox key.');
        }
        $this->key = $key;
    }

    public function seal(string $context, array $data): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            json_encode($data, JSON_THROW_ON_ERROR), $context, $nonce, $this->key
        );
        return base64_encode($nonce . $cipher);
    }

    public function open(string $context, string $value): array
    {
        $bytes = base64_decode($value, true);
        $size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $plain = $bytes !== false && strlen($bytes) > $size
            ? sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes, $size), $context, substr($bytes, 0, $size), $this->key)
            : false;
        if ($plain === false) { throw new RuntimeException('Inbox authentication failed.'); }
        return json_decode($plain, true, 16, JSON_THROW_ON_ERROR);
    }
}

<?php

declare(strict_types=1);

namespace Codepunker\Cipher;

/**
 * Authenticated encryption using libsodium:
 * - KDF: Argon2id (sodium_crypto_pwhash, ALG_ARGON2ID13)
 * - AEAD: XChaCha20-Poly1305-IETF
 *
 * Envelope format:
 *   "MEA2:" + base64(header || ciphertext_with_poly1305_tag)
 *
 * Header (58 bytes, authenticated as AAD):
 *   4 bytes  magic    ("MEA2")
 *   1 byte   version  (2)
 *   1 byte   kdf      (1 = Argon2id13)
 *   4 bytes  opsLimit (uint32 big-endian)
 *   8 bytes  memLimit (uint64 big-endian)
 *   16 bytes salt     (random Argon2id salt)
 *   24 bytes nonce    (random XChaCha20-Poly1305 nonce)
 */
class Crypto
{
    public const PREFIX = 'MEA2:';
    public const MAGIC = 'MEA2';
    public const VERSION = 2;
    public const KDF_ARGON2ID13 = 1;
    public const HEADER_LEN = 58;

    public const ERR_AUTH_FAILED = 100;
    public const ERR_FORMAT = 101;

    private const MAX_OPS_LIMIT = 16;
    private const MAX_MEM_LIMIT = 1073741824; // 1 GiB

    /**
     * Encrypt plaintext using a password.
     */
    public static function encrypt(
        #[\SensitiveParameter] string $plaintext,
        #[\SensitiveParameter] string $password
    ): string {
        self::assertSodium();

        if ($password === '') {
            throw new \InvalidArgumentException('Password cannot be empty.');
        }

        $opsLimit = SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE;
        $memLimit = SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE;
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        $header = pack('a4CCNJ', self::MAGIC, self::VERSION, self::KDF_ARGON2ID13, $opsLimit, $memLimit)
            . $salt
            . $nonce;

        if (strlen($header) !== self::HEADER_LEN) {
            throw new \RuntimeException('Internal error: invalid envelope header length.', self::ERR_FORMAT);
        }

        $key = null;
        try {
            $key = sodium_crypto_pwhash(
                SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
                $password,
                $salt,
                $opsLimit,
                $memLimit,
                SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
            );

            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $plaintext,
                $header,
                $nonce,
                $key
            );
        } finally {
            if (is_string($key)) {
                sodium_memzero($key);
            }
        }

        return self::PREFIX . base64_encode($header . $ciphertext);
    }

    /**
     * Decrypt an MEA2-encoded ciphertext using a password.
     */
    public static function decrypt(
        string $encoded,
        #[\SensitiveParameter] string $password
    ): string {
        self::assertSodium();

        if ($password === '') {
            throw new \InvalidArgumentException('Password cannot be empty.');
        }

        $trimmed = trim($encoded);
        if (!str_starts_with($trimmed, self::PREFIX)) {
            throw new \RuntimeException('Unsupported or invalid encrypted format (expected MEA2).', self::ERR_FORMAT);
        }

        $raw = base64_decode(substr($trimmed, strlen(self::PREFIX)), true);
        $minLength = self::HEADER_LEN + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
        if ($raw === false || strlen($raw) < $minLength) {
            throw new \RuntimeException('Corrupted ciphertext: payload is invalid or truncated.', self::ERR_FORMAT);
        }

        $header = substr($raw, 0, self::HEADER_LEN);
        $ciphertext = substr($raw, self::HEADER_LEN);

        $meta = unpack('a4magic/Cversion/Ckdf/Nops/Jmem', substr($header, 0, 18));
        if ($meta === false) {
            throw new \RuntimeException('Corrupted ciphertext: unable to parse header.', self::ERR_FORMAT);
        }

        if ($meta['magic'] !== self::MAGIC || $meta['version'] !== self::VERSION) {
            throw new \RuntimeException('Unsupported encrypted file version.', self::ERR_FORMAT);
        }

        if ($meta['kdf'] !== self::KDF_ARGON2ID13) {
            throw new \RuntimeException('Unsupported key derivation algorithm.', self::ERR_FORMAT);
        }

        $opsLimit = (int) $meta['ops'];
        $memLimit = (int) $meta['mem'];

        if ($opsLimit < SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE || $opsLimit > self::MAX_OPS_LIMIT) {
            throw new \RuntimeException('Invalid Argon2id opsLimit in envelope header.', self::ERR_FORMAT);
        }

        if ($memLimit < SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE || $memLimit > self::MAX_MEM_LIMIT) {
            throw new \RuntimeException('Invalid Argon2id memLimit in envelope header.', self::ERR_FORMAT);
        }

        $salt = substr($header, 18, SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $nonce = substr($header, 18 + SODIUM_CRYPTO_PWHASH_SALTBYTES, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        $key = null;
        try {
            $key = sodium_crypto_pwhash(
                SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
                $password,
                $salt,
                $opsLimit,
                $memLimit,
                SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
            );

            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                $ciphertext,
                $header,
                $nonce,
                $key
            );
        } finally {
            if (is_string($key)) {
                sodium_memzero($key);
            }
        }

        if ($plaintext === false) {
            throw new \RuntimeException('Unable to decrypt: invalid password or corrupted data.', self::ERR_AUTH_FAILED);
        }

        return $plaintext;
    }

    /**
     * Check whether a string starts with the MEA2 envelope prefix.
     */
    public static function isEncrypted(string $data): bool
    {
        return str_starts_with(ltrim($data), self::PREFIX);
    }

    private static function assertSodium(): void
    {
        if (!extension_loaded('sodium')) {
            throw new \RuntimeException('The PHP sodium extension is required but not enabled.', self::ERR_FORMAT);
        }
        if (PHP_INT_SIZE < 8) {
            throw new \RuntimeException('64-bit PHP is required for MEA2 envelope handling.', self::ERR_FORMAT);
        }
    }
}

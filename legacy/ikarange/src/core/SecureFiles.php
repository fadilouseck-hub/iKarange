<?php

/**
 * Encrypted file storage (AES-256-GCM) under storage/, with the key derived from MOBILE_SECRET.
 *
 * Same format and key as the mobile medical-records vault ("V1" + 12-byte IV + 16-byte tag + ciphertext, key
 * HMAC-SHA256("vault-v1", MOBILE_SECRET)), so files written by the vault before this class existed stay readable.
 * Used by the vault (src/api/mobile/index.php delegates to it), the subscription documents (identity documents,
 * photos) and the invoice / contract PDFs. Paths are always relative to storage/ and never come from user input.
 */
final class SecureFiles
{
    /** The 32-byte key, or null when MOBILE_SECRET is missing or shorter than 32 characters. */
    public static function key(): ?string
    {
        $secret = (string)(getenv('MOBILE_SECRET') ?: '');
        return strlen($secret) >= 32 ? hash_hmac('sha256', 'vault-v1', $secret, true) : null;
    }

    public static function available(): bool
    {
        return self::key() !== null;
    }

    /** @throws RuntimeException when no key is configured */
    public static function encrypt(string $plain): string
    {
        $key = self::key();
        if ($key === null) throw new RuntimeException('MOBILE_SECRET is not configured: encrypted storage unavailable.');
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) throw new RuntimeException('Encryption failed.');
        return 'V1' . $iv . $tag . $cipher;
    }

    /** The plain content, or null when the blob is not ours, was tampered with, or no key is configured. */
    public static function decrypt(string $blob): ?string
    {
        $key = self::key();
        if ($key === null || !str_starts_with($blob, 'V1') || strlen($blob) < 30) return null;
        $plain = openssl_decrypt(substr($blob, 30), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($blob, 2, 12), substr($blob, 14, 16));
        return $plain === false ? null : $plain;
    }

    /** Absolute path of storage/ (or of a file under it). */
    public static function root(string $relative = ''): string
    {
        $root = dirname(__DIR__, 2) . '/storage';
        return $relative === '' ? $root : $root . '/' . ltrim($relative, '/');
    }

    /** Encrypts and writes a file under storage/. @throws RuntimeException */
    public static function put(string $relative, string $plain): void
    {
        self::assertRelative($relative);
        $file = self::root($relative);
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create storage directory.');
        }
        if (file_put_contents($file, self::encrypt($plain), LOCK_EX) === false) {
            throw new RuntimeException('Cannot write encrypted file.');
        }
        @chmod($file, 0640);
    }

    /** Reads and decrypts a file under storage/, or null when missing / unreadable. */
    public static function get(string $relative): ?string
    {
        self::assertRelative($relative);
        $file = self::root($relative);
        if (!is_file($file)) return null;
        $blob = file_get_contents($file);
        return $blob === false ? null : self::decrypt($blob);
    }

    public static function delete(string $relative): bool
    {
        self::assertRelative($relative);
        $file = self::root($relative);
        return is_file($file) && @unlink($file);
    }

    /** A random file name for a new encrypted file in $dir (relative to storage/). */
    public static function newPath(string $dir, string $prefix = ''): string
    {
        return trim($dir, '/') . '/' . $prefix . bin2hex(random_bytes(12)) . '.bin';
    }

    private static function assertRelative(string $relative): void
    {
        if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/')) {
            throw new InvalidArgumentException('Invalid storage path.');
        }
    }
}

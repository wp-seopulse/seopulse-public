<?php

/**
 * Abstract base class for authenticated data encryption
 *
 * Seals values with libsodium secretbox (or AES-256-GCM as fallback) under a versioned
 * prefix; values written by the former AES-256-CTR scheme stay readable.
 * Provides the shared encrypt/decrypt algorithm used by both the CORE and the PRO
 * plugins. Concrete subclasses only need to implement key and salt resolution.
 *
 * Why two separate subclasses instead of a single shared class?
 * - CORE (`SEOPulse\Services\DataEncryption`) derives its key/salt lazily on each
 *   call from WordPress constants, keeping the class stateless.
 * - PRO (`SEOPulsePro\Core\DataEncryption`) resolves key/salt once in the constructor
 *   and stores them for repeated use.
 * Both strategies are intentional; this abstract class captures only the algorithm
 * they share so that any future improvements (e.g. cipher upgrade) are applied once.
 *
 * @package SEOPulse\Core\Abstracts
 * @since 1.0.0
 */

declare(strict_types=1);

namespace SEOPulse\Core\Abstracts;

if (!defined('ABSPATH')) {
    exit;
}

abstract class AbstractDataEncryption
{
    /** Legacy cipher retained only to decrypt values written by earlier releases. */
    protected const METHOD = 'aes-256-ctr';

    /** Prefix of values sealed with libsodium secretbox (XSalsa20-Poly1305). */
    private const PREFIX_SODIUM = 'v2s:';

    /** Prefix of values sealed with AES-256-GCM (used when libsodium is missing). */
    private const PREFIX_GCM = 'v2g:';

    private const GCM_METHOD  = 'aes-256-gcm';
    private const GCM_TAG_LEN = 16;

    /**
     * Returns the encryption key.
     *
     * Implementations should derive this from WordPress constants
     * (e.g. `LOGGED_IN_KEY`, `SEOPULSE_ENCRYPTION_KEY`) or site-specific secrets.
     *
     * @return string
     */
    abstract protected function getKey(): string;

    /**
     * Returns the encryption salt.
     *
     * Implementations should derive this from WordPress constants
     * (e.g. `LOGGED_IN_SALT`, `SEOPULSE_ENCRYPTION_SALT`) or site-specific secrets.
     *
     * @return string
     */
    abstract protected function getSalt(): string;

    /**
     * Whether authenticated encryption is available with the current PHP runtime.
     *
     * @return bool
     */
    public function isEncryptionAvailable(): bool
    {
        if (!function_exists('hash_hkdf') || !function_exists('random_bytes')) {
            return false;
        }

        $has_sodium = function_exists('sodium_crypto_secretbox')
            && function_exists('sodium_crypto_secretbox_open');
        $has_gcm = extension_loaded('openssl')
            && function_exists('openssl_encrypt')
            && in_array(self::GCM_METHOD, openssl_get_cipher_methods(), true);

        if (!$has_sodium && !$has_gcm) {
            return false;
        }

        try {
            $key = $this->deriveKey();
            $valid = strlen($key) === 32;

            if (function_exists('sodium_memzero')) {
                sodium_memzero($key);
            }

            return $valid;
        } catch (\Throwable $exception) {
            return false;
        }
    }

    /**
     * Whether a value carries one of this class's authenticated encryption prefixes.
     *
     * @param string $raw Stored value.
     * @return bool
     */
    public function isAuthenticated(string $raw): bool
    {
        return str_starts_with($raw, self::PREFIX_SODIUM)
            || str_starts_with($raw, self::PREFIX_GCM);
    }

    /**
     * Encrypts a value with authenticated encryption only.
     *
     * There is deliberately no unauthenticated or Base64 fallback. Callers must
     * handle RuntimeException when the server cannot provide a secure cipher.
     *
     * @param string $value Plaintext value to encrypt.
     * @return string Versioned, base64-encoded ciphertext.
     * @throws \RuntimeException When authenticated encryption is unavailable or fails.
     */
    public function encrypt(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (!$this->isEncryptionAvailable()) {
            throw new \RuntimeException('Authenticated encryption is not available on this server.');
        }

        if (function_exists('sodium_crypto_secretbox')) {
            $key = $this->deriveKey();

            try {
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                $box   = sodium_crypto_secretbox($value, $nonce, $key);

                // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
                return self::PREFIX_SODIUM . base64_encode($nonce . $box);
            } catch (\Throwable $exception) {
                // AES-GCM below remains a valid authenticated fallback.
            } finally {
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($key);
                }
            }
        }

        if (extension_loaded('openssl') && in_array(self::GCM_METHOD, openssl_get_cipher_methods(), true)) {
            $key = $this->deriveKey();

            try {
                $iv     = random_bytes((int) openssl_cipher_iv_length(self::GCM_METHOD));
                $tag    = '';
                $cipher = openssl_encrypt(
                    $value,
                    self::GCM_METHOD,
                    $key,
                    OPENSSL_RAW_DATA,
                    $iv,
                    $tag,
                    '',
                    self::GCM_TAG_LEN,
                );

                if ($cipher !== false && strlen($tag) === self::GCM_TAG_LEN) {
                    // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
                    return self::PREFIX_GCM . base64_encode($iv . $tag . $cipher);
                }
            } catch (\Throwable $exception) {
                // Report a single stable failure to the caller below.
            } finally {
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($key);
                }
            }
        }

        throw new \RuntimeException('Authenticated encryption failed. No secure ciphertext was written.');
    }

    /**
     * Decrypts a value produced by encrypt(), including legacy AES-256-CTR values.
     *
     * Returns an empty string when decryption or authentication fails.
     *
     * @param string $raw Value produced by encrypt().
     * @return string Decrypted plaintext, or an empty string on failure.
     */
    public function decrypt(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        try {
            if (str_starts_with($raw, self::PREFIX_SODIUM)) {
                return $this->openSodium(substr($raw, strlen(self::PREFIX_SODIUM)));
            }

            if (str_starts_with($raw, self::PREFIX_GCM)) {
                return $this->openGcm(substr($raw, strlen(self::PREFIX_GCM)));
            }

            return $this->legacyDecrypt($raw);
        } catch (\Throwable $exception) {
            return '';
        }
    }

    /**
     * Whether a stored value uses an older, unauthenticated format.
     *
     * @param string $raw Stored value.
     * @return bool
     */
    public function isLegacy(string $raw): bool
    {
        return $raw !== '' && !$this->isAuthenticated($raw);
    }

    /**
     * Derives a 32-byte subkey bound to the scheme from the key and salt.
     *
     * @return string Raw 32-byte key.
     */
    private function deriveKey(): string
    {
        $key_material = $this->getKey();
        $salt         = $this->getSalt();

        if ($key_material === '' || $salt === '') {
            throw new \RuntimeException('Encryption key material is not configured.');
        }

        return hash_hkdf('sha256', $key_material, 32, 'seopulse-data-encryption-v2', $salt);
    }

    private function openSodium(string $encoded): string
    {
        if (!function_exists('sodium_crypto_secretbox_open')) {
            return '';
        }

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
        $decoded = base64_decode($encoded, true);

        if ($decoded === false || strlen($decoded) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }

        $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box   = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key   = $this->deriveKey();
        $plain = sodium_crypto_secretbox_open($box, $nonce, $key);
        sodium_memzero($key);

        return $plain === false ? '' : $plain;
    }

    private function openGcm(string $encoded): string
    {
        if (!extension_loaded('openssl')) {
            return '';
        }

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
        $decoded = base64_decode($encoded, true);
        $iv_len  = (int) openssl_cipher_iv_length(self::GCM_METHOD);

        if ($decoded === false || strlen($decoded) <= $iv_len + self::GCM_TAG_LEN) {
            return '';
        }

        $iv     = substr($decoded, 0, $iv_len);
        $tag    = substr($decoded, $iv_len, self::GCM_TAG_LEN);
        $cipher = substr($decoded, $iv_len + self::GCM_TAG_LEN);
        $plain  = openssl_decrypt($cipher, self::GCM_METHOD, $this->deriveKey(), OPENSSL_RAW_DATA, $iv, $tag);

        return $plain === false ? '' : $plain;
    }

    /**
     * Decrypts a legacy AES-256-CTR value.
     *
     * Returns an empty string when decryption fails rather than the raw
     * ciphertext, to avoid silently leaking garbled data.
     *
     * @param string $raw Base64-encoded IV + ciphertext produced by the legacy encrypt().
     * @return string Decrypted plaintext, or an empty string on failure.
     */
    private function legacyDecrypt(string $raw): string
    {
        if (empty($raw)) {
            return '';
        }

        if (!extension_loaded('openssl')) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
            return base64_decode($raw) ?: '';
        }

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
        $decoded = base64_decode($raw, true);
        if ($decoded === false) {
            return '';
        }

        $key        = $this->getKey();
        $salt       = $this->getSalt();
        $iv_len = openssl_cipher_iv_length(self::METHOD);
        if (!is_int($iv_len) || strlen($decoded) <= $iv_len) {
            return '';
        }

        $iv         = substr($decoded, 0, $iv_len);
        $ciphertext = substr($decoded, $iv_len);

        $decrypted = openssl_decrypt($ciphertext, self::METHOD, $key, 0, $iv);
        if ($decrypted === false) {
            return '';
        }

        // The legacy writer appended the site salt as a minimal integrity
        // sentinel. Reject decrypted data that does not contain that suffix.
        $salt_len = strlen($salt);
        if ($salt_len === 0 || substr($decrypted, -$salt_len) !== $salt) {
            return '';
        }

        return substr($decrypted, 0, -$salt_len);
    }
}

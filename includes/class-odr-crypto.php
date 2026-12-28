<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Cryptographic helpers for encrypting sensitive credentials at rest
 * and verifying SHA-256 package integrity.
 */
class ODR_Crypto {
    const PREFIX = 'odr_enc_v1:';

    /**
     * Derive a 256-bit key from WordPress salts.
     *
     * @return string
     */
    private static function key() {
        $material = '';
        if (function_exists('wp_salt')) {
            $material = wp_salt('auth') . '|' . wp_salt('secure_auth');
        } else {
            $material = defined('AUTH_KEY') ? AUTH_KEY : __FILE__;
        }
        return hash('sha256', $material, true);
    }

    /**
     * Encrypt a plaintext string using AES-256-CBC + HMAC-SHA256 when OpenSSL is available.
     *
     * @param string $plaintext
     * @return string
     */
    public static function encrypt($plaintext) {
        $plaintext = (string) $plaintext;
        if ($plaintext === '') {
            return '';
        }

        if (!function_exists('openssl_encrypt') || !in_array('aes-256-cbc', openssl_get_cipher_methods(), true)) {
            return $plaintext;
        }

        try {
            $iv = random_bytes(16);
        } catch (Throwable $e) {
            return $plaintext;
        }

        $key    = self::key();
        $cipher = openssl_encrypt($plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            return $plaintext;
        }

        $hmac = hash_hmac('sha256', $iv . $cipher, $key, true);
        return self::PREFIX . base64_encode($iv . $hmac . $cipher);
    }

    /**
     * Decrypt a string previously encrypted by ODR_Crypto::encrypt().
     * Gracefully returns legacy plaintext values as-is.
     *
     * @param string $value
     * @return string
     */
    public static function decrypt($value) {
        $value = (string) $value;
        if ($value === '') {
            return '';
        }

        if (strpos($value, self::PREFIX) !== 0) {
            return $value;
        }

        if (!function_exists('openssl_decrypt')) {
            return '';
        }

        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= 48) {
            return '';
        }

        $iv     = substr($raw, 0, 16);
        $hmac   = substr($raw, 16, 32);
        $cipher = substr($raw, 48);
        $key    = self::key();

        $calc = hash_hmac('sha256', $iv . $cipher, $key, true);
        if (!hash_equals($hmac, $calc)) {
            return '';
        }

        $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return $plain === false ? '' : $plain;
    }

    /**
     * Write a SHA-256 sidecar file for a backup archive.
     *
     * @param string $archive_path
     * @return string|false Returns the SHA-256 hex digest or false on failure.
     */
    public static function write_sha256_sidecar($archive_path) {
        if (!is_file($archive_path)) {
            return false;
        }
        clearstatcache(true, $archive_path);
        $hash = @hash_file('sha256', $archive_path);
        if (!$hash) {
            return false;
        }
        @file_put_contents(
            $archive_path . '.sha256',
            $hash . '  ' . basename($archive_path) . "\n"
        );
        return $hash;
    }

    /**
     * Verify an archive against its .sha256 sidecar if present.
     *
     * @param string $archive_path
     * @return array{ok:bool,sha256:string,sidecar_checked:bool,error:string}
     */
    public static function verify_sha256($archive_path) {
        $sha256 = is_file($archive_path) ? (string) @hash_file('sha256', $archive_path) : '';
        $sidecar = $archive_path . '.sha256';

        if (!is_file($sidecar)) {
            return [
                'ok'              => $sha256 !== '',
                'sha256'          => $sha256,
                'sidecar_checked' => false,
                'error'           => $sha256 !== '' ? '' : 'Could not compute SHA-256 checksum.',
            ];
        }

        $parts    = preg_split('/\s+/', trim((string) @file_get_contents($sidecar)));
        $expected = isset($parts[0]) ? strtolower((string) $parts[0]) : '';

        if ($expected !== '' && (!$sha256 || !hash_equals($expected, strtolower($sha256)))) {
            return [
                'ok'              => false,
                'sha256'          => $sha256,
                'sidecar_checked' => true,
                'error'           => 'Backup integrity check failed: SHA-256 does not match the sidecar checksum.',
            ];
        }

        return [
            'ok'              => true,
            'sha256'          => $sha256,
            'sidecar_checked' => true,
            'error'           => '',
        ];
    }
}

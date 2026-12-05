<?php
declare(strict_types=1);

/**
 * WhatsApp Flows endpoint encryption, in plain PHP (no extensions beyond openssl).
 *
 * Meta sends every data_exchange request to your Flow endpoint encrypted:
 *   encrypted_aes_key   RSA-OAEP with SHA-256 (hash and MGF1), your public key
 *   encrypted_flow_data AES-128-GCM, the 16-byte tag appended
 *   initial_vector      16 bytes
 * and expects the answer encrypted with the same AES key and the request IV with
 * every bit flipped, returned as the raw base64 string (text/plain).
 *
 * The catch this class exists for: openssl_private_decrypt() with
 * OPENSSL_PKCS1_OAEP_PADDING always uses SHA-1, so it can never decrypt Meta's
 * key, even with the right private key. We decrypt the raw RSA block with
 * OPENSSL_NO_PADDING and remove the OAEP-SHA256 padding ourselves (RFC 8017 7.1.2).
 */
final class FlowCrypto
{
    /**
     * @return array{0: array, 1: string, 2: string} [the request as an array, AES key, IV]
     * @throws FlowDecryptError when it can't be decrypted (answer HTTP 421 so Meta refreshes the key)
     */
    public static function decryptRequest(array $body, string $privateKeyPem, string $passphrase = ''): array
    {
        foreach (['encrypted_aes_key', 'encrypted_flow_data', 'initial_vector'] as $k) {
            if (empty($body[$k]) || !is_string($body[$k])) throw new FlowDecryptError("Missing $k");
        }
        $key = openssl_pkey_get_private($privateKeyPem, $passphrase);
        if ($key === false) throw new FlowDecryptError('Invalid private key');

        $raw = '';
        if (!openssl_private_decrypt(base64_decode($body['encrypted_aes_key'], true) ?: '', $raw, $key, OPENSSL_NO_PADDING)) {
            throw new FlowDecryptError('RSA decryption failed');
        }
        $aesKey = self::oaepSha256Unpad($raw);
        if ($aesKey === null || strlen($aesKey) !== 16) {
            throw new FlowDecryptError('The private key doesn’t match the public key uploaded to Meta');
        }

        $iv = base64_decode($body['initial_vector'], true) ?: '';
        $data = base64_decode($body['encrypted_flow_data'], true) ?: '';
        if (strlen($data) < 17) throw new FlowDecryptError('Encrypted data too short');
        $plain = openssl_decrypt(substr($data, 0, -16), 'aes-128-gcm', $aesKey, OPENSSL_RAW_DATA, $iv, substr($data, -16));
        if ($plain === false) throw new FlowDecryptError('AES-GCM decryption failed (tag mismatch)');

        $json = json_decode($plain, true);
        if (!is_array($json)) throw new FlowDecryptError('Decrypted payload is not JSON');
        return [$json, $aesKey, $iv];
    }

    /** The response body: base64(ciphertext . tag), encrypted with the flipped request IV. */
    public static function encryptResponse(array $response, string $aesKey, string $iv): string
    {
        $tag = '';
        $cipher = openssl_encrypt(
            json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'aes-128-gcm', $aesKey, OPENSSL_RAW_DATA, self::flip($iv), $tag, '', 16
        );
        if ($cipher === false) throw new RuntimeException('AES-GCM encryption failed');
        return base64_encode($cipher . $tag);
    }

    /** Every bit of the IV inverted (Meta's rule for the response IV). */
    public static function flip(string $iv): string
    {
        $out = '';
        for ($i = 0, $n = strlen($iv); $i < $n; $i++) $out .= chr(ord($iv[$i]) ^ 0xFF);
        return $out;
    }

    /** RSAES-OAEP decoding with SHA-256 and an empty label. Null when the padding is wrong. */
    public static function oaepSha256Unpad(string $em): ?string
    {
        $hLen = 32;
        $k = strlen($em);
        if ($k < 2 * $hLen + 2 || $em[0] !== "\x00") return null;

        $maskedSeed = substr($em, 1, $hLen);
        $maskedDb = substr($em, 1 + $hLen);
        $seed = $maskedSeed ^ self::mgf1($maskedDb, $hLen);
        $db = $maskedDb ^ self::mgf1($seed, $k - $hLen - 1);

        if (!hash_equals(hash('sha256', '', true), substr($db, 0, $hLen))) return null;
        $rest = substr($db, $hLen);
        $i = strspn($rest, "\x00");
        if ($i >= strlen($rest) || $rest[$i] !== "\x01") return null;
        return substr($rest, $i + 1);
    }

    /** MGF1 with SHA-256 (RFC 8017 B.2.1). */
    private static function mgf1(string $seed, int $len): string
    {
        $t = '';
        for ($i = 0; strlen($t) < $len; $i++) $t .= hash('sha256', $seed . pack('N', $i), true);
        return substr($t, 0, $len);
    }
}

final class FlowDecryptError extends RuntimeException {}

<?php
declare(strict_types=1);

/** Meta signs every webhook and Flow request: X-Hub-Signature-256: sha256=<hmac_sha256(raw body, app secret)>. */
final class Signature
{
    public static function valid(string $rawBody, string $header, string $appSecret): bool
    {
        if ($appSecret === '' || !str_starts_with($header, 'sha256=')) return false;
        return hash_equals('sha256=' . hash_hmac('sha256', $rawBody, $appSecret), $header);
    }
}

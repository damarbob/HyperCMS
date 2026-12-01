<?php

namespace App\Data\Webhooks;

/**
 * The signature of a delivery. It is the HMAC-SHA256 of the timestamp, a dot and the body, with the secret of the webhook, so a
 * receiver can tell that HyperCMS sent it and, by the timestamp, that it is not an old delivery sent again.
 */
final class Signature
{
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * Whether a signature is the one this secret makes for this timestamp and body.
     */
    public static function verify(string $secret, int $timestamp, string $body, string $signature): bool
    {
        return hash_equals(self::sign($secret, $timestamp, $body), $signature);
    }
}

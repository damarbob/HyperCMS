<?php

namespace App\Data\Webhooks;

use Closure;
use InvalidArgumentException;

/**
 * Where a webhook may be sent. Anyone who can make a webhook can make the server call an address, so an address on the
 * server's own network is refused, as is one that holds a name and a password. The name is looked up, every address it
 * leads to must be public, and the delivery connects to the address that was checked, so the name cannot lead somewhere else
 * between the check and the call.
 */
final class Target
{
    public const MAX_LENGTH = 500;

    /**
     * @param string                               $url          The address typed in.
     * @param bool                                 $allowPrivate Whether an address on a private network is allowed, which a site on one network needs.
     * @param (Closure(string): list<string>)|null $resolver     Finds the IP addresses of a name, for a test to replace.
     *
     * @return array{scheme: string, host: string, port: int, ip: string, url: string} `url` is the address rebuilt from the parts
     *         that were checked, without a fragment, and it is the one to call.
     *
     * @throws InvalidArgumentException With a message for the person who typed the address.
     */
    public static function check(string $url, bool $allowPrivate = false, ?Closure $resolver = null): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > self::MAX_LENGTH) {
            throw new InvalidArgumentException(lang('Webhooks.urlInvalid'));
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = (string) ($parts['host'] ?? '');
        if ($parts === false || ! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException(lang('Webhooks.urlInvalid'));
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException(lang('Webhooks.urlCredentials'));
        }

        // A name is plain ASCII, so what this class reads and what cURL reads cannot differ over a character, and a trailing dot
        // and capitals do not make a second spelling of the same host.
        $host = strtolower(rtrim(trim($host, '[]'), '.'));
        if ($host === '' || (! str_contains($host, ':') && preg_match('/^[a-z0-9._-]+$/', $host) !== 1)) {
            throw new InvalidArgumentException(lang('Webhooks.urlInvalid'));
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException(lang('Webhooks.urlInvalid'));
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($resolver ?? self::lookup(...))($host);
        if ($ips === []) {
            throw new InvalidArgumentException(lang('Webhooks.urlUnknownHost', ['host' => $host]));
        }
        if (! $allowPrivate) {
            foreach ($ips as $ip) {
                if (! self::isPublic($ip)) {
                    throw new InvalidArgumentException(lang('Webhooks.urlPrivate'));
                }
            }
        }

        $shown = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $url   = $scheme . '://' . $shown . ':' . $port . ((string) ($parts['path'] ?? '') === '' ? '/' : (string) $parts['path']) . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ips[0], 'url' => $url];
    }

    /**
     * Whether an IP address is on the public internet.
     *
     * The address is read as bytes, so how it was written changes nothing. An IPv4 address is public unless it is in a private,
     * loopback, link-local (which holds the metadata service of a cloud host), shared, documentation, benchmarking, multicast
     * or reserved range. An IPv6 address that carries an IPv4 address (mapped, translated by NAT64 or SIIT, or 6to4) is
     * public only when that IPv4 address is. Any other IPv6 address must be global unicast, 2000::/3, outside the ranges
     * kept for documentation and for the tunnels, so loopback, unspecified, link-local, unique local and multicast are out.
     */
    public static function isPublic(string $ip): bool
    {
        $bytes = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        if ($bytes === false) {
            return false;
        }

        if (strlen($bytes) === 4) {
            return self::isPublicV4(array_values(unpack('C4', $bytes)));
        }

        $zeros = static fn (int $from, int $to): bool => substr($bytes, $from, $to - $from) === str_repeat("\0", $to - $from);
        $last4 = array_values(unpack('C4', substr($bytes, 12, 4)));

        // ::ffff:0:0/96, an IPv4 address written as IPv6, whatever the notation.
        if ($zeros(0, 10) && substr($bytes, 10, 2) === "\xff\xff") {
            return self::isPublicV4($last4);
        }
        // ::ffff:0:0:0/96, the same address translated by SIIT.
        if ($zeros(0, 8) && substr($bytes, 8, 4) === "\xff\xff\x00\x00") {
            return self::isPublicV4($last4);
        }
        // ::/96, the old IPv4-compatible form, which includes :: and ::1. None of it is public.
        if ($zeros(0, 12)) {
            return false;
        }
        // 64:ff9b::/96, NAT64, takes the IPv4 address in its last four bytes. 64:ff9b:1::/48 is local use.
        if (substr($bytes, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
            return self::isPublicV4($last4);
        }
        // 2002::/16, 6to4, takes it in bytes two to five.
        if (substr($bytes, 0, 2) === "\x20\x02") {
            return self::isPublicV4(array_values(unpack('C4', substr($bytes, 2, 4))));
        }

        // Only global unicast is left, 2000::/3.
        if ((ord($bytes[0]) & 0xE0) !== 0x20) {
            return false;
        }
        // 2001::/23 holds Teredo and other protocol assignments, and 2001:db8::/32 is for documentation.
        if (substr($bytes, 0, 2) === "\x20\x01" && (ord($bytes[2]) & 0xFE) === 0x00) {
            return false;
        }
        if (substr($bytes, 0, 4) === "\x20\x01\x0d\xb8") {
            return false;
        }

        return true;
    }

    /**
     * @param list<int> $o The four bytes of an IPv4 address.
     */
    private static function isPublicV4(array $o): bool
    {
        [$a, $b, $c] = $o;

        return ! (
            $a === 0                                          // 0.0.0.0/8, this network
            || $a === 10                                      // 10.0.0.0/8, private
            || ($a === 100 && ($b & 0xC0) === 64)             // 100.64.0.0/10, shared address space
            || $a === 127                                     // 127.0.0.0/8, loopback
            || ($a === 169 && $b === 254)                     // 169.254.0.0/16, link-local
            || ($a === 172 && ($b & 0xF0) === 16)             // 172.16.0.0/12, private
            || ($a === 192 && $b === 0 && $c === 0)           // 192.0.0.0/24, protocol assignments
            || ($a === 192 && $b === 0 && $c === 2)           // 192.0.2.0/24, documentation
            || ($a === 192 && $b === 88 && $c === 99)         // 192.88.99.0/24, 6to4 relay
            || ($a === 192 && $b === 168)                     // 192.168.0.0/16, private
            || ($a === 198 && ($b & 0xFE) === 18)             // 198.18.0.0/15, benchmarking
            || ($a === 198 && $b === 51 && $c === 100)        // 198.51.100.0/24, documentation
            || ($a === 203 && $b === 0 && $c === 113)         // 203.0.113.0/24, documentation
            || $a >= 224                                      // 224.0.0.0/4 multicast and 240.0.0.0/4 reserved
        );
    }

    /**
     * @return list<string>
     */
    private static function lookup(string $host): array
    {
        $found = gethostbynamel($host) ?: [];
        if (function_exists('dns_get_record')) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                if (isset($record['ipv6'])) {
                    $found[] = (string) $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($found));
    }
}

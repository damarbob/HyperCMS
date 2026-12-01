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
     * @return array{scheme: string, host: string, port: int, ip: string}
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

        $host = trim($host, '[]');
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

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    /**
     * Whether an IP address is on the public internet. Private ranges, loopback, link-local (which holds the metadata
     * service of a cloud host), shared address space and reserved ranges are not, nor an IPv4 address written as IPv6.
     */
    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // `::ffff:10.0.0.1` is the address 10.0.0.1.
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $mapped) === 1) {
            $ip = $mapped[1];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Shared address space, 100.64.0.0/10, which neither flag covers.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);

            return $long === false || ($long & 0xFFC00000) !== 0x64400000;
        }

        // The unspecified and the unique local IPv6 addresses.
        $packed = inet_pton($ip);

        return $packed !== false && $packed !== str_repeat("\0", 16) && (ord($packed[0]) & 0xFE) !== 0xFC;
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

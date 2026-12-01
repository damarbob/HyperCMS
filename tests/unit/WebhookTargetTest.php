<?php

use App\Data\Webhooks\Target;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Where a webhook may be sent, with no network.
 *
 * @internal
 */
final class WebhookTargetTest extends CIUnitTestCase
{
    /**
     * @param list<string> $ips
     */
    private function resolving(array $ips): Closure
    {
        return static fn (string $host): array => $ips;
    }

    private function refused(string $url, ?Closure $resolver = null, bool $allowPrivate = false): bool
    {
        try {
            Target::check($url, $allowPrivate, $resolver ?? $this->resolving(['93.184.216.34']));
        } catch (InvalidArgumentException) {
            return true;
        }

        return false;
    }

    public function testAPublicAddressIsAcceptedWithTheIpThatWasChecked(): void
    {
        $target = Target::check('https://hooks.example.com/in', false, $this->resolving(['93.184.216.34', '93.184.216.35']));

        $this->assertSame(['scheme' => 'https', 'host' => 'hooks.example.com', 'port' => 443, 'ip' => '93.184.216.34', 'url' => 'https://hooks.example.com:443/in'], $target);
        $this->assertSame(80, Target::check('http://hooks.example.com', false, $this->resolving(['93.184.216.34']))['port']);
        $this->assertSame(8443, Target::check('https://hooks.example.com:8443/x', false, $this->resolving(['93.184.216.34']))['port']);
    }

    public function testOnlyHttpAndHttpsAddressesWithAHostAreAccepted(): void
    {
        foreach (['', 'ftp://example.com/x', 'file:///etc/passwd', 'gopher://example.com', 'example.com/hook', '//example.com', 'https://', 'javascript:alert(1)', str_repeat('a', 501)] as $url) {
            $this->assertTrue($this->refused($url), $url);
        }
    }

    public function testTheAddressToCallIsRebuiltFromTheCheckedPartsAndKeepsItsQuery(): void
    {
        $resolver = $this->resolving(['93.184.216.34']);

        $this->assertSame('https://hooks.example.com:443/', Target::check('https://hooks.example.com', false, $resolver)['url']);
        $this->assertSame('http://hooks.example.com:8080/a/b?x=1&y=2', Target::check('http://hooks.example.com:8080/a/b?x=1&y=2#frag', false, $resolver)['url'], 'a fragment is dropped');
        $this->assertSame('https://[2606:4700:4700::1111]:443/in', Target::check('https://[2606:4700:4700::1111]/in', false)['url']);
    }

    public function testTheHostIsPlainLowercaseAsciiWithNoTrailingDot(): void
    {
        $resolver = $this->resolving(['93.184.216.34']);

        $this->assertSame('hooks.example.com', Target::check('https://Hooks.EXAMPLE.com./in', false, $resolver)['host']);

        foreach (['https://h\u00f6oks.example.com/in', 'https://h%6Foks.example.com/in', 'https://hooks.example.com%00.evil.test/in', 'https://hooks example.com/in', 'https://hooks.example.com\\@evil.test/in', 'https://exa mple.com/', 'https://\u2488.example.com/'] as $url) {
            $this->assertTrue($this->refused($url, $resolver), json_encode($url));
        }
    }

    public function testAnAddressWithANameAndAPasswordIsRefused(): void
    {
        $this->assertTrue($this->refused('https://user:pass@hooks.example.com/in'));
        $this->assertTrue($this->refused('https://user@hooks.example.com/in'));
    }

    public function testAPortOutOfRangeIsRefused(): void
    {
        $this->assertTrue($this->refused('https://hooks.example.com:0/in'));
        $this->assertTrue($this->refused('https://hooks.example.com:70000/in'));
    }

    public function testEveryAddressOnTheServersOwnNetworkIsRefused(): void
    {
        $private = [
            '127.0.0.1', '127.1.2.3', '10.0.0.5', '172.16.0.1', '172.31.255.254', '192.168.1.10', '169.254.169.254', '0.0.0.0',
            '100.64.0.1', '100.127.255.254', '::1', '::', 'fe80::1', 'fc00::1', 'fd12:3456::1', '::ffff:10.0.0.1', '::ffff:127.0.0.1',
            // The same addresses in other notations and wrappers.
            '::ffff:a00:1', '::ffff:0a00:0001', '0:0:0:0:0:ffff:7f00:1', '::ffff:c0a8:101', '::ffff:a9fe:a9fe', '::ffff:0:10.0.0.1',
            '64:ff9b::a00:1', '64:ff9b::10.0.0.1', '64:ff9b::7f00:1', '64:ff9b:1::1', '2002:a00:1::', '2002:7f00:1::1', '2002:a9fe:a9fe::',
            '::10.0.0.1', '::7f00:1', 'ff02::1', 'ff00::', '2001:db8::1', '2001::1', '2001:1::1', '100::1', 'fec0::1',
            // Reserved and documentation ranges of IPv4.
            '192.0.2.1', '198.51.100.7', '203.0.113.9', '198.18.0.1', '192.0.0.8', '224.0.0.1', '239.255.255.250', '240.0.0.1', '255.255.255.255', '192.88.99.1',
        ];

        foreach ($private as $ip) {
            $host = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $this->assertTrue($this->refused('http://' . $host . '/hook'), 'a literal ' . $ip);
            $this->assertTrue($this->refused('https://hooks.example.com/hook', $this->resolving([$ip])), 'a name that leads to ' . $ip);
        }
    }

    public function testControlsThePublicAddressesJustOutsideThoseRangesAreAccepted(): void
    {
        foreach (['8.8.8.8', '172.15.255.255', '172.32.0.1', '100.63.255.255', '100.128.0.1', '11.0.0.1', '192.0.1.1', '198.20.0.1', '223.255.255.255', '2606:4700:4700::1111', '2a00:1450:4001::1', '::ffff:808:808', '64:ff9b::808:808', '2002:808:808::1'] as $ip) {
            $this->assertTrue(Target::isPublic($ip), $ip);
        }
    }

    public function testOneBadAddressAmongPublicOnesRefusesTheName(): void
    {
        $this->assertTrue($this->refused('https://hooks.example.com/in', $this->resolving(['93.184.216.34', '10.0.0.5'])));
    }

    public function testAnAddressThatLeadsNowhereIsRefused(): void
    {
        $this->assertTrue($this->refused('https://hooks.example.com/in', $this->resolving([])));
    }

    public function testAPrivateAddressIsAllowedOnlyWhenTheSiteSaysSo(): void
    {
        $this->assertTrue($this->refused('http://10.0.0.5/hook'));
        $this->assertSame('10.0.0.5', Target::check('http://10.0.0.5/hook', true)['ip']);
        $this->assertFalse($this->refused('http://localhost:8080/hook', $this->resolving(['127.0.0.1']), true));
    }
}

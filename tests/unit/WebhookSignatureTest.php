<?php

use App\Data\Webhooks\Events;
use App\Data\Webhooks\Signature;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The signature of a delivery and the list of events.
 *
 * @internal
 */
final class WebhookSignatureTest extends CIUnitTestCase
{
    public function testTheSignatureIsTheHmacOfTheTimestampAndTheBody(): void
    {
        $expected = 'sha256=' . hash_hmac('sha256', '1790000000.{"a":1}', 'whsec_x');

        $this->assertSame($expected, Signature::sign('whsec_x', 1790000000, '{"a":1}'));
        $this->assertMatchesRegularExpression('/^sha256=[0-9a-f]{64}$/', $expected);
    }

    public function testASignatureVerifiesOnlyForTheSameSecretTimestampAndBody(): void
    {
        $signature = Signature::sign('whsec_x', 1790000000, '{"a":1}');

        $this->assertTrue(Signature::verify('whsec_x', 1790000000, '{"a":1}', $signature));
        $this->assertFalse(Signature::verify('whsec_y', 1790000000, '{"a":1}', $signature), 'another secret');
        $this->assertFalse(Signature::verify('whsec_x', 1790000001, '{"a":1}', $signature), 'another timestamp');
        $this->assertFalse(Signature::verify('whsec_x', 1790000000, '{"a":2}', $signature), 'another body');
        $this->assertFalse(Signature::verify('whsec_x', 1790000000, '{"a":1}', 'sha256=' . str_repeat('0', 64)));
        $this->assertFalse(Signature::verify('whsec_x', 1790000000, '{"a":1}', ''));
    }

    public function testEveryEventIsValidExceptThePing(): void
    {
        foreach (Events::ALL as $event) {
            $this->assertTrue(Events::isValid($event), $event);
        }

        $this->assertFalse(Events::isValid(Events::PING));
        $this->assertFalse(Events::isValid('entry.deleted'));
        $this->assertFalse(Events::isValid(null));
        $this->assertSame(9, count(Events::ALL));
    }
}

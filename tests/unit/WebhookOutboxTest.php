<?php

use App\Data\Webhooks\Dispatcher;
use App\Data\Webhooks\Webhooks;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The parts of the outbox that need no database.
 *
 * @internal
 */
final class WebhookOutboxTest extends CIUnitTestCase
{
    public function testTheWaitGrowsAfterEachFailedTryAndTheLastTryEndsIt(): void
    {
        $this->assertSame(60, Dispatcher::delay(1));
        $this->assertSame(300, Dispatcher::delay(2));
        $this->assertSame(1800, Dispatcher::delay(3));
        $this->assertSame(7200, Dispatcher::delay(4));
        $this->assertSame(21600, Dispatcher::delay(5));
        $this->assertNull(Dispatcher::delay(Dispatcher::MAX_ATTEMPTS), 'after the last try there is no wait');
        $this->assertNull(Dispatcher::delay(Dispatcher::MAX_ATTEMPTS + 3));
    }

    public function testAWebhookWithNoListTakesEveryEvent(): void
    {
        $this->assertTrue(Webhooks::takes(null, 'entry.created'));
        $this->assertTrue(Webhooks::takes('', 'schema.changed'));
    }

    public function testAWebhookWithAListTakesOnlyThoseEvents(): void
    {
        $list = '["entry.created","entry.published"]';

        $this->assertTrue(Webhooks::takes($list, 'entry.created'));
        $this->assertTrue(Webhooks::takes($list, 'entry.published'));
        $this->assertFalse(Webhooks::takes($list, 'entry.updated'));
        $this->assertFalse(Webhooks::takes($list, 'schema.changed'));
        $this->assertFalse(Webhooks::takes('not json', 'entry.created'), 'a list that cannot be read takes nothing');
        $this->assertFalse(Webhooks::takes('{"a":1}', 'entry.created'));
    }

    public function testOneEntryIsNamedByItsIdAndSeveralAsAList(): void
    {
        $one  = Webhooks::entries(2, [7]);
        $many = Webhooks::entries(2, [7, 8, '9', 7]);

        $this->assertSame(['id' => 7], $one['entry']);
        $this->assertArrayNotHasKey('entries', $one);
        $this->assertSame([['id' => 7], ['id' => 8], ['id' => 9]], $many['entries']);
        $this->assertFalse($many['truncated']);
        $this->assertSame(2, $many['model']['id']);
    }

    public function testABulkChangeNamesNoMoreThanTheCapAndSaysSo(): void
    {
        $many = Webhooks::entries(2, range(1, Webhooks::MAX_IDS + 40));

        $this->assertCount(Webhooks::MAX_IDS, $many['entries']);
        $this->assertTrue($many['truncated']);
    }

    public function testAPayloadHoldsIdsAndNoContent(): void
    {
        $text = json_encode(Webhooks::entries(2, [7, 8]));

        $this->assertSame(['model', 'entries', 'truncated'], array_keys(json_decode($text, true)));
        $this->assertStringNotContainsString('fields', $text);
    }
}

<?php

use App\Data\Content\Delivery;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The ETag of a content answer and the check of If-None-Match.
 *
 * @internal
 */
final class DeliveryTest extends CIUnitTestCase
{
    public function testTheSameInputsGiveTheSameQuotedTag(): void
    {
        $a = Delivery::etag(['path' => 'content/articles', 'model' => 4, 'who' => 'key:3']);

        $this->assertSame($a, Delivery::etag(['path' => 'content/articles', 'model' => 4, 'who' => 'key:3']));
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $a);
    }

    public function testTheOrderOfTheParametersDoesNotChangeTheTag(): void
    {
        $this->assertSame(
            Delivery::etag(['query' => ['sort' => '-views', 'filter' => ['views' => ['gte' => '1', 'lt' => '9']]]]),
            Delivery::etag(['query' => ['filter' => ['views' => ['lt' => '9', 'gte' => '1']], 'sort' => '-views']])
        );
    }

    public function testAnythingTheAnswerDependsOnChangesTheTag(): void
    {
        $base = ['path' => 'content/articles', 'query' => ['limit' => '10'], 'who' => 'key:3', 'model' => 4, 'global' => 7];

        foreach (['path' => 'content/pages', 'query' => ['limit' => '11'], 'who' => 'key:4', 'model' => 5, 'global' => 8] as $part => $other) {
            $this->assertNotSame(Delivery::etag($base), Delivery::etag([$part => $other] + $base), $part);
        }
    }

    public function testAListKeepsItsOrderSinceItIsPartOfTheAnswer(): void
    {
        $this->assertNotSame(Delivery::etag(['fields' => ['a', 'b']]), Delivery::etag(['fields' => ['b', 'a']]));
    }

    public function testIfNoneMatchIsReadInItsUsualForms(): void
    {
        $tag = '"abc"';

        $this->assertTrue(Delivery::matches('"abc"', $tag));
        $this->assertTrue(Delivery::matches('W/"abc"', $tag));
        $this->assertTrue(Delivery::matches('"zzz", "abc"', $tag));
        $this->assertTrue(Delivery::matches('*', $tag));
        $this->assertFalse(Delivery::matches('"abd"', $tag));
        $this->assertFalse(Delivery::matches('abc', $tag), 'a tag without its quotes is not a tag');
        $this->assertFalse(Delivery::matches('', $tag));
    }
}

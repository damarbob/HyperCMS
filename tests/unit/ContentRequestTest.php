<?php

use App\Data\Content\ContentRequest;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The query string of the content API, read and checked with no database.
 *
 * @internal
 */
final class ContentRequestTest extends CIUnitTestCase
{
    private const DEFINITION = [
        ['id' => 'title', 'type' => 'text'],
        ['id' => 'views', 'type' => 'number'],
        ['id' => 'author', 'type' => 'relation', 'model' => 2],
        ['id' => 'related', 'type' => 'relation', 'model' => 1, 'multiple' => true],
        ['id' => 'token', 'type' => 'text', 'format' => 'password'],
    ];

    private const INDEXED = ['title' => 'string', 'views' => 'number', 'token' => 'string'];

    /**
     * @param array<string, mixed> $query
     */
    private function parse(array $query): ContentRequest
    {
        return ContentRequest::parse($query, self::DEFINITION, self::INDEXED);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function refused(array $query): string
    {
        try {
            $this->parse($query);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        $this->fail('The query was accepted.');
    }

    public function testAnEmptyQueryGivesTheDefaults(): void
    {
        $request = $this->parse([]);

        $this->assertSame(20, $request->limit);
        $this->assertSame(1, $request->page);
        $this->assertSame('-created_at', $request->sortText);
        $this->assertNull($request->filter);
        $this->assertNull($request->fields);
        $this->assertSame([], $request->populate);
        $this->assertSame('published', $request->status);
    }

    public function testLimitAndPageAreWholeNumbersInRange(): void
    {
        $request = $this->parse(['limit' => '100', 'page' => '3']);
        $this->assertSame([100, 3], [$request->limit, $request->page]);

        foreach (['0', '101', '-1', '2.5', 'ten', '', '1e2', '99999999999'] as $bad) {
            $this->assertNotSame('', $this->refused(['limit' => $bad]), "limit $bad");
        }
        foreach (['0', 'x', '1000001'] as $bad) {
            $this->assertNotSame('', $this->refused(['page' => $bad]), "page $bad");
        }
        $this->assertNotSame('', $this->refused(['limit' => ['1']]), 'an array is not a number');
    }

    public function testASortNamesOneKeyWithAMinusForDescending(): void
    {
        $this->assertSame('title', $this->parse(['sort' => 'title'])->sortText);
        $this->assertSame('-views', $this->parse(['sort' => '-views'])->sortText);
        $this->assertSame('id', $this->parse(['sort' => 'id'])->sortText);
        $this->assertSame('-created_at', $this->parse(['sort' => '-created_at'])->sortText);

        foreach (['body', '-nothing', '', '-', 'title,views'] as $bad) {
            $this->assertNotSame('', $this->refused(['sort' => $bad]), "sort $bad");
        }
    }

    public function testAPasswordFieldIsNeverSortedOrFilteredOn(): void
    {
        $this->assertNotNull($this->parse(['filter' => ['title' => 'abc']])->filter, 'control: a filter on a normal field is accepted');
        $this->assertSame('title', $this->parse(['sort' => 'title'])->sortText, 'control: a sort on a normal field is accepted');

        $this->refused(['sort' => 'token']);
        $this->refused(['filter' => ['token' => 'abc']]);
    }

    public function testAFieldThatWasAPasswordInAnEarlierVersionIsNeverSortedOrFilteredOnEither(): void
    {
        $indexed = self::INDEXED + ['old_secret' => 'string'];
        $definition = [...self::DEFINITION, ['id' => 'old_secret', 'type' => 'text']];

        $this->assertSame('old_secret', ContentRequest::parse(['sort' => 'old_secret'], $definition, $indexed)->sortText, 'control: without the earlier list it is a normal field');

        foreach ([['sort' => 'old_secret'], ['filter' => ['old_secret' => 'x']], ['fields' => 'old_secret']] as $query) {
            try {
                ContentRequest::parse($query, $definition, $indexed, ['old_secret']);
                $this->fail('The query was accepted: ' . json_encode($query));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAFilterIsReadByTheFieldFilters(): void
    {
        $this->assertNotNull($this->parse(['filter' => ['views' => ['gte' => '10', 'lt' => '20']]])->filter);
        $this->assertNull($this->parse(['filter' => []])->filter);

        $this->refused(['filter' => ['body' => 'x']]);
        $this->refused(['filter' => ['views' => ['like' => '1']]]);
        $this->refused(['filter' => 'title']);
    }

    public function testFieldsMayNameOnlyFieldsThatCanBeGiven(): void
    {
        $this->assertSame(['title', 'views'], $this->parse(['fields' => 'title, views,title'])->fields);

        $this->refused(['fields' => 'nothing']);
        $this->refused(['fields' => 'token']);
        $this->refused(['fields' => '']);
        $this->refused(['fields' => ['title']]);
    }

    public function testPopulateMayNameOnlyRelationsOrAStar(): void
    {
        $this->assertSame(['author'], $this->parse(['populate' => 'author'])->populate);
        $this->assertSame(['author', 'related'], $this->parse(['populate' => 'author,related'])->populate);
        $this->assertSame(['*'], $this->parse(['populate' => '*'])->populate);

        $this->refused(['populate' => 'title']);
        $this->refused(['populate' => 'nothing']);
        $this->refused(['populate' => '*,author']);
    }

    public function testTheStatusIsPublishedOrDraft(): void
    {
        $this->assertSame('draft', $this->parse(['status' => 'draft'])->status);

        $this->refused(['status' => 'archived']);
        $this->refused(['status' => ['draft']]);
    }
}

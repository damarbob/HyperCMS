<?php

use App\Data\Entries\EntryStatus;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The status of an entry of a model that keeps drafts.
 *
 * @internal
 */
final class EntryStatusTest extends CIUnitTestCase
{
    public function testOnlyPublishedAndDraftAreStatuses(): void
    {
        $this->assertTrue(EntryStatus::isValid('published'));
        $this->assertTrue(EntryStatus::isValid('draft'));

        foreach (['', 'Draft', 'archived', null, 1, ['draft']] as $bad) {
            $this->assertFalse(EntryStatus::isValid($bad), json_encode($bad));
        }
    }

    public function testTheStatusFieldIsTakenOutOfAPayload(): void
    {
        $this->assertSame(['title' => 'A'], EntryStatus::strip(['title' => 'A', 'hyper_status' => 'draft']));
        $this->assertSame(['title' => 'A'], EntryStatus::strip(['title' => 'A']), 'a payload without it is left as it is');
        $this->assertSame([], EntryStatus::strip(['hyper_status' => 'published']));
    }

    public function testTheStatusIsWrittenOnceAndTheLastOneWins(): void
    {
        $this->assertSame(['title' => 'A', 'hyper_status' => 'draft'], EntryStatus::with(['title' => 'A'], 'draft'));
        $this->assertSame(['title' => 'A', 'hyper_status' => 'published'], EntryStatus::with(['title' => 'A', 'hyper_status' => 'draft'], 'published'));
        $this->assertSame(['hyper_status' => 'draft', 'title' => 'A'], EntryStatus::with(['hyper_status' => 'draft', 'title' => 'A'], 'draft'), 'a status that is there keeps its place');
    }
}

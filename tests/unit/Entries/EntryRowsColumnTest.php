<?php

use App\Data\Entries\EntryRows;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The list columns that a sort or a search may name.
 *
 * @internal
 */
final class EntryRowsColumnTest extends CIUnitTestCase
{
    public function testAKnownNameGivesItsColumn(): void
    {
        $rows = new EntryRows();

        $this->assertSame('e.id', $rows->column('id'));
        $this->assertSame('e.updated_at', $rows->column('date_modified'));
        $this->assertSame('r.created_at', $rows->column('date_modified', true));
        $this->assertSame('fields', $rows->column('fields'));
        $this->assertSame('r.fields', $rows->column('fields', true));
    }

    public function testAnUnknownNameIsRefused(): void
    {
        $rows = new EntryRows();

        foreach (['nope', 'e.id', '(SELECT 1)', 'id; DROP TABLE x', ''] as $name) {
            try {
                $rows->column($name);
                $this->fail('"' . $name . '" was accepted');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Unknown list column', $e->getMessage());
            }
        }
    }
}

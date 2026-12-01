<?php

use App\Data\EntryStore;
use App\Data\WriteVersions;
use App\Modules\Modules;
use CodeIgniter\Test\CIUnitTestCase;
use PagingSystem\Libraries\Pages;
use PagingSystem\Libraries\SiteSettings;
use StarDust\Filter\Ast\AndNode;
use StarDust\Filter\Ast\FilterNode;

/**
 * A page, a part and an asset that is a draft is not served, and a published page is not hidden by a draft that
 * shares its address.
 *
 * @internal
 */
final class PagesDraftsTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('PagingSystem', ROOTPATH . 'modules/PagingSystem');
    }

    /**
     * @param list<array<string, mixed>> $rows    The entries of the model.
     * @param array<string, string>      $indexed The fields the index holds.
     */
    private function pages(array $rows, array $indexed): Pages
    {
        $store = new class ($rows, $indexed) extends EntryStore {
            public ?FilterNode $filter = null;

            /**
             * @param list<array<string, mixed>> $rows
             * @param array<string, string>      $indexed
             */
            public function __construct(private array $rows, private array $indexed)
            {
            }

            public function indexedFields(int $modelId): array
            {
                return $this->indexed;
            }

            public function fieldPage(int $modelId, array $hiddenModelIds, ?\StarDust\Read\SortSpec $sort, ?FilterNode $filter, int $limit, int $page, int $countCap): array
            {
                $this->filter = $filter;

                // The index leaves nothing out here, so the check of each row is what is under test.
                return ['data' => $this->rows, 'total' => count($this->rows), 'more' => false];
            }

            public function ofModels(array $modelIds): array
            {
                return $this->rows;
            }

            public function dataTable(array $post, array $hiddenModelIds = []): array
            {
                return ['data' => array_values(array_filter($this->rows, static fn (array $row): bool => (int) $row['model_id'] === $post['model_id']))];
            }

            public function findArray(int $id): array|false
            {
                foreach ($this->rows as $row) {
                    if ((int) $row['id'] === $id) {
                        return $row;
                    }
                }

                return false;
            }
        };

        $modules = (new ReflectionClass(Modules::class))->newInstanceWithoutConstructor();

        return new class ($modules, $store, new WriteVersions()) extends Pages {
            public function modelId(string $key): ?int
            {
                return $key === 'part' ? 9 : 7;
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id, string $url, string $status, int $model = 7, array $more = []): array
    {
        return [
            'id'       => (string) $id,
            'model_id' => (string) $model,
            'status'   => $status,
            'fields'   => json_encode(['hyper_page_url' => $url, 'hyper_title' => 'Page ' . $id] + $more),
        ];
    }

    public function testTheHomePageIsTheChosenOneWhileItCanBeServed(): void
    {
        $pages = $this->pages([
            $this->row(1, 'home', 'published'),
            $this->row(2, 'welcome', 'published'),
            $this->row(3, 'soon', 'draft'),
            $this->row(4, '', 'published', 9),
        ], []);

        $this->assertSame(2, $pages->home(2, 'home')['id']);
        $this->assertSame(1, $pages->home(null, 'home')['id']);
        $this->assertSame(1, $pages->home(3, 'home')['id'], 'A draft is not served.');
        $this->assertSame(1, $pages->home(4, 'home')['id'], 'An entry of another model is not a page.');
        $this->assertSame(1, $pages->home(99, 'home')['id']);
        $this->assertNull($pages->home(null, 'nowhere'));
    }

    public function testThePagesToChooseFromArePublishedPagesByTitle(): void
    {
        $pages = $this->pages([
            $this->row(2, 'b', 'published'),
            $this->row(1, 'a', 'published'),
            $this->row(3, 'c', 'draft'),
        ], []);

        $this->assertSame([['id' => 1, 'title' => 'Page 1', 'path' => 'a'], ['id' => 2, 'title' => 'Page 2', 'path' => 'b']], $pages->choices());
    }

    public function testAPublishedPageIsFound(): void
    {
        $pages = $this->pages([$this->row(1, '/about', 'published')], ['hyper_page_url' => 'string']);

        $this->assertSame(1, $pages->find('/about')['id'], 'control: a published page is served');
    }

    public function testADraftPageIsNotFoundThroughTheIndex(): void
    {
        $pages = $this->pages([$this->row(1, '/about', 'draft')], ['hyper_page_url' => 'string']);

        $this->assertNull($pages->find('/about'));
    }

    public function testADraftPageIsNotFoundWhileTheFieldIsStillBeingIndexed(): void
    {
        $pages = $this->pages([$this->row(1, '/about', 'draft'), $this->row(2, '/other', 'published')], []);

        $this->assertNull($pages->find('/about'));
        $this->assertSame(2, $pages->find('/other')['id'], 'control: the same read serves the published one');
    }

    public function testAPublishedPageWinsOverADraftThatSharesItsAddress(): void
    {
        $pages = $this->pages([$this->row(1, '/about', 'draft'), $this->row(2, '/about', 'published')], ['hyper_page_url' => 'string']);

        $this->assertSame(2, $pages->find('/about')['id']);
    }

    public function testTheIndexIsAskedForPublishedEntriesWhenItHoldsTheStatus(): void
    {
        $pages = $this->pages([$this->row(1, '/about', 'published')], ['hyper_page_url' => 'string', 'hyper_status' => 'string']);
        $pages->find('/about');

        $store = (new ReflectionProperty(Pages::class, 'entries'))->getValue($pages);

        $this->assertInstanceOf(AndNode::class, $store->filter, 'the address and the status are both asked for');
        $this->assertCount(2, $store->filter->args);
    }

    public function testAnAddressIsTakenByADraftToo(): void
    {
        foreach ([[], ['hyper_page_url' => 'string']] as $indexed) {
            $this->assertTrue($this->pages([$this->row(1, 'soon', 'draft')], $indexed)->addressTaken('soon'));
            $this->assertFalse($this->pages([], $indexed)->addressTaken('soon'));
        }
    }

    public function testADraftPartIsNotServed(): void
    {
        $pages = $this->pages([
            $this->row(1, '', 'published', 9, ['part_kind' => 'header']),
            $this->row(2, '', 'draft', 9, ['part_kind' => 'footer']),
        ], []);

        $parts = $pages->partsOf(['page_header' => 1, 'page_footer' => 2], new SiteSettings());

        $this->assertSame(1, $parts['header']['id'], 'control: a published part is served');
        $this->assertNull($parts['footer']);
        $this->assertSame([1], array_column($pages->partChoices('header'), 'id'));
        $this->assertSame([], $pages->partChoices('footer'));
    }
}

<?php

use App\Libraries\Upgrade\Convert\PageParts;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * What the upgrade makes of the entries of the old page model and of the meta model.
 *
 * @internal
 */
final class PagePartsTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('PagingSystem', ROOTPATH . 'modules/PagingSystem');
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function entry(int $id, array $fields, bool $published = true): array
    {
        return ['id' => $id, 'published' => $published, 'fields' => $fields];
    }

    private function attached(int $id, ?string $hook, string $url = '', bool $published = true): array
    {
        return $this->entry($id, ['hyper_page_hook_id' => $hook, 'hyper_page_url' => $url], $published);
    }

    public function testEntriesAreToldApartByTheirAttachment(): void
    {
        $sorted = PageParts::sort([
            $this->attached(1, 'frontend:main', 'home'),
            $this->attached(2, 'frontend:header'),
            $this->attached(3, 'frontend:footer', '', false),
            $this->attached(4, 'frontend:head'),
            $this->attached(5, null, 'lost'),
            $this->attached(6, 'something:else', 'other'),
            $this->attached(7, null),
            $this->attached(8, null, 'hidden', false),
        ]);

        $ids = static fn (string $kind): array => array_column($sorted[$kind], 'id');
        $this->assertSame([2], $ids('header'));
        $this->assertSame([3], $ids('footer'));
        $this->assertSame([4], $ids('head'));
        $this->assertSame([5, 6], $ids('unattached'), 'An entry with an address would be served. One without it, or a draft, would not.');
    }

    public function testOnePartIsCopiedAsItIsWithItsEditorData(): void
    {
        $part = PageParts::join([$this->entry(1, ['hyper_title' => 'Top', 'hyper_html' => ' <nav>M</nav> ', 'hyper_css' => 'nav{}', 'hyper_page_project_data' => '{"pages":[]}'])], 'header');

        $this->assertSame(['hyper_title' => 'Top', 'part_kind' => 'header', 'hyper_html' => ' <nav>M</nav> ', 'hyper_css' => 'nav{}', 'hyper_page_project_data' => '{"pages":[]}'], $part);
    }

    public function testSeveralPartsAreJoinedInTheirOrder(): void
    {
        $part = PageParts::join([
            $this->entry(1, ['hyper_title' => 'One', 'hyper_html' => '<html><head><style>a{}</style></head><body class="x"><p>1</p></body></html>', 'hyper_css' => '.one{}', 'hyper_page_project_data' => '{}']),
            $this->entry(2, ['hyper_title' => 'Two', 'hyper_html' => '<p>2</p>', 'hyper_css' => '.two{}']),
        ], 'footer');

        $this->assertSame('One, Two', $part['hyper_title']);
        $this->assertSame(".one{}\n.two{}", $part['hyper_css']);
        $this->assertSame('', $part['hyper_page_project_data'], 'The editor opens the joined HTML.');
        $this->assertSame('<html><head><style>a{}</style></head><body class="x"><p>1</p><p>2</p></body></html>', $part['hyper_html']);
        $this->assertSame('<p>1</p><p>2</p>', PageParts::join([$this->entry(1, ['hyper_html' => '<p>1</p>']), $this->entry(2, ['hyper_html' => '<p>2</p>'])], 'footer')['hyper_html']);
    }

    public function testHeadPartsGoInFrontOfTheHeadCodeOnce(): void
    {
        $parts = [
            $this->entry(1, ['hyper_html' => '<link href="a.css">', 'hyper_css' => 'b{}']),
            $this->entry(2, ['hyper_html' => '<script></script>'], false),
        ];

        $code = PageParts::headCode('<meta x>', $parts);

        $this->assertSame('<style>b{}</style><link href="a.css">' . "\n" . '<meta x>', $code, 'A draft head part is not added.');
        $this->assertSame($code, PageParts::headCode($code, $parts));
        $this->assertSame('', PageParts::headCode('', []));
    }

    public function testMetaEntriesBecomeTheDescriptionAndTheTagsOfTheSite(): void
    {
        $tag     = fn (int $id, string $name, string $content, bool $published = true): array => $this->entry($id, ['meta_name' => $name, 'meta_content' => $content], $published);
        $entries = [
            $tag(1, 'description', 'First'),
            $tag(2, 'Description', 'Second'),
            $tag(3, 'theme-color', '#000'),
            $tag(4, 'theme-color', '#fff'),
            $tag(5, 'author', 'Old'),
            $tag(6, 'robots', 'none', false),
        ];

        $moved = PageParts::meta('', [['name' => 'Author', 'content' => 'Held']], $entries);

        $this->assertSame('First', $moved['description']);
        $this->assertSame([2], $moved['left']);
        $this->assertSame([['name' => 'Author', 'content' => 'Held'], ['name' => 'theme-color', 'content' => '#000'], ['name' => 'theme-color', 'content' => '#fff']], $moved['meta']);

        $again = PageParts::meta($moved['description'], $moved['meta'], $entries);
        $this->assertSame($moved['meta'], $again['meta'], 'A second run adds nothing.');
        $this->assertSame('First', $again['description']);
    }
}

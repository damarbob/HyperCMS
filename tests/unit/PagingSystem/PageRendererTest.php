<?php

use App\Libraries\Upgrade\Convert\PageUrls;
use App\Modules\Blueprint;
use CodeIgniter\Test\CIUnitTestCase;
use PagingSystem\Config\PagingSystem as PagingConfig;
use PagingSystem\Libraries\PageRenderer;
use PagingSystem\Libraries\Pages;
use PagingSystem\Libraries\SiteSettings;

/**
 * How a page is put together from the page, its parts, the assets and the meta tags, and the small rules around it: which
 * addresses the module leaves alone, which models fit a blueprint, and the address a title makes.
 *
 * @internal
 */
final class PageRendererTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('PagingSystem', ROOTPATH . 'modules/PagingSystem');
    }

    /**
     * A source of pages that holds them in memory.
     *
     * @param array<string, mixed>       $page
     * @param list<array<string, mixed>> $parts
     * @param list<array<string, mixed>> $assets
     * @param list<array<string, mixed>> $meta
     * @param array<string, string>      $lookups
     */
    private function source(array $page, array $parts = [], array $assets = [], array $meta = [], array $lookups = []): Pages
    {
        return new class($page, $parts, $assets, $meta, $lookups) extends Pages {
            public function __construct(private array $page, private array $partList, private array $assetList, private array $metaList, private array $lookups)
            {
            }

            public function find(string $path): ?array
            {
                return $path === 'about' ? $this->page : null;
            }

            public function parts(): array
            {
                return $this->partList;
            }

            public function assets(): array
            {
                return $this->assetList;
            }

            public function metaTags(): array
            {
                return $this->metaList;
            }

            public function lookup(int $modelId, string $findField, string $findValue, string $returnField): ?string
            {
                return $this->lookups["$modelId|$findField|$findValue|$returnField"] ?? null;
            }
        };
    }

    private function entry(int $id, array $fields): array
    {
        return ['id' => $id, 'fields' => $fields];
    }

    public function testThePageGoesInTheMiddleAndItsPartsAroundIt(): void
    {
        $page   = $this->entry(5, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'About us', Pages::HTML => '<p>Body</p>', Pages::CSS => 'p{margin:0}']);
        $header = $this->entry(2, [Pages::HOOK => Pages::HEADER, Pages::HTML => '<nav>Menu</nav>', Pages::CSS => 'nav{x:1}']);
        $footer = $this->entry(3, [Pages::HOOK => Pages::FOOTER, Pages::HTML => '<footer>End</footer>', Pages::CSS => '']);

        $result = (new PageRenderer($this->source($page, [$footer, $header])))->render('about', []);
        $html   = $result['html'];

        $this->assertFalse($result['dynamic']);
        $this->assertStringContainsString('<title>About us</title>', $html);
        $this->assertStringContainsString('p{margin:0}', $html);
        $this->assertStringContainsString('nav{x:1}', $html, 'The CSS of a part is in the head too.');
        $this->assertLessThan(strpos($html, '<p>Body</p>'), strpos($html, '<nav>Menu</nav>'), 'A header comes before the page.');
        $this->assertGreaterThan(strpos($html, '<p>Body</p>'), strpos($html, '<footer>End</footer>'), 'A footer comes after it.');
    }

    public function testTheSettingsOfTheSiteGoIntoTheHeadOfAPage(): void
    {
        $page = $this->entry(5, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'About', Pages::HTML => '<p>x</p>', Pages::CSS => '.page{c:1}']);
        $meta = [['name' => 'author', 'content' => 'Old'], ['name' => 'robots', 'content' => 'all']];
        $site = new SiteSettings(null, null, 'id', '{title} | Acme', 'About Acme.', [['name' => 'Author', 'content' => 'New']], '<style>.head{c:1}</style>');

        $html = (new PageRenderer($this->source($page, [], [], $meta), $site))->render('about', [])['html'];

        $this->assertStringContainsString('<html lang="id">', $html);
        $this->assertStringContainsString('<title>About | Acme</title>', $html);
        $this->assertStringContainsString('content="New"', $html);
        $this->assertStringNotContainsString('content="Old"', $html, 'A tag of the settings replaces one of the meta model.');
        $this->assertStringContainsString('content="all"', $html);
        $this->assertStringContainsString('<meta name="description" content="About Acme.">', $html);
        $this->assertLessThan(strpos($html, '.page{c:1}'), strpos($html, '.head{c:1}'), 'The page wins over the head code.');
        $this->assertLessThan(strpos($html, '</head>'), strpos($html, '.head{c:1}'));
    }

    public function testTheDescriptionOfTheSiteGivesWayToTheOneOfAPage(): void
    {
        $page = $this->entry(5, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => '<meta name="Description" content="Own."><p>x</p>']);
        $site = new SiteSettings(description: 'Of the site.');

        $html = (new PageRenderer($this->source($page), $site))->render('about', [])['html'];

        $this->assertStringContainsString('content="Own."', $html);
        $this->assertStringNotContainsString('Of the site.', $html);
    }

    public function testASiteWithNoSettingsIsServedAsItWas(): void
    {
        $page = $this->entry(5, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => '<p>x</p>']);

        $html = (new PageRenderer($this->source($page)))->render('about', [])['html'];

        $this->assertStringNotContainsString('lang=', $html);
        $this->assertStringNotContainsString('description', $html);
        $this->assertStringContainsString('<title>T</title>', $html);
    }

    public function testTheCssOfThePageComesAfterTheCssOfEveryPartWhateverTheIds(): void
    {
        $page   = $this->entry(5, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => '<p>x</p>', Pages::CSS => '.page{c:1}']);
        $early  = $this->entry(2, [Pages::HOOK => Pages::HEADER, Pages::HTML => '<nav>M</nav>', Pages::CSS => '.early{c:1}']);
        $late   = $this->entry(9, [Pages::HOOK => Pages::FOOTER, Pages::HTML => '<footer>E</footer>', Pages::CSS => '.late{c:1}']);

        $html = (new PageRenderer($this->source($page, [$late, $early])))->render('about', [])['html'];

        $this->assertLessThan(strpos($html, '.page{c:1}'), strpos($html, '.early{c:1}'));
        $this->assertLessThan(strpos($html, '.page{c:1}'), strpos($html, '.late{c:1}'), 'A part made after the page does not override it.');
    }

    public function testAStoredDocumentIsNotNestedInsideThePage(): void
    {
        $doc    = static fn (string $body, string $attributes = '', string $head = ''): string => "<!DOCTYPE html><html><head>$head</head><body$attributes>$body</body></html>";
        $page   = $this->entry(5, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => $doc('<main>Body</main>')]);
        $header = $this->entry(2, [Pages::HOOK => Pages::HEADER, Pages::HTML => $doc('<nav>Menu</nav>')]);
        $footer = $this->entry(3, [Pages::HOOK => Pages::FOOTER, Pages::HTML => $doc('<footer>End</footer>')]);

        $html = (new PageRenderer($this->source($page, [$header, $footer])))->render('about', [])['html'];

        $this->assertSame(1, substr_count($html, '<html'), 'There is one html element.');
        $this->assertSame(1, substr_count($html, '<head>'), 'There is one head.');
        $this->assertSame(1, substr_count($html, '<body'), 'There is one body.');
        $this->assertSame(1, substr_count(strtolower($html), '<!doctype'), 'There is one doctype.');
        $this->assertLessThan(strpos($html, '<main>Body</main>'), strpos($html, '<nav>Menu</nav>'));
        $this->assertGreaterThan(strpos($html, '<main>Body</main>'), strpos($html, '<footer>End</footer>'));
    }

    public function testWhatAStoredDocumentHoldsInItsHeadGoesToTheHead(): void
    {
        $page = $this->entry(5, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => '<html><head><link rel="stylesheet" href="/extra.css"></head><body><p>x</p></body></html>']);
        $html = (new PageRenderer($this->source($page)))->render('about', [])['html'];

        $this->assertMatchesRegularExpression('#<head>.*href=./extra.css.*</head>#s', $html);
        $this->assertDoesNotMatchRegularExpression('#<body[^>]*>.*extra.css.*</body>#s', $html);
    }

    public function testTheAttributesOfTheBodyOfThePageAndItsPartsAreKeptAndThePageWins(): void
    {
        $page   = $this->entry(5, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => '<html><head></head><body id="page" class="wide"><p>x</p></body></html>']);
        $header = $this->entry(2, [Pages::HOOK => Pages::HEADER, Pages::HTML => '<html><head></head><body id="part" class="dark wide" data-x="1"><nav>Menu</nav></body></html>']);

        $html = (new PageRenderer($this->source($page, [$header])))->render('about', [])['html'];

        $this->assertMatchesRegularExpression('#<body[^>]*\bid="page"#', $html, 'The page keeps its own id.');
        $this->assertStringNotContainsString('id="part"', $html);
        $this->assertMatchesRegularExpression('#<body[^>]*\bclass="dark wide"#', $html, 'The classes of the parts and the page are put together once each.');
        $this->assertMatchesRegularExpression('#<body[^>]*\bdata-x="1"#', $html, 'An attribute only a part has is kept.');
    }

    public function testAssetsAndMetaTagsGoWhereTheyAreMeantToGo(): void
    {
        $page = $this->entry(1, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => '<p>x</p>']);
        $html = (new PageRenderer($this->source(
            $page,
            [],
            [
                ['type' => 'style', 'url' => '/media/1/site.css', 'placement' => 'head'],
                ['type' => 'script', 'url' => '/media/2/site.js', 'placement' => 'body'],
            ],
            [['name' => 'description', 'content' => 'A "quoted" site']],
        )))->render('about', [])['html'];

        $this->assertMatchesRegularExpression('#<head>.*<link rel=.stylesheet. href=./media/1/site.css.>.*</head>#s', $html);
        $this->assertMatchesRegularExpression('#<body>.*<script[^>]*src=./media/2/site.js.></script>.*</body>#s', $html, 'A body script is at the end of the body.');
        $this->assertMatchesRegularExpression('#<head>.*<meta name="description" content="A &quot;quoted&quot; site">.*</head>#s', $html);
    }

    public function testAMetaTagThatNamesAnEntryIsFilledFromTheQueryString(): void
    {
        $tag  = '<meta property="og:title" data-hyper-query-model-id="9" data-hyper-query-find-field="slug" data-hyper-query-find-value="{uri-query-param}" data-hyper-query-return-field="title">';
        $page = $this->entry(1, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => $tag . '<p>x</p>']);
        $src  = $this->source($page, lookups: ['9|slug|first|title' => 'First post']);

        $found = (new PageRenderer($src))->render('about', ['slug' => 'first']);
        $this->assertTrue($found['dynamic'], 'A page that reads the query string must not be kept for every query.');
        $this->assertStringContainsString('content="First post"', $found['html']);
        $this->assertStringNotContainsString('data-hyper-query', $found['html']);

        $none = (new PageRenderer($src))->render('about', []);
        $this->assertStringNotContainsString('First post', $none['html']);
        $this->assertStringNotContainsString('data-hyper-query', $none['html']);
    }

    public function testAPageSaysWhichQueryParametersItReads(): void
    {
        $tag  = static fn (string $field, string $value): string => '<meta property="og:title" data-hyper-query-model-id="9" data-hyper-query-find-field="' . $field . '" data-hyper-query-find-value="' . $value . '" data-hyper-query-return-field="title">';
        $page = $this->entry(1, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => $tag('slug', '{uri-query-param}') . $tag('slug', '{uri-query-param}') . $tag('id', '{uri-query-param}') . $tag('kind', 'fixed') . '<p>x</p>']);

        $found = (new PageRenderer($this->source($page)))->render('about', ['slug' => 'a', 'utm' => '1']);
        $this->assertTrue($found['dynamic']);
        $this->assertSame(['slug', 'id'], $found['params'], 'Each parameter is listed once, and a fixed value is not a parameter.');

        $plain = (new PageRenderer($this->source($this->entry(1, [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'T', Pages::HTML => '<p>x</p>']))))->render('about', []);
        $this->assertFalse($plain['dynamic']);
        $this->assertSame([], $plain['params']);
    }

    public function testAnUnknownAddressHasNoPage(): void
    {
        $this->assertNull((new PageRenderer($this->source($this->entry(1, []))))->render('missing', []));
    }

    public function testTheAddressesOfTheApplicationAreLeftToIt(): void
    {
        $config  = new PagingConfig();
        $pattern = '~' . str_replace('~', '\~', $config->routePattern()) . '~';

        foreach (['admin', 'admin/users', 'media/12/photo.png', 'api/v1/models', 'auth/login'] as $path) {
            $this->assertSame(0, preg_match($pattern, $path), "$path should be left alone");
        }
        foreach (['about', 'admin-guide', 'products/shoes', 'media-kit', ''] as $path) {
            $this->assertSame(1, preg_match($pattern, $path), "$path may be a page");
        }
    }

    public function testABlueprintFitsAModelWithTheSameFieldsOrOnesItAccepts(): void
    {
        $blueprint = new Blueprint('asset', 'Assets', '', [['id' => 'asset_url', 'type' => 'file'], ['id' => 'asset_type', 'type' => 'choice']], accepts: ['asset_url' => ['text']]);

        $this->assertTrue($blueprint->fits([['id' => 'asset_url', 'type' => 'file'], ['id' => 'asset_type', 'type' => 'choice'], ['id' => 'extra', 'type' => 'text']]));
        $this->assertTrue($blueprint->fits([['id' => 'asset_url', 'type' => 'text'], ['id' => 'asset_type', 'type' => 'choice']]), 'A link held as text fits.');
        $this->assertFalse($blueprint->fits([['id' => 'asset_url', 'type' => 'number'], ['id' => 'asset_type', 'type' => 'choice']]));
        $this->assertFalse($blueprint->fits([['id' => 'asset_url', 'type' => 'file']]), 'A missing field does not fit.');
    }

    public function testTheAttachmentFieldOffersTheHooksOfTheFrontend(): void
    {
        helper(['star', 'hyper_ui']);
        $input = (new \App\Fields\HookField())->input(null, ['id' => 'hyper_page_hook_id', 'label' => 'Attachment', 'type' => 'hook', 'group' => 'Frontend'], null);

        foreach ([Pages::MAIN, Pages::HEAD, Pages::HEADER, Pages::FOOTER] as $hook) {
            $this->assertStringContainsString('value="' . $hook . '"', $input, "$hook should be offered");
        }
    }

    public function testAMainPageWithATitleAndNoAddressGetsTheAddressItsTitleMakes(): void
    {
        $filled = PageUrls::fill([Pages::HOOK => Pages::MAIN, Pages::TITLE => 'About Us & More', Pages::URL => '']);
        $this->assertSame('about-us-more', $filled[Pages::URL]);

        $kept = [Pages::HOOK => Pages::MAIN, Pages::TITLE => 'About', Pages::URL => 'company'];
        $this->assertSame($kept, PageUrls::fill($kept));

        $part = [Pages::HOOK => Pages::FOOTER, Pages::TITLE => 'Footer', Pages::URL => null];
        $this->assertSame($part, PageUrls::fill($part), 'A part has no address.');

        $untitled = [Pages::HOOK => Pages::MAIN, Pages::TITLE => ''];
        $this->assertSame($untitled, PageUrls::fill($untitled));
    }
}

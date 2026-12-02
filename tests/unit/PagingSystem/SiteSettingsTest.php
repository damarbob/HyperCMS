<?php

use CodeIgniter\Test\CIUnitTestCase;
use PagingSystem\Libraries\SiteSettings;

/**
 * What the settings of the site take from a stored value or a posted form, and what they refuse to save.
 *
 * @internal
 */
final class SiteSettingsTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('PagingSystem', ROOTPATH . 'modules/PagingSystem');
    }

    public function testNothingStoredMeansEverythingIsEmpty(): void
    {
        $this->assertEquals(new SiteSettings(), SiteSettings::from(null));
        $this->assertEquals(new SiteSettings(), SiteSettings::from(['homePage' => '', 'meta' => [['name' => ' ', 'content' => '']], 'headCode' => ['x']]));
    }

    public function testAPostedFormIsReadAndTrimmed(): void
    {
        $site = SiteSettings::from([
            'homePage'     => '12',
            'notFoundPage' => '0',
            'defaultHeader' => '7',
            'language'     => ' en-GB ',
            'titlePattern' => '{title} | Acme',
            'meta'         => [3 => ['name' => 'author', 'content' => ' Acme ']],
        ]);

        $this->assertSame(12, $site->homePage);
        $this->assertNull($site->notFoundPage);
        $this->assertSame(7, $site->defaultHeader);
        $this->assertNull($site->defaultFooter);
        $this->assertSame('en-GB', $site->language);
        $this->assertSame([['name' => 'author', 'content' => 'Acme']], $site->meta);
        $this->assertSame([], $site->problems());
        $this->assertSame('About | Acme', $site->title('About'));
        $this->assertSame('About', (new SiteSettings())->title('About'));
    }

    public function testAssetsAreReadAndBlankRowsLeftOut(): void
    {
        $site = SiteSettings::from(['assets' => [
            ['type' => 'script', 'url' => ' /media/app.js ', 'placement' => 'body'],
            ['type' => 'nonsense', 'url' => 'https://cdn.example.com/a.css', 'placement' => 'nowhere'],
            ['type' => 'style', 'url' => '  ', 'placement' => 'head'],
            'not a row',
        ]]);

        $this->assertSame([
            ['type' => 'script', 'url' => '/media/app.js', 'placement' => 'body'],
            ['type' => 'style', 'url' => 'https://cdn.example.com/a.css', 'placement' => 'head'],
        ], $site->assets);
        $this->assertSame([], $site->problems());
    }

    /**
     * @dataProvider badAssetAddresses
     */
    public function testAnAssetAddressThatIsNotALinkOrAPathIsRefused(string $url): void
    {
        $this->assertSame(['siteBadAsset'], SiteSettings::from(['assets' => [['type' => 'script', 'url' => $url]]])->problems(), $url);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badAssetAddresses(): array
    {
        return [
            'a script address' => ['javascript:alert(1)'],
            'a data address'   => ['data:text/javascript,alert(1)'],
            'a bare name'      => ['app.js'],
            'a quote'          => ['/a.js" onload="x'],
            'a space'          => ['/a b.js'],
        ];
    }

    public function testAssetAddressesThatAreFineAreAccepted(): void
    {
        foreach (['/media/app.js', '/a.css?v=2', 'https://cdn.example.com/x.css', 'http://example.com/y.js', '//cdn.example.com/z.js'] as $url) {
            $this->assertSame([], SiteSettings::from(['assets' => [['type' => 'style', 'url' => $url]]])->problems(), $url);
        }
    }

    public function testTooManyAssetsAreRefused(): void
    {
        $rows = array_fill(0, SiteSettings::LIMITS['assets'] + 1, ['type' => 'style', 'url' => '/a.css']);

        $this->assertSame(['siteTooLong'], SiteSettings::from(['assets' => $rows])->problems());
    }

    public function testTheSettingsAsTheApiGivesThem(): void
    {
        $site = SiteSettings::from(['homePage' => 4, 'defaultHeader' => 7, 'language' => 'id', 'meta' => [['name' => 'author', 'content' => 'Acme']], 'assets' => [['type' => 'style', 'url' => '/a.css']]]);

        $this->assertSame([
            'language'       => 'id',
            'title_pattern' => null,
            'description'   => null,
            'meta'          => [['name' => 'author', 'content' => 'Acme']],
            'assets'        => [['type' => 'style', 'url' => '/a.css', 'placement' => 'head']],
            'head_code'     => null,
            'home_page'     => 4,
            'not_found_page' => null,
            'default_header' => 7,
            'default_footer' => null,
            'models'        => ['page' => 'pages', 'part' => null],
        ], $site->forApi('pages', null));
    }

    public function testBadValuesAreNamed(): void
    {
        $this->assertSame(['siteBadLanguage'], SiteSettings::from(['language' => 'en" onload="x'])->problems());
        $this->assertSame(['siteBadPattern'], SiteSettings::from(['titlePattern' => 'Acme'])->problems());
        $this->assertSame(['siteBadMetaName'], SiteSettings::from(['meta' => [['name' => '', 'content' => 'x']]])->problems());
        $this->assertSame(['siteTooLong'], SiteSettings::from(['description' => str_repeat('a', SiteSettings::LIMITS['description'] + 1)])->problems());
    }
}

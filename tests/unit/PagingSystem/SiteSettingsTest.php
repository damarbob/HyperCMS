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

    public function testBadValuesAreNamed(): void
    {
        $this->assertSame(['siteBadLanguage'], SiteSettings::from(['language' => 'en" onload="x'])->problems());
        $this->assertSame(['siteBadPattern'], SiteSettings::from(['titlePattern' => 'Acme'])->problems());
        $this->assertSame(['siteBadMetaName'], SiteSettings::from(['meta' => [['name' => '', 'content' => 'x']]])->problems());
        $this->assertSame(['siteTooLong'], SiteSettings::from(['description' => str_repeat('a', SiteSettings::LIMITS['description'] + 1)])->problems());
    }
}

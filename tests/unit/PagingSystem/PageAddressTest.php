<?php

use CodeIgniter\Test\CIUnitTestCase;
use PagingSystem\Libraries\PageAddress;

/**
 * Which addresses a new page may take, and the one its title makes.
 *
 * @internal
 */
final class PageAddressTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('PagingSystem', ROOTPATH . 'modules/PagingSystem');
    }

    public function testWhatIsTypedIsTidied(): void
    {
        $this->assertSame('about/team', PageAddress::clean('  /About/Team/ '));
    }

    public function testATitleMakesAnAddressThatCanBeTaken(): void
    {
        $this->assertSame('about-us-more', PageAddress::fromTitle('About Us & More'));
        $this->assertSame('cafe', PageAddress::fromTitle('Café'));
        $this->assertSame('', PageAddress::fromTitle('!!!'));

        foreach (['About Us & More', 'a -- b __ c', 'Harga 2026 / Paket', str_repeat('long word ', 40)] as $title) {
            $this->assertNull(PageAddress::problem(PageAddress::fromTitle($title)), $title);
        }
    }

    public function testBadAndReservedAddressesAreNamed(): void
    {
        foreach (['home', 'about/team', 'a_b-c', 'admin-guide', 'media-kit'] as $good) {
            $this->assertNull(PageAddress::problem($good), $good);
        }

        $this->assertSame('addressEmpty', PageAddress::problem(''));
        foreach (['has space', 'About', 'a//b', '-a', 'a-', 'a?b', 'a.html', str_repeat('a', PageAddress::LIMIT + 1)] as $bad) {
            $this->assertSame('addressBad', PageAddress::problem($bad), $bad);
        }
        foreach (['admin', 'admin/users', 'api', 'media/x', 'auth', 'public', 'test'] as $reserved) {
            $this->assertSame('addressReserved', PageAddress::problem($reserved), $reserved);
        }
    }
}

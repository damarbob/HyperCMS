<?php

use CodeIgniter\Test\CIUnitTestCase;
use Media\Libraries\Browser;

/**
 * The size of file the library says it takes.
 *
 * @internal
 */
final class UploadLimitTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('Media', ROOTPATH . 'modules/Media');
    }

    public function testTheSmallestLimitThatIsSetWins(): void
    {
        $this->assertSame(102400, Browser::uploadLimit(102400, '8M', '16M'));
        $this->assertSame(8 * 1024 * 1024, Browser::uploadLimit(0, '8M', '16M'));
        $this->assertSame(2048, Browser::uploadLimit(0, '8M', '2k'));
        $this->assertSame(1024 ** 3, Browser::uploadLimit(0, '1G', '0'), 'A post size of 0 is no limit.');
        $this->assertSame(0, Browser::uploadLimit(0, '0', '-1'));
    }
}

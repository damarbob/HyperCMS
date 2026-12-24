<?php

use App\Libraries\SettingValues;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class SettingValuesTest extends CIUnitTestCase
{
    // Underscores, since PHP leaves a name with a dot out of the list getenv() returns
    private const SET = [
        'stardust_usersTable'          => 'zzpeople',
        'stardust_usersUsernameColumn' => 'zzhandle',
        'hyper_probeSecret'            => 'zzsecretvalue',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::SET as $name => $value) {
            putenv($name . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::SET) as $name) {
            putenv($name);
        }

        parent::tearDown();
    }

    public function testHidesASettingValue(): void
    {
        $this->assertSame('refused by [hidden]', SettingValues::hide('refused by zzsecretvalue'));
    }

    public function testLeavesTableAndColumnNames(): void
    {
        $message = 'no zzhandle in zzpeople';

        $this->assertSame($message, SettingValues::hide($message));
    }
}

<?php

use App\Data\Entries\SecretFields;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Password values are left out of the rows that are handed to other programs.
 *
 * @internal
 */
final class SecretFieldsTest extends CIUnitTestCase
{
    private const DEFINITION = '[{"id":"title","type":"text"},{"id":"wifi","type":"text","format":"password"},{"id":"price","type":"number"}]';

    public function testOnlyPasswordTextFieldsAreSecret(): void
    {
        $this->assertSame(['wifi'], SecretFields::ids(self::DEFINITION));
        $this->assertSame([], SecretFields::ids('[{"id":"a","type":"longtext","format":"password"}]'));
        $this->assertSame([], SecretFields::ids('not json'));
    }

    public function testTheValueIsLeftOutAndTheRestStaysAsItWas(): void
    {
        $rows = SecretFields::remove([['id' => 1, 'model_fields' => self::DEFINITION, 'fields' => '{"title":"A/B é","wifi":"hunter2","price":12.0,"extra":{}}']]);

        $this->assertSame('{"title":"A/B é","price":12.0,"extra":{}}', $rows[0]['fields']);
    }

    public function testAnEntryWithOnlyTheSecretBecomesAnEmptyObject(): void
    {
        $rows = SecretFields::remove([['model_fields' => self::DEFINITION, 'fields' => '{"wifi":"hunter2"}']]);

        $this->assertSame('{}', $rows[0]['fields']);
    }

    public function testTheOldListIsReadToo(): void
    {
        $rows = SecretFields::remove([['model_fields' => self::DEFINITION, 'fields' => '[{"id":"wifi","value":"hunter2"},{"id":"title","value":"A"}]']]);

        $this->assertSame('[{"id":"title","value":"A"}]', $rows[0]['fields']);
    }

    public function testARowWithoutSecretsIsUntouched(): void
    {
        $row = ['model_fields' => '[{"id":"title","type":"text"}]', 'fields' => '{ "title": "A" }'];

        $this->assertSame([$row], SecretFields::remove([$row]));
    }
}

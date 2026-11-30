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

    public function testTheDefaultOfAPasswordFieldIsLeftOutOfTheDefinition(): void
    {
        $definition = '[{"id":"title","type":"text","default":"Untitled"},{"id":"wifi","type":"text","format":"password","default":"hunter2"},{"id":"tags","type":"choice","choices":[]}]';
        $rows       = SecretFields::remove([['model_fields' => $definition, 'fields' => '{}']]);

        $this->assertSame('[{"id":"title","type":"text","default":"Untitled"},{"id":"wifi","type":"text","format":"password"},{"id":"tags","type":"choice","choices":[]}]', $rows[0]['model_fields']);
    }

    public function testAFieldThatWasAPasswordInAnEarlierVersionStaysSecret(): void
    {
        $asked = [];
        $past  = static function (array $ids) use (&$asked): array {
            $asked = $ids;

            return [7 => ['old_key']];
        };
        $rows = SecretFields::remove([
            ['model_id' => 7, 'model_fields' => '[{"id":"title","type":"text"}]', 'fields' => '{"title":"A","old_key":"hunter2"}'],
            ['model_id' => 8, 'model_fields' => '[{"id":"title","type":"text"}]', 'fields' => '{"title":"B","old_key":"kept"}'],
        ], $past);

        $this->assertSame([7, 8], $asked);
        $this->assertSame('{"title":"A"}', $rows[0]['fields']);
        $this->assertSame('{"title":"B","old_key":"kept"}', $rows[1]['fields']);
    }

    public function testARowWithoutSecretsIsUntouched(): void
    {
        $row = ['model_fields' => '[{"id":"title","type":"text"}]', 'fields' => '{ "title": "A" }'];

        $this->assertSame([$row], SecretFields::remove([$row]));
    }

    public function testTheDefaultOfAPasswordFieldIsLeftOutOfADefinition(): void
    {
        $definition = '[{"id":"title","type":"text","default":"Hello"},{"id":"wifi","type":"text","format":"password","default":"hunter2"}]';

        $this->assertSame('[{"id":"title","type":"text","default":"Hello"},{"id":"wifi","type":"text","format":"password"}]', SecretFields::withoutDefaults($definition));

        $plain = '[{"id":"title","type":"text","default":"Hello"}]';
        $this->assertSame($plain, SecretFields::withoutDefaults($plain), 'A definition with no password field is returned as it was.');
    }
}

<?php

use CodeIgniter\Test\CIUnitTestCase;
use PagingSystem\Libraries\Pages;

/**
 * The lookup behind the dynamic meta tags of a page. The page names the model and the visitor gives the value, so a password
 * field must be neither searched nor read.
 *
 * @internal
 */
final class PagesLookupTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('PagingSystem', ROOTPATH . 'modules/PagingSystem');
    }

    /**
     * A source whose model holds one entry and whose password fields are the ones given.
     *
     * @param list<string> $secret
     */
    private function source(array $secret): Pages
    {
        return new class($secret) extends Pages {
            public function __construct(private array $secret)
            {
            }

            protected function secretFields(int $modelId): array
            {
                return $this->secret;
            }

            protected function where(int $modelId, string $field, array $values, int $limit = 200): array
            {
                $entry = ['id' => 1, 'fields' => ['title' => 'First post', 'slug' => 'first', 'token' => 'hunter2']];

                return in_array($entry['fields'][$field] ?? null, $values, true) ? [$entry] : [];
            }
        };
    }

    public function testAFieldThatIsNotSecretIsFoundAndRead(): void
    {
        $this->assertSame('First post', $this->source([])->lookup(9, 'slug', 'first', 'title'));
    }

    public function testAPasswordFieldCannotBeRead(): void
    {
        $this->assertSame('hunter2', $this->source([])->lookup(9, 'slug', 'first', 'token'), 'Without the fence the value would go out.');
        $this->assertNull($this->source(['token'])->lookup(9, 'slug', 'first', 'token'));
    }

    public function testAPasswordFieldCannotBeSearched(): void
    {
        $this->assertSame('First post', $this->source([])->lookup(9, 'token', 'hunter2', 'title'), 'Without the fence a guess would be confirmed.');
        $this->assertNull($this->source(['token'])->lookup(9, 'token', 'hunter2', 'title'));
    }
}

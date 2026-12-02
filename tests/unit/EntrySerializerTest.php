<?php

use App\Data\Content\EntrySerializer;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * What the content API hands out for an entry, with no database.
 *
 * @internal
 */
final class EntrySerializerTest extends CIUnitTestCase
{
    private const ARTICLE = [
        ['id' => 'title', 'label' => 'Title', 'type' => 'text'],
        ['id' => 'views', 'label' => 'Views', 'type' => 'number'],
        ['id' => 'published_at', 'label' => 'Published', 'type' => 'datetime'],
        ['id' => 'cover', 'label' => 'Cover', 'type' => 'file', 'multiple' => false],
        ['id' => 'gallery', 'label' => 'Gallery', 'type' => 'file', 'multiple' => true],
        ['id' => 'author', 'label' => 'Author', 'type' => 'relation', 'model' => 2],
        ['id' => 'related', 'label' => 'Related', 'type' => 'relation', 'model' => 1, 'multiple' => true],
        ['id' => 'token', 'label' => 'Token', 'type' => 'text', 'format' => 'password'],
    ];

    private const PERSON = [
        ['id' => 'name', 'label' => 'Name', 'type' => 'text'],
        ['id' => 'photo', 'label' => 'Photo', 'type' => 'file', 'multiple' => false],
        ['id' => 'boss', 'label' => 'Boss', 'type' => 'relation', 'model' => 2],
    ];

    /** @var list<list<int>> */
    private array $fileCalls = [];

    /** @var list<list<int>> */
    private array $entryCalls = [];

    /**
     * @param array<int, array<string, mixed>> $entries The entries a relation may be filled in with, by id.
     */
    private function serializer(array $entries = []): EntrySerializer
    {
        $library = [
            1 => ['id' => 1, 'name' => 'one.png', 'mime' => 'image/png', 'alt' => 'First'],
            2 => ['id' => 2, 'name' => 'two jpg.jpg', 'mime' => 'image/jpeg', 'alt' => null],
            3 => ['id' => 3, 'name' => 'three.png', 'mime' => 'image/png', 'alt' => ''],
        ];

        return new EntrySerializer(
            function (array $ids) use ($library): array {
                $this->fileCalls[] = $ids;

                return array_intersect_key($library, array_flip($ids));
            },
            function (array $ids) use ($entries): array {
                $this->entryCalls[] = $ids;

                return array_values(array_intersect_key($entries, array_flip($ids)));
            },
            [1 => ['handle' => 'articles', 'slug_field' => 'title'], 2 => ['handle' => 'people', 'slug_field' => null]],
            static fn (): array => [],
        );
    }

    /**
     * @param array<string, mixed> $values
     * @param list<array<string, mixed>> $definition
     *
     * @return array<string, mixed>
     */
    private function row(int $id, int $modelId, array $values, array $definition): array
    {
        return [
            'id'            => (string) $id,
            'model_id'      => (string) $modelId,
            'model_fields'  => json_encode($definition),
            'fields'        => json_encode($values),
            'created_at'    => '2026-01-05 09:30:00',
            'date_modified' => '2026-01-06 10:00:00.5',
        ];
    }

    private function article(array $values = []): array
    {
        return $this->row(7, 1, $values + ['title' => 'Hello', 'views' => 16, 'published_at' => '2026-01-05 09:30:00', 'cover' => 2, 'gallery' => [3, 1], 'author' => 20, 'related' => [8, 9], 'token' => 'secret'], self::ARTICLE);
    }

    public function testAnEntryIsTypedAndNamedByItsModelHandle(): void
    {
        $out = $this->serializer()->serialize([$this->article()])[0];

        $this->assertSame(7, $out['id']);
        $this->assertSame('articles', $out['model']);
        $this->assertSame('2026-01-05T09:30:00Z', $out['created_at']);
        $this->assertSame('2026-01-06T10:00:00.5Z', $out['updated_at']);
        $this->assertSame('Hello', $out['slug']);
        $this->assertSame(16, $out['fields']->views);
        $this->assertSame('2026-01-05T09:30:00Z', $out['fields']->published_at);
    }

    public function testAFieldTheModuleKeepsForItselfIsNeverGivenAndTheRestIs(): void
    {
        $serializer = new EntrySerializer(
            static fn (array $ids): array => [],
            static fn (array $ids): array => [],
            [1 => ['handle' => 'articles', 'slug_field' => 'title']],
            static fn (): array => [],
            static fn (int $modelId): array => $modelId === 1 ? ['views', 'title'] : [],
        );

        $out = $serializer->serialize([$this->article()])[0];

        $this->assertObjectNotHasProperty('views', $out['fields']);
        $this->assertObjectNotHasProperty('title', $out['fields']);
        $this->assertSame('Hello', $out['slug'], 'The slug is the address of the entry, not a value of a private field.');
        $this->assertObjectHasProperty('gallery', $out['fields'], 'Other fields stay (control).');

        $other = $serializer->serialize([$this->row(8, 2, ['name' => 'Ann'], self::PERSON)])[0];
        $this->assertObjectHasProperty('name', $other['fields'], 'A model with no private fields is given whole (control).');
    }

    public function testAFileBecomesAnObjectAndAListKeepsItsOrder(): void
    {
        $fields = $this->serializer()->serialize([$this->article()])[0]['fields'];

        $this->assertSame(2, $fields->cover['id']);
        $this->assertSame('two jpg.jpg', $fields->cover['name']);
        $this->assertSame('image/jpeg', $fields->cover['mime']);
        $this->assertSame('', $fields->cover['alt']);
        $this->assertStringEndsWith('media/2/two%20jpg.jpg', $fields->cover['url']);
        $this->assertSame([3, 1], array_column($fields->gallery, 'id'));
        $this->assertSame('First', $fields->gallery[1]['alt']);
    }

    public function testEveryFileOfTheRequestIsLookedUpInOneCall(): void
    {
        $this->serializer()->serialize([$this->article(), $this->row(8, 1, ['cover' => 1, 'gallery' => [2]], self::ARTICLE)]);

        $this->assertCount(1, $this->fileCalls);
        $this->assertEqualsCanonicalizing([1, 2, 3], $this->fileCalls[0]);
    }

    public function testAFileThatIsGoneIsLeftOutAndNoLookupIsMadeWhenThereAreNone(): void
    {
        $fields = $this->serializer()->serialize([$this->article(['cover' => 99, 'gallery' => [99, 3]])])[0]['fields'];

        $this->assertNull($fields->cover);
        $this->assertSame([3], array_column($fields->gallery, 'id'));

        $this->fileCalls = [];
        $this->serializer()->serialize([$this->row(9, 1, ['title' => 'x'], self::ARTICLE)]);
        $this->assertSame([], $this->fileCalls);
    }

    public function testARelationIsAnIdAndAListOfThemIsAListOfIds(): void
    {
        $fields = $this->serializer()->serialize([$this->article()])[0]['fields'];

        $this->assertSame(['id' => 20], $fields->author);
        $this->assertSame([['id' => 8], ['id' => 9]], $fields->related);
        $this->assertSame([], $this->entryCalls, 'nothing is filled in unless asked');
    }

    public function testAPasswordFieldAndItsValueNeverLeave(): void
    {
        $fields = $this->serializer()->serialize([$this->article()])[0]['fields'];

        $this->assertArrayNotHasKey('token', (array) $fields);
        $this->assertStringNotContainsString('secret', json_encode($this->serializer()->serialize([$this->article()])));
    }

    public function testAFieldRemovedFromTheModelIsNotGivenEvenWhenOldEntriesHoldIt(): void
    {
        $fields = $this->serializer()->serialize([$this->article(['old_field' => 'left over'])])[0]['fields'];

        $this->assertArrayNotHasKey('old_field', (array) $fields);
    }

    public function testOnlyTheAskedFieldsAreGiven(): void
    {
        $out = $this->serializer()->serialize([$this->article()], ['title', 'cover'])[0];

        $this->assertSame(['title', 'cover'], array_keys((array) $out['fields']));
        $this->assertSame([2], $this->fileCalls[0], 'and only their files are looked up');
    }

    public function testARelationIsFilledInOneLevelDeep(): void
    {
        $person = $this->row(20, 2, ['name' => 'Ana', 'photo' => 1, 'boss' => 21], self::PERSON);
        $fields = $this->serializer([20 => $person])->serialize([$this->article()], null, ['author'])[0]['fields'];

        $this->assertSame(20, $fields->author['id']);
        $this->assertSame('people', $fields->author['model']);
        $this->assertSame('Ana', $fields->author['fields']->name);
        $this->assertSame('one.png', $fields->author['fields']->photo['name']);
        $this->assertSame(['id' => 21], $fields->author['fields']->boss, 'a relation of a filled in entry stays an id');
        $this->assertSame([['id' => 8], ['id' => 9]], $fields->related, 'a relation that was not asked for stays an id');
        $this->assertSame([[20]], $this->entryCalls);
        $this->assertCount(1, $this->fileCalls, 'the files of the filled in entry share the one lookup');
    }

    public function testAnEntryTheCallerMayNotReadStaysAnId(): void
    {
        $fields = $this->serializer([])->serialize([$this->article()], null, ['author'])[0]['fields'];

        $this->assertSame(['id' => 20], $fields->author);
    }

    public function testEveryRelationIsFilledInWithAStar(): void
    {
        $person = $this->row(20, 2, ['name' => 'Ana'], self::PERSON);
        $other  = $this->row(8, 1, ['title' => 'Other'], self::ARTICLE);
        $fields = $this->serializer([20 => $person, 8 => $other])->serialize([$this->article()], null, ['*'])[0]['fields'];

        $this->assertSame('Ana', $fields->author['fields']->name);
        $this->assertSame('Other', $fields->related[0]['fields']->title);
        $this->assertSame(['id' => 9], $fields->related[1]);
    }

    public function testNoMoreEntriesThanTheCapAreFilledIn(): void
    {
        $ids = range(1000, 1000 + EntrySerializer::MAX_POPULATED + 49);
        $row = $this->row(7, 1, ['related' => $ids], self::ARTICLE);
        $this->serializer()->serialize([$row], null, ['related']);

        $this->assertCount(EntrySerializer::MAX_POPULATED, $this->entryCalls[0]);
    }

    public function testADateIsReadInTheFormsTheTablesUse(): void
    {
        $this->assertSame('2026-01-05T09:30:00Z', EntrySerializer::iso('2026-01-05 09:30:00'));
        $this->assertSame('2026-01-05T09:30:00Z', EntrySerializer::iso('2026-01-05T09:30'));
        $this->assertSame('2026-01-05T09:30:00.250Z', EntrySerializer::iso('2026-01-05 09:30:00.250'));
        $this->assertNull(EntrySerializer::iso('2026-02-31 09:30:00'));
        $this->assertNull(EntrySerializer::iso('yesterday'));
        $this->assertNull(EntrySerializer::iso(null));
        $this->assertNull(EntrySerializer::iso(5));
    }
}

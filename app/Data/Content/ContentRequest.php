<?php

namespace App\Data\Content;

use App\Data\Entries\FieldFilters;
use App\Data\Entries\SecretFields;
use InvalidArgumentException;
use StarDust\Filter\Ast\FilterNode;
use StarDust\Read\SortDirection;
use StarDust\Read\SortSpec;

/**
 * The query string of a read of one model through the content API, read and checked.
 *
 * `limit` and `page` page the list, `sort` names one key with a leading `-` for descending, `filter[field][op]=value`
 * keeps the entries that match, `fields` lists the fields to give, `populate` lists the relations to fill in, and `status`
 * says whether published or draft entries are wanted. Every problem is an `InvalidArgumentException` whose message is
 * written for the caller.
 */
final class ContentRequest
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 100;

    /**
     * A page number that large only asks for an offset the read would refuse, and would overflow the sum of the offset.
     */
    public const MAX_PAGE = 1_000_000;

    public const STATUSES = ['published', 'draft'];

    /**
     * @param list<string>|null $fields   The field ids to give, or null for every field.
     * @param list<string>      $populate The relation field ids to fill in, or `*`.
     */
    public function __construct(
        public readonly int $limit,
        public readonly int $page,
        public readonly string $sortText,
        public readonly SortSpec $sort,
        public readonly ?FilterNode $filter,
        public readonly ?array $fields,
        public readonly array $populate,
        public readonly string $status,
    ) {
    }

    /**
     * @param array<string, mixed>       $query      The query string as PHP read it.
     * @param list<array<string, mixed>> $definition The fields of the model.
     * @param array<string, string>      $indexed    The fields that can be sorted and filtered on right now, by id with their type.
     * @param list<string>               $earlier    The fields that were a password in an earlier saved version of the model. They
     *                                               stay registered and keep the values entries hold for them, so they count as
     *                                               passwords here as well.
     *
     * @throws InvalidArgumentException
     */
    public static function parse(array $query, array $definition, array $indexed, array $earlier = []): self
    {
        $limit = self::whole($query['limit'] ?? null, 'limit', 1, self::MAX_LIMIT) ?? self::DEFAULT_LIMIT;
        $page  = self::whole($query['page'] ?? null, 'page', 1, self::MAX_PAGE) ?? 1;

        $status = $query['status'] ?? 'published';
        if (! is_string($status) || ! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException(lang('Content.statusInvalid', ['values' => implode(', ', self::STATUSES)]));
        }

        // A password is never sorted or filtered on, since an order or a match tells a caller what it holds.
        $secret  = array_values(array_unique([...SecretFields::ids((string) json_encode($definition)), ...$earlier]));
        $indexed = array_diff_key($indexed, array_flip($secret));

        $text = $query['sort'] ?? '-created_at';
        if (! is_string($text) || $text === '' || $text === '-') {
            throw new InvalidArgumentException(lang('Content.sortInvalid'));
        }

        $filter = $query['filter'] ?? [];
        if (! is_array($filter)) {
            throw new InvalidArgumentException(lang('Content.filterInvalid'));
        }

        return new self(
            $limit,
            $page,
            $text,
            self::sort($text, $indexed),
            $filter === [] ? null : FieldFilters::parse($filter, $indexed),
            self::list($query['fields'] ?? null, 'fields', self::ids($definition, $secret)),
            self::populate($query['populate'] ?? null, $definition),
            $status,
        );
    }

    /**
     * @param array<string, string> $indexed
     */
    private static function sort(string $text, array $indexed): SortSpec
    {
        $direction = str_starts_with($text, '-') ? SortDirection::Desc : SortDirection::Asc;
        $key       = ltrim($text, '-');

        if ($key === 'id') {
            return SortSpec::byId($direction);
        }
        if ($key === 'created_at') {
            return SortSpec::byCreatedAt($direction);
        }
        if (! isset($indexed[$key])) {
            throw new InvalidArgumentException(lang('Content.sortNotIndexed', ['field' => $key, 'indexed' => implode(', ', array_merge(['id', 'created_at'], array_keys($indexed)))]));
        }

        return SortSpec::byField($key, $direction);
    }

    /**
     * @param list<array<string, mixed>> $definition
     * @param list<string>               $secret
     *
     * @return list<string> The ids of the fields that can be given.
     */
    private static function ids(array $definition, array $secret): array
    {
        $ids = [];
        foreach ($definition as $field) {
            if (is_array($field) && is_string($field['id'] ?? null) && ! in_array($field['id'], $secret, true)) {
                $ids[] = $field['id'];
            }
        }

        return $ids;
    }

    /**
     * A comma separated list that may only name ids from a list.
     *
     * @param list<string> $allowed
     *
     * @return list<string>|null Null when the parameter is absent.
     */
    private static function list(mixed $value, string $name, array $allowed): ?array
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw new InvalidArgumentException(lang('Content.listInvalid', ['name' => $name]));
        }

        $names = array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== '')));
        if ($names === []) {
            throw new InvalidArgumentException(lang('Content.listInvalid', ['name' => $name]));
        }
        foreach ($names as $item) {
            if (! in_array($item, $allowed, true)) {
                throw new InvalidArgumentException(lang('Content.unknownField', ['name' => $name, 'field' => $item, 'fields' => implode(', ', $allowed)]));
            }
        }

        return $names;
    }

    /**
     * @param list<array<string, mixed>> $definition
     *
     * @return list<string>
     */
    private static function populate(mixed $value, array $definition): array
    {
        if ($value === '*') {
            return ['*'];
        }

        $relations = [];
        foreach ($definition as $field) {
            if (is_array($field) && ($field['type'] ?? null) === 'relation' && is_string($field['id'] ?? null)) {
                $relations[] = $field['id'];
            }
        }

        return self::list($value, 'populate', $relations) ?? [];
    }

    private static function whole(mixed $value, string $name, int $min, int $max): ?int
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || preg_match('/^\d{1,9}$/', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            throw new InvalidArgumentException(lang('Content.numberInvalid', ['name' => $name, 'min' => $min, 'max' => $max]));
        }

        return (int) $value;
    }
}

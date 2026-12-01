<?php

namespace App\Libraries\Upgrade\Convert;

use PagingSystem\Libraries\StoredHtml;

/**
 * What becomes of the entries of the old page model, which held pages and the parts of every page, told apart by the
 * field `hyper_page_hook_id`. A header or a footer becomes an entry of the part model, a head part becomes head code of
 * the site, and the meta tags become settings of the site. It works on values and touches no database.
 *
 * An entry is given as its id, its values and whether it is published.
 */
final class PageParts
{
    public const FIELD = 'hyper_page_hook_id';

    private const MAIN  = 'frontend:main';
    private const KINDS = ['frontend:header' => 'header', 'frontend:footer' => 'footer', 'frontend:head' => 'head'];

    /**
     * The entries that are not pages, by what they are. An entry attached to nowhere that was never served, and that has
     * an address, would start being served once the field is gone, so it is listed as `unattached`.
     *
     * @param list<array{id: int, published: bool, fields: array<string, mixed>}> $entries
     *
     * @return array{header: list<array<string, mixed>>, footer: list<array<string, mixed>>, head: list<array<string, mixed>>, unattached: list<array<string, mixed>>}
     */
    public static function sort(array $entries): array
    {
        $sorted = ['header' => [], 'footer' => [], 'head' => [], 'unattached' => []];
        foreach ($entries as $entry) {
            $hook = $entry['fields'][self::FIELD] ?? null;
            if ($hook === self::MAIN) {
                continue;
            }

            $kind = is_string($hook) ? (self::KINDS[$hook] ?? null) : null;
            if ($kind !== null) {
                $sorted[$kind][] = $entry;
            } elseif ($entry['published'] && self::text($entry, 'hyper_page_url') !== '') {
                $sorted['unattached'][] = $entry;
            }
        }

        return $sorted;
    }

    /**
     * The values of one part made from entries of one kind. Several become one that holds them in the order given, which
     * is how the site showed them. Its editor data is left empty, so the editor opens the joined HTML.
     *
     * @param non-empty-list<array<string, mixed>> $entries
     *
     * @return array<string, string>
     */
    public static function join(array $entries, string $kind): array
    {
        $raw    = static fn (array $entry, string $field): string => is_string($entry['fields'][$field] ?? null) ? $entry['fields'][$field] : '';
        $titles = array_values(array_filter(array_map(static fn (array $entry): string => self::text($entry, 'hyper_title'), $entries)));
        $part   = ['hyper_title' => $titles === [] ? ucfirst($kind) : implode(', ', $titles), 'part_kind' => $kind];

        if (count($entries) === 1) {
            return $part + [
                'hyper_html'              => $raw($entries[0], 'hyper_html'),
                'hyper_css'               => $raw($entries[0], 'hyper_css'),
                'hyper_page_project_data' => $raw($entries[0], 'hyper_page_project_data'),
            ];
        }

        $head       = '';
        $body       = '';
        $attributes = [];
        $css        = [];
        foreach ($entries as $entry) {
            $split      = StoredHtml::split(StoredHtml::parse($raw($entry, 'hyper_html')));
            $head      .= $split['head'];
            $body      .= $split['body'];
            $attributes = StoredHtml::mergeAttributes($attributes, $split['attributes']);
            $css[]      = $raw($entry, 'hyper_css');
        }

        return $part + [
            'hyper_html'              => $head === '' && $attributes === [] ? $body : '<html><head>' . $head . '</head><body' . StoredHtml::tagAttributes($attributes) . '>' . $body . '</body></html>',
            'hyper_css'               => implode("\n", array_filter($css, static fn (string $one): bool => trim($one) !== '')),
            'hyper_page_project_data' => '',
        ];
    }

    /**
     * The head code of the site with the published head parts in front of what it holds, which is where the site had
     * them. A part that is in it already is not added again.
     *
     * @param list<array<string, mixed>> $entries
     */
    public static function headCode(string $code, array $entries): string
    {
        $added = [];
        foreach ($entries as $entry) {
            if (! $entry['published']) {
                continue;
            }
            $css   = self::text($entry, 'hyper_css');
            $piece = trim(($css === '' ? '' : "<style>$css</style>") . self::text($entry, 'hyper_html'));
            if ($piece !== '' && ! str_contains($code, $piece)) {
                $added[] = $piece;
            }
        }

        return implode("\n", array_filter([...$added, $code], static fn (string $one): bool => $one !== ''));
    }

    /**
     * The default description and the meta tags of the site once the entries of the meta model are among them. A name the
     * settings already have keeps what they say, since that is what the site showed. The first description becomes the
     * default one, and any other that differs from it is listed as left out.
     *
     * @param list<array{name: string, content: string}> $held The meta tags of the settings.
     * @param list<array<string, mixed>>                 $entries The entries of the meta model.
     *
     * @return array{description: string, meta: list<array{name: string, content: string}>, left: list<int>} The `left` are entry ids.
     */
    public static function meta(string $description, array $held, array $entries): array
    {
        $named = array_map(static fn (array $tag): string => strtolower($tag['name']), $held);
        $left  = [];

        foreach ($entries as $entry) {
            $name  = self::text($entry, 'meta_name');
            $lower = strtolower($name);
            if (! $entry['published'] || $name === '' || in_array($lower, $named, true)) {
                continue;
            }

            $content = self::text($entry, 'meta_content');
            if ($lower !== 'description') {
                $held[] = ['name' => $name, 'content' => $content];
            } elseif ($description === '') {
                $description = $content;
            } elseif ($content !== '' && $content !== $description) {
                $left[] = $entry['id'];
            }
        }

        return ['description' => $description, 'meta' => $held, 'left' => $left];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private static function text(array $entry, string $field): string
    {
        $value = $entry['fields'][$field] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }
}

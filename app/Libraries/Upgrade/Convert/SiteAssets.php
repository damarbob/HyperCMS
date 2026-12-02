<?php

namespace App\Libraries\Upgrade\Convert;

/**
 * What becomes of the entries of the old asset model, which listed the scripts and style sheets every page loads. They
 * become rows of the site settings. It works on values and touches no database.
 *
 * An entry is given as its id, its values and whether it is published. A file of the media library is turned into its
 * address by the function given, so the converted row does not depend on the library any more.
 */
final class SiteAssets
{
    /**
     * @param list<array{id: int, published: bool, fields: array<string, mixed>}> $entries
     * @param callable(int): string                                              $fileUrl The address of a file by its id, or an empty string.
     * @param list<array{type: string, url: string, placement: string}>          $existing The rows the settings hold already.
     *
     * @return array{assets: list<array{type: string, url: string, placement: string}>, added: int, problems: list<string>}
     */
    public static function from(array $entries, callable $fileUrl, array $existing): array
    {
        $assets   = $existing;
        $added    = 0;
        $problems = [];

        foreach ($entries as $entry) {
            $fields    = $entry['fields'];
            $type      = is_string($fields['asset_type'] ?? null) ? $fields['asset_type'] : '';
            $placement = is_string($fields['asset_placement'] ?? null) && $fields['asset_placement'] === 'body' ? 'body' : 'head';
            $value     = $fields['asset_url'] ?? null;
            $url       = is_int($value) || (is_string($value) && ctype_digit($value)) ? $fileUrl((int) $value) : (is_string($value) ? trim($value) : '');

            if (! $entry['published']) {
                // A draft was not loaded, so it is not made to load now.
                $problems[] = "Entry {$entry['id']} was an asset kept as a draft, so it was not moved into the settings.";

                continue;
            }
            if (! in_array($type, ['script', 'style'], true) || $url === '') {
                $problems[] = "Entry {$entry['id']} is an asset with no type or no address, so it was not moved into the settings.";

                continue;
            }

            $row = ['type' => $type, 'url' => $url, 'placement' => $placement];
            if (! in_array($row, $assets, true)) {
                $assets[] = $row;
                $added++;
            }
        }

        return ['assets' => $assets, 'added' => $added, 'problems' => $problems];
    }
}

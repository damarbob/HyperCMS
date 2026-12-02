<?php

use App\Libraries\Upgrade\Convert\SiteAssets;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * How the entries of the old asset model become rows of the site settings.
 *
 * @internal
 */
final class SiteAssetsTest extends CIUnitTestCase
{
    /**
     * @param array<string, mixed> $fields
     *
     * @return array{id: int, published: bool, fields: array<string, mixed>}
     */
    private function entry(int $id, array $fields, bool $published = true): array
    {
        return ['id' => $id, 'published' => $published, 'fields' => $fields];
    }

    private function files(): callable
    {
        return static fn (int $id): string => $id === 7 ? '/uploads/site.css' : '';
    }

    public function testEntriesBecomeRowsInTheirOrder(): void
    {
        $out = SiteAssets::from([
            $this->entry(1, ['asset_url' => 7, 'asset_type' => 'style', 'asset_placement' => 'head']),
            $this->entry(2, ['asset_url' => ' https://cdn.example.com/a.js ', 'asset_type' => 'script', 'asset_placement' => 'body']),
        ], $this->files(), []);

        $this->assertSame([
            ['type' => 'style', 'url' => '/uploads/site.css', 'placement' => 'head'],
            ['type' => 'script', 'url' => 'https://cdn.example.com/a.js', 'placement' => 'body'],
        ], $out['assets']);
        $this->assertSame(2, $out['added']);
        $this->assertSame([], $out['problems']);
    }

    public function testAnOddPlacementIsTheHead(): void
    {
        $out = SiteAssets::from([$this->entry(1, ['asset_url' => '/a.css', 'asset_type' => 'style', 'asset_placement' => 'nowhere'])], $this->files(), []);

        $this->assertSame('head', $out['assets'][0]['placement']);
    }

    public function testRunningTwiceAddsNothing(): void
    {
        $entries = [$this->entry(1, ['asset_url' => '/a.css', 'asset_type' => 'style', 'asset_placement' => 'head'])];
        $first   = SiteAssets::from($entries, $this->files(), []);
        $second  = SiteAssets::from($entries, $this->files(), $first['assets']);

        $this->assertSame($first['assets'], $second['assets']);
        $this->assertSame(0, $second['added']);
    }

    public function testRowsThatAreAlreadyThereComeFirstAndStay(): void
    {
        $existing = [['type' => 'script', 'url' => '/own.js', 'placement' => 'head']];
        $out      = SiteAssets::from([$this->entry(1, ['asset_url' => '/a.css', 'asset_type' => 'style', 'asset_placement' => 'head'])], $this->files(), $existing);

        $this->assertSame($existing[0], $out['assets'][0]);
        $this->assertCount(2, $out['assets']);
    }

    public function testWhatCannotBeMovedIsNamed(): void
    {
        $out = SiteAssets::from([
            $this->entry(1, ['asset_url' => '/a.css', 'asset_type' => 'style'], false),
            $this->entry(2, ['asset_url' => 99, 'asset_type' => 'style']),
            $this->entry(3, ['asset_url' => '/b.css', 'asset_type' => 'other']),
            $this->entry(4, ['asset_type' => 'script']),
        ], $this->files(), []);

        $this->assertSame([], $out['assets']);
        $this->assertCount(4, $out['problems']);
        $this->assertStringContainsString('Entry 1 ', $out['problems'][0]);
        $this->assertStringContainsString('Entry 4 ', $out['problems'][3]);
    }
}

<?php

use CodeIgniter\Test\CIUnitTestCase;
use PagingSystem\Libraries\Pages;

/**
 * When the editor offers the Bootstrap blocks, which is when a style asset of the site is Bootstrap.
 *
 * @internal
 */
final class BootstrapAssetTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('PagingSystem', ROOTPATH . 'modules/PagingSystem');
    }

    /**
     * @return list<array{type: string, url: string, placement: string}>
     */
    private function style(string $url, string $type = 'style'): array
    {
        return [['type' => $type, 'url' => $url, 'placement' => 'head']];
    }

    /**
     * @dataProvider bootstrapFiles
     */
    public function testABootstrapStyleSheetIsFound(string $url): void
    {
        $this->assertTrue(Pages::usesBootstrap($this->style($url)), $url);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bootstrapFiles(): array
    {
        return [
            'minified'       => ['https://cdn.example.com/bootstrap@5.3.3/dist/css/bootstrap.min.css'],
            'plain'          => ['/media/bootstrap.css'],
            'with a version' => ['/media/bootstrap-5.3.3.min.css'],
            'upper case'     => ['/media/Bootstrap.MIN.css'],
            'with a query'   => ['/assets/bootstrap.min.css?v=5.3'],
            'a grid file'    => ['/css/bootstrap-grid.min.css'],
        ];
    }

    /**
     * @dataProvider otherFiles
     */
    public function testOtherAssetsAreNotBootstrap(string $url, string $type): void
    {
        $this->assertFalse(Pages::usesBootstrap($this->style($url, $type)), $url);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function otherFiles(): array
    {
        return [
            'the site style sheet'  => ['/media/site.css', 'style'],
            'a similar name'        => ['/media/not-bootstrap.css', 'style'],
            'a folder of that name' => ['/bootstrap/site.css', 'style'],
            'the script'            => ['/media/bootstrap.bundle.min.js', 'script'],
            'a script of that name' => ['/media/bootstrap.min.css', 'script'],
        ];
    }

    public function testNoAssetsMeansNoBootstrap(): void
    {
        $this->assertFalse(Pages::usesBootstrap([]));
    }
}

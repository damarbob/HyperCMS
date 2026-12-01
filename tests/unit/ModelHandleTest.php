<?php

use App\Data\ModelHandle;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * The handle of a model, the readable name that stands for its id.
 *
 * @internal
 */
final class ModelHandleTest extends CIUnitTestCase
{
    public function testAHandleStartsWithALetterAndHoldsLowercaseDigitsDashAndUnderscore(): void
    {
        foreach (['articles', 'a', 'product-list', 'product_list', 'v2', str_repeat('a', 64)] as $handle) {
            $this->assertTrue(ModelHandle::isValid($handle), $handle);
        }

        foreach (['', '3', '3d', '-a', '_a', 'Articles', 'two words', 'caf' . "\u{e9}", str_repeat('a', 65)] as $handle) {
            $this->assertFalse(ModelHandle::isValid($handle), $handle);
        }
    }

    public function testANameBecomesAHandle(): void
    {
        $this->assertSame('articles', ModelHandle::fromName('Articles'));
        $this->assertSame('product-list', ModelHandle::fromName('  Product list! '));
        $this->assertSame('daftar-artikel', ModelHandle::fromName('Daftar Artikel'));
    }

    public function testANameThatDoesNotStartWithALetterGetsTheWordModelInFront(): void
    {
        $this->assertSame('model-2024-reports', ModelHandle::fromName('2024 reports'));
        $this->assertSame('model', ModelHandle::fromName('!!!'));
    }

    public function testEveryHandleMadeFromANameIsValid(): void
    {
        foreach (['Articles', '2024 reports', '!!!', str_repeat('Long name ', 20), 'Kategori produk', '  '] as $name) {
            $this->assertTrue(ModelHandle::isValid(ModelHandle::fromName($name)), $name);
        }
    }

    public function testATakenHandleGetsANumberAndTheNumberKeepsCounting(): void
    {
        $this->assertSame('articles', ModelHandle::unique('articles', ['pages']));
        $this->assertSame('articles-2', ModelHandle::unique('articles', ['articles']));
        $this->assertSame('articles-3', ModelHandle::unique('articles', ['articles', 'articles-2']));
    }

    public function testTheNumberFitsInTheLongestHandle(): void
    {
        $long   = str_repeat('a', 64);
        $unique = ModelHandle::unique($long, [$long]);

        $this->assertTrue(ModelHandle::isValid($unique));
        $this->assertSame(64, strlen($unique));
        $this->assertStringEndsWith('-2', $unique);
    }
}

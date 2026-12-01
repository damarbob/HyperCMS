<?php

use CodeIgniter\Test\CIUnitTestCase;
use Config\Cors;

/**
 * The origins a website may call the content API from.
 *
 * @internal
 */
final class ApiCorsTest extends CIUnitTestCase
{
    public function testWithNoSettingEveryOriginIsAllowed(): void
    {
        $this->assertSame(['*'], Cors::origins(null));
        $this->assertSame(['*'], Cors::origins(''));
        $this->assertSame(['*'], Cors::origins("  \n "));
    }

    public function testOriginsAreSplitOnLinesCommasAndSpaces(): void
    {
        $this->assertSame(
            ['https://example.com', 'http://localhost:3000', 'https://shop.example.org'],
            Cors::origins("https://example.com\nhttp://localhost:3000, https://shop.example.org")
        );
    }

    public function testAnOriginIsLowercasedAndListedOnce(): void
    {
        $this->assertSame(['https://example.com'], Cors::origins("HTTPS://Example.com\nhttps://example.com"));
    }

    public function testALineThatIsNotAnOriginIsLeftOutBesideAValidOne(): void
    {
        $this->assertSame(['https://example.com'], Cors::origins("https://example.com\nexample.org\nhttps://example.net/path\nftp://example.com"));
    }

    public function testTextWithNoOriginInItAllowsNoneSoATypoNeverOpensTheApi(): void
    {
        $this->assertSame([], Cors::origins('example.com'));
        $this->assertSame([], Cors::origins("example.org\nhttps://example.net/path"));
        $this->assertSame(['https://example.com'], Cors::origins('https://example.com'), 'control: a valid origin is still allowed');
    }

    public function testTheApiConfigHoldsTheAgreedHeadersAndMethods(): void
    {
        $api = (new Cors())->api;

        $this->assertSame(['GET', 'OPTIONS'], $api['allowedMethods']);
        $this->assertSame(['Authorization', 'Content-Type', 'If-None-Match'], $api['allowedHeaders']);
        $this->assertContains('ETag', $api['exposedHeaders']);
        $this->assertFalse($api['supportsCredentials']);
    }
}

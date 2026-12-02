<?php

use CodeIgniter\Test\CIUnitTestCase;
use PagingSystem\Libraries\HtmlSanitizer;

/**
 * What the sanitizer takes out of a page and what it leaves. Each case that expects something gone has a twin that expects
 * the harmless version to stay, so a sanitizer that removed everything would fail.
 *
 * @internal
 */
final class HtmlSanitizerTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        service('autoloader')->addNamespace('PagingSystem', ROOTPATH . 'modules/PagingSystem');
    }

    private function clean(string $html): string
    {
        return (new HtmlSanitizer())->clean($html);
    }

    public function testOrdinaryMarkupIsKept(): void
    {
        $html = '<section class="hero" id="top"><h1>Hello</h1><p>One <a href="/about" title="About">link</a> and <a href="https://example.com/x?y=1">another</a>.</p><img src="/media/a.png" alt="A" width="10"></section>';

        $this->assertSame($html, $this->clean($html));
        $this->assertFalse((new HtmlSanitizer())->changes($html));
    }

    public function testScriptsGoWithTheirText(): void
    {
        $out = $this->clean('<p>a</p><script>alert(1)</script><p>b</p>');

        $this->assertSame('<p>a</p><p>b</p>', $out);
        $this->assertTrue((new HtmlSanitizer())->changes('<p>a</p><script>alert(1)</script>'));
    }

    public function testEventAttributesGoAndTheElementStays(): void
    {
        $out = $this->clean('<div class="x" onclick="a()" onMouseOver="b()" ONLOAD="c()">t</div><img src="/a.png" onerror="d()">');

        $this->assertStringContainsString('<div class="x">t</div>', $out);
        $this->assertStringContainsString('src="/a.png"', $out);
        $this->assertSame(0, preg_match('/\son[a-z]+\s*=/i', $out), $out);
    }

    /**
     * @dataProvider badAddresses
     */
    public function testAddressesWithAScriptSchemeAreDropped(string $address): void
    {
        $out = $this->clean('<a href="' . $address . '">x</a>');

        $this->assertSame('<a>x</a>', $out, $address);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badAddresses(): array
    {
        return [
            'plain'        => ['javascript:alert(1)'],
            'upper case'   => ['JaVaScRiPt:alert(1)'],
            'tab inside'   => ["java\tscript:alert(1)"],
            'newline'      => ["java\nscript:alert(1)"],
            'leading space' => ['  javascript:alert(1)'],
            'entity'       => ['&#106;avascript:alert(1)'],
            'vbscript'     => ['vbscript:msgbox(1)'],
            'data html'    => ['data:text/html;base64,PHNjcmlwdD4='],
            'zero width'   => ["java\u{200B}script:alert(1)"],
        ];
    }

    public function testSafeAddressesStay(): void
    {
        foreach (['/path', 'page.html', '#top', '?q=1', '//cdn.example.com/a', 'https://example.com', 'http://example.com', 'mailto:a@example.com', 'tel:+62123'] as $address) {
            $this->assertSame('<a href="' . $address . '">x</a>', $this->clean('<a href="' . $address . '">x</a>'), $address);
        }
    }

    public function testDataImagesStayOnImagesOnly(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgo=';

        $this->assertStringContainsString('src="' . $png . '"', $this->clean('<img src="' . $png . '">'));
        $this->assertStringNotContainsString('src=', $this->clean('<img src="data:image/svg+xml;base64,PHN2Zz4=">'));
        $this->assertStringNotContainsString('href=', $this->clean('<a href="' . $png . '">x</a>'));
    }

    public function testSrcsetIsCheckedAddressByAddress(): void
    {
        $this->assertStringContainsString('srcset="/a.png 1x, /b.png 2x"', $this->clean('<img src="/a.png" srcset="/a.png 1x, /b.png 2x">'));
        $this->assertStringNotContainsString('srcset', $this->clean('<img src="/a.png" srcset="/a.png 1x, javascript:alert(1) 2x">'));
    }

    public function testFormsKeepASafeActionOnly(): void
    {
        $this->assertStringContainsString('action="/send"', $this->clean('<form action="/send" method="post"><input name="a"></form>'));
        $this->assertStringNotContainsString('action', $this->clean('<form action="javascript:alert(1)"><button formaction="javascript:alert(2)">x</button></form>'));
        $this->assertStringNotContainsString('formaction', $this->clean('<form><button formaction="javascript:alert(2)">x</button></form>'));
    }

    public function testFramesObjectsAndEmbedsGo(): void
    {
        foreach (['<iframe src="https://example.com"></iframe>', '<object data="/a.swf"></object>', '<embed src="/a.swf">', '<base href="https://evil.example/">', '<template><img src=x onerror=alert(1)></template>'] as $html) {
            $this->assertSame('<p>k</p>', $this->clean($html . '<p>k</p>'), $html);
        }
    }

    public function testStyleSheetsStayUnlessTheyRunCode(): void
    {
        $this->assertSame('<style>.a{color:red}</style>', $this->clean('<style>.a{color:red}</style>'));
        $this->assertSame('', $this->clean('<style>.a{width:expression(alert(1))}</style>'));
        $this->assertSame('', $this->clean('<style>.a{background:url(javascript:alert(1))}</style>'));
        $this->assertSame('<div style="color:red">x</div>', $this->clean('<div style="color:red">x</div>'));
        $this->assertSame('<div>x</div>', $this->clean('<div style="width:expression(alert(1))">x</div>'));
        $this->assertSame('<div>x</div>', $this->clean('<div style="background:url(&quot;javascript:alert(1)&quot;)">x</div>'));
        $this->assertSame('', $this->clean('<style>.a{width:exp/**/ression(alert(1))}</style>'));
    }

    public function testCssCannotCloseItsStyleElement(): void
    {
        $sanitizer = new HtmlSanitizer();

        $this->assertSame('.a{color:red}', $sanitizer->cleanCss('.a{color:red}'));
        $this->assertStringNotContainsString('<', $sanitizer->cleanCss('.a{}</style><script>alert(1)</script>'));
        $this->assertSame('.a::after{content:"\3c b"}', $sanitizer->cleanCss('.a::after{content:"<b"}'));
        $this->assertSame('', $sanitizer->cleanCss('.a{width:expression(alert(1))}'));
    }

    public function testVectorImagesKeepTheirShapesButNotTheirScripts(): void
    {
        $svg = '<svg viewBox="0 0 10 10" width="10"><defs><linearGradient id="g"><stop offset="0" stop-color="#fff"></stop></linearGradient></defs><path d="M0 0L10 10" fill="url(#g)"></path><use href="#g"></use></svg>';
        $out = $this->clean($svg);

        $this->assertStringContainsString('<linearGradient id="g">', $out);
        $this->assertStringContainsString('<path d="M0 0L10 10"', $out);
        $this->assertStringContainsString('<use href="#g"', $out);

        $bad = $this->clean('<svg><script>alert(1)</script><path d="M0" onload="a()"></path><a xlink:href="javascript:alert(1)"><text>t</text></a><use href="https://example.com/x.svg#a"></use><animate attributeName="href" values="javascript:alert(1)"></animate><foreignObject><div>f</div></foreignObject></svg>');
        $this->assertStringNotContainsString('script', $bad);
        $this->assertStringNotContainsString('onload', $bad);
        $this->assertStringNotContainsString('javascript', $bad);
        $this->assertStringNotContainsString('example.com', $bad);
        $this->assertStringNotContainsString('animate', $bad);
        $this->assertStringNotContainsString('foreignObject', $bad);
        $this->assertStringContainsString('<path d="M0" />', $bad);
    }

    public function testUnknownElementsAreReplacedByTheirChildren(): void
    {
        $this->assertSame('<p>kept <b>text</b></p>', $this->clean('<p><blink>kept <b>text</b></blink></p>'));
    }

    public function testCustomElementsStay(): void
    {
        $this->assertSame('<site-nav class="a"><a href="/">Home</a></site-nav>', $this->clean('<site-nav class="a"><a href="/">Home</a></site-nav>'));
    }

    public function testCommentsAndConditionalCommentsGo(): void
    {
        $this->assertSame('<p>a</p><p>b</p>', $this->clean('<p>a</p><!-- note --><!--[if IE]><script>x</script><![endif]--><p>b</p>'));
    }

    public function testDocumentsStayDocuments(): void
    {
        $out = $this->clean('<!DOCTYPE html><html lang="id"><head><title>T</title><meta name="description" content="d"><meta http-equiv="refresh" content="0;url=javascript:alert(1)"><link rel="stylesheet" href="/a.css"><link rel="import" href="/x.html"><script src="/a.js"></script></head><body class="home" onload="a()"><p>hi</p></body></html>');

        $this->assertStringContainsString('<html lang="id">', $out);
        $this->assertStringContainsString('<title>T</title>', $out);
        $this->assertStringContainsString('<meta name="description" content="d">', $out);
        $this->assertStringContainsString('<link rel="stylesheet" href="/a.css">', $out);
        $this->assertStringContainsString('<body class="home">', $out);
        $this->assertStringNotContainsString('http-equiv', $out);
        $this->assertStringNotContainsString('import', $out);
        $this->assertStringNotContainsString('<script', $out);
        $this->assertStringNotContainsString('onload', $out);
    }

    public function testEmptyTextIsLeftAlone(): void
    {
        $this->assertSame('', $this->clean(''));
        $this->assertSame('  ', $this->clean('  '));
    }

    public function testCleaningTwiceChangesNothing(): void
    {
        $dirty = '<div onclick="a()"><script>1</script><p>x</p><svg><path d="M0"/></svg><a href="javascript:1">y</a></div>';
        $once  = $this->clean($dirty);

        $this->assertSame($once, $this->clean($once));
        $this->assertFalse((new HtmlSanitizer())->changes($once));
    }

    /**
     * Script that a browser builds from broken markup after the text was split the wrong way.
     *
     * @dataProvider mutations
     */
    public function testBrokenMarkupDoesNotBecomeScript(string $html): void
    {
        $out = strtolower($this->clean($html));

        $this->assertStringNotContainsString('<script', $out, $html);
        $this->assertSame(0, preg_match('/<[^>]*\son[a-z]+\s*=/', $out), $html);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function mutations(): array
    {
        return [
            'unclosed script'   => ['<scr<script>ipt>alert(1)</scr</script>ipt>'],
            'image tag'         => ['<image src=x onerror=alert(1)>'],
            'noscript trick'    => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>">'],
            'math trick'        => ['<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>'],
            'svg style trick'   => ['<svg><style><img src=x onerror=alert(1)></style></svg>'],
            'title trick'       => ['<title></title><img src=x onerror=alert(1)>'],
            'textarea trick'    => ['<textarea></textarea><img src=x onerror=alert(1)>'],
            'attribute quotes'  => ['<img src="x" `onerror=alert(1)`>'],
            'slash separator'   => ['<img/src=x/onerror=alert(1)>'],
        ];
    }
}

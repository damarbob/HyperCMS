<?php

namespace PagingSystem\Libraries;

use DOMAttr;
use DOMElement;
use DOMNode;

/**
 * Takes what can run script out of the HTML of a page. It is for people who may edit pages but have not been trusted to put
 * code on them, so the result must be safe to serve on the same address as the admin.
 *
 * The HTML is parsed the way a browser parses it and rebuilt from the tree, so a trick that depends on how the text is split
 * has nothing to hold on to. Then three rules apply.
 * - An element stays only when it is on the list of known elements or is a custom element (a name with a hyphen, which does
 *   nothing until a script defines it). A few elements are dropped with everything inside them, and any other is replaced by
 *   its children.
 * - An attribute is dropped when it names an event (`onclick`), carries a document (`srcdoc`) or switches the page's own rules
 *   (`http-equiv`). A link, source or form address keeps only the schemes in {@see self::SCHEMES}.
 * - Comments, processing instructions and CDATA sections are dropped.
 *
 * Style sheets stay, because a page is styled by them. A style that asks a browser to run code, which only old browsers do,
 * is dropped.
 */
final class HtmlSanitizer
{
    /**
     * Elements that stay, in lower case.
     */
    private const ELEMENTS = [
        'html', 'head', 'body', 'title', 'meta', 'link', 'style',
        'a', 'abbr', 'address', 'article', 'aside', 'audio', 'b', 'bdi', 'bdo', 'blockquote', 'br', 'button', 'caption', 'cite', 'code', 'col', 'colgroup',
        'data', 'dd', 'del', 'details', 'dfn', 'dialog', 'div', 'dl', 'dt', 'em', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'header', 'hgroup', 'hr', 'i', 'img', 'input', 'ins', 'kbd', 'label', 'legend', 'li', 'main', 'mark', 'menu', 'meter', 'nav', 'ol', 'optgroup', 'option',
        'output', 'p', 'picture', 'pre', 'progress', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'search', 'section', 'select', 'small', 'source', 'span', 'strong',
        'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'textarea', 'tfoot', 'th', 'thead', 'time', 'tr', 'track', 'u', 'ul', 'var', 'video', 'wbr',
        'svg', 'g', 'path', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'rect', 'text', 'tspan', 'defs', 'lineargradient', 'radialgradient', 'stop',
        'clippath', 'mask', 'pattern', 'symbol', 'use', 'desc', 'filter', 'fegaussianblur', 'feoffset', 'feblend', 'fecolormatrix', 'femerge', 'femergenode',
        'feflood', 'fecomposite',
    ];

    /**
     * Elements that go with everything inside them. Text inside most of these is code or markup that is not shown.
     */
    private const DROPPED = [
        'script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'base', 'template', 'noscript', 'noembed', 'noframes', 'xmp', 'plaintext',
        'listing', 'math', 'foreignobject', 'animate', 'animatemotion', 'animatetransform', 'set', 'discard', 'handler', 'portal', 'slot', 'param', 'image',
        'selectedcontent',
    ];

    /**
     * Attributes that hold an address.
     */
    private const URLS = ['href', 'src', 'action', 'formaction', 'poster', 'cite', 'background', 'xlink:href', 'data', 'longdesc', 'manifest', 'ping', 'codebase', 'icon'];

    /**
     * What an address may start with. An address with no scheme is a path on the site and stays.
     */
    private const SCHEMES = ['http', 'https', 'mailto', 'tel', 'sms'];

    /**
     * Attributes that go whatever they hold.
     */
    private const BLOCKED = ['srcdoc', 'http-equiv', 'is'];

    /**
     * Where a `data:` image is accepted, which is where a browser shows it and never runs it.
     */
    private const DATA_IMAGE_IN = ['img', 'source', 'video'];

    private const DATA_IMAGE = '#^data:image/(png|gif|jpe?g|webp|avif);base64,[A-Za-z0-9+/=\s]*$#i';

    /**
     * The rel values a link keeps. Others, such as `import` and `prefetch`, are dropped with the link.
     */
    private const LINK_RELS = ['stylesheet', 'icon', 'shortcut', 'apple-touch-icon', 'preconnect', 'dns-prefetch', 'canonical', 'alternate', 'manifest', 'preload'];

    /**
     * The HTML of a page without anything that runs. A whole document stays a document, and a fragment stays a fragment.
     */
    public function clean(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }

        $dom = StoredHtml::parse($html);
        foreach ($this->children($dom) as $node) {
            $this->walk($node);
        }

        $html5 = StoredHtml::html5();
        $root  = $dom->documentElement;
        $shell = $dom->getElementsByTagName('head')->length > 0 || $dom->getElementsByTagName('body')->length > 0
            || ($root !== null && $root->attributes->length > 0);
        if ($shell) {
            return $html5->saveHTML($dom);
        }

        $out  = '';
        $list = $root !== null && strtolower($root->nodeName) === 'html' ? $root->childNodes : $dom->childNodes;
        foreach ($list as $node) {
            if ($node->nodeType !== XML_DOCUMENT_TYPE_NODE) {
                $out .= $html5->saveHTML($node);
            }
        }

        return $out;
    }

    /**
     * The CSS of a page without what would end its style element or run code. CSS that asks a browser to run code is
     * dropped whole. A `<` is written as the CSS escape for it, which means the same inside a string or a name and can no
     * longer close the element that holds the CSS.
     */
    public function cleanCss(string $css): string
    {
        if ($this->runsCode($css)) {
            return '';
        }

        return str_replace('<', '\3c ', $css);
    }

    /**
     * Whether the sanitizer would change this HTML, ignoring how it is written. A rewrite of the same tree does not count.
     */
    public function changes(string $html): bool
    {
        return $this->normal($this->clean($html)) !== $this->normal($html);
    }

    private function walk(DOMNode $node): void
    {
        if ($node instanceof DOMElement) {
            $name = strtolower($node->localName ?? $node->nodeName);

            if (in_array($name, self::DROPPED, true) || ($name === 'link' && ! $this->safeLink($node)) || ($name === 'style' && $this->badStyle($node))) {
                $node->parentNode?->removeChild($node);

                return;
            }
            if (! in_array($name, self::ELEMENTS, true) && ! str_contains($name, '-')) {
                // Not a known element, so keep what it holds and leave it out.
                foreach ($this->children($node) as $child) {
                    $this->walk($child);
                }
                while ($node->firstChild !== null) {
                    $node->parentNode?->insertBefore($node->firstChild, $node);
                }
                $node->parentNode?->removeChild($node);

                return;
            }

            $this->attributes($node, $name);
            foreach ($this->children($node) as $child) {
                $this->walk($child);
            }

            return;
        }

        if ($node->nodeType !== XML_TEXT_NODE && $node->nodeType !== XML_DOCUMENT_TYPE_NODE) {
            $node->parentNode?->removeChild($node);
        }
    }

    private function attributes(DOMElement $element, string $name): void
    {
        $drop = [];
        foreach ($element->attributes as $attribute) {
            /** @var DOMAttr $attribute */
            $key   = strtolower($attribute->name);
            $value = $attribute->value;

            if (str_starts_with($key, 'on') || in_array($key, self::BLOCKED, true) || ! preg_match('/^[a-z_][a-z0-9_:.-]*$/', $key)) {
                $drop[] = $attribute;
            } elseif ($key === 'style' && $this->runsCode($value)) {
                $drop[] = $attribute;
            } elseif ($key === 'srcset') {
                if (! $this->safeSrcset($value, $name)) {
                    $drop[] = $attribute;
                }
            } elseif (in_array($key, self::URLS, true) && ! $this->safeUrl($value, ! $this->isSvg($name) && in_array($name, self::DATA_IMAGE_IN, true))) {
                $drop[] = $attribute;
            } elseif ($this->isSvg($name) && in_array($key, ['href', 'xlink:href'], true) && ! str_starts_with(trim($value), '#')) {
                // A vector image refers only to its own parts, since an outside file could carry script.
                $drop[] = $attribute;
            }
        }

        // Removed by node, since an attribute with a namespace such as `xlink:href` is not found by its name.
        foreach ($drop as $attribute) {
            $element->removeAttributeNode($attribute);
        }
    }

    private function isSvg(string $name): bool
    {
        return in_array($name, ['svg', 'g', 'path', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'rect', 'text', 'tspan', 'defs', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern', 'symbol', 'use', 'desc', 'filter'], true);
    }

    private function safeUrl(string $value, bool $dataImage): bool
    {
        // A browser ignores tabs, line breaks and other control characters inside a scheme, so `java	script:` runs.
        $url = preg_replace('/[\x00-\x20\x7F-\x9F\x{200B}-\x{200F}\x{2028}\x{2029}\x{FEFF}]+/u', '', $value) ?? '';
        if ($url === '') {
            return true;
        }
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $url, $found) !== 1) {
            return true;
        }
        if (in_array(strtolower($found[1]), self::SCHEMES, true)) {
            return true;
        }

        return $dataImage && preg_match(self::DATA_IMAGE, $url) === 1;
    }

    private function safeSrcset(string $value, string $name): bool
    {
        foreach (explode(',', $value) as $candidate) {
            $address = preg_split('/\s+/', trim($candidate))[0] ?? '';
            if ($address !== '' && ! $this->safeUrl($address, in_array($name, self::DATA_IMAGE_IN, true))) {
                return false;
            }
        }

        return true;
    }

    private function safeLink(DOMElement $link): bool
    {
        $rels = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [];
        if ($rels === [''] || array_diff($rels, self::LINK_RELS) !== []) {
            return false;
        }

        return $this->safeUrl($link->getAttribute('href'), false);
    }

    /**
     * A style inside a vector image is read as markup by a browser and as plain text by the parser here, so markup hidden in
     * it would come alive on the page. A style that holds a `<` is dropped for the same reason, since style text has no use for one.
     */
    private function badStyle(DOMElement $style): bool
    {
        for ($parent = $style->parentNode; $parent !== null; $parent = $parent->parentNode) {
            if ($parent instanceof DOMElement && strtolower($parent->nodeName) === 'svg') {
                return true;
            }
        }

        return str_contains($style->textContent, '<') || $this->runsCode($style->textContent);
    }

    /**
     * Whether style text asks a browser to run code or to fetch a script.
     */
    private function runsCode(string $css): bool
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;
        $css = preg_replace('/\\\\([0-9a-f]{1,6})\s?/i', '', $css) ?? $css;

        return preg_match('/expression\s*\(|javascript\s*:|vbscript\s*:|-moz-binding|behavior\s*:/i', $css) === 1;
    }

    /**
     * @return list<DOMNode>
     */
    private function children(DOMNode $node): array
    {
        $list = [];
        foreach ($node->childNodes as $child) {
            $list[] = $child;
        }

        return $list;
    }

    /**
     * The HTML in one fixed shape, to compare two writings of the same tree.
     */
    private function normal(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $dom = StoredHtml::parse($html);
        $out = StoredHtml::html5()->saveHTML($dom);

        return preg_replace('/\s+/', ' ', trim($out)) ?? $out;
    }
}

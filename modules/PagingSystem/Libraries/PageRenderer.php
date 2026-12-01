<?php

namespace PagingSystem\Libraries;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Masterminds\HTML5;

/**
 * Makes the HTML of a page from the page, its header and footer, and the assets and settings of the site.
 *
 * The header goes above the page and the footer below it. The CSS of the parts comes first and the CSS of the page last, so
 * the page wins over a part whatever the order of their ids. The meta tags that name a model, a field and a value are
 * filled from the entries, which is why a page that has them depends on the address it was asked for.
 */
final class PageRenderer
{
    private const DYNAMIC = ['data-hyper-query-model-id', 'data-hyper-query-find-field', 'data-hyper-query-find-value', 'data-hyper-query-return-field'];

    public function __construct(private readonly Pages $pages, private readonly SiteSettings $site = new SiteSettings())
    {
    }

    /**
     * @param array<string, mixed> $query The query string of the request, for the meta tags that read it.
     *
     * @return array{html: string, dynamic: bool, params: list<string>}|null Null when no page has the path. The params
     *                                                                      are the query parameters the page reads.
     */
    public function render(string $path, array $query): ?array
    {
        $page = $this->pages->find($path);

        return $page === null ? null : $this->compose($page, $query);
    }

    /**
     * The HTML of a page that was already found.
     *
     * @param array{id: int, fields: array<string, mixed>} $page
     * @param array<string, mixed>                         $query
     *
     * @return array{html: string, dynamic: bool, params: list<string>}
     */
    public function compose(array $page, array $query): array
    {
        $head   = '';
        $header = '';
        $main   = '';
        $footer = '';

        foreach ($this->site->meta as $tag) {
            $head .= '<meta name="' . esc($tag['name'], 'attr') . '" content="' . esc($tag['content'], 'attr') . '">';
        }

        foreach ($this->pages->assets() as $asset) {
            $tag = $asset['type'] === 'style'
                ? "<link rel='stylesheet' href='" . esc($asset['url'], 'attr') . "'>"
                : "<script type='text/javascript' src='" . esc($asset['url'], 'attr') . "'></script>";

            match ($asset['placement']) {
                'head'  => $head .= $tag,
                'body'  => $footer .= $tag,
                default => $main .= $tag,
            };
        }

        $partBody = [];
        // In the order of their ids, which is the order their rules and the attributes of their bodies apply in.
        $parts = array_filter($this->pages->partsOf($page['fields'], $this->site));
        uasort($parts, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        foreach ($parts as $slot => $part) {
            $split = $this->split($this->html5()->loadHTML((string) ($part['fields'][Pages::HTML] ?? '')));
            $head .= '<style>' . ($part['fields'][Pages::CSS] ?? '') . '</style>' . $split['head'];
            if ($slot === 'header') {
                $header .= $split['body'];
            } else {
                $footer .= $split['body'];
            }
            $partBody = $this->mergeAttributes($partBody, $split['attributes']);
        }

        $fields = $page['fields'];
        $params = [];
        $head .= '<title>' . esc($this->site->title((string) ($fields[Pages::TITLE] ?? ''))) . '</title>';

        $dom     = $this->html5()->loadHTML((string) ($fields[Pages::HTML] ?? ''));
        $dynamic = $this->fillMeta($dom, $query, $params);
        $split   = $this->split($dom);
        $head   .= $split['head'];
        $main   .= $split['body'];

        $pageBody    = $split['attributes'];
        $pageCss     = '<style>' . ($fields[Pages::CSS] ?? '') . '</style>';
        $description = trim((string) ($fields[Pages::DESCRIPTION] ?? ''));

        // The page comes after the head code and every part, so its rules win over theirs whatever the order of the ids.
        $head .= $this->site->headCode . $pageCss;

        $attributes = '';
        foreach ($this->mergeAttributes($partBody, $pageBody, true) as $name => $value) {
            $attributes .= ' ' . $name . '="' . esc($value, 'attr') . '"';
        }

        $language = $this->site->language === '' ? '' : ' lang="' . esc($this->site->language, 'attr') . '"';

        $document = "<html$language>

<head>
    <meta charset=\"UTF-8\">
    <meta name=\"viewport\" content=\"initial-scale=1, width=device-width\" />
    $head
</head>

<body$attributes>
    $header
    $main
    $footer
</body>

</html>";

        return ['html' => $this->arrange($document, $description !== '' ? $description : $this->site->description), 'dynamic' => $dynamic, 'params' => array_values(array_unique($params))];
    }

    private function html5(): HTML5
    {
        return new HTML5(['disable_html_ns' => true, 'preserve_whitespace' => true]);
    }

    /**
     * Take what a stored page or part holds apart: what sits in its head, what sits in its body, and the attributes of its body.
     * The editor stores a whole document, and a document pasted inside the page would nest an html, a head and a body inside
     * the ones of the page. A fragment with no such tags is all body.
     *
     * @return array{head: string, body: string, attributes: array<string, string>}
     */
    private function split(DOMDocument $dom): array
    {
        $html5 = $this->html5();
        $head  = $dom->getElementsByTagName('head')->item(0);
        $body  = $dom->getElementsByTagName('body')->item(0);
        $out   = ['head' => '', 'body' => '', 'attributes' => []];

        if ($head === null && $body === null) {
            $root = $dom->documentElement;
            $list = $root !== null && strtolower($root->nodeName) === 'html' ? $root->childNodes : $dom->childNodes;
            foreach ($list as $node) {
                if ($node->nodeType !== XML_DOCUMENT_TYPE_NODE) {
                    $out['body'] .= $html5->saveHTML($node);
                }
            }

            return $out;
        }

        if ($head !== null) {
            $out['head'] = $html5->saveHTML($head->childNodes);
        }
        if ($body !== null) {
            $out['body'] = $html5->saveHTML($body->childNodes);
            foreach ($body->attributes as $attribute) {
                $out['attributes'][$attribute->name] = $attribute->value;
            }
        }

        return $out;
    }

    /**
     * Put the attributes of one body on those of another. A class is added to the ones there, and any other attribute is kept
     * from the first body unless the new one is allowed to replace it.
     *
     * @param array<string, string> $into
     * @param array<string, string> $from
     *
     * @return array<string, string>
     */
    private function mergeAttributes(array $into, array $from, bool $replace = false): array
    {
        foreach ($from as $name => $value) {
            if ($name === 'class' && isset($into['class'])) {
                $into['class'] = implode(' ', array_unique(array_filter(explode(' ', $into['class'] . ' ' . $value))));
            } elseif ($replace || ! isset($into[$name])) {
                $into[$name] = $value;
            }
        }

        return $into;
    }

    /**
     * Fill the meta tags that ask for the value of a field of some entry, and take their helper attributes away. A tag whose
     * value comes from the query string stays empty when the request has no such parameter.
     *
     * @param array<string, mixed> $query
     * @param list<string>        $params Gets the name of each query parameter that a tag reads.
     *
     * @return bool Whether the document had such a tag.
     */
    private function fillMeta(DOMDocument $dom, array $query, array &$params): bool
    {
        $had = false;
        foreach ($dom->getElementsByTagName('meta') as $meta) {
            foreach (self::DYNAMIC as $attribute) {
                if (! $meta->hasAttribute($attribute)) {
                    continue 2;
                }
            }

            $had   = true;
            $model = (int) $meta->getAttribute('data-hyper-query-model-id');
            $field = $meta->getAttribute('data-hyper-query-find-field');
            $value = $meta->getAttribute('data-hyper-query-find-value');
            $take  = $meta->getAttribute('data-hyper-query-return-field');
            if ($value === '{uri-query-param}') {
                $params[] = $field;
                $value = isset($query[$field]) && is_scalar($query[$field]) ? (string) $query[$field] : '';
            }

            $found = $value === '' || $model < 1 ? null : $this->pages->lookup($model, $field, $value, $take);
            if ($found !== null) {
                $meta->setAttribute('content', $found);
            }
            foreach (self::DYNAMIC as $attribute) {
                $meta->removeAttribute($attribute);
            }
        }

        return $had;
    }

    /**
     * Put every meta tag in the head and every script that is not in the head at the end of the body, whatever the editor
     * left in the page. The description is added when the HTML of nothing on the page gave it one.
     */
    private function arrange(string $document, string $description): string
    {
        $html5 = $this->html5();
        $dom   = $html5->loadHTML($document);

        $head = $dom->getElementsByTagName('head')->item(0);
        $body = $dom->getElementsByTagName('body')->item(0);

        if (! $head) {
            $head = $dom->createElement('head');
            $root = $dom->getElementsByTagName('html')->item(0) ?: $dom->appendChild($dom->createElement('html'));
            $root->insertBefore($head, $body ?? null);
        }
        if (! $body) {
            $body = $dom->createElement('body');
            $dom->documentElement->appendChild($body);
        }

        $xpath = new DOMXPath($dom);
        $nodes = [];
        foreach ($xpath->query('//meta') as $node) {
            $nodes[] = [$node, true, false];
        }
        foreach ($xpath->query('//script') as $node) {
            $nodes[] = [$node, false, $node->parentNode->nodeName === 'head'];
        }

        foreach ($nodes as [$node, $isMeta, $inHead]) {
            if ($isMeta) {
                if ($node->parentNode !== $head) {
                    $node->parentNode->removeChild($node);
                    $head->appendChild($node);
                }
            } elseif (! $inHead && $node->parentNode !== $body) {
                $node->parentNode->removeChild($node);
                $body->appendChild($node);
            }
        }

        if ($description !== '' && ! $this->describes($head)) {
            $meta = $dom->createElement('meta');
            $meta->setAttribute('name', 'description');
            $meta->setAttribute('content', $description);
            $head->appendChild($meta);
        }

        return $html5->saveHTML($dom);
    }

    private function describes(DOMElement $head): bool
    {
        foreach ($head->getElementsByTagName('meta') as $meta) {
            if (strcasecmp($meta->getAttribute('name'), 'description') === 0) {
                return true;
            }
        }

        return false;
    }
}

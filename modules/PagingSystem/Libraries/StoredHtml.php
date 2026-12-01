<?php

namespace PagingSystem\Libraries;

use DOMDocument;
use Masterminds\HTML5;

/**
 * The HTML that a page or a part stores, which is a whole document when the editor saved it and a fragment otherwise.
 */
final class StoredHtml
{
    public static function html5(): HTML5
    {
        return new HTML5(['disable_html_ns' => true, 'preserve_whitespace' => true]);
    }

    public static function parse(string $html): DOMDocument
    {
        return self::html5()->loadHTML($html);
    }

    /**
     * Take what is stored apart: what sits in its head, what sits in its body, and the attributes of its body. A document
     * pasted inside a page would nest an html, a head and a body inside the ones of the page. A fragment with no such tags
     * is all body.
     *
     * @return array{head: string, body: string, attributes: array<string, string>}
     */
    public static function split(DOMDocument $dom): array
    {
        $html5 = self::html5();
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
    public static function mergeAttributes(array $into, array $from, bool $replace = false): array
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
     * The attributes of a body as they are written in its tag, with a space in front of each.
     *
     * @param array<string, string> $attributes
     */
    public static function tagAttributes(array $attributes): string
    {
        $text = '';
        foreach ($attributes as $name => $value) {
            $text .= ' ' . $name . '="' . esc($value, 'attr') . '"';
        }

        return $text;
    }
}

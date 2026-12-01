<?php

namespace App\Data;

/**
 * The handle of a model, a short readable name such as `articles` that stands for its numeric id wherever a person or
 * a program has to type it. The id keeps working, and a handle is optional until the model is saved once.
 */
final class ModelHandle
{
    public const PATTERN = '/^[a-z][a-z0-9_-]{0,63}$/';

    private const MAX = 64;

    public static function isValid(string $handle): bool
    {
        return preg_match(self::PATTERN, $handle) === 1;
    }

    /**
     * A handle made from the name of a model, such as `product-list` for "Product list". A name with no letter at the
     * start of its ASCII form gets the word `model` in front, since a handle starts with a letter.
     */
    public static function fromName(string $name): string
    {
        $text = trim($name);
        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            $text  = is_string($ascii) && $ascii !== '' ? $ascii : $text;
        }

        $handle = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');
        if ($handle === '' || ! ctype_alpha($handle[0])) {
            $handle = 'model' . ($handle === '' ? '' : '-' . $handle);
        }

        return rtrim(substr($handle, 0, self::MAX), '-_');
    }

    /**
     * The handle, or the handle with a number after it when another model already has it.
     *
     * @param list<string> $taken The handles in use.
     */
    public static function unique(string $handle, array $taken): string
    {
        $taken = array_flip($taken);
        if (! isset($taken[$handle])) {
            return $handle;
        }

        for ($n = 2;; $n++) {
            $suffix    = '-' . $n;
            $candidate = rtrim(substr($handle, 0, self::MAX - strlen($suffix)), '-_') . $suffix;
            if (! isset($taken[$candidate])) {
                return $candidate;
            }
        }
    }
}

<?php

namespace App\Libraries;

use CodeIgniter\Config\DotEnv;
use Config\Paths;
use Error;
use Exception;
use ReflectionProperty;
use Throwable;

/**
 * Keeps the values of the site's settings out of what a browser or an API client is told about an error.
 *
 * A message can name them on its own. A refused database login names the user, and a missing table names the database.
 * The settings are the lines of `.env`, the environment variables named like them, and the database, mail and encryption
 * values of the config. A value shorter than four characters is left, since hiding it would break up ordinary words.
 */
class SettingValues
{
    private const HIDDEN = '[hidden]';

    public static function hide(string $text): string
    {
        return str_replace(self::values(), self::HIDDEN, $text);
    }

    /**
     * Hides the values in the message of an exception and of each one behind it.
     */
    public static function hideIn(Throwable $exception): void
    {
        do {
            $message = new ReflectionProperty($exception instanceof Error ? Error::class : Exception::class, 'message');
            $message->setValue($exception, self::hide($exception->getMessage()));
        } while ($exception = $exception->getPrevious());
    }

    /**
     * @return list<string> the longest first, so that a value holding another one is hidden whole
     */
    private static function values(): array
    {
        $file = (new DotEnv((new Paths())->envDirectory))->parse() ?? [];
        $environment = array_filter(
            getenv(),
            static fn (string $name): bool => preg_match('/^(app|database|email|encryption|hyper|voltic|star|stardust|filemanager)[._]/i', $name) === 1,
            ARRAY_FILTER_USE_KEY,
        );

        $settings = $file + $environment;
        unset($settings['CI_ENVIRONMENT']);
        // A driver, table or column name is no secret, and `users` or `username` would be hidden in ordinary sentences.
        $settings = array_filter($settings, static fn (string $name): bool => preg_match('/(DBDriver|Table|Column)$/', $name) !== 1, ARRAY_FILTER_USE_KEY);

        $database = config('Database')->default;
        $email    = config('Email');
        $values   = [
            ...array_values($settings),
            $database['hostname'] ?? '',
            $database['username'] ?? '',
            $database['password'] ?? '',
            $database['database'] ?? '',
            $email->SMTPHost,
            $email->SMTPUser,
            $email->SMTPPass,
            config('Encryption')->key,
        ];

        $values = array_unique(array_filter(
            array_map('strval', $values),
            static fn (string $value): bool => strlen($value) >= 4 && ! in_array(strtolower($value), ['true', 'false'], true),
        ));
        usort($values, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $values;
    }
}

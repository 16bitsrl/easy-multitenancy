<?php

namespace Bit16\EasyMultitenancy\Console;

/**
 * An Artisan command line given as one string ("scout:flush "App\Models\Song""),
 * read as a shell reads it: what tenant:run receives is typed in a shell, or
 * written by Laravel's scheduler with escapeshellarg().
 */
class CommandLine
{
    /**
     * Split a command line into its words. Single quotes keep everything as
     * written; inside double quotes a backslash escapes only a double quote, a
     * backslash, "$" and "`", as in a POSIX shell; outside quotes it escapes a
     * space, a quote or a backslash, and is kept before anything else, so
     * App\Models\Song stays as written.
     *
     * @return array<int, string>
     */
    public static function split(string $line): array
    {
        $words = [];
        $word = null;
        $length = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];

            if (ctype_space($char)) {
                if ($word !== null) {
                    $words[] = $word;
                    $word = null;
                }

                continue;
            }

            $word ??= '';

            if ($char === "'") {
                $end = strpos($line, "'", $i + 1);
                $end = $end === false ? $length : $end;
                $word .= substr($line, $i + 1, $end - $i - 1);
                $i = $end;
            } elseif ($char === '"') {
                for ($i++; $i < $length && $line[$i] !== '"'; $i++) {
                    if ($line[$i] === '\\' && $i + 1 < $length && in_array($line[$i + 1], ['"', '\\', '$', '`'], true)) {
                        $i++;
                    }

                    $word .= $line[$i];
                }
            } elseif ($char === '\\' && $i + 1 < $length && (ctype_space($line[$i + 1]) || in_array($line[$i + 1], ['"', "'", '\\'], true))) {
                $word .= $line[++$i];
            } else {
                $word .= $char;
            }
        }

        if ($word !== null) {
            $words[] = $word;
        }

        return $words;
    }

    /**
     * Write words back as a line that Symfony's StringInput (used by
     * Artisan::call() for a string) reads as the same words.
     *
     * @param  array<int, string>  $words
     */
    public static function forArtisan(array $words): string
    {
        return implode(' ', array_map(
            fn (string $word) => '"'.addcslashes($word, '"\\').'"',
            $words,
        ));
    }
}

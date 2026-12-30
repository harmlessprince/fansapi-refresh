<?php

namespace App\Upstream;

use InvalidArgumentException;

// Reads the headers out of a command copied with "Copy as cURL (bash)" in the browser's DevTools.
final class CurlHeaders
{
    // headers a copied request has but we must not send: curl and Guzzle set these themselves, and a copied
    // accept-encoding could ask for compression the PHP client cannot unpack
    private const SKIPPED = ['accept-encoding', 'host', 'content-length', 'connection'];

    // returns ['url' => ..., 'headers' => [name => value]], with header names in lower case
    public static function parse(string $curl): array
    {
        $tokens = self::tokens($curl);
        $url = null;
        $headers = [];

        for ($i = 0; $i < count($tokens); $i++) {
            $token = $tokens[$i];

            if (in_array($token, ['-H', '--header'], true) && isset($tokens[$i + 1])) {
                [$name, $value] = array_pad(explode(':', $tokens[++$i], 2), 2, '');
                $name = strtolower(trim($name));

                if ($name !== '' && ! in_array($name, self::SKIPPED, true) && ! str_starts_with($name, ':')) {
                    $headers[$name] = trim($value);
                }
            } elseif (in_array($token, ['-b', '--cookie'], true) && isset($tokens[$i + 1])) {
                $headers['cookie'] = trim($tokens[++$i]);
            } elseif (preg_match('#^https?://#', $token)) {
                $url = $token;
            }
        }

        if ($url === null) {
            throw new InvalidArgumentException('No URL found. Paste the whole command from "Copy as cURL (bash)".');
        }

        return ['url' => $url, 'headers' => $headers];
    }

    // splits a shell command into words: handles 'single', "double" and $'ansi' quotes and line continuations
    private static function tokens(string $command): array
    {
        $command = str_replace("\\\n", ' ', str_replace("\r\n", "\n", $command));
        $tokens = [];
        $word = '';
        $inWord = false;
        $length = strlen($command);

        for ($i = 0; $i < $length; $i++) {
            $char = $command[$i];

            if ($char === "'" || ($char === '$' && ($command[$i + 1] ?? '') === "'")) {
                $ansi = $char === '$';
                $i += $ansi ? 2 : 1;
                $inWord = true;

                while ($i < $length && $command[$i] !== "'") {
                    if ($ansi && $command[$i] === '\\' && $i + 1 < $length) {
                        $next = $command[++$i];
                        $word .= match ($next) {
                            'n' => "\n", 't' => "\t", 'r' => "\r", default => $next,   // \' and \\ and the rest
                        };
                    } else {
                        $word .= $command[$i];
                    }
                    $i++;
                }
            } elseif ($char === '"') {
                $i++;
                $inWord = true;

                while ($i < $length && $command[$i] !== '"') {
                    if ($command[$i] === '\\' && $i + 1 < $length) {
                        $i++;
                    }
                    $word .= $command[$i];
                    $i++;
                }
            } elseif (ctype_space($char)) {
                if ($inWord) {
                    $tokens[] = $word;
                    $word = '';
                    $inWord = false;
                }
            } elseif ($char === '\\' && $i + 1 < $length) {
                $word .= $command[++$i];
                $inWord = true;
            } else {
                $word .= $char;
                $inWord = true;
            }
        }

        if ($inWord) {
            $tokens[] = $word;
        }

        return $tokens;
    }
}

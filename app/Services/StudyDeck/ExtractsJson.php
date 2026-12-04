<?php

namespace App\Services\StudyDeck;

use RuntimeException;

/** Model replies are JSON wrapped in prose or code fences often enough to need one tolerant reader. */
trait ExtractsJson
{
    /** @return array<string,mixed> */
    protected function extractJson(string $reply): array
    {
        $text = trim($reply);
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text);

        $decoded = json_decode((string) $text, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        throw new RuntimeException('The model reply was not valid JSON: ' . mb_substr($text, 0, 200));
    }

    /**
     * extractJson(), and when the reply was cut off part-way (the usual malformed answer) the objects and array items it did finish are kept
     * by closing what is still open locally, instead of paying for another model call. Opt-in: a caller that must not accept a partial
     * document keeps using extractJson(), whose behaviour is unchanged.
     *
     * @return array<string,mixed>
     */
    protected function extractJsonSalvaging(string $reply): array
    {
        try {
            return $this->extractJson($reply);
        } catch (RuntimeException $e) {
            $text = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($reply)));
            $start = strpos($text, '{');
            $closed = $start === false ? null : self::closeCutOffJson(substr($text, $start));
            $decoded = $closed === null ? null : json_decode($closed, true);
            if (is_array($decoded)) {
                return $decoded;
            }

            throw $e;
        }
    }

    /**
     * Cuts the text back to its last finished object or array and closes whatever encloses it. A half-written string or value after that
     * point is dropped, never completed. Null when no object or array was finished.
     */
    private static function closeCutOffJson(string $text): ?string
    {
        $stack = [];
        $inString = false;
        $escaped = false;
        $cut = null;
        $closers = [];
        $length = strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($c === '\\') {
                    $escaped = true;
                } elseif ($c === '"') {
                    $inString = false;
                }

                continue;
            }
            if ($c === '"') {
                $inString = true;
            } elseif ($c === '{') {
                $stack[] = '}';
            } elseif ($c === '[') {
                $stack[] = ']';
            } elseif ($c === '}' || $c === ']') {
                array_pop($stack);
                // Only a point inside an enclosing container is worth cutting back to; the outermost close means the document was complete.
                if ($stack !== []) {
                    $cut = $i + 1;
                    $closers = $stack;
                }
            }
        }

        if ($cut === null) {
            return null;
        }

        return rtrim(substr($text, 0, $cut), " \n\r\t,") . implode('', array_reverse($closers));
    }
}

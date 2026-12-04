<?php

namespace App\Services\VideoGeneration;

final class ByteRange
{
    /** @return array{start:int,end:int}|false|null */
    public static function parse(?string $header, int $size): array|false|null
    {
        if ($header === null) {
            return null;
        }
        if ($size <= 0 || preg_match('/^bytes=(\d*)-(\d*)$/D', trim($header), $matches) !== 1 || ($matches[1] === '' && $matches[2] === '')) {
            return false;
        }

        if ($matches[1] === '') {
            $suffixLength = (int) $matches[2];
            if ($suffixLength <= 0) {
                return false;
            }
            $start = max(0, $size - $suffixLength);
            $end = $size - 1;
        } else {
            $start = (int) $matches[1];
            $end = $matches[2] === '' ? $size - 1 : min((int) $matches[2], $size - 1);
            if ($start >= $size || $end < $start) {
                return false;
            }
        }

        return ['start' => $start, 'end' => $end];
    }
}

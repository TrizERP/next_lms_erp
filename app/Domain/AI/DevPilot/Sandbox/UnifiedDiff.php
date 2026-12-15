<?php

namespace App\Domain\AI\DevPilot\Sandbox;

/**
 * A small unified diff, so an approver sees exactly what a file change would do to the file as it is now, not just the new content.
 * Line-based longest-common-subsequence; inputs are capped so a huge file cannot make this expensive.
 */
final class UnifiedDiff
{
    private const MAX_LINES = 1500;

    public static function make(string $path, ?string $old, string $new): string
    {
        $a = $old === null ? [] : preg_split('/\R/', $old);
        $b = preg_split('/\R/', $new);
        $header = ($old === null ? "--- /dev/null\n" : "--- a/{$path}\n") . "+++ b/{$path}\n";

        if (count($a) > self::MAX_LINES || count($b) > self::MAX_LINES) {
            return $header . "@@ file too large to diff line by line (" . count($a) . ' -> ' . count($b) . " lines) @@\n";
        }

        $n = count($a);
        $m = count($b);
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        $lines = [];
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $lines[] = ' ' . $a[$i];
                $i++;
                $j++;
            } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $lines[] = '-' . $a[$i++];
            } else {
                $lines[] = '+' . $b[$j++];
            }
        }
        while ($i < $n) {
            $lines[] = '-' . $a[$i++];
        }
        while ($j < $m) {
            $lines[] = '+' . $b[$j++];
        }

        if (! array_filter($lines, static fn (string $l) => $l[0] !== ' ')) {
            return $header . "@@ no change @@\n";
        }

        return $header . implode("\n", $lines) . "\n";
    }
}

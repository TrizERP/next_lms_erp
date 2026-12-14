<?php

namespace App\Services\VideoGeneration;

/**
 * Exact arithmetic for the numbers a video states: integers, decimals, fractions, negatives, percentages, brackets, powers and multi-step
 * calculations, all as exact fractions (so 1/3 + 1/6 is 1/2, not 0.4999). No model is involved: this is what decides "is the arithmetic right".
 *
 * It only ever says a calculation is wrong when BOTH sides were read completely; anything it cannot read (a variable, a word, a stray symbol)
 * is skipped instead of guessed, so it cannot reject a correct script because of its own parsing limits.
 */
final class MathExpression
{
    private const LIMIT = 1.0e12;

    /** @var list<string> */
    private array $tok = [];
    private int $pos = 0;

    /** @return array{0:int,1:int}|null numerator and denominator in lowest terms, null when the text is not a complete number expression */
    public static function evaluate(string $text): ?array
    {
        $p = new self();
        $text = self::dividedBy($text);
        $text = str_replace(['−', '–', '—', '÷', '×', '✕', '⋅', '·', '∗', ' '], ['-', '-', '-', '/', '*', '*', '*', '*', '*', ''], trim($text));
        $text = (string) preg_replace('/(?<=\d),(?=\d{3}\b)/', '', $text);
        $text = (string) preg_replace('/(?<=[\d)])x(?=[\d(])/i', '*', $text);
        if ($text === '' || !preg_match_all('/\d+(?:\.\d+)?|[-+*\/()%^]|./u', $text, $m)) {
            return null;
        }
        $p->tok = $m[0];
        try {
            $v = $p->sum();
            if ($p->pos !== count($p->tok)) {
                return null;
            }

            return $v;
        } catch (\RuntimeException) {
            return null;
        }
    }

    public static function same(array $a, array $b): bool
    {
        return $a[0] === $b[0] && $a[1] === $b[1];
    }

    public static function format(array $f): string
    {
        return $f[1] === 1 ? (string) $f[0] : $f[0] . '/' . $f[1];
    }

    /**
     * Every "lhs = rhs" the text states where both sides are complete number expressions, with whether it holds.
     *
     * @return list<array{raw:string,ok:bool,lhs:string,rhs:string}>
     */
    public static function equations(string $text): array
    {
        $text = self::dividedBy($text);
        $text = str_replace(['−', '–', '÷', '×', '✕', '⋅', '·'], ['-', '-', '/', '*', '*', '*', '*'], $text);
        $text = (string) preg_replace('/(?<=\d),(?=\d{3}\b)/', '', $text);
        $out = [];
        // A maximal run of calculation characters that contains an "=" and starts and ends on a digit, bracket or percent sign.
        preg_match_all('/(?<![\w.])[(\-]*\d[\d\s.+\-*\/()%^=xX]*[\d)%](?![\w]|\.\d)/u', $text, $runs, PREG_OFFSET_CAPTURE);
        foreach ($runs[0] as [$run, $at]) {
            // "25% of 80 = 20": a run that continues a sentence ("of", "times", "plus"...) is not a complete statement, so it is not judged.
            $before = rtrim(substr($text, max(0, $at - 14), min($at, 14)));
            if (preg_match('/\b(of|times|plus|minus|divided|by|into|over|from|than|less|more|and)$/iu', $before)) {
                continue;
            }
            // "x + 2 = 13": a run that continues an expression with a variable or an operator in front of it is half of a bigger statement.
            // A radical sign in front ("√25 = 5") makes the run the inside of a root, which this evaluator cannot read: skipped, never misjudged as "25 = 5".
            if (preg_match('/(?<![A-Za-z])[A-Za-z]$|[+\-*\/^(=√∛∜]$/u', $before)) {
                continue;
            }
            if (substr_count($run, '=') < 1 || str_contains($run, '==')) {
                continue;
            }
            $sides = array_map('trim', explode('=', $run));
            for ($i = 0; $i + 1 < count($sides); $i++) {
                $l = self::evaluate($sides[$i]);
                $r = self::evaluate($sides[$i + 1]);
                if ($l === null || $r === null) {
                    continue;
                }
                $out[] = ['raw' => $sides[$i] . ' = ' . $sides[$i + 1], 'ok' => self::same($l, $r), 'lhs' => self::format($l), 'rhs' => self::format($r)];
            }
        }

        return $out;
    }

    /** "a/b ÷ c/d" divides by the whole fraction c/d (not by c and then d), the way it is written and read. */
    private static function dividedBy(string $text): string
    {
        return (string) preg_replace('/÷\s*(-?\d+(?:\.\d+)?(?:\s*\/\s*\d+(?:\.\d+)?)?)/u', '/($1)', $text);
    }

    /** @return array{0:int,1:int} */
    private function sum(): array
    {
        $v = $this->product();
        while (($t = $this->tok[$this->pos] ?? null) === '+' || $t === '-') {
            $this->pos++;
            $r = $this->product();
            $v = $t === '+' ? self::add($v, $r) : self::add($v, [-$r[0], $r[1]]);
        }

        return $v;
    }

    private function product(): array
    {
        $v = $this->unary();
        while (($t = $this->tok[$this->pos] ?? null) === '*' || $t === '/') {
            $this->pos++;
            $r = $this->unary();
            if ($t === '/') {
                if ($r[0] === 0) {
                    throw new \RuntimeException('division by zero');
                }
                $r = [$r[1] * ($r[0] < 0 ? -1 : 1), abs($r[0])];
            }
            $v = self::norm($v[0] * $r[0], $v[1] * $r[1]);
        }

        return $v;
    }

    private function unary(): array
    {
        $t = $this->tok[$this->pos] ?? null;
        if ($t === '-' || $t === '+') {
            $this->pos++;
            $v = $this->unary();

            return $t === '-' ? [-$v[0], $v[1]] : $v;
        }

        return $this->power();
    }

    private function power(): array
    {
        $b = $this->atom();
        if (($this->tok[$this->pos] ?? null) === '^') {
            $this->pos++;
            $neg = ($this->tok[$this->pos] ?? null) === '-';
            if ($neg) {
                $this->pos++;
            }
            $e = $this->atom();
            if ($e[1] !== 1 || $e[0] < 0 || $e[0] > 12) {
                throw new \RuntimeException('exponent');
            }
            $n = 1;
            $d = 1;
            for ($i = 0; $i < $e[0]; $i++) {
                $n *= $b[0];
                $d *= $b[1];
                if (abs($n) > self::LIMIT || $d > self::LIMIT) {
                    throw new \RuntimeException('too large');
                }
            }
            if ($neg) {
                if ($n === 0) {
                    throw new \RuntimeException('division by zero');
                }
                [$n, $d] = [$d * ($n < 0 ? -1 : 1), abs($n)];
            }
            $b = [$n, $d];
            $b = self::norm($b[0], $b[1]);
        }

        return $b;
    }

    private function atom(): array
    {
        $t = $this->tok[$this->pos] ?? null;
        if ($t === null) {
            throw new \RuntimeException('end');
        }
        if ($t === '(') {
            $this->pos++;
            $v = $this->sum();
            if (($this->tok[$this->pos] ?? null) !== ')') {
                throw new \RuntimeException('bracket');
            }
            $this->pos++;

            return $this->percent($v);
        }
        if (!preg_match('/^\d+(?:\.\d+)?$/', $t)) {
            throw new \RuntimeException('token');
        }
        $this->pos++;
        $dot = strpos($t, '.');
        $v = $dot === false ? [(int) $t, 1] : self::norm((int) str_replace('.', '', $t), 10 ** (strlen($t) - $dot - 1));

        return $this->percent($v);
    }

    private function percent(array $v): array
    {
        if (($this->tok[$this->pos] ?? null) === '%') {
            $this->pos++;

            return self::norm($v[0], $v[1] * 100);
        }

        return $v;
    }

    private static function add(array $a, array $b): array
    {
        return self::norm($a[0] * $b[1] + $b[0] * $a[1], $a[1] * $b[1]);
    }

    private static function norm(int|float $n, int|float $d): array
    {
        if (is_float($n) || is_float($d) || abs($n) > self::LIMIT || abs($d) > self::LIMIT) {
            throw new \RuntimeException('too large');
        }
        $n = (int) $n;
        $d = (int) $d;
        if ($d === 0) {
            throw new \RuntimeException('division by zero');
        }
        if ($d < 0) {
            $n = -$n;
            $d = -$d;
        }
        $g = self::gcd(abs($n), $d);

        return [intdiv($n, $g ?: 1), intdiv($d, $g ?: 1)];
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }
}

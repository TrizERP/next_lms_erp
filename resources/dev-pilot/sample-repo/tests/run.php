<?php

// A dependency-free test runner: prints one line per check and exits non-zero if any check fails.
require __DIR__ . '/../src/Calculator.php';

$calc = new Calculator();
$failures = 0;

function check(string $name, callable $fn): void
{
    global $failures;
    try {
        $ok = $fn();
    } catch (Throwable $e) {
        $ok = false;
        echo "  error: " . $e->getMessage() . "\n";
    }
    echo ($ok ? 'PASS' : 'FAIL') . " $name\n";
    if (! $ok) {
        $failures++;
    }
}

check('add', fn () => $calc->add(2, 3) === 5);
check('subtract', fn () => $calc->subtract(5, 3) === 2);

if (method_exists($calc, 'multiply')) {
    check('multiply', fn () => $calc->multiply(4, 3) === 12);
} else {
    check('multiply exists', fn () => false);
}

if (method_exists($calc, 'divide')) {
    check('divide', fn () => $calc->divide(8, 2) === 4);
    check('divide by zero throws', function () use ($calc) {
        try {
            $calc->divide(1, 0);
        } catch (InvalidArgumentException) {
            return true;
        }

        return false;
    });
} else {
    check('divide exists', fn () => false);
}

echo $failures === 0 ? "ALL PASSED\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);

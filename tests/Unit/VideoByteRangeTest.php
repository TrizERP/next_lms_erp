<?php

namespace Tests\Unit;

use App\Services\VideoGeneration\ByteRange;
use PHPUnit\Framework\TestCase;

class VideoByteRangeTest extends TestCase
{
    public function test_it_parses_and_clamps_a_byte_range(): void
    {
        self::assertSame(['start' => 10, 'end' => 99], ByteRange::parse('bytes=10-150', 100));
        self::assertSame(['start' => 90, 'end' => 99], ByteRange::parse('bytes=-10', 100));
        self::assertSame(['start' => 10, 'end' => 99], ByteRange::parse('bytes=10-', 100));
    }

    public function test_it_rejects_unsatisfiable_or_malformed_ranges(): void
    {
        self::assertFalse(ByteRange::parse('bytes=100-', 100));
        self::assertFalse(ByteRange::parse('bytes=4-2', 100));
        self::assertFalse(ByteRange::parse('bytes=1-2,4-5', 100));
        self::assertFalse(ByteRange::parse('bytes=-0', 100));
    }
}

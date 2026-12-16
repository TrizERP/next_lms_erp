<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\Textbook\TextbookPatterns as P;
use PHPUnit\Framework\TestCase;

/**
 * Found on a real NCERT book: trim() with a dash in the character list stripped the bytes of neighbouring multibyte
 * characters ("100₁₀₂" lost its last byte) and the structure could not be saved as JSON.
 */
class TextbookPatternsTrimTest extends TestCase
{
    public function test_trim_set_keeps_multibyte_characters_intact(): void
    {
        foreach (['Compound X₀', '₹ 500', 'Rule 10₂', 'Zn²⁺ — ions', 'ℓ'] as $s) {
            $out = P::trimSet(" \t:.-–—" . $s . " –—:", " \t:.-–—");
            $this->assertTrue(mb_check_encoding($out, 'UTF-8'), $s);
        }
        $this->assertSame('X₀', P::trimSet('– X₀ —', " \t:.-–—"));
        $this->assertSame('₹ 500', P::trimSet('₹ 500', " \t:.-–—"));
    }

    public function test_byte_wise_trim_really_corrupts_these_strings(): void
    {
        $this->assertFalse(mb_check_encoding(trim('X₀', " \t:.-–—"), 'UTF-8'));
    }
}

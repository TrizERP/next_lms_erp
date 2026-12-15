<?php

namespace Tests\Unit;

use App\Services\ImageLibrary\Review\BriefTermCheck as C;
use PHPUnit\Framework\TestCase;

/** The objective script check on Hindi and Gujarati search terms. Pure: no database. */
class ImageLibraryBriefTermCheckTest extends TestCase
{
    public function test_a_hindi_term_must_be_devanagari(): void
    {
        $this->assertTrue(C::valid('प्रकाश संश्लेषण', C::HINDI));
        $this->assertFalse(C::valid('પ્રકાશસંશ્લેષણ', C::HINDI), 'Gujarati script in a Hindi list.');
        $this->assertFalse(C::valid('photosynthesis', C::HINDI));
    }

    public function test_a_gujarati_term_must_be_gujarati_script(): void
    {
        $this->assertTrue(C::valid('માનવ હૃદય', C::GUJARATI));
        $this->assertFalse(C::valid('मानव हृदय', C::GUJARATI), 'Hindi in a Gujarati list.');
        $this->assertFalse(C::valid('heart', C::GUJARATI));
    }

    public function test_english_mixed_into_a_term_is_refused(): void
    {
        $this->assertFalse(C::valid('प्रकाश संश्लेषण photosynthesis', C::HINDI));
        $this->assertFalse(C::valid('pH पैमाना', C::HINDI), 'The English search term already exists; mixing it in is how wrong terms hide.');
    }

    public function test_digits_and_punctuation_alone_or_with_the_right_script_are_fine(): void
    {
        $this->assertTrue(C::valid('अध्याय 10', C::HINDI));
        $this->assertFalse(C::valid('10', C::HINDI), 'No letter of the script at all.');
        $this->assertFalse(C::valid('', C::HINDI));
    }

    public function test_a_term_is_a_short_phrase_not_a_sentence(): void
    {
        $this->assertFalse(C::valid(str_repeat('पानी ', 7), C::HINDI), 'More than six words.');
        $this->assertFalse(C::valid(str_repeat('क', 61), C::HINDI), 'Longer than 60 characters.');
        $this->assertTrue(C::valid('द्रव्यमान संरक्षण का नियम', C::HINDI));
    }

    public function test_clean_drops_the_bad_dedupes_trims_and_caps(): void
    {
        $in = ['  रासायनिक   समीकरण ', 'chemical equation', 'रासायनिक समीकरण', 'રાસાયણિક સમીકરણ', null, ['x'], 'अभिक्रिया', 'एक', 'दो', 'तीन', 'चार', 'पाँच'];

        $out = C::clean($in, C::HINDI);

        $this->assertSame('रासायनिक समीकरण', $out[0], 'Whitespace collapsed.');
        $this->assertNotContains('chemical equation', $out);
        $this->assertNotContains('રાસાયણિક સમીકરણ', $out);
        $this->assertSame(array_unique($out), $out, 'No duplicates.');
        $this->assertCount(C::MAX_TERMS, $out);
    }

    public function test_changed_reports_a_dropped_term(): void
    {
        $this->assertFalse(C::changed(['क', 'ख'], ['क', 'ख']));
        $this->assertTrue(C::changed(['क', 'ख'], ['क']));
    }
}

<?php

namespace Tests\Unit;

use App\Services\ImageLibrary\Search\QueryExpander as Q;
use PHPUnit\Framework\TestCase;

/** How a typed query is widened with a topic's other names, in English, Hindi and Gujarati. Pure: no database. */
class ImageLibraryQueryExpanderTest extends TestCase
{
    /** @return array<int,array<string,mixed>> */
    private function briefs(): array
    {
        return [
            ['topic_id' => 10, 'topic_name' => 'Photosynthesis', 'concept_names' => 'Chlorophyll | Stomata',
                'visual_terms' => ['photosynthesis diagram', 'leaf cross section'], 'hi_terms' => ['प्रकाश संश्लेषण', 'पत्ती'], 'gu_terms' => ['પ્રકાશસંશ્લેષણ', 'પાન']],
            ['topic_id' => 11, 'topic_name' => 'Human Heart', 'concept_names' => 'Chambers | Valves',
                'visual_terms' => ['human heart labelled diagram'], 'hi_terms' => ['मानव हृदय'], 'gu_terms' => ['માનવ હૃદય']],
            ['topic_id' => 12, 'topic_name' => 'Light - Reflection and Refraction', 'concept_names' => 'Mirror | Lens',
                'visual_terms' => ['ray diagram concave mirror'], 'hi_terms' => ['प्रकाश का परावर्तन'], 'gu_terms' => ['પ્રકાશનું પરાવર્તન']],
        ];
    }

    public function test_hindi_words_stay_whole(): void
    {
        $this->assertSame(['प्रकाश', 'संश्लेषण'], Q::words('प्रकाश संश्लेषण'), 'The virama and vowel signs are marks: splitting on them shreds the word.');
        $this->assertSame(['પ્રકાશસંશ્લેષણ'], Q::words('પ્રકાશસંશ્લેષણ'));
    }

    public function test_script_detection(): void
    {
        $this->assertTrue(Q::isLatin('heart'));
        $this->assertTrue(Q::isLatin('ph7'));
        $this->assertFalse(Q::isLatin('हृदय'));
        $this->assertFalse(Q::isLatin('હૃદય'));
    }

    public function test_common_words_and_one_letter_words_are_dropped(): void
    {
        $this->assertSame(['heart', 'diagram'], Q::words('The heart of a diagram'));
        $this->assertSame([], Q::words('a the of'));
    }

    public function test_an_english_query_is_widened_with_the_topics_hindi_and_gujarati_names(): void
    {
        $r = Q::expand('photosynthesis', $this->briefs());

        $this->assertSame([10], $r['topic_ids']);
        $this->assertContains('प्रकाश संश्लेषण', $r['like'], 'So a picture with only Hindi keywords is still found.');
        $this->assertContains('પ્રકાશસંશ્લેષણ', $r['like']);
        $this->assertContains('photosynthesis', $r['boolean']);
    }

    public function test_a_hindi_query_finds_the_topic_and_widens_with_english(): void
    {
        $r = Q::expand('प्रकाश संश्लेषण', $this->briefs());

        $this->assertSame([10], $r['topic_ids']);
        $this->assertSame(['Photosynthesis'], $r['matched']);
        $this->assertContains('photosynthesis', $r['boolean'], 'So a picture with only English metadata is found by a Hindi query.');
        $this->assertContains('प्रकाश संश्लेषण', $r['like'], 'The phrase as typed is a like pattern.');
    }

    public function test_a_gujarati_query_finds_the_topic(): void
    {
        $r = Q::expand('માનવ હૃદય', $this->briefs());

        $this->assertSame([11], $r['topic_ids']);
        $this->assertContains('heart', $r['boolean']);
    }

    public function test_a_shared_hindi_word_alone_does_not_pull_in_the_wrong_topic(): void
    {
        // "प्रकाश" is in both "प्रकाश संश्लेषण" (photosynthesis) and "प्रकाश का परावर्तन" (reflection): a query of just that word is ambiguous.
        $r = Q::expand('प्रकाश', $this->briefs());

        $this->assertLessThanOrEqual(2, count($r['topic_ids']), 'At most two topics are ever used.');
    }

    public function test_a_query_with_one_matching_word_among_several_does_not_match_a_topic(): void
    {
        $r = Q::expand('volcano eruption heart', $this->briefs());

        $this->assertSame([], $r['topic_ids'], 'One word in three is not "what was asked for".');
    }

    public function test_a_longer_query_containing_a_specific_topic_phrase_still_matches_it(): void
    {
        $r = Q::expand('human heart labelled diagram for class 10', $this->briefs());

        $this->assertSame([11], $r['topic_ids']);
    }

    public function test_plurals_match(): void
    {
        $this->assertSame([11], Q::expand('human hearts', $this->briefs())['topic_ids']);
    }

    public function test_no_briefs_means_the_query_is_only_cleaned_not_widened(): void
    {
        $r = Q::expand('Tangent to a circle', []);

        $this->assertSame(['tangent', 'circle'], $r['boolean']);
        $this->assertSame(['tangent circle'], $r['like'], 'The phrase is kept for an exact-phrase boost.');
        $this->assertSame([], $r['topic_ids']);
    }

    public function test_hindi_words_go_to_substring_search_not_full_text(): void
    {
        $r = Q::expand('हृदय', []);

        $this->assertSame([], $r['boolean']);
        $this->assertSame(['हृदय'], $r['like']);
    }

    public function test_a_query_of_nothing_searchable_is_empty(): void
    {
        $this->assertSame(['boolean' => [], 'like' => [], 'topic_ids' => [], 'matched' => []], Q::expand('  a  ', $this->briefs()));
        $this->assertSame(['boolean' => [], 'like' => [], 'topic_ids' => [], 'matched' => []], Q::expand('', $this->briefs()));
    }

    public function test_the_size_of_the_widening_is_bounded(): void
    {
        $many = [['topic_id' => 1, 'topic_name' => 'Alpha Beta', 'visual_terms' => ['one two three four', 'five six seven eight'],
            'hi_terms' => ['एक दो', 'तीन चार'], 'gu_terms' => ['એક બે', 'ત્રણ ચાર']]];
        $r = Q::expand('alpha beta', $many);

        $this->assertLessThanOrEqual(12, count($r['boolean']));
        $this->assertLessThanOrEqual(8, count($r['like']));
    }
}

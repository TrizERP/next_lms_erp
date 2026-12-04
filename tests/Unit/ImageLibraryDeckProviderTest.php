<?php

namespace Tests\Unit;

use App\Services\ImageLibrary\Integration\LibraryImageSearch;
use App\Services\ImageLibrary\LicenseGate;
use App\Services\StudyDeck\ImagePlanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The Image Library as a deck picture source: how a library picture becomes an ImagePlanner candidate. Pure: no database, no app.
 * (Whether the library is switched on, and the search itself, need the framework and are not tested here.)
 */
class ImageLibraryDeckProviderTest extends TestCase
{
    /** @return array<string,mixed> a presented card as ImagePresenter produces it */
    private function card(array $override = []): array
    {
        return $override + [
            'id' => 42,
            'title' => 'Stomata 2.jpg',
            'alt_text' => 'Open stomata on the underside of a leaf, seen under a microscope',
            'teaches' => 'Gas exchange through stomata',
            'caption' => null,
            'width' => 1920,
            'height' => 1080,
            'status' => 'active',
            'accuracy_status' => 'teacher_verified',
            'license_label' => 'CC BY 4.0',
            'license_tier' => 'B',
            'allow_deck' => true,
            'attribution' => '"Stomata" by A. Creator, CC BY 4.0',
            'hd_url' => 'https://cdn.example/image_library/42/hd.webp',
            'url' => 'https://cdn.example/image_library/42/original.jpg',
            'curriculum' => [['topic' => 'Life Processes', 'chapter' => 'Life Processes']],
        ];
    }

    // ---- licence translation ----------------------------------------------------------------------------------------------

    #[DataProvider('translations')]
    public function test_library_labels_become_the_planners_spelling(string $label, string $tier, string $expected): void
    {
        $this->assertSame($expected, LibraryImageSearch::plannerLicence($label, $tier));
    }

    public static function translations(): array
    {
        return [
            'cc by 4' => ['CC BY 4.0', 'B', 'BY 4.0'],
            'cc by 2' => ['CC BY 2.0', 'B', 'BY 2.0'],
            'cc by-sa 3' => ['CC BY-SA 3.0', 'B-SA', 'BY-SA 3.0'],
            'cc by-sa 4' => ['CC BY-SA 4.0', 'B-SA', 'BY-SA 4.0'],
            'cc0' => ['CC0', 'A', 'CC0'],
            'cc0 1.0' => ['CC0 1.0', 'A', 'CC0'],
            'public domain' => ['Public domain', 'A', 'PDM'],
            'pdm' => ['PDM', 'A', 'PDM'],
            'lower case' => ['cc by 4.0', 'B', 'BY 4.0'],
            'no version' => ['CC BY', 'B', 'BY'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_label_that_is_not_cleanly_open_is_never_offered(?string $label): void
    {
        $this->assertNull(LibraryImageSearch::plannerLicence($label, 'UNKNOWN'));
    }

    public static function refusals(): array
    {
        return [
            'non-commercial' => ['CC BY-NC 4.0'],
            'non-commercial share-alike' => ['CC BY-NC-SA 3.0'],
            'no derivatives' => ['CC BY-ND 4.0'],
            'no derivatives, no commercial' => ['CC BY-NC-ND 2.0'],
            'gfdl' => ['GFDL'],
            'all rights reserved' => ['All rights reserved'],
            'stock site' => ['Pexels License'],
            'trailing words' => ['CC BY-SA 4.0 International'],
            'prefix only' => ['CC'],
            'empty' => [''],
            'null' => [null],
        ];
    }

    public function test_a_publisher_textbook_picture_carries_the_planners_textbook_label(): void
    {
        $this->assertSame(ImagePlanner::TEXTBOOK_LICENCE, LibraryImageSearch::plannerLicence('Publisher textbook (permitted for this project)', LicenseGate::TIER_PUBLISHER));
        $this->assertSame(ImagePlanner::TEXTBOOK_LICENCE, LibraryImageSearch::plannerLicence(null, LicenseGate::TIER_PUBLISHER));
    }

    /**
     * The contract that matters: what this class translates TO is accepted by the planner, and what it refuses the planner would
     * refuse too. If either vocabulary changes, this fails instead of every library picture being quietly "licence not accepted".
     */
    public function test_the_planner_accepts_exactly_what_is_translated(): void
    {
        $planner = (new ReflectionClass(ImagePlanner::class))->newInstanceWithoutConstructor();

        foreach (['CC BY 4.0', 'CC BY 2.0', 'CC BY-SA 3.0', 'CC BY-SA 4.0', 'CC0', 'Public domain'] as $label) {
            $translated = LibraryImageSearch::plannerLicence($label, 'B');
            $this->assertNotNull($translated, $label);
            $this->assertTrue($planner->licenceAccepted($translated), "The planner must accept '{$translated}' (from '{$label}').");
        }
        $this->assertTrue($planner->licenceAccepted((string) LibraryImageSearch::plannerLicence(null, LicenseGate::TIER_PUBLISHER)));

        foreach (['CC BY-NC 4.0', 'CC BY-ND 4.0', 'CC BY-NC-SA 3.0', 'GFDL', 'All rights reserved'] as $label) {
            $this->assertNull(LibraryImageSearch::plannerLicence($label, 'B'), $label);
            $this->assertFalse($planner->licenceAccepted($label), "The planner itself must also refuse '{$label}'.");
        }
    }

    // ---- the candidate ----------------------------------------------------------------------------------------------------

    public function test_a_library_picture_becomes_a_candidate_the_planner_can_judge(): void
    {
        $c = LibraryImageSearch::candidate($this->card());

        $this->assertSame('https://cdn.example/image_library/42/hd.webp', $c['url'], 'The 1920 px rendition, not the original.');
        $this->assertSame('BY 4.0', $c['license']);
        $this->assertSame('library', $c['provider']);
        $this->assertSame(42, $c['library_asset_id'], 'Lineage for takedown.');
        $this->assertSame('"Stomata" by A. Creator, CC BY 4.0', $c['attribution']);
        $this->assertSame(1920, $c['width']);
    }

    public function test_the_curated_description_is_what_the_planner_reads_not_the_file_name(): void
    {
        $c = LibraryImageSearch::candidate($this->card());

        $this->assertSame('Open stomata on the underside of a leaf, seen under a microscope', $c['title']);
        $this->assertContains('Gas exchange through stomata', $c['tags']);
        $this->assertContains('Life Processes', $c['tags']);
        $this->assertSame(array_values(array_unique($c['tags'])), $c['tags'], 'No duplicate tags.');
    }

    public function test_without_alt_text_the_title_is_used(): void
    {
        $c = LibraryImageSearch::candidate($this->card(['alt_text' => '  ']));

        $this->assertSame('Stomata 2.jpg', $c['title']);
    }

    public function test_the_original_is_used_when_there_is_no_hd_rendition(): void
    {
        $c = LibraryImageSearch::candidate($this->card(['hd_url' => null]));

        $this->assertSame('https://cdn.example/image_library/42/original.jpg', $c['url']);
    }

    public function test_a_blank_attribution_is_null_not_an_empty_credit(): void
    {
        $this->assertNull(LibraryImageSearch::candidate($this->card(['attribution' => '  ']))['attribution']);
        $this->assertNull(LibraryImageSearch::candidate($this->card(['attribution' => null]))['attribution']);
    }

    #[DataProvider('notOffered')]
    public function test_a_picture_that_must_not_reach_a_deck_is_not_offered(array $override): void
    {
        $this->assertNull(LibraryImageSearch::candidate($this->card($override)));
    }

    public static function notOffered(): array
    {
        return [
            'deck use not allowed' => [['allow_deck' => false]],
            'not listed (a candidate)' => [['status' => 'candidate']],
            'quarantined' => [['status' => 'quarantine']],
            'rejected' => [['status' => 'rejected']],
            'taken down' => [['status' => 'takedown']],
            'non-commercial licence' => [['license_label' => 'CC BY-NC 4.0']],
            'no licence' => [['license_label' => null, 'license_tier' => 'UNKNOWN']],
            'no url at all' => [['hd_url' => null, 'url' => null]],
            'blank url' => [['hd_url' => '', 'url' => '']],
        ];
    }

    // ---- the relevance floor ----------------------------------------------------------------------------------------------

    /** A candidate whose only description is $alt (no teaches line, no topics), so a test controls exactly what the rule can read. */
    private function described(string $alt): array
    {
        return LibraryImageSearch::candidate($this->card(['alt_text' => $alt, 'teaches' => null, 'caption' => null, 'curriculum' => []]));
    }

    public function test_a_picture_that_mentions_what_was_asked_for_is_offered(): void
    {
        $c = $this->described('Open stomata on the underside of a leaf, seen under a microscope');

        $this->assertTrue(LibraryImageSearch::covers('stomata', $c));
        $this->assertTrue(LibraryImageSearch::covers('stomata on a leaf', $c), 'Two real words (stomata, leaf): both appear.');
        $this->assertTrue(LibraryImageSearch::covers('leaf stomata microscope', $c));
    }

    public function test_sharing_one_word_is_the_weak_match_that_is_refused(): void
    {
        $c = $this->described('Open stomata on the underside of a leaf, seen under a microscope');

        // The case that exposed the problem: full-text search offered a picture for "photosynthesis in a leaf" because both say "leaf".
        $this->assertFalse(LibraryImageSearch::covers('photosynthesis in a leaf', $c), 'Two real words need both; one is not enough.');
        $this->assertFalse(LibraryImageSearch::covers('stomata opening and closing', $c), 'Three real words need two; one of three is not enough.');
        $this->assertFalse(LibraryImageSearch::covers('volcano eruption lava', $c));
    }

    public function test_the_share_required_grows_with_the_question(): void
    {
        $c = $this->described('alpha beta gamma delta');

        $this->assertTrue(LibraryImageSearch::covers('alpha', $c), '1 word: 1 needed');
        $this->assertFalse(LibraryImageSearch::covers('alpha zulu', $c), '2 words: 2 needed');
        $this->assertTrue(LibraryImageSearch::covers('alpha beta zulu', $c), '3 words: 2 needed');
        $this->assertFalse(LibraryImageSearch::covers('alpha zulu yankee', $c), '3 words: 1 is not 2');
        $this->assertTrue(LibraryImageSearch::covers('alpha beta gamma zulu', $c), '4 words: 3 needed');
        $this->assertFalse(LibraryImageSearch::covers('alpha beta zulu yankee', $c), '4 words: 2 is not 3');
    }

    public function test_two_letter_words_count_and_common_words_do_not(): void
    {
        $ph = $this->described('pH scale from 0 to 14 with colours');

        $this->assertTrue(LibraryImageSearch::covers('pH scale', $ph), 'The "pH" in "pH scale" must not be dropped as too short.');
        $this->assertFalse(LibraryImageSearch::covers('pH', $this->described('The phases of the moon')), 'pH is not the start of "phases".');
        $this->assertTrue(LibraryImageSearch::covers('the scale of a pH', $ph), 'Common words add nothing and ask for nothing.');
        $this->assertFalse(LibraryImageSearch::covers('in of the', $ph), 'A query of nothing but common words matches nothing.');
        $this->assertFalse(LibraryImageSearch::covers('', $ph));
    }

    public function test_words_match_whole_with_an_optional_plural_and_never_inside_another_word(): void
    {
        $rocks = $this->described('A catalogue of rocks');

        $this->assertFalse(LibraryImageSearch::covers('cat', $rocks), '"cat" is not "catalogue".');
        $this->assertTrue(LibraryImageSearch::covers('rock', $rocks), 'A plural still matches its singular.');
        $this->assertTrue(LibraryImageSearch::covers('rocks', $rocks));
        $this->assertFalse(LibraryImageSearch::covers('rocket', $rocks));
        $this->assertFalse(LibraryImageSearch::covers('ocks', $rocks), 'Nor from the middle of a word.');
    }

    public function test_the_topics_a_picture_teaches_count_as_its_description(): void
    {
        $c = LibraryImageSearch::candidate($this->card([
            'alt_text' => 'A coloured strip', 'teaches' => null, 'caption' => null,
            'curriculum' => [['topic' => 'pH scale', 'chapter' => 'Acids, Bases and Salts']],
        ]));

        $this->assertTrue(LibraryImageSearch::covers('pH scale', $c));
        $this->assertTrue(LibraryImageSearch::covers('acids bases', $c));
    }

    public function test_a_publisher_picture_is_offered_with_the_textbook_label(): void
    {
        $c = LibraryImageSearch::candidate($this->card(['license_label' => 'Publisher textbook (permitted for this project)', 'license_tier' => LicenseGate::TIER_PUBLISHER]));

        $this->assertSame(ImagePlanner::TEXTBOOK_LICENCE, $c['license']);
    }
}

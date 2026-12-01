<?php

namespace Tests\Unit;

use App\Services\ImageLibrary\Harvest\CommonsFileMapper;
use App\Services\ImageLibrary\LicenseGate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Commons harvest rules, against the shapes the MediaWiki API really returns (several of these are copied from live answers for
 * "human heart diagram" and "Mendel pea plant cross"). Plain TestCase: no network, no framework, no database.
 */
class ImageLibraryCommonsMapperTest extends TestCase
{
    private function mapper(array $options = []): CommonsFileMapper
    {
        return new CommonsFileMapper(new LicenseGate(), $options);
    }

    /** One API page. Everything can be overridden; the defaults are a clean, usable CC BY-SA diagram. */
    private function page(array $over = []): array
    {
        $meta = $over['meta'] ?? [];
        $info = ($over['info'] ?? []) + [
            'mime' => 'image/png', 'width' => 1400, 'height' => 1000,
            'url' => 'https://upload.wikimedia.org/wikipedia/commons/a/aa/Heart_diagram.png',
            'thumburl' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/a/aa/Heart_diagram.png/1920px-Heart_diagram.png',
            'thumbwidth' => 1920, 'thumbheight' => 1371,
            'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Heart_diagram.png',
        ];
        $info['extmetadata'] = $this->meta($meta);
        unset($over['meta'], $over['info']);

        return $over + ['pageid' => 123, 'index' => 1, 'title' => 'File:Heart diagram.png', 'imageinfo' => [$info]];
    }

    private function meta(array $over): array
    {
        $defaults = [
            'LicenseShortName' => 'CC BY-SA 4.0',
            'Artist' => '<a href="//commons.wikimedia.org/wiki/User:Jane" title="User:Jane">Jane Doe</a>',
            'ObjectName' => 'Human heart diagram',
            'ImageDescription' => '<div class="description"><span lang="en">Diagram of the four chambers of the human heart.</span></div>',
            'Categories' => 'Heart diagrams|CC-BY-SA-4.0|Uploaded with UploadWizard|Human anatomy',
            'Restrictions' => '',
        ];
        $out = [];
        foreach ($over + $defaults as $k => $v) {
            $out[$k] = ['value' => $v];
        }

        return $out;
    }

    private function ok(array $result): array
    {
        $this->assertTrue($result['ok'], 'expected a candidate, got: ' . ($result['reason'] ?? ''));

        return $result['candidate'];
    }

    public function test_a_clean_file_becomes_a_candidate_with_plain_text_fields(): void
    {
        $c = $this->ok($this->mapper()->map($this->page(), 'human heart diagram'));

        $this->assertSame('Human heart diagram', $c['title']);
        $this->assertSame('Jane Doe', $c['creator'], 'the creator is plain text, not an <a> tag');
        $this->assertSame('Diagram of the four chambers of the human heart.', $c['alt_text']);
        $this->assertSame('CC BY-SA 4.0', $c['license_code']);
        $this->assertSame('B-SA', $c['tier']);
        $this->assertSame('File:Heart diagram.png', $c['file_title']);
        $this->assertSame('https://commons.wikimedia.org/wiki/File:Heart_diagram.png', $c['source_url']);
        $this->assertSame(['Heart diagrams', 'Human anatomy'], $c['keywords'], 'housekeeping categories are dropped');
    }

    public function test_formats(): void
    {
        $this->assertSame('format', $this->mapper()->map($this->page(['info' => ['mime' => 'image/gif']]), 'heart')['reason']);
        $this->assertSame('format', $this->mapper()->map($this->page(['info' => ['mime' => 'application/pdf']]), 'heart')['reason']);
        $this->assertSame('format', $this->mapper()->map($this->page(['info' => ['mime' => 'image/tiff']]), 'heart')['reason']);
        foreach (['image/jpeg', 'image/png', 'image/webp'] as $mime) {
            $this->ok($this->mapper()->map($this->page(['info' => ['mime' => $mime]]), 'human heart'));
        }
    }

    public function test_an_svg_is_never_downloaded_only_its_rendered_png(): void
    {
        $page = $this->page(['title' => 'File:Heart diagram-en.svg', 'info' => [
            'mime' => 'image/svg+xml', 'width' => 893, 'height' => 703,
            'url' => 'https://upload.wikimedia.org/wikipedia/commons/e/e0/Heart_diagram-en.svg',
            'thumburl' => 'https://thumb.wikimedia.org/wikipedia/commons/thumb/e/e0/Heart_diagram-en.svg/1920px-Heart_diagram-en.svg.png',
            'thumbwidth' => 1920, 'thumbheight' => 1511,
        ]]);
        $c = $this->ok($this->mapper()->map($page, 'human heart diagram'));

        $this->assertTrue($c['is_svg']);
        $this->assertStringEndsWith('.svg.png', $c['download_url']);
        $this->assertStringNotContainsString('upload.wikimedia.org', $c['download_url']);
        $this->assertSame(1920, $c['download_width']);
    }

    public function test_an_svg_with_no_rendering_is_refused_rather_than_downloaded_raw(): void
    {
        $page = $this->page(['info' => ['mime' => 'image/svg+xml', 'thumburl' => '']]);

        $this->assertSame('no_url', $this->mapper()->map($page, 'human heart')['reason']);
    }

    public function test_a_small_svg_is_fine_because_its_size_is_only_nominal(): void
    {
        $this->ok($this->mapper()->map($this->page(['info' => ['mime' => 'image/svg+xml', 'width' => 60, 'height' => 60]]), 'human heart'));
    }

    public function test_a_bitmap_narrower_than_the_target_is_fetched_as_the_original_never_the_upscaled_thumbnail(): void
    {
        // Commons really does return a "rendered" 1920px thumbnail for an 839px PNG: that is only an upscale.
        $page = $this->page(['info' => ['width' => 839, 'height' => 655]]);
        $c = $this->ok($this->mapper()->map($page, 'human heart'));

        $this->assertStringEndsWith('/aa/Heart_diagram.png', $c['download_url']);
        $this->assertSame(839, $c['download_width']);
    }

    public function test_a_bitmap_wider_than_the_target_uses_the_smaller_rendering(): void
    {
        $c = $this->ok($this->mapper()->map($this->page(['info' => ['width' => 6000, 'height' => 4000, 'thumbwidth' => 1920, 'thumbheight' => 1280]]), 'human heart'));

        $this->assertStringContainsString('/thumb/', $c['download_url']);
        $this->assertSame(1920, $c['download_width']);
    }

    public function test_size_limits_apply_to_bitmaps_and_can_be_changed(): void
    {
        $this->assertSame('too_small', $this->mapper()->map($this->page(['info' => ['width' => 640, 'height' => 480]]), 'human heart')['reason']);
        $this->assertSame('too_small', $this->mapper()->map($this->page(['info' => ['width' => 2000, 'height' => 300]]), 'human heart')['reason'], 'a thin strip is not a teaching picture');
        $this->ok($this->mapper(['min_long_edge' => 600, 'min_short_edge' => 400])->map($this->page(['info' => ['width' => 640, 'height' => 480]]), 'human heart'));
    }

    #[DataProvider('licences')]
    public function test_only_licences_the_gate_allows_outright_are_harvested(string $label, bool $harvested): void
    {
        $r = $this->mapper()->map($this->page(['meta' => ['LicenseShortName' => $label]]), 'human heart');

        $this->assertSame($harvested, $r['ok'], $label);
        if (!$harvested) {
            $this->assertSame('licence', $r['reason'], $label);
        }
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function licences(): array
    {
        return [
            'CC0' => ['CC0', true],
            'public domain' => ['Public domain', true],
            'CC BY' => ['CC BY 4.0', true],
            'CC BY-SA' => ['CC BY-SA 3.0', true],
            'NC' => ['CC BY-NC 4.0', false],
            'ND' => ['CC BY-ND 2.0', false],
            'GFDL only' => ['GFDL', false],
            'Commons says "No restrictions" for Internet Archive scans: unverified' => ['No restrictions', false],
            'fair use' => ['Fair use', false],
            'empty' => ['', false],
        ];
    }

    public function test_a_credited_licence_needs_a_named_creator_but_cc0_does_not(): void
    {
        $this->assertSame('no_creator', $this->mapper()->map($this->page(['meta' => ['Artist' => '', 'Credit' => '']]), 'human heart')['reason']);
        $this->assertSame('Own work', $this->ok($this->mapper()->map($this->page(['meta' => ['Artist' => '', 'Credit' => 'Own work']]), 'human heart'))['creator'], 'Credit is the fallback');
        $this->ok($this->mapper()->map($this->page(['meta' => ['LicenseShortName' => 'CC0', 'Artist' => '']]), 'human heart'));
    }

    public function test_any_commons_restriction_skips_the_file(): void
    {
        foreach (['trademarked', 'personality', 'insignia', 'currency'] as $restriction) {
            $this->assertSame('restricted', $this->mapper()->map($this->page(['meta' => ['Restrictions' => $restriction]]), 'human heart')['reason'], $restriction);
        }
    }

    public function test_content_a_school_should_not_meet_is_skipped(): void
    {
        $this->assertSame('not_for_school', $this->mapper()->map($this->page(['meta' => ['Categories' => 'Heart diagrams|Autopsy']]), 'human heart')['reason']);
        $this->assertSame('junk', $this->mapper()->map($this->page(['meta' => ['ObjectName' => 'Heart logo']]), 'human heart')['reason']);
        $this->assertSame('junk', $this->mapper()->map($this->page(['meta' => ['Categories' => 'Flags of India']]), 'human heart')['reason']);
    }

    #[DataProvider('languages')]
    public function test_a_diagram_labelled_in_another_language_is_skipped_but_english_and_indian_languages_are_kept(string $file, ?string $detected, bool $kept): void
    {
        $mapper = $this->mapper();
        $this->assertSame($detected, $mapper->language($file), $file);

        $r = $mapper->map($this->page(['title' => $file]), 'human heart diagram');
        $this->assertSame($kept, $r['ok'], $file . ' ' . ($r['reason'] ?? ''));
        if (!$kept) {
            $this->assertSame('foreign_language', $r['reason']);
        }
    }

    /** @return array<string,array{0:string,1:?string,2:bool}> */
    public static function languages(): array
    {
        return [
            'English suffix' => ['File:Heart diagram-en.svg', 'en', true],
            'no suffix' => ['File:Heart diagram.png', null, true],
            'Hindi' => ['File:Heart diagram-hi.svg', 'hi', true],
            'Gujarati' => ['File:Heart diagram-gu.svg', 'gu', true],
            'Persian' => ['File:Heart diagram-fa.svg', 'fa', false],
            'Azerbaijani' => ['File:Diagram of the human heart az.svg', 'az', false],
            'Greek' => ['File:Diagram of the human heart el.svg', 'el', false],
            'Croatian' => ['File:Diagram of the human heart hr.svg', 'hr', false],
            'Syriac' => ['File:Diagram of the human heart (cropped) syc.svg', 'syc', false],
            'Italian after a hyphen' => ['File:Diagram of the human heart (cropped)-it.png', 'it', false],
            'bracketed' => ['File:Heart diagram (fr).svg', 'fr', false],
            'region code' => ['File:Heart diagram-zh-hans.svg', 'zh-hans', false],
            // Ordinary English words that are also language codes are NOT read as a language after a space.
            'the word "it"' => ['File:Anatomy of the heart and what makes it.png', null, true],
            'the word "is"' => ['File:What the heart is.png', null, true],
            'a normal ending word' => ['File:Plant cell.png', null, true],
            'three letters that are not a language' => ['File:Hair cut.png', null, true],
        ];
    }

    public function test_a_file_must_be_about_most_of_what_the_phrase_asks_for(): void
    {
        $m = $this->mapper();
        $ok = fn (string $term, string $title, string $description = ''): bool => $m->relevance($term, $title, $description)['ok'];

        $this->assertTrue($ok('chloroplast labelled diagram', 'Chloroplast structure in a leaf cell'));
        $this->assertFalse($ok('chloroplast labelled diagram', 'Sunset over a beach'), 'unrelated, even though the search engine returned it');
        $this->assertTrue($ok('photosynthesis diagram', 'Photosynthetic pathway'), 'a stem match');
        $this->assertTrue($ok('diagram photograph', 'Anything at all'), 'a phrase with no topical word cannot fail');
    }

    /** The cases the first dry run got wrong: one shared generic word used to be enough. */
    public function test_one_shared_generic_word_is_not_enough(): void
    {
        $m = $this->mapper();
        $ok = fn (string $term, string $title, string $description = ''): bool => $m->relevance($term, $title, $description)['ok'];

        // "pH scale chart": a geologic time scale and an 18th-century coastal chart each share one word.
        $this->assertFalse($ok('pH scale chart', 'Geologic time scale spiral'));
        $this->assertFalse($ok('pH scale chart', 'A new and accurate chart of the North American Coast'));
        $this->assertTrue($ok('pH scale chart', 'Power of Hydrogen (pH) chart'));
        $this->assertTrue($ok('pH scale chart', 'pH scale with common substances'));

        // "types of chemical reactions": "types" and "effects" and "everyday life" are not the subject.
        $this->assertFalse($ok('types of chemical reactions', 'Reaction-diffusion patterns'));
        $this->assertTrue($ok('types of chemical reactions', 'Chemical reactions: classification'));
        $this->assertFalse($ok('effects of oxidation reactions in everyday life', 'Roman finger ring'), 'matches nothing of the subject');
        $this->assertTrue($ok('rusting of iron oxidation reaction', 'Rusting of iron nails by oxidation'));
    }

    /** From the second dry run: "pH scale colour chart universal indicator" was answered with a global-warming bar chart. */
    public function test_weak_words_like_chart_and_scale_never_prove_a_file_is_about_the_subject(): void
    {
        $m = $this->mapper();
        $term = 'pH scale colour chart universal indicator';

        // chart + colour + scale all appear (3 of 6), but only "chart" is in the title: that is weak, and not enough of the title.
        $this->assertFalse($m->relevance($term, 'Global warming stripes bar chart', 'A colour scale of temperature')['ok']);
        $this->assertTrue($m->relevance($term, 'Universal indicator pH colour chart', '')['ok']);

        // Two of three words in the title are both weak: nothing distinctive names the subject.
        $this->assertFalse($m->relevance('rainfall chart map', 'Chart map of the sea', '')['ok']);
        $this->assertTrue($m->relevance('rainfall chart map', 'Rainfall map of Gujarat', 'a chart of rainfall')['ok']);

        // A phrase made ONLY of weak words has nothing distinctive to demand.
        $this->assertTrue($m->relevance('colour chart', 'Colour chart', '')['ok']);
    }

    public function test_a_long_phrase_needs_half_its_words_in_the_title_or_categories_not_just_one(): void
    {
        $m = $this->mapper();
        $term = 'thermal decomposition ferrous sulphate crystals experiment'; // 6 topical words: 4 needed overall, 3 in the title

        // The Slovenian spa: "thermal" in the title, the rest in a description about mineral deposits.
        $this->assertFalse($m->relevance($term, 'Lime residue thermal water spa', 'crystals of sulphate and ferrous minerals')['ok']);
        $this->assertTrue($m->relevance($term, 'Thermal decomposition of ferrous sulphate', 'crystals')['ok']);
    }

    public function test_a_two_letter_symbol_must_stand_alone_and_a_generic_word_never_counts(): void
    {
        $m = $this->mapper();

        $this->assertSame(['ph', 'scale', 'chart'], $m->topicalWords('pH scale chart'), '"pH" is kept: it is the subject');
        $this->assertFalse($m->relevance('ph', 'A photograph of a leaf', '')['ok'], '"ph" is not inside "photograph"');
        $this->assertTrue($m->relevance('ph', 'Soil pH measurement', '')['ok']);
        $this->assertSame(['chloroplast'], $m->topicalWords('chloroplast labelled diagram'), 'kind words do not count as the topic');
        $this->assertSame(['chemical', 'reactions'], $m->topicalWords('types of chemical reactions'), '"types" is generic');
    }

    public function test_a_word_only_in_the_description_is_not_enough(): void
    {
        $m = $this->mapper();

        $this->assertFalse($m->relevance('chloroplast', 'Leaf', 'Shows a chloroplast in a leaf cell')['ok'], 'the title and categories must name it');
        $this->assertTrue($m->relevance('chloroplast', 'Chloroplast', '')['ok']);
        $this->assertSame(1, $m->relevance('chloroplast', 'Chloroplast', '')['title_hits']);
    }

    /** 60% of the topical words overall, rounded up. */
    #[DataProvider('thresholds')]
    public function test_how_many_of_the_phrase_s_words_a_file_needs(string $term, int $needed): void
    {
        $this->assertSame($needed, $this->mapper()->relevance($term, 'x', '')['needed'], $term);
    }

    /** @return array<string,array{0:string,1:int}> */
    public static function thresholds(): array
    {
        return [
            'one word' => ['chloroplast', 1],
            'two words need both' => ['chemical reactions', 2],
            'three words need two' => ['ph scale chart', 2],
            'four words need three' => ['rusting iron oxidation reaction', 3],
            'five words need three' => ['magnesium ribbon burning combination reaction', 3],
            'six words need four' => ['balancing chemical equation law conservation mass', 4],
        ];
    }

    public function test_the_longer_the_phrase_the_more_of_it_must_match(): void
    {
        $m = $this->mapper();
        $term = 'balancing chemical equation law conservation mass'; // 6 topical words: 4 must be present, 3 in the title

        $this->assertSame(4, $m->relevance($term, 'x', '')['needed']);
        $this->assertTrue($m->relevance($term, 'Balancing a chemical equation', 'law of conservation')['ok']);
        $this->assertFalse($m->relevance($term, 'Chemical plant', 'chemical equation')['ok'], 'two of six');
    }

    /** From the dry run: "pH" was dropped from the query, so Commons answered with paper flowers. */
    public function test_search_forms_keep_symbols_like_pH_and_drop_words_that_only_dilute(): void
    {
        $m = $this->mapper();

        $forms = $m->queryForms('pH scale colour chart universal indicator');
        $this->assertSame('ph scale colour chart universal', $forms[0], '"pH" is the subject and must be searched for');
        $this->assertContains('ph scale', $forms, 'the shortest form still starts with the subject');
        $this->assertSame(['ph scale colour chart universal', 'ph scale colour', 'ph scale'], $forms);

        // "photograph" and "labelled" are rarely in a title; "types of" and "effects of" say nothing about the subject.
        $this->assertSame(['chloroplast diagram'], $m->queryForms('chloroplast labelled diagram'));
        $this->assertSame(['chemical reactions'], $m->queryForms('types of chemical reactions'));
        // Three words: the phrase, then its first two (the subject), so a too-specific phrase still finds the subject.
        $this->assertSame(['magnesium ribbon burning', 'magnesium ribbon'], $m->queryForms('magnesium ribbon burning photograph'));

        // Digits and stopwords go; order is kept so the subject, which comes first, leads every form.
        $this->assertSame(['ph scale diagram acidic neutral', 'ph scale diagram', 'ph scale'], $m->queryForms('pH scale diagram acidic neutral basic 0 to 14'));
        $this->assertSame([], $m->queryForms('photograph of the'));
        $this->assertSame([], $m->queryForms(''));
    }

    /** From the live run: three photographs of one iron bridge were offered for "Corrosion". */
    public function test_photographs_of_one_series_share_a_key_and_different_subjects_do_not(): void
    {
        $m = $this->mapper();

        $bridge = ['Nandu River Iron Bridge corrosion - 04', 'Nandu River Iron Bridge corrosion - 03', 'Nandu River Iron Bridge corrosion - 02'];
        $this->assertCount(1, array_unique(array_map($m->seriesKey(...), $bridge)));
        $this->assertSame('nandu river iron bridge corrosion', $m->seriesKey($bridge[0]));

        $this->assertSame('tarnished silver (mexico)', $m->seriesKey('Tarnished silver (Mexico) 2 (17097337970)'), 'the camera id and the number both come off');
        $this->assertSame($m->seriesKey('Tarnished silver (Mexico) 2 (17097337970)'), $m->seriesKey('Tarnished silver (Mexico) 1 (17098688769)'));
        $this->assertSame('litmus paper', $m->seriesKey('Litmus paper'));

        // Different subjects are not one series, even with a shared word.
        $this->assertNotSame($m->seriesKey('Iron nail'), $m->seriesKey('Iron bridge'));
        // A title that is only a number keeps something to compare rather than becoming empty for everything.
        $this->assertSame('', $m->seriesKey('20210822'));
    }

    public function test_a_keyword_stuffed_title_is_junk(): void
    {
        $stuffed = 'NSDAP Uniformen RZM Reichszeugmeisterei Parteiamtliche Dienstkleidung der Gliederungen der NSDAP Bildtafel Plakat 1934 German Nazi Party uniforms plate poster wall chart paper advertisment no known copyright restrictions';

        $this->assertSame('junk', $this->mapper()->map($this->page(['meta' => ['ObjectName' => $stuffed]]), 'ph chart paper')['reason']);
    }

    public function test_an_off_topic_file_is_turned_away_by_the_mapper(): void
    {
        $r = $this->mapper()->map($this->page(['meta' => ['ObjectName' => 'Sunset', 'ImageDescription' => 'A beach.', 'Categories' => 'Beaches']]), 'chloroplast diagram');
        $this->assertSame('off_topic', $r['reason']);
    }

    public function test_a_title_match_is_recorded_and_lifts_the_score(): void
    {
        $c = $this->ok($this->mapper()->map($this->page(), 'human heart diagram'));
        $this->assertGreaterThanOrEqual(2, $c['title_hits']);

        $m = $this->mapper();
        $base = ['rank' => 3, 'featured' => false, 'quality' => false, 'download_width' => 900, 'download_height' => 700, 'label_lang' => null];
        $this->assertGreaterThan($m->score($base), $m->score(['title_hits' => 2] + $base));
        $this->assertSame($m->score(['title_hits' => 3] + $base), $m->score(['title_hits' => 9] + $base), 'capped at three');
    }

    #[DataProvider('typeHints')]
    public function test_the_picture_kind_is_guessed_only_from_the_files_own_words(string $title, string $categories, string $mime, ?string $expected): void
    {
        $this->assertSame($expected, $this->mapper()->typeHint($title . ' ' . $categories, $mime));
    }

    /** @return array<string,array{0:string,1:string,2:string,3:?string}> */
    public static function typeHints(): array
    {
        return [
            'map' => ['Physical map of India', 'Maps of India', 'image/png', 'map'],
            'chart' => ['Frequency polygon', 'Statistics', 'image/png', 'chart_graph'],
            'circuit' => ['Series circuit', 'Electronic circuits', 'image/svg+xml', 'circuit_apparatus'],
            'cycle' => ['Water cycle', 'Hydrology', 'image/png', 'flowchart_process'],
            'micrograph' => ['Chloroplasts micrograph', 'Microscopy', 'image/jpeg', 'scientific_image'],
            'artwork' => ['Sita Swayamvar painting', 'Paintings of India', 'image/jpeg', 'artwork'],
            'diagram' => ['Heart diagram', 'Human anatomy', 'image/png', 'labelled_diagram'],
            'engraving' => ['Portrait print', 'Engravings of India', 'image/jpeg', 'artwork'],
            // From the pilot: a photograph OF a temple or an artefact is a photograph, not artwork.
            'photo of a temple' => ['Somnath temple', 'Temples of Gujarat|Monuments of India', 'image/jpeg', 'photograph'],
            'photo of an artefact' => ['Example of a Wrought Iron Nail', 'Museum collection|Artifacts', 'image/jpeg', 'photograph'],
            'jpeg with no telling words is a photograph' => ['Peacock at dawn', 'Pavo cristatus', 'image/jpeg', 'photograph'],
            'png with no telling words is left for the reviewer' => ['Peacock', 'Birds', 'image/png', null],
            'svg with no telling words is left for the reviewer' => ['Peacock', 'Birds', 'image/svg+xml', null],
        ];
    }

    /** From the pilot: an archaeology photo of a nail was tagged a labelled diagram because its text said "cross-section". */
    public function test_the_description_never_decides_what_kind_of_picture_a_file_is(): void
    {
        $c = $this->ok($this->mapper()->map($this->page([
            'info' => ['mime' => 'image/jpeg'],
            'meta' => ['ObjectName' => 'Iron nail encased by lead', 'Categories' => 'Iron nails', 'ImageDescription' => 'Diagram showing a cross-section of the nail, with a map of the find.'],
        ]), 'iron nail'));

        $this->assertSame('photograph', $c['image_type_hint']);
    }

    /** From the pilot: "pH" matched inside the abbreviated name "J.ph Tortoreti", and a print of Scaramouche entered the pH topic. */
    public function test_a_short_symbol_does_not_match_inside_an_abbreviation(): void
    {
        $m = $this->mapper();

        $this->assertFalse($m->relevance('ph', 'J.ph Tortoreti dans le personnage de Scaramouche', '')['ok']);
        $this->assertTrue($m->relevance('ph', 'Soil pH measurement', '')['ok']);
        $this->assertTrue($m->relevance('ph', 'The pH.', '')['ok'], 'a sentence ending in pH still counts');
        $this->assertTrue($m->relevance('ph', 'pH-Wert', '')['ok'], 'a hyphenated pH still counts');
    }

    public function test_the_search_phrase_never_decides_what_kind_of_picture_a_file_is(): void
    {
        // A micrograph found by a "diagram" query stays a micrograph: the phrase is not evidence about the file.
        $c = $this->ok($this->mapper()->map($this->page([
            'info' => ['mime' => 'image/jpeg'],
            'meta' => ['ObjectName' => 'Chloroplasts micrograph', 'Categories' => 'Microscopy', 'ImageDescription' => 'Chloroplasts in moss cells.'],
        ]), 'chloroplast labelled diagram'));

        $this->assertSame('scientific_image', $c['image_type_hint']);
    }

    public function test_scoring_lifts_featured_quality_sharp_and_indian_language_files_above_plain_ones(): void
    {
        $m = $this->mapper();
        $base = ['rank' => 5, 'featured' => false, 'quality' => false, 'download_width' => 900, 'download_height' => 700, 'label_lang' => null];

        $this->assertGreaterThan($m->score($base), $m->score(['featured' => true] + $base));
        $this->assertGreaterThan($m->score($base), $m->score(['quality' => true] + $base));
        $this->assertGreaterThan($m->score(['featured' => true] + $base), $m->score(['featured' => true, 'quality' => true] + $base));
        $this->assertGreaterThan($m->score($base), $m->score(['download_width' => 1920] + $base));
        $this->assertGreaterThan($m->score(['download_width' => 1280] + $base), $m->score(['download_width' => 1920] + $base));
        $this->assertGreaterThan($m->score($base), $m->score(['label_lang' => 'gu'] + $base));
        // Commons' own order still counts: rank 1 beats rank 20 when nothing else differs.
        $this->assertGreaterThan($m->score(['rank' => 20] + $base), $m->score(['rank' => 1] + $base));
    }

    public function test_a_long_description_becomes_one_short_alt_sentence(): void
    {
        $long = 'The human heart has four chambers. ' . str_repeat('It pumps blood through the body and lungs without rest. ', 10);
        $c = $this->ok($this->mapper()->map($this->page(['meta' => ['ImageDescription' => $long]]), 'human heart'));

        $this->assertLessThanOrEqual(250, mb_strlen($c['alt_text']));
        $this->assertStringEndsWith('.', $c['alt_text']);
        $this->assertGreaterThan(250, mb_strlen($c['description']), 'the full text is kept as the long description');

        $none = $this->ok($this->mapper()->map($this->page(['meta' => ['ImageDescription' => '']]), 'human heart'));
        $this->assertSame('Human heart diagram', $none['alt_text'], 'no description: the title stands in');
    }

    public function test_featured_and_quality_images_are_recognised_from_their_categories(): void
    {
        $c = $this->ok($this->mapper()->map($this->page(['meta' => ['Categories' => 'Heart diagrams|Featured pictures on Wikimedia Commons|Quality images']]), 'human heart'));

        $this->assertTrue($c['featured']);
        $this->assertTrue($c['quality']);
        $this->assertSame(['Heart diagrams'], $c['keywords'], 'the badges are not search keywords');
    }
}

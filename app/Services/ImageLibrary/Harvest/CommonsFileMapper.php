<?php

namespace App\Services\ImageLibrary\Harvest;

use App\Services\ImageLibrary\LicenseGate;

/**
 * Turns one Wikimedia Commons file (a page from the MediaWiki API) into a library candidate, or says why it is not one.
 *
 * Pure: no network, no database, so every rule below is a table test on real API shapes.
 *
 * WHY NOT WikimediaCommonsImageSearch. That class serves decks that need a PHOTOGRAPH and so throws away diagrams, charts, maps and
 * drawings: the exact things this library exists to hold. It also drops anything under 800 px and anything without a named author. Its
 * parameters, its habit of skipping every file Commons marks with a Restriction, and its "a BY file must name its author" rule are
 * proven and are kept here; its photograph-only filter is not.
 *
 * WHAT IS DECIDED HERE
 *   format       JPEG, PNG, WebP, and SVG. An SVG can carry script, so it is never stored: Commons renders it to a PNG at the size
 *                asked for (iiurlwidth) and that PNG is what we keep. A bitmap narrower than the target is fetched as the ORIGINAL:
 *                Commons will happily "render" an 839 px PNG at 1920 px, which is only an upscale.
 *   licence      LicenseGate decides, on the licence label alone. Only a clean "allow" is harvested: an unreadable label (Commons
 *                uses "No restrictions" for Internet Archive scans) is not worth a reviewer's time, and a refusal is final.
 *   credit       A BY / BY-SA file with no named creator cannot be credited, so it is not harvested.
 *   restrictions Any file Commons marks (trademark, personality rights, insignia, currency) is skipped.
 *   language     A diagram whose filename ends in a language code is labelled in that language. English and the Indian languages
 *                are wanted (a Gujarati-labelled heart is valuable to a Gujarati-medium school); a Persian or Croatian one is not.
 *   relevance    At least one TOPICAL word of the search phrase must appear in the file's title, categories or description.
 *                "diagram" and "photograph" say what kind of picture is wanted, not what it shows, so they do not count.
 *
 * A candidate is a SUGGESTION. Everything harvested enters as `candidate` and a teacher approves it; the picture-kind guess
 * (`image_type_hint`) is only filled when the words say so, and left empty rather than guessed wrongly.
 */
final class CommonsFileMapper
{
    private const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'];

    /** Not for a school. Copied from the existing photograph search: a learner should not meet these by accident. */
    private const NOT_FOR_SCHOOL = '/\b(nude|nudity|erotic|sexual|sex|porn\w*|genital\w*|lingerie|bikini|topless|gore|corpse|autopsy|violence)\b/i';

    /** Not a teaching picture, or a picture whose use needs more than a licence (a state's flag, currency, a logo). */
    private const JUNK = '/\b(logos?|screenshots?|book covers?|banknotes?|bank notes?|postage stamps?|stamps?|flags? of|coats? of arms|signatures?|autographs?|qr codes?|barcodes?|wikimedia|wikipedia)\b/i';

    /** Words that say what KIND of picture is wanted, not what it shows. */
    private const KIND_WORDS = ['diagram', 'diagrams', 'photograph', 'photographs', 'photo', 'photos', 'picture', 'pictures', 'image', 'images', 'illustration', 'illustrations', 'labelled', 'labeled', 'drawing', 'drawings', 'figure', 'sketch', 'view', 'structure'];

    private const STOPWORDS = ['a', 'an', 'the', 'of', 'is', 'are', 'was', 'were', 'with', 'to', 'in', 'on', 'for', 'and', 'or', 'by', 'from', 'this', 'that', 'its', 'their', 'using', 'use', 'how', 'why', 'what', 'our', 'your', 'it', 'as', 'at', 'be', 'no', 'not', 'vs', 'india', 'indian'];

    /** Words common in a teaching phrase that say nothing about the subject ("types of ...", "effects of ... in everyday life"). */
    private const GENERIC = ['type', 'types', 'kind', 'kinds', 'effect', 'effects', 'everyday', 'example', 'examples', 'step', 'steps', 'introduction', 'simple', 'basic', 'different', 'various', 'common', 'importance', 'concept', 'concepts', 'meaning', 'definition', 'general', 'overview', 'role', 'form', 'forms', 'uses', 'working', 'method', 'methods', 'study', 'life', 'real', 'world', 'daily', 'classroom', 'students', 'student', 'class', 'school'];

    /** Categories that describe the FILE's housekeeping, not what it shows. */
    private const HOUSEKEEPING = '/\b(CC[- ]|PD[- ]|self-published|uploaded|media (needing|with|lacking)|pages with|wikipedia|wikimedia|commons|licen[cs]e|files? (with|from|uploaded|missing|by|in)|quality images|featured pictures|valued images|images from|photographs by|created with|taken with|template|unidentified|own work|\d{4} (photographs|in)|photos by|diagrams? by|svg|png|jpe?g|raster|vector graphics|bitmap)\b/i';

    /** Topical in a phrase but in countless titles: they never prove a file is about THIS subject. */
    private const WEAK = ['chart', 'charts', 'graph', 'graphs', 'map', 'maps', 'scale', 'scales', 'colour', 'colours', 'color', 'colors', 'table', 'tables', 'list', 'series', 'set', 'sets', 'model', 'models', 'system', 'systems', 'pattern', 'patterns', 'property', 'properties', 'water'];

    private const ENGLISH = ['en', 'en-us', 'en-gb', 'en-in', 'en-ca', 'en-au'];

    /** Indian languages: wanted. Labelled diagrams in these are exactly what a Hindi- or Gujarati-medium school needs. */
    private const INDIAN = ['hi', 'gu', 'mr', 'bn', 'ta', 'te', 'kn', 'ml', 'pa', 'ur', 'sa', 'ne', 'as', 'or'];

    /** Languages seen on Commons file names that are NOT wanted. Anything not in any list is not read as a language at all. */
    private const FOREIGN = [
        'ar', 'az', 'be', 'bg', 'bs', 'ca', 'cs', 'cy', 'da', 'de', 'el', 'eo', 'es', 'et', 'eu', 'fa', 'fi', 'fr', 'gl', 'he', 'hr', 'hu', 'hy',
        'id', 'is', 'it', 'ja', 'ka', 'kk', 'ko', 'lt', 'lv', 'mk', 'ms', 'nb', 'nl', 'nn', 'no', 'pl', 'pt', 'pt-br', 'ro', 'ru', 'si', 'sk',
        'sl', 'sq', 'sr', 'sv', 'sw', 'syc', 'th', 'tl', 'tr', 'uk', 'uz', 'vi', 'zh', 'zh-hans', 'zh-hant', 'zh-cn', 'zh-tw',
    ];

    /** Codes that are also ordinary English words: read as a language only after a hyphen or underscore, never after a space. */
    private const AMBIGUOUS = ['is', 'it', 'no', 'he', 'id', 'ar', 'ca', 'be', 'hi', 'as', 'or', 'sa', 'pa', 'te', 'ta', 'ur', 'ne', 'si', 'mr'];

    /** @param array{min_long_edge?:int,min_short_edge?:int,max_width?:int} $options */
    public function __construct(
        private readonly LicenseGate $gate,
        private readonly array $options = [],
    ) {
    }

    /**
     * @param array<string,mixed> $page one entry of query.pages from the MediaWiki API (formatversion 2)
     * @return array{ok:true,candidate:array<string,mixed>}|array{ok:false,reason:string}
     */
    public function map(array $page, string $term): array
    {
        $info = (array) ($page['imageinfo'][0] ?? []);
        $mime = (string) ($info['mime'] ?? '');
        $isSvg = $mime === 'image/svg+xml';
        if (!in_array($mime, self::MIMES, true)) {
            return $this->no('format');
        }

        $width = (int) ($info['width'] ?? 0);
        $height = (int) ($info['height'] ?? 0);
        $maxWidth = (int) ($this->options['max_width'] ?? 1920);

        // An SVG's size is nominal (it is rendered at whatever width is asked for), so only bitmaps are held to a minimum.
        if (!$isSvg) {
            $long = max($width, $height);
            $short = min($width, $height);
            if ($long < (int) ($this->options['min_long_edge'] ?? 800) || $short < (int) ($this->options['min_short_edge'] ?? 400)) {
                return $this->no('too_small');
            }
        }

        $download = $this->downloadTarget($info, $isSvg, $width, $height, $maxWidth);
        if ($download === null) {
            return $this->no('no_url');
        }

        $meta = (array) ($info['extmetadata'] ?? []);
        $value = fn (string $key): string => $this->text((string) ($meta[$key]['value'] ?? ''));

        if ($value('Restrictions') !== '') {
            return $this->no('restricted');
        }

        $label = $value('LicenseShortName');
        $verdict = $this->gate->evaluate($label);
        if ($verdict['decision'] !== LicenseGate::ALLOW) {
            return $this->no('licence');
        }

        $creator = mb_substr($value('Artist') !== '' ? $value('Artist') : $value('Credit'), 0, 255);
        if ($verdict['credit_required'] && $creator === '') {
            return $this->no('no_creator');
        }

        $fileTitle = (string) ($page['title'] ?? '');
        $title = $this->title($value('ObjectName'), $fileTitle);
        $categories = $this->categories($value('Categories'));
        $description = $value('ImageDescription');
        $haystack = $title . ' ' . implode(' ', $categories) . ' ' . $description;

        if (preg_match(self::NOT_FOR_SCHOOL, $haystack) === 1) {
            return $this->no('not_for_school');
        }
        if (preg_match(self::JUNK, $title . ' ' . implode(' ', $categories)) === 1) {
            return $this->no('junk');
        }
        // Mass uploads stuff a title with every keyword they can ("... plate poster wall chart paper advertisment ..."), which makes it
        // match almost any phrase. No teaching picture has a title of this length.
        if (count(preg_split('/\s+/', $title) ?: []) > 22) {
            return $this->no('junk');
        }

        $language = $this->language($fileTitle);
        if ($language !== null && !in_array($language, [...self::ENGLISH, ...self::INDIAN], true)) {
            return $this->no('foreign_language');
        }

        $relevance = $this->relevance($term, $title . ' ' . implode(' ', $categories), $description);
        if (!$relevance['ok']) {
            return $this->no('off_topic');
        }

        $allCategories = $this->categoryNames($value('Categories'));

        return [
            'ok' => true,
            'candidate' => [
                'file_title' => $fileTitle,
                'page_id' => (string) ($page['pageid'] ?? ''),
                'rank' => (int) ($page['index'] ?? 999),
                'title' => $title,
                'description' => mb_substr($description, 0, 2000),
                'alt_text' => $this->altText($description, $title),
                'keywords' => array_slice($categories, 0, 10),
                'creator' => $creator !== '' ? $creator : null,
                'license_code' => $label,
                'license_url' => ($u = $value('LicenseUrl')) !== '' ? $u : null,
                'source_url' => (string) ($info['descriptionurl'] ?? ''),
                'download_url' => $download['url'],
                'download_width' => $download['width'],
                'download_height' => $download['height'],
                'is_svg' => $isSvg,
                'label_lang' => $language,
                'image_type_hint' => $this->typeHint($title . ' ' . implode(' ', $categories), $mime),
                'title_hits' => $relevance['title_hits'],
                'featured' => $this->hasCategory($allCategories, 'featured pictures'),
                'quality' => $this->hasCategory($allCategories, 'quality images') || $this->hasCategory($allCategories, 'valued images'),
                'tier' => $verdict['tier'],
            ],
        ];
    }

    /**
     * What a title is once its numbering is taken off, so photographs from one series compare equal:
     * "Nandu River Iron Bridge corrosion - 04", "... - 03" and "... - 02" are one bridge photographed three times, and a topic
     * does not need all three. Camera ids in brackets ("(17097337970)") and trailing digits go; the words stay.
     */
    public function seriesKey(string $title): string
    {
        $key = mb_strtolower(trim($title));
        // Repeated, because a title can end "... 2 (17097337970)": the id comes off, then the 2.
        for ($i = 0; $i < 4; $i++) {
            $stripped = (string) preg_replace('/[\s_\-–,.:]*(?:\(\s*\d+\s*\)|\[\s*\d+\s*\]|\d+)\s*$/u', '', $key);
            if ($stripped === $key) {
                break;
            }
            $key = $stripped;
        }

        return trim((string) preg_replace('/\s+/u', ' ', $key));
    }

    /** Higher is better. Commons' own relevance order is the base; recognised quality and sharpness lift a file above it. */
    public function score(array $candidate): float
    {
        $score = 1.0 / (1 + max(0, (int) $candidate['rank']));
        // Words of the phrase in the TITLE are the best evidence a file is about it; Commons' text search also matches wikitext.
        $score += 0.25 * min(3, (int) ($candidate['title_hits'] ?? 0));
        $score += $candidate['featured'] ? 1.0 : 0.0;
        $score += $candidate['quality'] ? 0.5 : 0.0;

        $edge = max((int) $candidate['download_width'], (int) $candidate['download_height']);
        $score += match (true) {
            $edge >= 1920 => 0.3,
            $edge >= 1280 => 0.15,
            default => 0.0,
        };
        // A picture in an Indian language is worth more to this library than an English one of the same quality.
        $score += in_array($candidate['label_lang'], self::INDIAN, true) ? 0.2 : 0.0;

        return $score;
    }

    /**
     * Which file to fetch, and how big it will be.
     *
     * @return array{url:string,width:int,height:int}|null
     */
    private function downloadTarget(array $info, bool $isSvg, int $width, int $height, int $maxWidth): ?array
    {
        $original = (string) ($info['url'] ?? '');
        $thumb = (string) ($info['thumburl'] ?? '');

        if ($isSvg) {
            // The rendered PNG, never the SVG itself.
            return str_starts_with($thumb, 'https://')
                ? ['url' => $thumb, 'width' => (int) ($info['thumbwidth'] ?? $maxWidth), 'height' => (int) ($info['thumbheight'] ?? 0)]
                : null;
        }

        // Wider than the target: ask for the smaller rendering. Narrower: the original, because a thumbnail of it would only be an upscale.
        if ($width > $maxWidth && str_starts_with($thumb, 'https://')) {
            return ['url' => $thumb, 'width' => (int) ($info['thumbwidth'] ?? $maxWidth), 'height' => (int) ($info['thumbheight'] ?? 0)];
        }

        return str_starts_with($original, 'https://') ? ['url' => $original, 'width' => $width, 'height' => $height] : null;
    }

    /** The language a file's name says its labels are in, or null when the name does not say. */
    public function language(string $fileTitle): ?string
    {
        $name = (string) preg_replace('/\.[A-Za-z0-9]{2,5}$/', '', (string) preg_replace('/^File:/i', '', $fileTitle));
        if (preg_match('/([\s_\-(])([A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})?)\)?$/', $name, $m) !== 1) {
            return null;
        }

        $code = strtolower($m[2]);
        $known = [...self::ENGLISH, ...self::INDIAN, ...self::FOREIGN];
        if (!in_array($code, $known, true)) {
            return null;
        }
        // "heart diagram it" is not Italian; "heart diagram-it" is.
        if (in_array($code, self::AMBIGUOUS, true) && !in_array($m[1], ['-', '_'], true)) {
            return null;
        }

        return $code;
    }

    /**
     * Whether a file is about what the phrase asks for, judged from the file's own words.
     *
     * The search engine returns anything that mentions the words anywhere, in the page's wikitext included, so "pH scale chart"
     * brings back a geologic time scale and a 1700s coastal chart. A file is accepted only when ALL of these hold:
     *   - at least 60% of the phrase's topical words appear anywhere in it (both of two, two of three, three of five...);
     *   - the title or descriptive categories carry at least half of them, because a word buried in a long description proves little;
     *   - at least one of those is DISTINCTIVE: "chart", "scale", "colour" and "map" are in a thousand titles and do not say which
     *     subject the file is about.
     * A phrase with no topical word at all (only "diagram", "photograph"...) cannot fail.
     *
     * @return array{ok:bool,hits:int,title_hits:int,needed:int}
     */
    public function relevance(string $term, string $titleAndCategories, string $description): array
    {
        $topical = $this->topicalWords($term);
        if ($topical === []) {
            return ['ok' => true, 'hits' => 0, 'title_hits' => 0, 'needed' => 0];
        }

        // Measured on real Commons answers (see the relevance lab in the commit message): 60% of the phrase anywhere and 50% of it in
        // the title or categories kept rusting nails and electrolysis apparatus and dropped brooches, uniforms and paper flowers.
        $count = count($topical);
        $needed = (int) ceil(0.6 * $count);
        $neededInTitle = (int) ceil(0.5 * $count);
        $strong = mb_strtolower($titleAndCategories);
        $all = $strong . ' ' . mb_strtolower($description);

        $hits = 0;
        $titleHits = 0;
        $distinctiveInTitle = 0;
        foreach ($topical as $word) {
            if ($this->mentions($all, $word)) {
                $hits++;
                if ($this->mentions($strong, $word)) {
                    $titleHits++;
                    $distinctiveInTitle += in_array($word, self::WEAK, true) ? 0 : 1;
                }
            }
        }

        // A phrase made only of weak words ("bar chart") has nothing distinctive to ask for.
        $onlyWeak = array_diff($topical, self::WEAK) === [];
        $ok = $hits >= $needed && $titleHits >= $neededInTitle && ($onlyWeak || $distinctiveInTitle >= 1);

        return ['ok' => $ok, 'hits' => $hits, 'title_hits' => $titleHits, 'needed' => $needed];
    }

    /**
     * Whether text mentions a word or another form of it: "cells" finds "cell", "photosynthesis" finds "photosynthetic". A word of
     * three letters or fewer ("pH", "gas") must stand alone, because a short stem is inside unrelated words ("ph" in "photograph").
     */
    private function mentions(string $text, string $word): bool
    {
        $length = mb_strlen($word);
        if ($length <= 3) {
            // Not after a dot either: "J.ph" is an abbreviated first name, not pH.
            return preg_match('/(?<![\p{L}\p{N}.])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', $text) === 1;
        }

        return str_contains($text, $length <= 8 ? mb_substr($word, 0, $length - 1) : mb_substr($word, 0, $length - 3));
    }

    /**
     * The searches to try for one phrase, longest first: Commons needs EVERY word to match, so a long phrase finds nothing where its
     * first words find the subject.
     *
     * Not WikimediaCommonsImageSearch::variants(), which drops every word under three letters. That silently removed "pH" from
     * "pH scale colour chart" and Commons answered with paper flowers: a subject that is not in the query cannot be recovered by any
     * filter afterwards. Here "pH" (and "AP", "GP") stay. Words that only dilute a search are left out: what KIND of picture is
     * wanted ("photograph", "labelled": rarely in a title) and generic teaching words ("types of", "effects of"). "diagram" stays,
     * because it is what separates a diagram from a photograph of the same thing.
     *
     * @return array<int,string>
     */
    public function queryForms(string $term): array
    {
        $dilute = ['photograph', 'photographs', 'photo', 'photos', 'picture', 'pictures', 'image', 'images', 'labelled', 'labeled', 'illustration', 'illustrations'];
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($term)) ?: [] as $w) {
            if (mb_strlen($w) >= 2 && !ctype_digit($w) && !in_array($w, self::STOPWORDS, true) && !in_array($w, self::GENERIC, true) && !in_array($w, $dilute, true)) {
                $words[$w] = $w;
            }
        }
        $words = array_values($words);
        if ($words === []) {
            return [];
        }

        $forms = [implode(' ', array_slice($words, 0, 5))];
        if (count($words) > 3) {
            $forms[] = implode(' ', array_slice($words, 0, 3));
        }
        if (count($words) > 2) {
            $forms[] = implode(' ', array_slice($words, 0, 2));
        }

        return array_values(array_unique($forms));
    }

    /** @return array<int,string> */
    public function topicalWords(string $term): array
    {
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($term)) ?: [] as $w) {
            // Two-letter words are kept ("pH", "AP") unless they are only digits or an ordinary word the stoplist drops.
            if (mb_strlen($w) >= 2 && !ctype_digit($w) && !in_array($w, self::STOPWORDS, true) && !in_array($w, self::KIND_WORDS, true) && !in_array($w, self::GENERIC, true)) {
                $words[$w] = $w;
            }
        }

        return array_values($words);
    }

    /**
     * What kind of picture the words say it is, or null. A wrong guess is worse than none: a diagram mislabelled as a photograph is
     * trusted by every later filter, whereas an empty kind simply asks the reviewer.
     */
    public function typeHint(string $fileWords, string $mime): ?string
    {
        // The file's TITLE AND CATEGORIES only. Not the search phrase (it says what was asked for, not what came back: a micrograph
        // found by a "diagram" query is still a micrograph), and not the description (an archaeology photo whose text mentions a
        // "cross-section" is not a diagram).
        $text = mb_strtolower($fileWords);
        $has = fn (string $pattern): bool => preg_match('/\b(' . $pattern . ')\b/', $text) === 1;

        return match (true) {
            $has('maps?|atlas') => 'map',
            $has('charts?|graphs?|histograms?|ogives?|pie chart|bar chart|frequency polygon') => 'chart_graph',
            $has('circuits?|ray diagrams?|apparatus|experimental set-?up|laboratory set-?up') => 'circuit_apparatus',
            $has('flow ?charts?|cycles?|food chains?|food webs?|life cycles?') => 'flowchart_process',
            $has('micrographs?|microscop\w*|x-?rays?|satellites?|telescopes?|nebulae?|histology|electron micrograph') => 'scientific_image',
            // Made pictures and objects of art. A photograph OF a temple, a fort or an artefact is a photograph, so those words are not here.
            $has('paintings?|miniatures?|sculptures?|manuscripts?|engravings?|lithographs?|woodcuts?|etchings?|coins?') => 'artwork',
            $has('diagrams?|schematics?|anatomy of|cross[- ]section') => 'labelled_diagram',
            // A JPEG with none of those words in its title, categories or description is, in practice, a photograph.
            $mime === 'image/jpeg' => 'photograph',
            default => null,
        };
    }

    /** One sentence of at most 250 characters saying what the file shows: Commons' own description when it has one, else its title. */
    private function altText(string $description, string $title): string
    {
        $description = trim($description);
        if ($description === '') {
            return mb_substr($title, 0, 250);
        }
        if (mb_strlen($description) <= 250) {
            return $description;
        }

        $cut = mb_substr($description, 0, 250);
        $sentence = mb_strrpos($cut, '. ');
        if ($sentence !== false && $sentence >= 40) {
            return mb_substr($cut, 0, $sentence + 1);
        }

        return mb_substr($cut, 0, 247) . '...';
    }

    private function title(string $objectName, string $fileTitle): string
    {
        $title = $objectName !== '' ? $objectName : (string) preg_replace('/\.[A-Za-z0-9]{2,5}$/', '', (string) preg_replace('/^File:/i', '', $fileTitle));

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', str_replace('_', ' ', $title))), 0, 255);
    }

    /** Descriptive categories only: housekeeping ones ("CC-BY-SA-3.0", "Uploaded with UploadWizard") say nothing about the picture. @return array<int,string> */
    private function categories(string $joined): array
    {
        return array_values(array_filter(
            $this->categoryNames($joined),
            fn (string $c) => mb_strlen($c) >= 3 && mb_strlen($c) <= 80 && preg_match(self::HOUSEKEEPING, $c) !== 1,
        ));
    }

    /** @return array<int,string> */
    private function categoryNames(string $joined): array
    {
        return array_values(array_filter(array_map('trim', explode('|', $joined)), 'strlen'));
    }

    /** @param array<int,string> $names */
    private function hasCategory(array $names, string $needle): bool
    {
        foreach ($names as $name) {
            if (str_contains(mb_strtolower($name), $needle)) {
                return true;
            }
        }

        return false;
    }

    /** Commons metadata is HTML ("<a href=...>Jane</a>"); a credit and a description are plain words. */
    private function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** @return array{ok:false,reason:string} */
    private function no(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}

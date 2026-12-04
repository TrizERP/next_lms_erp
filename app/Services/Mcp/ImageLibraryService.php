<?php

namespace App\Services\Mcp;

use App\Models\ImageLibrary\ImageAsset;
use App\Services\ImageLibrary\LicenseGate;
use Throwable;

/**
 * The Image Library as an agent sees it: what to search, what comes back, and what is never shown.
 *
 * WHO IS ASKING COMES FROM THE TOKEN, NEVER FROM THE ARGUMENTS
 *
 * The school is `McpRequestContext::$selectedInstituteId`, which the hydrator checked against the institutes the caller's
 * token grants. No argument names a school, and one that tries is listed back under `ignored_arguments` rather than
 * quietly obeyed or quietly dropped.
 *
 * THE SEARCH AND THE PRESENTER ARE THE LIBRARY'S OWN
 *
 * Filtering, ranking and URLs come from ImageSearchService and ImagePresenter through the reader; this class does not
 * search and does not build a URL. What it adds is a second lock: the reader is asked for `status = active` and the
 * requested use, and every card it hands back is checked again here. A picture that is not listed, belongs to another
 * school, or is not cleared for the use asked for (CC BY-SA and publisher-textbook pictures are deck-only) is dropped even
 * if a bug in a layer below let it through. The rule is stated once, in `visible()`, and the tests pin it.
 *
 * CREDITS ARE NEVER INVENTED
 *
 * `credit` is the attribution line the library stored when the picture was ingested or approved. A picture that needs a
 * credit but has none stored says so in `problems` instead of getting a made-up line; a wrong credit is worse than none.
 *
 * AN EMPTY ANSWER IS AN ANSWER
 *
 * `results: []` with a hint on how to widen is the normal outcome while the library is still filling, and it means exactly
 * that: nothing suitable is listed. A failure is a structured `ToolResult::failure`, never an exception that reaches the
 * agent, and it carries no SQL, path or host.
 */
class ImageLibraryService
{
    public const DEFAULT_LIMIT = 8;

    public const MAX_LIMIT = 20;

    public const MAX_QUERY_LENGTH = 200;

    public const MAX_MIN_WIDTH = 20000;

    public const USES = ['deck', 'video'];

    public const SEARCH_TOOL = 'image_library.search';

    public const GET_TOOL = 'image_library.get';

    /** Said once, in every answer: the credit and the no-edit rule are what keep a picture's licence true. */
    public const HOW_TO_USE = 'Credits: put each used picture\'s `credit` text, exactly as given, on the Credits slide (deck) or the '
        .'end-card (video); it is required when `credit_required` is true. A picture with `unmodified_only` true (CC BY-SA) must be '
        .'placed as it is: do not crop, recolour, annotate or write over it. Do not use a picture that has anything in `problems`. '
        .'`teacher_verified` means a teacher checked the facts it shows; `ai_checked` means only a model did, so prefer '
        .'teacher_verified for labelled diagrams, charts and maps. Pictures that are not public are served by short-lived signed '
        .'URLs: download the file when you build, do not store the link.';

    private const CURRICULUM_FILTERS = ['standard_id', 'subject_id', 'chapter_id', 'topic_id', 'concept_id'];

    private const SEARCH_ARGUMENTS = [
        'query', 'standard_id', 'subject_id', 'chapter_id', 'topic_id', 'concept_id',
        'image_type', 'style', 'min_width', 'use', 'limit',
    ];

    private const MAX_TOPICS_PER_HIT = 5;

    /**
     * @param  array{image_types?: array<int, string>, styles?: array<int, string>}|null  $vocabulary  the accepted keys, or null to read config/image_library.php
     */
    public function __construct(
        private readonly ImageLibraryReader $reader,
        private readonly ?array $vocabulary = null,
    ) {
    }

    /** @return array<int, string> */
    public function imageTypes(): array
    {
        return $this->vocabulary['image_types'] ?? array_keys((array) config('image_library.image_types', []));
    }

    /** @return array<int, string> */
    public function styles(): array
    {
        return $this->vocabulary['styles'] ?? array_keys((array) config('image_library.styles', []));
    }

    /**
     * Pictures that fit, best match first.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function search(McpRequestContext $context, array $arguments): array
    {
        $tenant = $context->selectedInstituteId;

        if ($tenant <= 0) {
            return $this->noInstitute(self::SEARCH_TOOL);
        }

        $errors = [];
        $query = $this->query($arguments['query'] ?? null, $errors);
        $curriculum = [];

        foreach (self::CURRICULUM_FILTERS as $field) {
            $id = $this->id($arguments[$field] ?? null, $field, $errors);

            if ($id !== null) {
                $curriculum[$field] = $id;
            }
        }

        $imageType = $this->choice($arguments['image_type'] ?? null, 'image_type', $this->imageTypes(), $errors);
        $style = $this->choice($arguments['style'] ?? null, 'style', $this->styles(), $errors);
        $use = $this->choice($arguments['use'] ?? null, 'use', self::USES, $errors) ?? 'deck';
        $minWidth = $this->minWidth($arguments['min_width'] ?? null, $errors);
        $limit = $this->limit($arguments['limit'] ?? null, $errors);

        if ($errors !== []) {
            return $this->invalid(self::SEARCH_TOOL, $errors);
        }

        $applied = array_filter(
            array_merge(['query' => $query], $curriculum, ['image_type' => $imageType, 'style' => $style, 'min_width' => $minWidth]),
            static fn ($value) => $value !== null
        );

        // Only the library's own filters; `status` and `scope` are pinned by the reader, not offered here.
        $filters = array_filter(
            ['q' => $query, 'image_type' => $imageType, 'style' => $style, 'min_width' => $minWidth, 'use' => $use, 'per_page' => $limit],
            static fn ($value) => $value !== null
        ) + $curriculum;

        try {
            $found = $this->reader->search($filters, $tenant);

            $results = [];

            foreach ((array) ($found['cards'] ?? []) as $card) {
                if (! $this->visible($card, $use)) {
                    continue;
                }

                $results[] = $this->hit($card) + ['matched_topics' => $this->topics($card, $curriculum, self::MAX_TOPICS_PER_HIT)];

                if (count($results) >= $limit) {
                    break;
                }
            }
        } catch (Throwable $exception) {
            return $this->unavailable(self::SEARCH_TOOL, $exception);
        }

        return [
            'success' => true,
            'use' => $use,
            'filters' => $applied,
            'count' => count($results),
            'total_matches' => (int) ($found['total'] ?? count($results)),
            'results' => $results,
            'hint' => $this->hint($results, $applied, $use),
            'how_to_use' => self::HOW_TO_USE,
        ] + $this->ignored($arguments, self::SEARCH_ARGUMENTS);
    }

    /**
     * One picture in full.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function get(McpRequestContext $context, array $arguments): array
    {
        $tenant = $context->selectedInstituteId;

        if ($tenant <= 0) {
            return $this->noInstitute(self::GET_TOOL);
        }

        $errors = [];
        $imageId = $this->id($arguments['image_id'] ?? null, 'image_id', $errors);

        if ($imageId === null && ! isset($errors['image_id'])) {
            $errors['image_id'] = 'is required: the `image_id` of a picture returned by image_library.search.';
        }

        if ($errors !== []) {
            return $this->invalid(self::GET_TOOL, $errors);
        }

        try {
            $detail = $this->reader->find($imageId, $tenant);

            // One answer for "does not exist", "not listed" and "another school's", so an id says nothing about its owner.
            if ($detail === null || ! $this->visible($detail, null)) {
                return ToolResult::failure(
                    self::GET_TOOL,
                    'No listed picture with this id is available to this institute.',
                    'IMAGE_NOT_FOUND',
                    ['image_id' => $imageId]
                );
            }

            $picture = $this->detail($detail);
        } catch (Throwable $exception) {
            return $this->unavailable(self::GET_TOOL, $exception);
        }

        return [
            'success' => true,
            'picture' => $picture,
            'how_to_use' => self::HOW_TO_USE,
        ] + $this->ignored($arguments, ['image_id']);
    }

    /**
     * The rule for what an agent may be shown, whatever the layers below returned.
     *
     * Listed (`active`), the caller's own or the platform's, and, when a use is named, cleared for that use.
     *
     * @param  array<string, mixed>  $card
     */
    private function visible(array $card, ?string $use): bool
    {
        if (($card['status'] ?? null) !== ImageAsset::STATUS_ACTIVE) {
            return false;
        }

        $own = ($card['is_own'] ?? false) === true;
        $platform = ($card['visibility'] ?? null) === ImageAsset::VISIBILITY_PLATFORM;

        if (! $own && ! $platform) {
            return false;
        }

        return match ($use) {
            'video' => ($card['allow_video'] ?? false) === true,
            'deck' => ($card['allow_deck'] ?? false) === true,
            default => true,
        };
    }

    /**
     * What every picture carries, in a search hit and in the full detail alike.
     *
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    private function hit(array $card): array
    {
        $credit = $this->text($card['attribution'] ?? null);
        $creditRequired = ($card['credit_required'] ?? false) === true;
        $url = $this->text($card['hd_url'] ?? null) ?? $this->text($card['url'] ?? null) ?? $this->text($card['preview_url'] ?? null);
        $accuracy = $this->text($card['accuracy_status'] ?? null);

        $problems = [];

        if ($creditRequired && $credit === null) {
            $problems[] = 'credit_text_missing';
        }

        if ($url === null) {
            $problems[] = 'no_fetchable_url';
        }

        return [
            'image_id' => (int) ($card['id'] ?? 0),
            'title' => $card['title'] ?? null,
            'alt_text' => $card['alt_text'] ?? null,
            'teaches' => $card['teaches'] ?? null,
            'image_type' => $card['image_type'] ?? null,
            'style' => $card['style'] ?? null,
            'width' => $card['width'] ?? null,
            'height' => $card['height'] ?? null,
            'thumbnail_url' => $card['thumbnail_url'] ?? null,
            // The full-HD copy (1920px longest edge) where one was made, else the original: what a slide or a 1080p frame needs.
            'url' => $url,
            // The untouched file, for the rare build that needs more than 1920px.
            'original_url' => $card['url'] ?? null,
            'licence' => $this->text($card['license_label'] ?? null) ?? $this->text($card['license_tier'] ?? null),
            'credit' => $credit,
            'credit_required' => $creditRequired,
            'unmodified_only' => ($card['license_tier'] ?? null) === LicenseGate::TIER_B_SA,
            'rights_note' => $card['rights_note'] ?? null,
            'allow_deck' => ($card['allow_deck'] ?? false) === true,
            'allow_video' => ($card['allow_video'] ?? false) === true,
            'accuracy_status' => $accuracy,
            'ai_checked' => in_array($accuracy, ['ai_checked', 'teacher_verified'], true),
            'teacher_verified' => $accuracy === 'teacher_verified',
            'problems' => $problems,
        ];
    }

    /**
     * The full picture: the hit's fields, the long description, every rendition and where it came from.
     *
     * Chosen field by field, not "everything the presenter has": the review history names staff and the licence ledger holds
     * the gate's internal reasoning, and neither is for an agent.
     *
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private function detail(array $detail): array
    {
        $provenance = (array) ($detail['provenance'] ?? []);

        return $this->hit($detail) + [
            'caption' => $detail['caption'] ?? null,
            'long_description' => $detail['long_description'] ?? null,
            'format' => $detail['format'] ?? null,
            'aspect_ratio' => $detail['aspect_ratio'] ?? null,
            'has_alpha' => (bool) ($detail['has_alpha'] ?? false),
            'background' => $detail['background'] ?? null,
            'has_text' => $detail['has_text'] ?? null,
            'depicts' => $detail['depicts'] ?? [],
            'keywords' => $detail['keywords_en'] ?? [],
            'sensitivity_tags' => $detail['sensitivity_tags'] ?? [],
            // A rendition that was never made falls back to the original, exactly as the presenter does.
            'renditions' => [
                'thumbnail' => $detail['thumbnail_url'] ?? null,
                'preview' => $detail['preview_url'] ?? null,
                'hd' => $detail['hd_url'] ?? null,
                'original' => $detail['url'] ?? null,
            ],
            'source_url' => $detail['source_url'] ?? null,
            'source' => [
                'licence_code' => $provenance['license_code'] ?? null,
                'licence_url' => $provenance['license_url'] ?? null,
                'creator' => $provenance['creator'] ?? null,
                'creator_url' => $provenance['creator_url'] ?? null,
                'ai_generated' => $provenance['ai_generated'] ?? null,
                'verification_status' => $provenance['verification_status'] ?? null,
            ],
            'topics' => $this->topics($detail, [], null),
        ];
    }

    /**
     * The topics a picture teaches, narrowed to the curriculum filters that were asked for.
     *
     * One entry per topic, with its concepts listed, because a picture aligned to twelve concepts of one topic is one topic.
     * The filters are checked against the SAME alignment row, as the search does.
     *
     * @param  array<string, mixed>  $card
     * @param  array<string, int>  $wanted
     * @return array<int, array<string, mixed>>
     */
    private function topics(array $card, array $wanted, ?int $max): array
    {
        $grouped = [];

        foreach ((array) ($card['curriculum'] ?? []) as $row) {
            foreach ($wanted as $column => $value) {
                if ((int) ($row[$column] ?? 0) !== $value) {
                    continue 2;
                }
            }

            $key = implode(':', [(int) ($row['standard_id'] ?? 0), (int) ($row['subject_id'] ?? 0), (int) ($row['chapter_id'] ?? 0), (int) ($row['topic_id'] ?? 0)]);

            $grouped[$key] ??= [
                'standard_id' => $row['standard_id'] ?? null,
                'standard' => $row['standard'] ?? null,
                'subject_id' => $row['subject_id'] ?? null,
                'subject' => $row['subject'] ?? null,
                'chapter_id' => $row['chapter_id'] ?? null,
                'chapter' => $row['chapter'] ?? null,
                'topic_id' => $row['topic_id'] ?? null,
                'topic' => $row['topic'] ?? null,
                'relevance' => $row['relevance'] ?? null,
                'concept_ids' => [],
            ];

            if (! empty($row['concept_id'])) {
                $grouped[$key]['concept_ids'][] = (int) $row['concept_id'];
            }
        }

        $topics = array_values($grouped);

        return $max === null ? $topics : array_slice($topics, 0, $max);
    }

    /**
     * What to try when nothing came back, or a caution when something did but was not a match.
     *
     * @param  array<int, array<string, mixed>>  $results
     * @param  array<string, mixed>  $applied
     */
    private function hint(array $results, array $applied, string $use): ?string
    {
        $curriculum = array_intersect_key($applied, array_flip(self::CURRICULUM_FILTERS));

        if ($results !== []) {
            return $curriculum === [] && ! isset($applied['query'])
                ? 'No query or curriculum filter was given, so these are the most-used pictures, not matches for a topic.'
                : null;
        }

        if ($applied === []) {
            return 'The library has no listed picture cleared for '.$use.' yet. Nothing is wrong with the request. Do not invent a '
                .'picture or a URL: use another visual, or leave the slide without one.';
        }

        // The filters that cut the most come first: a size or look is dropped before a chapter, a chapter before a subject.
        $steps = [];

        foreach (['min_width', 'style', 'image_type', 'concept_id', 'topic_id', 'chapter_id', 'subject_id', 'standard_id'] as $field) {
            if (isset($applied[$field])) {
                $steps[] = 'drop `'.$field.'`';
            }
        }

        if (isset($applied['query'])) {
            $steps[] = 'use fewer or simpler words in `query`';
        }

        $hint = 'No listed picture matched. Widen one step at a time: '.implode(', then ', $steps).'.';

        if ($use === 'video') {
            $hint .= ' `use=video` leaves out CC BY-SA and publisher-textbook pictures; the same search with `use=deck` may find more.';
        }

        return $hint.' If it is still empty, the library has nothing suitable yet: do not invent a picture or a URL.';
    }

    /**
     * Arguments nobody reads, listed back so a caller does not believe one was obeyed (a tenant, above all).
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<int, string>  $known
     * @return array<string, array<int, string>>
     */
    private function ignored(array $arguments, array $known): array
    {
        $extra = array_values(array_map('strval', array_diff(array_keys($arguments), $known)));

        return $extra === [] ? [] : ['ignored_arguments' => $extra];
    }

    // ---- reading the arguments --------------------------------------------------------------------------------------------

    /** @param array<string, string> $errors */
    private function query(mixed $value, array &$errors): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            $errors['query'] = 'must be a string.';

            return null;
        }

        $text = trim($value);

        if ($text === '') {
            return null;
        }

        if (mb_strlen($text) > self::MAX_QUERY_LENGTH) {
            $errors['query'] = 'is too long: at most '.self::MAX_QUERY_LENGTH.' characters.';

            return null;
        }

        // The library searches words of two letters or more; a query of none would be ignored and return unrelated pictures.
        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [], static fn ($word) => mb_strlen($word) >= 2);

        if ($words === []) {
            $errors['query'] = 'needs at least one word of two or more letters.';

            return null;
        }

        return $text;
    }

    /** @param array<string, string> $errors */
    private function id(mixed $value, string $field, array &$errors): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $id = $this->whole($value);

        if ($id === null || $id < 1) {
            $errors[$field] = 'must be a whole number of 1 or more.';

            return null;
        }

        return $id;
    }

    /**
     * @param  array<int, string>  $allowed
     * @param  array<string, string>  $errors
     */
    private function choice(mixed $value, string $field, array $allowed, array &$errors): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $key = is_string($value) ? strtolower(trim($value)) : null;

        if ($key === null || ! in_array($key, $allowed, true)) {
            $errors[$field] = 'must be one of: '.implode(', ', $allowed).'.';

            return null;
        }

        return $key;
    }

    /** @param array<string, string> $errors */
    private function minWidth(mixed $value, array &$errors): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $width = $this->whole($value);

        if ($width === null || $width < 0 || $width > self::MAX_MIN_WIDTH) {
            $errors['min_width'] = 'must be a whole number of pixels from 0 to '.self::MAX_MIN_WIDTH.'.';

            return null;
        }

        return $width === 0 ? null : $width;
    }

    /**
     * A number is clamped, not refused: "give me 50" means "as many as you will", and the answer says how many it is.
     *
     * @param  array<string, string>  $errors
     */
    private function limit(mixed $value, array &$errors): int
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_LIMIT;
        }

        $limit = $this->whole($value);

        if ($limit === null) {
            $errors['limit'] = 'must be a whole number from 1 to '.self::MAX_LIMIT.'.';

            return self::DEFAULT_LIMIT;
        }

        return max(1, min($limit, self::MAX_LIMIT));
    }

    /** A whole number given as an integer, an integral float or a string of digits; anything else is not one. */
    private function whole(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) && is_finite($value) && abs($value) < 1.0e9 && floor($value) === $value) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/^\s*-?\d{1,9}\s*$/', $value) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    private function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    // ---- answers that are not pictures ------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function noInstitute(string $tool): array
    {
        return ToolResult::failure($tool, 'No institute is selected for this request, and the library is read per institute.', 'NO_INSTITUTE');
    }

    /**
     * @param  array<string, string>  $errors  argument => what is wrong with it
     * @return array<string, mixed>
     */
    private function invalid(string $tool, array $errors): array
    {
        return ToolResult::failure($tool, 'Some arguments were not accepted, so nothing was searched.', 'INVALID_ARGUMENT', ['errors' => $errors]);
    }

    /** @return array<string, mixed> */
    private function unavailable(string $tool, Throwable $exception): array
    {
        // Logged for the people who run this; the caller gets no SQL, path or host. Logging must never cost the answer.
        try {
            report($exception);
        } catch (Throwable) {
            //
        }

        return ToolResult::failure(
            $tool,
            'The Image Library could not be read just now. This is not a finding that no picture exists: try again shortly.',
            'IMAGE_LIBRARY_UNAVAILABLE'
        );
    }
}

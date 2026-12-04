<?php

namespace Tests\Unit;

use App\Mcp\AbstractMcpTool;
use App\Mcp\Tools\ImageLibraryGetTool;
use App\Mcp\Tools\ImageLibrarySearchTool;
use App\Providers\McpServiceProvider;
use App\Services\Mcp\ImageLibraryReader;
use App\Services\Mcp\ImageLibraryService;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Auth\Access\AuthorizationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use RuntimeException;
use Throwable;

/**
 * The two Image Library agent tools: what they accept, what they refuse to show, and what they say when there is nothing or
 * something broke. A fake reader stands in for the library, so no query runs. Plain PHPUnit TestCase on purpose: phpunit.xml
 * points at the live shared database.
 *
 * The fake reader IGNORES the filters it is given and returns whatever it was loaded with. That is the point: the tools'
 * second lock (listed, this school's or the platform's, cleared for the use) has to hold even if a layer below let a picture
 * through, and a reader that filtered for itself would prove nothing.
 */
class ImageLibraryMcpToolsTest extends TestCase
{
    private const TENANT = 7;

    // ---- fixtures ---------------------------------------------------------------------------------------------------------

    /** A card as ImagePresenter::cards() builds it: a listed, platform-owned CC BY picture of the heart, usable in both. */
    private function card(array $over = []): array
    {
        return array_merge([
            'id' => 1,
            'title' => 'Human heart, labelled',
            'caption' => 'Front view',
            'alt_text' => 'Labelled diagram of the human heart',
            'teaches' => 'The four chambers and the valves of the heart',
            'image_type' => 'labelled_diagram',
            'style' => 'schematic',
            'format' => 'png',
            'width' => 2400,
            'height' => 1800,
            'aspect_ratio' => 1.333,
            'has_alpha' => false,
            'status' => 'active',
            'visibility' => 'platform',
            'accuracy_status' => 'teacher_verified',
            'license_tier' => 'B',
            'license_label' => 'CC BY 4.0',
            'allow_deck' => true,
            'allow_video' => true,
            'credit_required' => true,
            'attribution' => '"Human heart" by A. Author, CC BY 4.0.',
            'rights_note' => 'CC BY: credit required.',
            'is_own' => false,
            'thumbnail_url' => 'thumb-1',
            'preview_url' => 'preview-1',
            'hd_url' => 'hd-1',
            'url' => 'original-1',
            'curriculum' => [
                ['standard_id' => 43, 'standard' => '10', 'subject_id' => 5, 'subject' => 'Science', 'chapter_id' => 9, 'chapter' => 'Life Processes', 'topic_id' => 5, 'topic' => 'Circulation', 'concept_id' => 51, 'relevance' => 'primary'],
            ],
        ], $over);
    }

    /** A deck-only picture: CC BY-SA, which the library never lets into a video. */
    private function deckOnly(int $id = 2): array
    {
        return $this->card([
            'id' => $id,
            'title' => 'Heart, share-alike',
            'license_tier' => 'B-SA',
            'license_label' => 'CC BY-SA 4.0',
            'allow_video' => false,
        ]);
    }

    /** A detail as ImagePresenter::detail() builds it: the card plus what only the detail view reads, including what must not leak. */
    private function detail(array $over = []): array
    {
        return $this->card($over) + [
            'long_description' => 'A front view of the heart showing the right and left atria and ventricles.',
            'keywords_en' => ['heart', 'circulation'],
            'depicts' => ['heart'],
            'background' => 'white',
            'has_text' => true,
            'sensitivity_tags' => ['human_anatomy'],
            'source_url' => 'source-page-1',
            'usage_count' => 41,
            'provenance' => [
                'license_code' => 'CC BY 4.0',
                'license_url' => 'licence-page',
                'license_decision' => 'allow',
                'license_reason' => 'CC BY',
                'creator' => 'A. Author',
                'creator_url' => 'creator-page',
                'unmodified_only' => false,
                'verification_status' => 'verified',
                'ai_generated' => false,
                'third_party_flags' => [],
            ],
            'history' => [['action' => 'approved', 'by' => 'A Reviewer']],
        ];
    }

    private function context(int $institute = self::TENANT, string $role = 'staff', bool $admin = false): McpRequestContext
    {
        return new McpRequestContext(
            userId: 5,
            role: $role,
            selectedInstituteId: $institute,
            allowedInstituteIds: [$institute],
            userProfileId: null,
            clientId: null,
            academicYear: 2026,
            termId: null,
            isAdmin: $admin,
            isStudent: $role === 'student',
        );
    }

    /** @param array<int, array<string, mixed>> $cards */
    private function service(array $cards = [], ?array $detail = null, ?Throwable $failure = null): array
    {
        $reader = new ImageLibraryFakeReader($cards, $detail, $failure);

        return [new ImageLibraryService($reader, ['image_types' => ['labelled_diagram', 'map', 'photograph'], 'styles' => ['schematic', 'cartoon']]), $reader];
    }

    // ---- use: video leaves out what is deck-only --------------------------------------------------------------------------

    public function test_use_video_excludes_a_deck_only_picture_even_if_the_library_returned_it(): void
    {
        [$service, $reader] = $this->service([$this->card(['id' => 1]), $this->deckOnly(2)]);

        $answer = $service->search($this->context(), ['query' => 'heart', 'use' => 'video']);

        $this->assertTrue($answer['success']);
        $this->assertSame([1], array_column($answer['results'], 'image_id'));
        $this->assertSame('video', $answer['use']);
        $this->assertSame('video', $reader->searches[0]['filters']['use'], 'the library was not asked for video pictures');
    }

    public function test_use_defaults_to_deck_and_keeps_a_deck_only_picture(): void
    {
        [$service, $reader] = $this->service([$this->card(['id' => 1]), $this->deckOnly(2)]);

        $answer = $service->search($this->context(), ['query' => 'heart']);

        $this->assertSame('deck', $answer['use']);
        $this->assertSame('deck', $reader->searches[0]['filters']['use']);
        $this->assertSame([1, 2], array_column($answer['results'], 'image_id'));
        $this->assertTrue($answer['results'][1]['unmodified_only'], 'CC BY-SA must be marked as not to be altered');
        $this->assertFalse($answer['results'][1]['allow_video']);
    }

    public function test_a_picture_not_cleared_for_decks_is_dropped_from_a_deck_search(): void
    {
        [$service] = $this->service([$this->card(['id' => 1, 'allow_deck' => false]), $this->card(['id' => 2])]);

        $answer = $service->search($this->context(), ['query' => 'heart', 'use' => 'deck']);

        $this->assertSame([2], array_column($answer['results'], 'image_id'));
    }

    // ---- who may see what -------------------------------------------------------------------------------------------------

    public function test_the_tenant_is_the_verified_context_never_an_argument(): void
    {
        [$service, $reader] = $this->service([$this->card()]);

        $answer = $service->search($this->context(7), [
            'query' => 'heart',
            'sub_institute_id' => 999,
            'institute_id' => 5,
            'tenant' => 'other',
        ]);

        $this->assertSame(7, $reader->searches[0]['tenant']);
        $this->assertSame(['query' => 'heart'], $answer['filters']);
        $this->assertSame(['q', 'use', 'per_page'], array_keys($reader->searches[0]['filters']), 'no tenant key reached the library');
        $this->assertSame(['sub_institute_id', 'institute_id', 'tenant'], $answer['ignored_arguments'], 'a tenant argument must be reported as ignored, not obeyed');
    }

    public function test_get_also_reads_the_tenant_from_the_context(): void
    {
        [$service, $reader] = $this->service([], $this->detail());

        $answer = $service->get($this->context(12), ['image_id' => 1, 'sub_institute_id' => 999]);

        $this->assertSame([['id' => 1, 'tenant' => 12]], $reader->finds);
        $this->assertSame(['sub_institute_id'], $answer['ignored_arguments']);
    }

    public function test_a_request_with_no_selected_institute_reads_nothing(): void
    {
        [$service, $reader] = $this->service([$this->card()], $this->detail());

        $search = $service->search($this->context(0), ['query' => 'heart']);
        $get = $service->get($this->context(0), ['image_id' => 1]);

        $this->assertFalse($search['success']);
        $this->assertSame('NO_INSTITUTE', $search['error']['code']);
        $this->assertSame('NO_INSTITUTE', $get['error']['code']);
        $this->assertSame([], $reader->searches);
        $this->assertSame([], $reader->finds);
    }

    public function test_another_schools_private_picture_and_anything_not_listed_is_never_returned(): void
    {
        [$service] = $this->service([
            $this->card(['id' => 1]),
            $this->card(['id' => 2, 'visibility' => 'tenant_private', 'is_own' => false]),
            $this->card(['id' => 3, 'status' => 'candidate']),
            $this->card(['id' => 4, 'status' => 'quarantine', 'is_own' => true, 'visibility' => 'tenant_private']),
            $this->card(['id' => 5, 'status' => 'takedown']),
            $this->card(['id' => 6, 'visibility' => 'tenant_private', 'is_own' => true]),
        ]);

        $answer = $service->search($this->context(), ['query' => 'heart']);

        $this->assertSame([1, 6], array_column($answer['results'], 'image_id'), "only the platform's listed picture and this school's own listed one");
    }

    public function test_get_answers_a_private_a_unlisted_and_a_missing_picture_the_same_way(): void
    {
        $missing = $this->service([], null)[0]->get($this->context(), ['image_id' => 1]);
        $private = $this->service([], $this->detail(['visibility' => 'tenant_private', 'is_own' => false]))[0]->get($this->context(), ['image_id' => 1]);
        $unlisted = $this->service([], $this->detail(['status' => 'candidate']))[0]->get($this->context(), ['image_id' => 1]);

        foreach ([$missing, $private, $unlisted] as $answer) {
            $this->assertFalse($answer['success']);
            $this->assertSame('IMAGE_NOT_FOUND', $answer['error']['code']);
            $this->assertArrayNotHasKey('picture', $answer);
        }

        $this->assertSame($missing['message'], $private['message'], 'an id must not say who owns it');
        $this->assertSame($missing['message'], $unlisted['message']);
    }

    // ---- limit ------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: mixed, 1: int}> */
    public static function limits(): array
    {
        return [
            'absent' => [null, 8],
            'empty string' => ['', 8],
            'zero' => [0, 1],
            'negative' => [-5, 1],
            'one' => [1, 1],
            'in range' => [5, 5],
            'digit string' => ['7', 7],
            'the maximum' => [20, 20],
            'over the maximum' => [21, 20],
            'far over' => [500, 20],
            'far over as text' => ['500', 20],
            'a whole float' => [4.0, 4],
        ];
    }

    #[DataProvider('limits')]
    public function test_limit_is_clamped_to_one_to_twenty_with_eight_as_the_default(mixed $given, int $expected): void
    {
        [$service, $reader] = $this->service();

        $service->search($this->context(), ['query' => 'heart', 'limit' => $given]);

        $this->assertSame($expected, $reader->searches[0]['filters']['per_page']);
    }

    public function test_no_more_than_the_limit_is_returned_even_if_the_library_returns_more(): void
    {
        $cards = array_map(fn (int $id) => $this->card(['id' => $id]), range(1, 30));
        [$service] = $this->service($cards);

        $this->assertCount(3, $service->search($this->context(), ['query' => 'heart', 'limit' => 3])['results']);
        $this->assertCount(8, $service->search($this->context(), ['query' => 'heart'])['results']);
        $this->assertCount(20, $service->search($this->context(), ['query' => 'heart', 'limit' => 1000])['results']);
    }

    // ---- what a hit says --------------------------------------------------------------------------------------------------

    public function test_a_hit_carries_everything_an_agent_needs_to_choose_and_to_credit(): void
    {
        [$service] = $this->service([$this->card()]);

        $hit = $service->search($this->context(), ['query' => 'heart', 'topic_id' => 5])['results'][0];

        $this->assertSame([
            'image_id', 'title', 'alt_text', 'teaches', 'image_type', 'style', 'width', 'height', 'thumbnail_url', 'url', 'original_url',
            'licence', 'credit', 'credit_required', 'unmodified_only', 'rights_note', 'allow_deck', 'allow_video',
            'accuracy_status', 'ai_checked', 'teacher_verified', 'problems', 'matched_topics',
        ], array_keys($hit));

        $this->assertSame(1, $hit['image_id']);
        $this->assertSame('hd-1', $hit['url'], 'the full-HD copy, exactly as the presenter produced it');
        $this->assertSame('original-1', $hit['original_url']);
        $this->assertSame('thumb-1', $hit['thumbnail_url']);
        $this->assertSame('CC BY 4.0', $hit['licence']);
        $this->assertSame('"Human heart" by A. Author, CC BY 4.0.', $hit['credit']);
        $this->assertTrue($hit['credit_required']);
        $this->assertFalse($hit['unmodified_only']);
        $this->assertSame([], $hit['problems']);
    }

    public function test_the_url_falls_back_hd_then_original_then_preview_and_is_never_made_up(): void
    {
        [$service] = $this->service([
            $this->card(['id' => 1, 'hd_url' => null]),
            $this->card(['id' => 2, 'hd_url' => null, 'url' => null]),
            $this->card(['id' => 3, 'hd_url' => null, 'url' => null, 'preview_url' => null]),
        ]);

        $hits = $service->search($this->context(), ['query' => 'heart'])['results'];

        $this->assertSame('original-1', $hits[0]['url']);
        $this->assertSame('preview-1', $hits[1]['url']);
        $this->assertNull($hits[2]['url']);
        $this->assertSame(['no_fetchable_url'], $hits[2]['problems'], 'a picture nobody can fetch is flagged, not hidden');
    }

    public function test_a_credit_that_is_required_but_not_stored_is_flagged_not_invented(): void
    {
        [$service] = $this->service([
            $this->card(['id' => 1, 'attribution' => null]),
            $this->card(['id' => 2, 'attribution' => null, 'credit_required' => false, 'license_tier' => 'A', 'license_label' => 'CC0']),
        ]);

        $hits = $service->search($this->context(), ['query' => 'heart'])['results'];

        $this->assertNull($hits[0]['credit']);
        $this->assertSame(['credit_text_missing'], $hits[0]['problems']);
        $this->assertSame([], $hits[1]['problems'], 'a public-domain picture needs no credit line');
    }

    public function test_the_accuracy_flags_say_who_checked(): void
    {
        [$service] = $this->service([
            $this->card(['id' => 1, 'accuracy_status' => 'teacher_verified']),
            $this->card(['id' => 2, 'accuracy_status' => 'ai_checked']),
            $this->card(['id' => 3, 'accuracy_status' => 'unreviewed']),
        ]);

        $hits = $service->search($this->context(), ['query' => 'heart'])['results'];

        $this->assertSame([[true, true], [true, false], [false, false]], array_map(fn ($h) => [$h['ai_checked'], $h['teacher_verified']], $hits));
        $this->assertSame('unreviewed', $hits[2]['accuracy_status']);
    }

    public function test_matched_topics_are_the_alignments_the_filters_asked_for_grouped_by_topic(): void
    {
        $row = fn (int $topic, int $concept, string $name) => [
            'standard_id' => 43, 'standard' => '10', 'subject_id' => 5, 'subject' => 'Science', 'chapter_id' => 9, 'chapter' => 'Life Processes',
            'topic_id' => $topic, 'topic' => $name, 'concept_id' => $concept, 'relevance' => 'primary',
        ];
        [$service] = $this->service([$this->card(['curriculum' => [$row(5, 51, 'Circulation'), $row(5, 52, 'Blood vessels'), $row(6, 61, 'Excretion')]])]);

        $narrowed = $service->search($this->context(), ['topic_id' => 5])['results'][0]['matched_topics'];
        $everything = $service->search($this->context(), ['query' => 'heart'])['results'][0]['matched_topics'];

        $this->assertCount(1, $narrowed);
        $this->assertSame('Circulation', $narrowed[0]['topic']);
        $this->assertSame([51, 52], $narrowed[0]['concept_ids'], 'two concepts of one topic are one topic');
        $this->assertSame('Life Processes', $narrowed[0]['chapter']);
        $this->assertSame(['Circulation', 'Excretion'], array_column($everything, 'topic'));
    }

    public function test_the_applied_filters_and_the_credit_rule_are_echoed_in_every_answer(): void
    {
        [$service] = $this->service([$this->card()]);

        $answer = $service->search($this->context(), ['query' => '  heart ', 'chapter_id' => '9', 'image_type' => 'Labelled_Diagram', 'min_width' => 0]);

        $this->assertSame(['query' => 'heart', 'chapter_id' => 9, 'image_type' => 'labelled_diagram'], $answer['filters'], 'normalised, with empty ones left out');
        $this->assertSame(1, $answer['count']);
        $this->assertSame(1, $answer['total_matches']);
        $this->assertStringContainsString('Credits slide', $answer['how_to_use']);
        $this->assertStringContainsString('CC BY-SA', $answer['how_to_use']);
        $this->assertNull($answer['hint'], 'a real match needs no hint');
    }

    public function test_the_filters_reach_the_library_as_its_own_search_arguments(): void
    {
        [$service, $reader] = $this->service();

        $service->search($this->context(), [
            'query' => 'heart', 'standard_id' => 43, 'subject_id' => '5', 'chapter_id' => 9, 'topic_id' => 5, 'concept_id' => 51,
            'image_type' => 'labelled_diagram', 'style' => 'schematic', 'min_width' => 1280, 'use' => 'deck', 'limit' => 4,
        ]);

        $this->assertSame([
            'q' => 'heart', 'image_type' => 'labelled_diagram', 'style' => 'schematic', 'min_width' => 1280, 'use' => 'deck', 'per_page' => 4,
            'standard_id' => 43, 'subject_id' => 5, 'chapter_id' => 9, 'topic_id' => 5, 'concept_id' => 51,
        ], $reader->searches[0]['filters']);
    }

    // ---- an empty answer is an answer -------------------------------------------------------------------------------------

    public function test_nothing_found_is_results_empty_with_a_hint_to_widen(): void
    {
        [$service] = $this->service([]);

        $answer = $service->search($this->context(), ['query' => 'mitochondria', 'chapter_id' => 9, 'image_type' => 'labelled_diagram']);

        $this->assertTrue($answer['success']);
        $this->assertSame([], $answer['results']);
        $this->assertSame(0, $answer['count']);
        $this->assertSame(0, $answer['total_matches']);
        $this->assertIsString($answer['hint']);
        $this->assertStringContainsString('drop `image_type`', $answer['hint']);
        $this->assertStringContainsString('drop `chapter_id`', $answer['hint']);
        $this->assertStringContainsString('fewer or simpler words', $answer['hint']);
        $this->assertLessThan(strpos($answer['hint'], 'drop `chapter_id`'), strpos($answer['hint'], 'drop `image_type`'), 'the type goes before the chapter');
        $this->assertStringContainsString('do not invent', $answer['hint']);
        $this->assertArrayHasKey('how_to_use', $answer);
        $this->assertArrayNotHasKey('error', $answer);
    }

    public function test_an_empty_video_search_says_a_deck_search_may_find_more(): void
    {
        [$service] = $this->service([]);

        $answer = $service->search($this->context(), ['query' => 'heart', 'use' => 'video']);

        $this->assertStringContainsString('use=deck', $answer['hint']);
    }

    public function test_an_empty_library_with_no_filters_still_answers_plainly(): void
    {
        [$service] = $this->service([]);

        $answer = $service->search($this->context(), []);

        $this->assertSame([], $answer['results']);
        $this->assertStringContainsString('no listed picture', $answer['hint']);
        $this->assertStringContainsString('Do not invent', $answer['hint']);
    }

    public function test_when_everything_returned_is_dropped_the_answer_is_empty_not_an_error(): void
    {
        [$service] = $this->service([$this->deckOnly(2)]);

        $answer = $service->search($this->context(), ['query' => 'heart', 'use' => 'video']);

        $this->assertTrue($answer['success']);
        $this->assertSame([], $answer['results']);
        $this->assertNotNull($answer['hint']);
    }

    public function test_a_search_with_nothing_to_search_for_says_it_is_not_a_match(): void
    {
        [$service] = $this->service([$this->card()]);

        $answer = $service->search($this->context(), []);

        $this->assertCount(1, $answer['results']);
        $this->assertStringContainsString('most-used', $answer['hint']);
    }

    // ---- errors are structured --------------------------------------------------------------------------------------------

    public function test_a_library_failure_is_a_structured_error_with_nothing_internal_in_it(): void
    {
        $failure = new RuntimeException('SQLSTATE[HY000] [2002] Connection refused (db-internal.example:3306) in /var/www/app/secret.php');
        [$service] = $this->service([], null, $failure);

        foreach ([
            $service->search($this->context(), ['query' => 'heart']),
            $service->get($this->context(), ['image_id' => 1]),
        ] as $answer) {
            $this->assertFalse($answer['success']);
            $this->assertSame('IMAGE_LIBRARY_UNAVAILABLE', $answer['error']['code']);
            $this->assertIsString($answer['message']);
            $this->assertNull($answer['data']);
            $this->assertArrayNotHasKey('results', $answer);

            $json = json_encode($answer, JSON_THROW_ON_ERROR);
            foreach (['SQLSTATE', 'db-internal', 'secret.php', '/var/www', 'trace', 'RuntimeException'] as $leak) {
                $this->assertStringNotContainsString($leak, $json, "the error leaked {$leak}");
            }
        }
    }

    public function test_an_error_names_the_tool_so_an_agent_can_tell_which_call_failed(): void
    {
        [$service] = $this->service();

        $this->assertSame('image_library.search', $service->search($this->context(), ['style' => 'nope'])['tool']);
        $this->assertSame('image_library.get', $service->get($this->context(), [])['tool']);
    }

    // ---- parameter validation ---------------------------------------------------------------------------------------------

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badSearchArguments(): array
    {
        return [
            'unknown image type' => [['image_type' => 'hologram'], 'image_type'],
            'image type of the wrong kind' => [['image_type' => ['map']], 'image_type'],
            'unknown style' => [['style' => 'oil_on_canvas'], 'style'],
            'unknown use' => [['use' => 'print'], 'use'],
            'zero id' => [['standard_id' => 0], 'standard_id'],
            'negative id' => [['chapter_id' => -4], 'chapter_id'],
            'text id' => [['topic_id' => 'abc'], 'topic_id'],
            'fractional id' => [['concept_id' => 1.5], 'concept_id'],
            'boolean id' => [['subject_id' => true], 'subject_id'],
            'negative width' => [['min_width' => -1], 'min_width'],
            'absurd width' => [['min_width' => 99999], 'min_width'],
            'text width' => [['min_width' => 'wide'], 'min_width'],
            'text limit' => [['limit' => 'many'], 'limit'],
            'fractional limit' => [['limit' => 2.5], 'limit'],
            'list query' => [['query' => ['heart']], 'query'],
            'query too long' => [['query' => str_repeat('heart ', 40)], 'query'],
            'query of no searchable word' => [['query' => 'a b ?'], 'query'],
        ];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('badSearchArguments')]
    public function test_a_bad_search_argument_is_refused_by_name_and_nothing_is_searched(array $arguments, string $field): void
    {
        [$service, $reader] = $this->service([$this->card()]);

        $answer = $service->search($this->context(), $arguments);

        $this->assertFalse($answer['success']);
        $this->assertSame('INVALID_ARGUMENT', $answer['error']['code']);
        $this->assertArrayHasKey($field, $answer['error']['details']['errors']);
        $this->assertSame([], $reader->searches, 'a refused call must not touch the library');
    }

    public function test_every_bad_argument_is_reported_at_once(): void
    {
        [$service] = $this->service();

        $answer = $service->search($this->context(), ['image_type' => 'x', 'style' => 'y', 'limit' => 'z']);

        $this->assertSame(['image_type', 'style', 'limit'], array_keys($answer['error']['details']['errors']));
        $this->assertStringContainsString('labelled_diagram, map, photograph', $answer['error']['details']['errors']['image_type'], 'the allowed values are listed');
    }

    public function test_a_good_argument_is_not_refused_for_its_spelling(): void
    {
        [$service, $reader] = $this->service();

        $answer = $service->search($this->context(), ['image_type' => ' MAP ', 'style' => 'Cartoon', 'use' => 'VIDEO', 'topic_id' => ' 5 ', 'query' => 'pH']);

        $this->assertTrue($answer['success']);
        $this->assertSame('map', $reader->searches[0]['filters']['image_type']);
        $this->assertSame('cartoon', $reader->searches[0]['filters']['style']);
        $this->assertSame('video', $reader->searches[0]['filters']['use']);
        $this->assertSame(5, $reader->searches[0]['filters']['topic_id']);
        $this->assertSame('pH', $reader->searches[0]['filters']['q'], 'a two-letter word is searchable');
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badGetArguments(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['image_id' => '']],
            'zero' => [['image_id' => 0]],
            'negative' => [['image_id' => -3]],
            'text' => [['image_id' => 'heart']],
            'list' => [['image_id' => [1]]],
        ];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('badGetArguments')]
    public function test_get_needs_a_real_image_id(array $arguments): void
    {
        [$service, $reader] = $this->service([], $this->detail());

        $answer = $service->get($this->context(), $arguments);

        $this->assertFalse($answer['success']);
        $this->assertSame('INVALID_ARGUMENT', $answer['error']['code']);
        $this->assertArrayHasKey('image_id', $answer['error']['details']['errors']);
        $this->assertSame([], $reader->finds);
    }

    // ---- get --------------------------------------------------------------------------------------------------------------

    public function test_get_returns_the_full_picture_without_the_review_history_or_the_licence_ledger(): void
    {
        [$service] = $this->service([], $this->detail());

        $answer = $service->get($this->context(), ['image_id' => '1']);

        $this->assertTrue($answer['success']);
        $picture = $answer['picture'];

        $this->assertSame(1, $picture['image_id']);
        $this->assertSame('A front view of the heart showing the right and left atria and ventricles.', $picture['long_description']);
        $this->assertSame([
            'thumbnail' => 'thumb-1', 'preview' => 'preview-1', 'hd' => 'hd-1', 'original' => 'original-1',
        ], $picture['renditions']);
        $this->assertSame('source-page-1', $picture['source_url']);
        $this->assertSame('A. Author', $picture['source']['creator']);
        $this->assertSame('CC BY 4.0', $picture['source']['licence_code']);
        $this->assertSame('"Human heart" by A. Author, CC BY 4.0.', $picture['credit']);
        $this->assertSame(['Circulation'], array_column($picture['topics'], 'topic'));
        $this->assertSame(['human_anatomy'], $picture['sensitivity_tags']);
        $this->assertStringContainsString('Credits slide', $answer['how_to_use']);

        $json = json_encode($answer, JSON_THROW_ON_ERROR);
        foreach (['history', 'A Reviewer', 'license_decision', 'license_reason', 'third_party_flags', 'usage_count'] as $internal) {
            $this->assertStringNotContainsString($internal, $json, "{$internal} is internal and must not reach an agent");
        }
    }

    public function test_get_lists_every_topic_not_just_five(): void
    {
        $rows = array_map(fn (int $topic) => ['standard_id' => 43, 'subject_id' => 5, 'chapter_id' => 9, 'topic_id' => $topic, 'topic' => "Topic {$topic}", 'concept_id' => $topic * 10, 'relevance' => 'supporting'], range(1, 8));
        [$service] = $this->service([], $this->detail(['curriculum' => $rows]));

        $this->assertCount(8, $service->get($this->context(), ['image_id' => 1])['picture']['topics']);
    }

    // ---- the tools --------------------------------------------------------------------------------------------------------

    /** @return array{0: ImageLibrarySearchTool, 1: ImageLibraryGetTool, 2: ImageLibraryFakeReader} */
    private function tools(array $cards = [], ?array $detail = null): array
    {
        [$service, $reader] = $this->service($cards, $detail);

        return [new ImageLibrarySearchTool($service), new ImageLibraryGetTool($service), $reader];
    }

    public function test_the_tools_are_named_read_only_and_declare_their_permission(): void
    {
        [$search, $get] = $this->tools();

        $this->assertInstanceOf(AbstractMcpTool::class, $search);
        $this->assertInstanceOf(AbstractMcpTool::class, $get);
        $this->assertSame('image_library.search', $search->name());
        $this->assertSame('image_library.get', $get->name());

        foreach ([$search, $get] as $tool) {
            $definition = $tool->definition();

            $this->assertNotSame('', trim($definition['description']));
            $this->assertTrue($definition['annotations']['read_only']);
            $this->assertFalse($definition['annotations']['requires_confirmation']);
            $this->assertSame('read', $definition['annotations']['risk']);
            $this->assertSame('image_library.read', $definition['annotations']['required_permission']);
            $this->assertContains('staff', $definition['annotations']['allowed_roles']);
            $this->assertNotContains('student', $definition['annotations']['allowed_roles']);
            $this->assertIsArray($definition['input_schema']);
            $this->assertFalse($definition['input_schema']['additionalProperties']);
        }
    }

    public function test_no_tool_argument_can_name_a_tenant_or_widen_what_is_listed(): void
    {
        [$search, $get] = $this->tools();
        $forbidden = [
            'institute_id', 'sub_institute_id', 'institute', 'tenant_id', 'tenant', 'client_id', 'user_id', 'academic_year', 'syear',
            'allowed_institute_ids', 'status', 'scope', 'visibility', 'include_duplicates',
        ];

        foreach ([$search, $get] as $tool) {
            $published = array_keys((array) $tool->toArray()['inputSchema']['properties']);
            $declared = array_keys((array) $tool->definition()['input_schema']['properties']);

            $this->assertSame([], array_values(array_intersect($forbidden, array_merge($published, $declared))), $tool->name());
        }
    }

    public function test_the_schema_published_over_mcp_is_the_schema_the_tool_declares(): void
    {
        // What OfficialMcpServerTest asserts for every registered tool, restated here without booting the application.
        [$search, $get] = $this->tools();

        foreach ([$search, $get] as $tool) {
            $published = $tool->toArray();
            $schema = $published['inputSchema'];
            $properties = (array) $schema['properties'];

            $this->assertArrayHasKey('confirmation_token', $properties);
            unset($properties['confirmation_token']);
            $schema['properties'] = (object) $properties;

            $this->assertJsonStringEqualsJsonString(
                json_encode($tool->definition()['input_schema'], JSON_THROW_ON_ERROR),
                json_encode($schema, JSON_THROW_ON_ERROR),
                $tool->name()
            );
            $this->assertSame($tool->description(), $published['description']);
            $this->assertTrue($published['annotations']['readOnlyHint']);
            $this->assertFalse($published['annotations']['destructiveHint']);
        }
    }

    public function test_the_search_schema_offers_exactly_the_documented_arguments(): void
    {
        [$search] = $this->tools();
        $schema = $search->definition()['input_schema'];
        $properties = $schema['properties'];

        $this->assertSame(
            ['query', 'standard_id', 'subject_id', 'chapter_id', 'topic_id', 'concept_id', 'image_type', 'style', 'min_width', 'use', 'limit'],
            array_keys($properties)
        );
        $this->assertSame(['labelled_diagram', 'map', 'photograph'], $properties['image_type']['enum']);
        $this->assertSame(['schematic', 'cartoon'], $properties['style']['enum']);
        $this->assertSame(['deck', 'video'], $properties['use']['enum']);
        $this->assertSame('deck', $properties['use']['default']);
        $this->assertSame([8, 1, 20], [$properties['limit']['default'], $properties['limit']['minimum'], $properties['limit']['maximum']]);
        $this->assertArrayNotHasKey('required', $schema, 'every search argument is optional');
    }

    public function test_the_get_schema_requires_the_image_id(): void
    {
        [, $get] = $this->tools();
        $schema = $get->definition()['input_schema'];

        $this->assertSame(['image_id'], array_keys($schema['properties']));
        $this->assertSame(['image_id'], $schema['required']);
    }

    public function test_the_tools_run_the_service_for_staff_and_admins(): void
    {
        [$search, $get, $reader] = $this->tools([$this->card()], $this->detail());

        $this->assertSame([1], array_column($search->execute(['query' => 'heart'], $this->context())['results'], 'image_id'));
        $this->assertSame(1, $get->execute(['image_id' => 1], $this->context(7, 'admin', true))['picture']['image_id']);
        $this->assertSame([self::TENANT], array_column($reader->searches, 'tenant'));
    }

    public function test_a_student_cannot_use_either_tool(): void
    {
        [$search, $get, $reader] = $this->tools([$this->card()], $this->detail());

        foreach ([[$search, ['query' => 'heart']], [$get, ['image_id' => 1]]] as [$tool, $arguments]) {
            try {
                $tool->execute($arguments, $this->context(7, 'student'));
                $this->fail($tool->name().' answered a student');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([], $reader->searches);
        $this->assertSame([], $reader->finds);
    }

    // ---- registration and hygiene -----------------------------------------------------------------------------------------

    public function test_both_tools_are_registered_once_in_the_one_place_tools_are_registered(): void
    {
        $registered = (new ReflectionClassConstant(McpServiceProvider::class, 'TOOLS'))->getValue();

        $this->assertSame(1, count(array_keys($registered, ImageLibrarySearchTool::class, true)));
        $this->assertSame(1, count(array_keys($registered, ImageLibraryGetTool::class, true)));
        $this->assertSame(count($registered), count(array_unique($registered)), 'a tool is registered twice');
    }

    public function test_no_other_tool_claims_these_names(): void
    {
        $clashes = [];

        foreach (glob(dirname(__DIR__, 2).'/app/Mcp/Tools/*.php') ?: [] as $file) {
            if (str_starts_with(basename($file), 'ImageLibrary')) {
                continue;
            }

            $source = (string) file_get_contents($file);

            foreach (['image_library.search', 'image_library.get'] as $name) {
                if (str_contains($source, "'{$name}'")) {
                    $clashes[] = basename($file).' claims '.$name;
                }
            }
        }

        // The registry keys by name, so a second tool with either name would silently replace the first.
        $this->assertSame([], $clashes);
    }

    public function test_the_new_code_hard_codes_no_url_and_reads_no_provider_credential(): void
    {
        $root = dirname(__DIR__, 2);

        foreach ([
            'app/Services/Mcp/ImageLibraryService.php',
            'app/Services/Mcp/ImageLibraryReader.php',
            'app/Services/Mcp/EloquentImageLibraryReader.php',
            'app/Mcp/Tools/ImageLibrarySearchTool.php',
            'app/Mcp/Tools/ImageLibraryGetTool.php',
        ] as $path) {
            $source = (string) file_get_contents($root.'/'.$path);

            $this->assertDoesNotMatchRegularExpression('#https?://#i', $source, "{$path} hard-codes a URL");
            $this->assertDoesNotMatchRegularExpression('/\benv\s*\(/', $source, "{$path} reads the environment");
        }
    }
}

/**
 * A library that returns what it was loaded with, whatever it is asked, and remembers what it was asked.
 */
final class ImageLibraryFakeReader implements ImageLibraryReader
{
    /** @var array<int, array{filters: array<string, mixed>, tenant: int}> */
    public array $searches = [];

    /** @var array<int, array{id: int, tenant: int}> */
    public array $finds = [];

    /**
     * @param  array<int, array<string, mixed>>  $cards
     * @param  array<string, mixed>|null  $detail
     */
    public function __construct(private readonly array $cards = [], private readonly ?array $detail = null, private readonly ?Throwable $failure = null)
    {
    }

    public function search(array $filters, int $tenant): array
    {
        $this->searches[] = ['filters' => $filters, 'tenant' => $tenant];

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return ['total' => count($this->cards), 'cards' => $this->cards];
    }

    public function find(int $imageId, int $tenant): ?array
    {
        $this->finds[] = ['id' => $imageId, 'tenant' => $tenant];

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->detail;
    }
}

<?php

namespace Tests\Feature\H5P;

use App\Http\Controllers\lms\h5p\H5PScenarioController;
use App\Models\PAL\TelemetryEvent;
use App\Services\lms\H5P\ScenarioSchema;
use App\Services\PAL\H5P\H5PXapiPipeline;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Persistence, authorisation and server-grading tests for the scenario popup hotspots.
 *
 * IN-MEMORY SQLITE ONLY. phpunit.xml does not force it and `.env` points at the shared database, so the boot
 * database is redirected here (same recipe as tests/Feature/ExamEvaluation/ExamEvaluationTestCase) and setUp refuses
 * to continue on any other driver. Run with the process-level overrides: DB_HOST=127.0.0.1 DB_PORT=1.
 *
 * The scenario tables come from the REAL migrations (original + the popup migration), so a bug in a migration fails
 * a test. The xAPI pipeline is replaced by a fake that stores what it is given, because that pipeline is not what
 * is under test.
 */
class ScenarioHotspotsPersistenceTest extends TestCase
{
    private const TENANT = 7;
    private const OTHER_TENANT = 8;
    private const TEACHER = 55;
    private const LEARNER = 91;
    private const REG = 'attempt-abcdef123456';

    private array $savedEnvironment = [];
    private string $bootDatabase = '';
    /** Overridden by the "migration not applied" tests. */
    protected bool $applyPopupMigration = true;

    public function createApplication()
    {
        $this->bootDatabase = (string) tempnam(sys_get_temp_dir(), 'scenario-boot-');
        $pdo = new \PDO('sqlite:'.$this->bootDatabase);
        $pdo->exec('CREATE TABLE custom_module_tables (id INTEGER PRIMARY KEY, module_name TEXT, access_link TEXT)');
        unset($pdo);
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->bootDatabase, 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'REDIS_HOST' => '127.0.0.1', 'REDIS_PORT' => '1', 'GEMINI_API_KEY' => ''] as $k => $v) {
            $this->savedEnvironment[$k] = getenv($k);
            putenv("$k=$v");
            $_ENV[$k] = $_SERVER[$k] = $v;
        }

        return parent::createApplication();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->savedEnvironment as $k => $prev) {
            if ($prev === false) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            } else {
                putenv("$k=$prev");
                $_ENV[$k] = $_SERVER[$k] = $prev;
            }
        }
        if ($this->bootDatabase !== '' && is_file($this->bootDatabase)) {
            @unlink($this->bootDatabase);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'logging.default' => 'null',
            'cache.default' => 'array',
        ]);
        DB::purge('sqlite');
        $this->assertSame('sqlite', DB::connection()->getDriverName(), 'refusing to run against a real database');

        (require base_path('database/migrations/2026_03_07_170942_create_h5p_scenarios_table.php'))->up();
        (require base_path('database/migrations/2026_03_07_171024_create_h5p_scenario_points_table.php'))->up();
        if ($this->applyPopupMigration) {
            (require base_path('database/migrations/2026_12_10_100000_extend_h5p_scenarios_for_popup_hotspots.php'))->up();
        }
        ScenarioSchema::forget();

        Schema::create('chapter_master', function ($t) {
            $t->integer('id')->primary();
            $t->integer('sub_institute_id')->nullable();
        });
        Schema::create('pal_telemetry_events', function ($t) {
            $t->bigIncrements('id');
            $t->integer('actor_id')->nullable();
            $t->integer('session_id')->nullable();
            $t->string('verb')->nullable();
            $t->string('object_id')->nullable();
            $t->integer('content_id')->nullable();
            $t->integer('concept_id')->nullable();
            $t->string('pedagogy_tag')->nullable();
            $t->string('h5p_type')->nullable();
            $t->text('framework_tags')->nullable();
            $t->string('context_id')->nullable();
            $t->text('result')->nullable();
            $t->text('raw_statement')->nullable();
            $t->string('timestamp')->nullable();
            $t->integer('duration_seconds')->nullable();
            $t->timestamps();
        });

        // The pipeline is not under test: keep what it is handed.
        $this->app->bind(H5PXapiPipeline::class, fn () => new class {
            public function process(array $statement, int $learner, $x = null, array $scope = []): void
            {
                TelemetryEvent::create([
                    'actor_id' => $learner,
                    'verb' => basename($statement['verb']['id']),
                    'object_id' => $statement['object']['id'],
                    'context_id' => $statement['context']['registration'],
                    'result' => $statement['result'] ?? [],
                    'raw_statement' => $statement,
                ]);
            }
        });
        Storage::fake('digitalocean');
        $this->asTeacher();
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function asTeacher(int $tenant = self::TENANT): void
    {
        session()->flush();
        session()->put(['sub_institute_id' => $tenant, 'user_id' => self::TEACHER, 'user_profile_name' => 'Teacher', 'is_student' => 0, 'is_admin' => 0]);
    }

    private function asLearner(int $tenant = self::TENANT): void
    {
        session()->flush();
        session()->put(['sub_institute_id' => $tenant, 'user_id' => self::LEARNER, 'user_profile_name' => 'Student', 'is_student' => 1, 'is_admin' => 0]);
    }

    /** A real (Symfony) upload: content is sniffed, unlike Laravel's fake files, which report the type of their extension. */
    private function realUpload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'scn');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function controller(): H5PScenarioController
    {
        return app(H5PScenarioController::class);
    }

    private function req(array $input = [], array $files = []): Request
    {
        return Request::create('/x', 'POST', $input + ['type' => 'JSON'], [], $files);
    }

    private function mcBlock(string $correct = '2'): array
    {
        return ['block_type' => 'multiple_choice', 'question' => 'Which is a star?', 'options' => ['Moon', 'Sun', 'Earth'], 'correct_answer' => $correct, 'hint' => 'Think light', 'feedback_correct' => 'Right: it makes light.', 'feedback_incorrect' => 'Not that one.', 'is_required' => true];
    }

    /** @return array<int,array<string,mixed>> */
    private function studioPoints(): array
    {
        return [
            ['id' => null, 'title' => 'The Sun', 'description' => '', 'x_pct' => 25.5, 'y_pct' => 40, 'blocks' => [
                ['block_type' => 'info', 'question' => '<p>The Sun is a star.</p><script>alert(1)</script>', 'is_required' => true],
                $this->mcBlock(),
            ]],
            ['id' => null, 'title' => 'The Moon', 'description' => '', 'x_pct' => 70, 'y_pct' => 20, 'blocks' => [
                ['block_type' => 'true_false', 'question' => 'The Moon makes its own light.', 'correct_answer' => '2', 'is_required' => true],
            ]],
        ];
    }

    private function studioStore(array $over = [], ?array $points = null): \Illuminate\Http\JsonResponse
    {
        $input = $over + [
            'studio' => 1, 'title' => 'Sky', 'description' => '<p>Look up</p>', 'standard_id' => 9, 'subject_id' => 3, 'chapter_id' => 12,
            'status' => 'published', 'mode' => 'exploration', 'points' => json_encode($points ?? $this->studioPoints()),
        ];

        return $this->controller()->store($this->req($input, ['image' => UploadedFile::fake()->image('sky.png', 400, 300)]));
    }

    private function legacyStore(): \Illuminate\Http\JsonResponse
    {
        return $this->controller()->store($this->req([
            'type' => 'API', 'title' => 'Old', 'description' => 'd', 'standard_id' => 9, 'subject_id' => 3, 'chapter_id' => 12,
            'points' => json_encode([['id' => null, 'title' => 'P', 'description' => 'desc', 'x' => 120, 'y' => 80]]),
        ], ['image' => UploadedFile::fake()->image('old.png', 400, 300)]));
    }

    private function show(int $id): array
    {
        $r = $this->controller()->show($this->req(), $id);

        return (array) json_decode($r->getContent(), true);
    }

    private function blockIds(int $scenarioId): array
    {
        return DB::table('h5p_scenario_point_blocks')->where('scenario_id', $scenarioId)->orderBy('id')->pluck('id', 'block_type')->all();
    }

    // ── authoring ───────────────────────────────────────────────────────────

    public function test_the_studio_saves_percent_positions_and_sanitised_blocks(): void
    {
        $res = $this->studioStore();
        $this->assertSame(200, $res->status());
        $id = $res->getData(true)['id'];

        $scenario = DB::table('h5p_scenarios')->find($id);
        $this->assertSame('published', $scenario->status);
        $this->assertSame(400, (int) $scenario->image_width);
        $this->assertSame(self::TENANT, (int) $scenario->sub_institute_id);
        $this->assertSame(self::TEACHER, (int) $scenario->created_by);

        $p = DB::table('h5p_scenario_points')->where('scenario_id', $id)->orderBy('sort_order')->first();
        $this->assertSame('pct', $p->coord_unit);
        $this->assertEqualsWithDelta(25.5, (float) $p->x_pct, 0.0001);
        $this->assertSame(26, (int) $p->position_x, 'legacy column carries the rounded percent so it is never NULL');

        $info = DB::table('h5p_scenario_point_blocks')->where('scenario_id', $id)->where('block_type', 'info')->first();
        $this->assertStringNotContainsString('script', $info->question);
        $this->assertSame(2, DB::table('h5p_scenario_point_blocks')->where('point_id', $p->id)->count());
    }

    public function test_a_legacy_client_still_creates_a_visible_pixel_scenario(): void
    {
        $id = $this->legacyStore()->getData(true)['id'];
        $this->assertSame('published', DB::table('h5p_scenarios')->find($id)->status);
        $p = DB::table('h5p_scenario_points')->where('scenario_id', $id)->first();
        $this->assertSame('px', $p->coord_unit);
        $this->assertSame(120, (int) $p->position_x);
        $this->assertNull($p->x_pct);
        $this->assertSame(0, DB::table('h5p_scenario_point_blocks')->count());

        $this->asLearner();
        $shown = $this->show($id)['scenario'];
        $this->assertSame('desc', $shown['points'][0]['description']);
        $this->assertSame('px', $shown['points'][0]['coord_unit']);
        $this->assertSame([], $shown['points'][0]['blocks']);
    }

    public function test_a_legacy_edit_keeps_blocks_and_does_not_move_converted_hotspots(): void
    {
        $id = $this->studioStore()->getData(true)['id'];
        $point = DB::table('h5p_scenario_points')->where('scenario_id', $id)->orderBy('sort_order')->first();

        // What the old edit screen posts: pixels, no blocks.
        $this->controller()->update($this->req([
            'type' => 'API', 'title' => 'Renamed', 'description' => 'd', 'standard_id' => 9, 'subject_id' => 3, 'chapter_id' => 12,
            'points' => json_encode([['id' => $point->id, 'title' => 'The Sun (edited)', 'description' => 'x', 'x' => 999, 'y' => 999]]),
        ]), $id);

        $after = DB::table('h5p_scenario_points')->find($point->id);
        $this->assertSame('The Sun (edited)', $after->title);
        $this->assertEqualsWithDelta(25.5, (float) $after->x_pct, 0.0001, 'converted hotspots are not moved by pixel coordinates');
        $this->assertSame(2, DB::table('h5p_scenario_point_blocks')->where('point_id', $point->id)->whereNull('deleted_at')->count(), 'blocks survive');
        $this->assertSame(1, DB::table('h5p_scenario_points')->where('scenario_id', $id)->whereNull('deleted_at')->count(), 'the omitted hotspot is removed, as before');
    }

    public function test_a_teacher_converts_a_legacy_scenario_by_saving_it_in_the_studio(): void
    {
        $id = $this->legacyStore()->getData(true)['id'];
        $point = DB::table('h5p_scenario_points')->where('scenario_id', $id)->first();

        $res = $this->controller()->update($this->req([
            'studio' => 1, 'title' => 'Old', 'description' => 'd', 'status' => 'published', 'mode' => 'exploration',
            'points' => json_encode([['id' => $point->id, 'title' => 'P', 'description' => 'desc', 'x_pct' => 30.1234, 'y_pct' => 20, 'blocks' => [['block_type' => 'info', 'question' => '<p>More</p>']]]]),
        ]), $id);
        $this->assertSame(200, $res->status());

        $after = DB::table('h5p_scenario_points')->find($point->id);
        $this->assertSame($point->id, $after->id, 'the hotspot keeps its id');
        $this->assertSame('pct', $after->coord_unit);
        $this->assertEqualsWithDelta(30.1234, (float) $after->x_pct, 0.00001);
    }

    public function test_publishing_needs_placed_hotspots_and_ai_content_needs_a_review(): void
    {
        $unplaced = $this->studioPoints();
        $unplaced[1]['x_pct'] = null;
        $res = $this->studioStore([], $unplaced);
        $this->assertSame(422, $res->status());
        $this->assertStringContainsString('place it on the picture', $res->getData(true)['message']);

        $res = $this->studioStore(['ai_generated' => 1]);
        $this->assertSame(422, $res->status());
        $this->assertStringContainsString('reviewed', $res->getData(true)['message']);

        $this->assertSame(200, $this->studioStore(['ai_generated' => 1, 'teacher_reviewed' => 1])->status());
        $this->assertSame(200, $this->studioStore(['ai_generated' => 1, 'status' => 'draft'], $unplaced)->status(), 'a draft may be unfinished');
    }

    public function test_invalid_blocks_are_refused_with_plain_messages(): void
    {
        $points = $this->studioPoints();
        $points[0]['blocks'][1]['correct_answer'] = '9';
        $points[0]['blocks'][] = ['block_type' => 'image', 'media_url' => 'javascript:alert(1)'];
        $res = $this->studioStore([], $points);
        $this->assertSame(422, $res->status());
        $this->assertCount(2, $res->getData(true)['errors']['scenario']);
        $this->assertSame(0, DB::table('h5p_scenarios')->count(), 'nothing is left behind');
    }

    public function test_uploads_are_checked_by_content(): void
    {
        $fake = $this->realUpload('shell.png', '<?php echo 1;');
        $res = $this->controller()->store($this->req(['type' => 'API', 'title' => 't', 'points' => '[]'], ['image' => $fake]));
        $this->assertSame(422, $res->status());

        $res = $this->controller()->media($this->req(['kind' => 'audio'], ['file' => $this->realUpload('a.mp3', 'not audio at all')]));
        $this->assertSame(422, $res->status());

        $ok = $this->controller()->media($this->req(['kind' => 'image'], ['file' => UploadedFile::fake()->image('p.png', 40, 40)]));
        $this->assertSame(200, $ok->status());
        $this->assertSame('image', $ok->getData(true)['kind']);
        $this->assertSame(422, $this->controller()->media($this->req(['kind' => 'exe']))->status());
    }

    // ── isolation and roles ─────────────────────────────────────────────────

    public function test_learners_cannot_author(): void
    {
        $this->asLearner();
        $this->assertSame(403, $this->studioStore()->status());
        $this->assertSame(403, $this->controller()->media($this->req(['kind' => 'image']))->status());
        $this->assertSame(403, $this->controller()->aiDraft($this->req(['chapter_id' => 12]))->status());
        $this->assertSame(0, DB::table('h5p_scenarios')->count());
    }

    public function test_another_school_cannot_see_edit_or_delete_a_scenario(): void
    {
        $id = $this->studioStore()->getData(true)['id'];

        $this->asTeacher(self::OTHER_TENANT);
        $this->assertSame(404, $this->controller()->show($this->req(), $id)->status());
        $this->assertSame(404, $this->controller()->edit($this->req(), $id)->status());
        $this->assertSame(404, $this->controller()->update($this->req(['studio' => 1, 'title' => 'x', 'points' => '[]']), $id)->status());
        $res = $this->controller()->destroy($this->req(['type' => 'API']), $id);
        $this->assertFalse($res['status']);
        $this->assertNull(DB::table('h5p_scenarios')->find($id)->deleted_at);

        $this->asLearner(self::OTHER_TENANT);
        $this->assertSame(404, $this->controller()->show($this->req(), $id)->status());
        $this->assertSame(404, (function () use ($id) {
            try {
                return $this->controller()->answer($this->req(['block_id' => 1, 'answer' => '1', 'registration' => self::REG]), $id)->status();
            } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
                return 404;
            }
        })());
    }

    public function test_learners_see_only_published_scenarios_and_never_the_key(): void
    {
        $draft = $this->studioStore(['status' => 'draft'])->getData(true)['id'];
        $live = $this->studioStore()->getData(true)['id'];

        $this->asLearner();
        $this->assertSame(404, $this->controller()->show($this->req(), $draft)->status());

        $payload = $this->show($live);
        $this->assertTrue($payload['server_graded']);
        $json = json_encode($payload);
        $this->assertStringNotContainsString('correct_answer', $json);
        $this->assertStringNotContainsString('Right: it makes light.', $json);
        $this->assertStringNotContainsString('Not that one.', $json);
        $this->assertStringContainsString('Think light', $json, 'the hint is for reading first');

        $list = json_decode($this->controller()->index($this->req(['standard_id' => 9, 'subject_id' => 3, 'chapter_id' => 12]))->getContent(), true);
        $this->assertCount(1, $list['scenarioLists']);

        $this->asTeacher();
        $teacher = $this->show($live);
        $this->assertFalse($teacher['server_graded']);
        $this->assertStringContainsString('"correct_answer":"2"', json_encode($teacher), 'a teacher editing needs the key');
    }

    // ── server grading ──────────────────────────────────────────────────────

    private function answer(int $scenario, int $block, string $answer, string $reg = self::REG): array
    {
        $r = $this->controller()->answer($this->req(['block_id' => $block, 'answer' => $answer, 'registration' => $reg]), $scenario);

        return ['code' => $r->status()] + (array) $r->getData(true);
    }

    public function test_exploration_grades_on_the_server_reveals_the_key_and_allows_retry(): void
    {
        $id = $this->studioStore()->getData(true)['id'];
        $mc = $this->blockIds($id)['multiple_choice'];
        $this->asLearner();

        $wrong = $this->answer($id, $mc, '1');
        $this->assertSame(200, $wrong['code']);
        $this->assertFalse($wrong['correct']);
        $this->assertSame('2', $wrong['correct_answer']);
        $this->assertSame('Not that one.', $wrong['feedback']);
        $this->assertTrue($wrong['can_retry']);

        $right = $this->answer($id, $mc, '2');
        $this->assertTrue($right['correct']);
        $this->assertSame('Right: it makes light.', $right['feedback']);
        $this->assertFalse($right['already_answered']);
        $this->assertSame(2, TelemetryEvent::where('verb', 'answered')->count(), 'both submissions are recorded');
        $this->assertSame('image_hotspot:'.$id, TelemetryEvent::first()->object_id, 'analytics keep the registry node key');
    }

    public function test_an_invalid_or_unscored_answer_is_refused(): void
    {
        $id = $this->studioStore()->getData(true)['id'];
        $ids = $this->blockIds($id);
        $this->asLearner();

        $this->assertSame(422, $this->answer($id, $ids['multiple_choice'], '9')['code']);
        $this->assertSame(422, $this->answer($id, $ids['info'], '1')['code'], 'content blocks are not scored');
        $this->assertSame(404, $this->answer($id, 99999, '1')['code']);
        $r = $this->controller()->answer($this->req(['block_id' => $ids['multiple_choice'], 'answer' => '1', 'registration' => 'bad id!']), $id);
        $this->assertSame(422, $r->status());
        $this->assertSame(0, TelemetryEvent::count());
    }

    public function test_assessment_is_final_per_attempt_hides_the_key_and_limits_attempts(): void
    {
        $id = $this->studioStore(['mode' => 'assessment', 'max_attempts' => 2, 'pass_percentage' => 50])->getData(true)['id'];
        $ids = $this->blockIds($id);
        $this->asLearner();

        $first = $this->answer($id, $ids['multiple_choice'], '1');
        $this->assertFalse($first['correct']);
        $this->assertNull($first['correct_answer'], 'the key stays hidden while the attempt is open');
        $this->assertFalse($first['can_retry']);
        $this->assertArrayNotHasKey('percent', $first['assessment'], 'no running score while the assessment runs');

        $again = $this->answer($id, $ids['multiple_choice'], '2');
        $this->assertTrue($again['already_answered']);
        $this->assertFalse($again['correct'], 'the recorded answer stands');
        $this->assertSame(1, TelemetryEvent::where('verb', 'answered')->count());

        $this->assertSame(200, $this->answer($id, $ids['multiple_choice'], '2', 'attempt-second-1111')['code']);
        $third = $this->answer($id, $ids['multiple_choice'], '2', 'attempt-third-22222');
        $this->assertSame(403, $third['code'], 'two attempts allowed');
    }

    public function test_completion_is_computed_by_the_server_and_needs_every_requirement(): void
    {
        $id = $this->studioStore(['mode' => 'assessment', 'pass_percentage' => 50])->getData(true)['id'];
        $ids = $this->blockIds($id);
        $points = DB::table('h5p_scenario_points')->where('scenario_id', $id)->orderBy('sort_order')->pluck('id')->all();
        $this->asLearner();
        $post = fn (string $action, array $in) => $this->controller()->{$action}($this->req($in + ['registration' => self::REG]), $id);

        $this->assertSame(422, $post('complete', [])->status(), 'nothing done yet');

        $this->answer($id, $ids['multiple_choice'], '2');
        $post('progress', ['point_id' => $points[0], 'block_id' => $ids['info']]);
        $this->assertSame(422, $post('complete', [])->status(), 'the second hotspot has an unanswered question');

        $this->answer($id, $ids['true_false'], '2');
        $done = $post('complete', []);
        $this->assertSame(200, $done->status());
        $body = $done->getData(true);
        $this->assertTrue($body['completed']);
        $this->assertSame(100, $body['assessment']['percent']);
        $this->assertSame('questions', $body['assessment']['basis']);
        $this->assertSame(100, $body['exploration']['percent']);
        $this->assertSame('2', $body['answers'][$ids['multiple_choice']], 'the key is shown once the attempt is over');

        $post('complete', []);
        $this->assertSame(1, TelemetryEvent::where('verb', 'completed')->count(), 'completion is recorded once');
        $result = TelemetryEvent::where('verb', 'completed')->first()->result;
        $this->assertSame(2, $result['score']['raw']);
        $this->assertSame(2, $result['score']['max']);
    }

    public function test_a_scenario_without_questions_is_scored_on_hotspot_coverage(): void
    {
        $points = [['id' => null, 'title' => 'A', 'x_pct' => 10, 'y_pct' => 10, 'blocks' => [['block_type' => 'info', 'question' => '<p>a</p>']]], ['id' => null, 'title' => 'B', 'x_pct' => 50, 'y_pct' => 50, 'blocks' => [['block_type' => 'info', 'question' => '<p>b</p>']]]];
        $id = $this->studioStore(['mode' => 'assessment', 'pass_percentage' => 50], $points)->getData(true)['id'];
        $ids = DB::table('h5p_scenario_point_blocks')->where('scenario_id', $id)->orderBy('id')->get(['id', 'point_id']);
        $this->asLearner();

        $first = $this->controller()->progress($this->req(['registration' => self::REG, 'point_id' => $ids[0]->point_id, 'block_id' => $ids[0]->id]), $id)->getData(true);
        $this->assertSame(50, $first['exploration']['percent']);
        $this->assertSame(422, $this->controller()->complete($this->req(['registration' => self::REG]), $id)->status());

        $this->controller()->progress($this->req(['registration' => self::REG, 'point_id' => $ids[1]->point_id, 'block_id' => $ids[1]->id]), $id);
        $done = $this->controller()->complete($this->req(['registration' => self::REG]), $id)->getData(true);
        $this->assertSame('coverage', $done['assessment']['basis']);
        $this->assertSame(100, $done['assessment']['percent']);
    }

    public function test_progress_cannot_name_a_hotspot_of_another_scenario(): void
    {
        $a = $this->studioStore()->getData(true)['id'];
        $b = $this->studioStore()->getData(true)['id'];
        $foreign = DB::table('h5p_scenario_points')->where('scenario_id', $b)->value('id');
        $this->asLearner();
        $this->assertSame(404, $this->controller()->progress($this->req(['registration' => self::REG, 'point_id' => $foreign]), $a)->status());
    }

    // ── before the migration is applied ─────────────────────────────────────

    public function test_the_old_screens_keep_working_before_the_migration_is_applied(): void
    {
        ScenarioSchema::forget(false);
        $this->assertFalse(ScenarioSchema::ready());

        $id = $this->legacyStore()->getData(true)['id'];
        $this->asLearner();
        $shown = $this->show($id);
        $this->assertSame('desc', $shown['scenario']['points'][0]['description']);
        $this->assertFalse($shown['server_graded']);
        $list = json_decode($this->controller()->index($this->req(['standard_id' => 9, 'subject_id' => 3, 'chapter_id' => 12]))->getContent(), true);
        $this->assertCount(1, $list['scenarioLists']);

        $this->asTeacher();
        $this->assertSame(409, $this->studioStore()->status(), 'the studio says it is not ready instead of failing on a missing column');
        $this->asLearner();
        $r = $this->controller()->progress($this->req(['registration' => self::REG, 'point_id' => 1]), $id);
        $this->assertSame(409, $r->status());
    }

    public function test_deleting_a_scenario_removes_its_points_and_blocks(): void
    {
        $id = $this->studioStore()->getData(true)['id'];
        $this->controller()->destroy($this->req(['type' => 'API']), $id);
        $this->assertNotNull(DB::table('h5p_scenarios')->find($id)->deleted_at);
        $this->assertSame(0, DB::table('h5p_scenario_points')->where('scenario_id', $id)->whereNull('deleted_at')->count());
        $this->assertSame(0, DB::table('h5p_scenario_point_blocks')->where('scenario_id', $id)->whereNull('deleted_at')->count());
    }
}

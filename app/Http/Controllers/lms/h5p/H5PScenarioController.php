<?php

namespace App\Http\Controllers\lms\h5p;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\h5p\H5pScenario;
use App\Models\h5p\H5pScenarioPoint;
use App\Models\h5p\H5pScenarioPointBlock;
use App\Models\PAL\TelemetryEvent;
use App\Services\lms\H5P\ScenarioAiDraft;
use App\Services\lms\H5P\ScenarioAssessment;
use App\Services\lms\H5P\ScenarioHotspotContent;
use App\Services\lms\H5P\ScenarioSchema;
use App\Services\lms\H5P\InteractiveVideoAssessment;
use App\Services\PAL\H5P\H5PXapiPipeline;
use Illuminate\Support\Facades\DB;
use function App\Helpers\is_mobile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;

/**
 * Scenario-based learning: a picture with numbered hotspots; each hotspot opens a popup of content and
 * question blocks.
 *
 * Two kinds of client use this controller and both must keep working:
 *   - the original screens (Blade, the mobile app, the old React pages): title + description per point, pixel
 *     coordinates. Their request and response shapes are unchanged.
 *   - the popup studio (`studio=1` on writes): percentage coordinates, blocks, mode, draft/published, server
 *     grading. Everything it needs is additive; see database/migrations/2026_12_10_100000_*.
 */
class H5PScenarioController extends Controller
{
    // ── Who may do what, and whose data ─────────────────────────────────────

    /** Learners explore and answer; they never author. Rights rows for the grading routes do not exist, so this cannot rely on them. */
    private function isLearner(): bool
    {
        if (session()->get('is_student')) {
            return true;
        }

        return in_array(strtolower((string) session()->get('user_profile_name')), ['student', 'parent'], true);
    }

    private function isPlatformAdmin(): bool
    {
        return (int) session()->get('is_admin') === 2;
    }

    /** @return int[] the school(s) of the verified session, never of a request parameter */
    private function tenantIds(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) session()->get('sub_institute_id')))));
    }

    /** Only a platform admin may name another school. Everyone else acts in the school their token was issued for. */
    private function actingTenant(Request $request)
    {
        if ($this->isPlatformAdmin() && is_numeric($request->sub_institute_id)) {
            return (int) $request->sub_institute_id;
        }

        return $this->tenantIds()[0] ?? null;
    }

    private function asJson(Request $request): bool
    {
        return in_array($request->input('type'), ['API', 'JSON'], true) || $request->boolean('studio') || $request->expectsJson();
    }

    private function refuseLearner(Request $request)
    {
        if (! $this->isLearner()) {
            return null;
        }
        $message = 'Only teachers can change scenarios.';
        if ($this->asJson($request)) {
            return response()->json(['status' => 0, 'message' => $message], 403);
        }
        abort(403, $message);
    }

    private function notReady()
    {
        return response()->json(['status' => 0, 'message' => 'This feature is being set up for your school. Please try again later.'], 409);
    }

    /**
     * A scenario of the caller's own school, or 404 -- one of another school is indistinguishable from a missing one.
     * Learners only ever reach published scenarios.
     */
    private function findScenario($id, bool $learnerView = false): H5pScenario
    {
        $query = H5pScenario::query()->whereNull('deleted_at');
        if (! $this->isPlatformAdmin()) {
            $query->whereIn('sub_institute_id', $this->tenantIds() ?: [0]);
        }
        if ($learnerView && ScenarioSchema::ready()) {
            $query->where('status', 'published');
        }

        return $query->findOrFail($id);
    }

    // ── Reading ─────────────────────────────────────────────────────────────

    /** The scenario as the caller may see it. For a learner, no answer key and no answer-dependent feedback. */
    private function payload(H5pScenario $scenario, bool $learner): array
    {
        $ready = ScenarioSchema::ready();
        $scenario->load($ready ? ['points.blocks'] : ['points']);
        $data = $scenario->toArray();

        if ($ready) {
            foreach ($data['points'] as &$point) {
                $point['blocks'] = array_map(
                    fn (array $block) => $learner ? ScenarioAssessment::blockForLearner($block) : $block,
                    $point['blocks'] ?? []
                );
            }
            unset($point);
        }

        return $data;
    }

    public function index(Request $request)
    {
        $type = $request->input('type');
        $sub_institutue_id = $this->actingTenant($request);

        $query = H5pScenario::with('points')->where(['standard_id' => $request->standard_id, 'subject_id' => $request->subject_id, 'chapter_id' => $request->chapter_id])
            ->where('sub_institute_id', $sub_institutue_id)->whereNull('deleted_at');
        if ($this->isLearner() && ScenarioSchema::ready()) {
            $query->where('status', 'published');
        }
        $res['scenarioLists'] = $query->orderBy('id', 'desc')->get();
        $res['chapter_id'] = $request->chapter_id;
        $res['standard_id'] = $request->standard_id;
        $res['subject_id'] = $request->subject_id;

        return is_mobile($type, 'lms/h5p/scenario/index', $res, "view");
    }

    public function create(Request $request)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $type = $request->input('type');
        $sub_institutue_id = $this->actingTenant($request);
        $res['scenarioLists'] = H5pScenario::where('sub_institute_id', $sub_institutue_id)->whereNull('deleted_at')->get();

        $res['chapter_id'] = $request->chapter_id;
        $res['standard_id'] = $request->standard_id;
        $res['subject_id'] = $request->subject_id;
        return is_mobile($type, 'lms/h5p/scenario/create', $res, "view");
    }

    public function show(Request $request, $id)
    {
        $type = $request->input('type');
        $learner = $this->isLearner();

        try {
            $scenario = $this->findScenario($id, $learner);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            if (in_array($type, ['API', 'JSON'])) {
                return response()->json(['error' => 'Scenario not found'], 404);
            }
            return redirect()->back()->with('data', ['status' => false, 'message' => 'Scenario not found']);
        }

        $data = [
            'scenario' => $this->payload($scenario, $learner),
            'chapter_id' => $request->chapter_id,
            'standard_id' => $request->standard_id,
            'subject_id' => $request->subject_id,
            // Learners' answers are graded here, not in the browser; the key is revealed only after they submit.
            'server_graded' => $learner && ScenarioSchema::ready(),
        ];

        return is_mobile($type, 'lms/h5p/scenario/show', $data, "view");
    }

    // Edit function
    public function edit(Request $request, $id)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $type = $request->input('type');

        try {
            $scenario = $this->findScenario($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            if (in_array($type, ['API', 'JSON'])) {
                return response()->json(['error' => 'Scenario not found'], 404);
            }
            return redirect()->back()->with('data', ['status' => false, 'message' => 'Scenario not found']);
        }

        $data = [
            'scenario' => $this->payload($scenario, false),
            'chapter_id' => $request->chapter_id,
            'standard_id' => $request->standard_id,
            'subject_id' => $request->subject_id,
        ];

        return is_mobile($type, 'lms/h5p/scenario/edit', $data, "view");
    }

    // ── Writing ─────────────────────────────────────────────────────────────

    /**
     * Stores an upload (DigitalOcean first, local public/h5p_content as the fallback).
     *
     * @return array{url:string,disk:string,path:string}
     */
    private function storeUpload($file, string $prefix): array
    {
        // The extension is ours, from the verified type -- never the client's.
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
        $newfilename = $prefix.'_'.date('Y-m-d_H-i-s').'_'.uniqid().'.'.$ext;

        try {
            $stored = Storage::disk('digitalocean')->putFileAs('public/h5p_content/', $file, $newfilename, 'public');
            if (! $stored || ! Storage::disk('digitalocean')->exists('public/h5p_content/'.$newfilename)) {
                throw new \Exception('DigitalOcean upload failed');
            }

            return ['url' => Storage::disk('digitalocean')->url('public/h5p_content/'.$newfilename), 'disk' => 'digitalocean', 'path' => 'public/h5p_content/'.$newfilename];
        } catch (\Exception $e) {
            $destinationPath = public_path('/h5p_content/');
            if (! file_exists($destinationPath)) {
                mkdir($destinationPath, 0755, true);
            }
            $file->move($destinationPath, $newfilename);

            return ['url' => asset('/h5p_content/'.$newfilename), 'disk' => 'local', 'path' => $destinationPath.$newfilename];
        }
    }

    private function discardUpload(?array $stored): void
    {
        if (! $stored) {
            return;
        }
        try {
            if ($stored['disk'] === 'digitalocean') {
                Storage::disk('digitalocean')->delete($stored['path']);
            } elseif (is_file($stored['path'])) {
                unlink($stored['path']);
            }
        } catch (\Throwable $e) {
            Log::warning('h5p scenario: could not remove an orphaned upload', ['path' => $stored['path'], 'error' => $e->getMessage()]);
        }
    }

    /** Hosts of our own storage, so an uploaded file's URL passes the media-URL rule even over plain http in development. */
    private function trustedHosts(): array
    {
        $hosts = [];
        foreach ([config('app.url'), config('filesystems.disks.digitalocean.url'), config('filesystems.disks.digitalocean.endpoint'), url('/')] as $url) {
            $parts = $url ? parse_url((string) $url) : null;
            if (! empty($parts['host'])) {
                $hosts[] = strtolower($parts['host']);
                if (! empty($parts['port'])) {
                    $hosts[] = strtolower($parts['host'].':'.$parts['port']);
                }
            }
        }

        return array_values(array_unique($hosts));
    }

    /** Verifies an uploaded file by its content and returns a plain-words problem, or null. */
    private function uploadProblem(string $kind, $file): ?string
    {
        if (! $file || ! $file->isValid()) {
            return 'The file did not upload. Please try again.';
        }

        return ScenarioHotspotContent::uploadProblem($kind, (string) $file->getMimeType(), strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension())), (int) $file->getSize());
    }

    /** @return array<int,array<string,mixed>> */
    private function decodePoints(Request $request): array
    {
        $points = $request->input('points');
        $decoded = is_string($points) ? json_decode($points, true) : $points;

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }

    /** Validation shared by store and update for studio requests. Returns a JSON response when something is wrong. */
    private function studioProblems(Request $request, array $points, ?H5pScenario $existing)
    {
        $problems = ScenarioHotspotContent::problems($points, $this->trustedHosts());
        $status = $request->input('status', $existing->status ?? 'draft');
        if (! in_array($status, ['draft', 'published'], true)) {
            $problems[] = 'Choose draft or published.';
        }
        if (! in_array($request->input('mode', $existing->mode ?? 'exploration'), ScenarioAssessment::MODES, true)) {
            $problems[] = 'Choose exploration or assessment mode.';
        }
        if ($status === 'published') {
            if ($points === []) {
                $problems[] = 'Add at least one hotspot before publishing.';
            }
            // AI output is a draft until a teacher has read it.
            $aiGenerated = $request->has('ai_generated') ? $request->boolean('ai_generated') : (bool) ($existing->ai_generated ?? false);
            if ($aiGenerated && ! $request->boolean('teacher_reviewed')) {
                $problems[] = 'Confirm that you have reviewed the AI-generated content before publishing.';
            }
            foreach ($points as $i => $p) {
                if (! isset($p['x_pct'], $p['y_pct']) || ! is_numeric($p['x_pct']) || ! is_numeric($p['y_pct'])) {
                    $problems[] = 'Hotspot '.($i + 1).': place it on the picture before publishing.';
                }
            }
        }
        if ($problems !== []) {
            return response()->json(['status' => 0, 'message' => implode(' ', array_slice($problems, 0, 4)), 'errors' => ['scenario' => $problems]], 422);
        }

        return null;
    }

    /** The scenario columns the studio controls. */
    private function studioColumns(Request $request, ?H5pScenario $existing): array
    {
        $status = $request->input('status', $existing->status ?? 'draft');
        $columns = [
            'status' => $status,
            'mode' => $request->input('mode', $existing->mode ?? 'exploration'),
            'max_attempts' => max(0, min(20, (int) $request->input('max_attempts', $existing->max_attempts ?? 0))),
            'pass_percentage' => max(0, min(100, (int) $request->input('pass_percentage', $existing->pass_percentage ?? 0))),
            'ai_generated' => $request->has('ai_generated') ? $request->boolean('ai_generated') : (bool) ($existing->ai_generated ?? false),
        ];
        if ($status === 'published' && empty($existing?->published_at)) {
            $columns['published_at'] = now();
        }

        return $columns;
    }

    /**
     * Writes the posted points (and, for the studio, their blocks).
     *
     * A legacy client never sends `blocks`, so it can edit titles and descriptions without wiping a hotspot's blocks;
     * and it cannot move a hotspot that has already been converted to percentages (it only knows pixels).
     */
    private function syncPoints(H5pScenario $scenario, array $points, $tenant, $userId, bool $studio): void
    {
        $ready = ScenarioSchema::ready();
        $existing = H5pScenarioPoint::where('scenario_id', $scenario->id)->get()->keyBy('id');
        $kept = [];

        foreach ($points as $order => $point) {
            $model = isset($point['id']) && $existing->has((int) $point['id']) ? $existing->get((int) $point['id']) : null;
            $attrs = [
                'title' => (string) ($point['title'] ?? ''),
                'description' => $studio ? ScenarioHotspotContent::sanitizeHtml($point['description'] ?? '') : ($point['description'] ?? null),
            ];

            $hasPct = $ready && isset($point['x_pct'], $point['y_pct']) && is_numeric($point['x_pct']) && is_numeric($point['y_pct']);
            if ($hasPct) {
                $x = ScenarioHotspotContent::percent($point['x_pct']);
                $y = ScenarioHotspotContent::percent($point['y_pct']);
                // position_x/y are NOT NULL legacy columns; they get the rounded percent. coord_unit says what they are.
                $attrs += ['x_pct' => $x, 'y_pct' => $y, 'coord_unit' => 'pct', 'position_x' => (int) round($x), 'position_y' => (int) round($y)];
            } elseif (! ($model && $ready && $model->coord_unit === 'pct')) {
                $attrs += ['position_x' => (int) ($point['x'] ?? 0), 'position_y' => (int) ($point['y'] ?? 0)];
            }
            if ($ready) {
                $attrs['sort_order'] = $order;
            }

            if ($model) {
                $model->fill($attrs + ['updated_by' => $userId, 'updated_at' => now()])->save();
            } else {
                $model = H5pScenarioPoint::create($attrs + [
                    'scenario_id' => $scenario->id,
                    'sub_institute_id' => $tenant,
                    'created_by' => $userId,
                    'created_at' => now(),
                ]);
            }
            $kept[] = $model->id;

            if ($ready && array_key_exists('blocks', $point) && is_array($point['blocks'])) {
                $this->syncBlocks($model, array_values(array_filter($point['blocks'], 'is_array')), $scenario, $tenant, $userId);
            }
        }

        $removed = array_diff($existing->keys()->all(), $kept);
        if ($removed !== []) {
            if ($ready) {
                H5pScenarioPointBlock::whereIn('point_id', $removed)->update(['deleted_by' => $userId, 'deleted_at' => now()]);
            }
            H5pScenarioPoint::whereIn('id', $removed)->delete();
        }
    }

    private function syncBlocks(H5pScenarioPoint $point, array $blocks, H5pScenario $scenario, $tenant, $userId): void
    {
        $existing = H5pScenarioPointBlock::where('point_id', $point->id)->get()->keyBy('id');
        $kept = [];
        $hosts = $this->trustedHosts();

        foreach ($blocks as $order => $block) {
            $row = ScenarioHotspotContent::blockRow($block, $order, $hosts);
            $model = isset($block['id']) && $existing->has((int) $block['id']) ? $existing->get((int) $block['id']) : null;
            if ($model) {
                $model->fill($row + ['updated_by' => $userId, 'updated_at' => now()])->save();
            } else {
                $model = H5pScenarioPointBlock::create($row + [
                    'point_id' => $point->id,
                    'scenario_id' => $scenario->id,
                    'sub_institute_id' => $tenant,
                    'created_by' => $userId,
                    'created_at' => now(),
                ]);
            }
            $kept[] = $model->id;
        }

        $removed = array_diff($existing->keys()->all(), $kept);
        if ($removed !== []) {
            H5pScenarioPointBlock::whereIn('id', $removed)->update(['deleted_by' => $userId, 'deleted_at' => now()]);
        }
    }

    public function store(Request $request)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $type = $request->input('type');
        $studio = $request->boolean('studio');
        $sub_institutue_id = $this->actingTenant($request);
        // The author is the verified user, not whatever user_id the request body claims.
        $user_id = session()->get('user_id');

        if ($studio && ! ScenarioSchema::ready()) {
            return $this->notReady();
        }

        $file = $request->file('image');
        if ($problem = $this->uploadProblem('image', $file)) {
            return $this->asJson($request) ? response()->json(['status' => 0, 'message' => $problem], 422) : $problem;
        }

        $points = $this->decodePoints($request);
        if ($studio && ($invalid = $this->studioProblems($request, $points, null))) {
            return $invalid;
        }

        $stored = $this->storeUpload($file, 'scenario');
        $size = @getimagesize($file->getRealPath() ?: $stored['path']) ?: null;

        DB::beginTransaction();
        try {
            $values = [
                'standard_id' => $request->standard_id,
                'subject_id' => $request->subject_id,
                'chapter_id' => $request->chapter_id,
                'title' => $request->title,
                'description' => $studio ? ScenarioHotspotContent::sanitizeHtml($request->description) : $request->description,
                'file_path' => $stored['url'],
                'sub_institute_id' => $sub_institutue_id,
                'created_by' => $user_id,
                'created_at' => now(),
            ];
            if (ScenarioSchema::ready()) {
                // A legacy client creates a scenario that is immediately visible, as it always was.
                $values += $studio ? $this->studioColumns($request, null) : [];
                $values += ['image_width' => $size[0] ?? null, 'image_height' => $size[1] ?? null];
            }
            $scenario = H5pScenario::create($values);

            $this->syncPoints($scenario, $points, $sub_institutue_id, $user_id, $studio);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->discardUpload($stored);
            Log::error('h5p scenario: store failed', ['error' => $e->getMessage()]);

            return $this->asJson($request)
                ? response()->json(['status' => 0, 'message' => 'We could not save the scenario. Please try again.'], 500)
                : redirect()->back()->with('data', ['status' => false, 'message' => 'We could not save the scenario. Please try again.']);
        }

        $res['status'] = 1;
        $res['message'] = 'Scenario created successfully';
        $res['id'] = $scenario->id;

        if ($type == 'API' || $studio) {
            return response()->json($res);
        }
        return redirect()->route('scenario_based.index', ['chapter_id' => $request->chapter_id, 'standard_id' => $request->standard_id, 'subject_id' => $request->subject_id])->with('data', $res);
    }

    // Update function
    public function update(Request $request, $id)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $studio = $request->boolean('studio');
        $stored = null;

        if ($studio && ! ScenarioSchema::ready()) {
            return $this->notReady();
        }

        try {
            $sub_institute_id = $this->actingTenant($request);
            $user_id = session()->get('user_id');

            // Find scenario (of this school)
            $scenario = $this->findScenario($id);

            $file = $request->hasFile('image') ? $request->file('image') : null;
            if ($file && ($problem = $this->uploadProblem('image', $file))) {
                return $this->asJson($request) ? response()->json(['status' => 0, 'message' => $problem], 422) : $problem;
            }

            $points = $request->has('points') ? $this->decodePoints($request) : null;
            if ($studio && ($invalid = $this->studioProblems($request, $points ?? [], $scenario))) {
                return $invalid;
            }

            DB::beginTransaction();

            if ($file) {
                $stored = $this->storeUpload($file, 'scenario');
                $scenario->file_path = $stored['url'];
                if (ScenarioSchema::ready()) {
                    $size = @getimagesize($file->getRealPath() ?: $stored['path']) ?: null;
                    $scenario->image_width = $size[0] ?? null;
                    $scenario->image_height = $size[1] ?? null;
                }
            }

            // Update scenario details
            $scenario->title = $request->title;
            $scenario->description = $studio ? ScenarioHotspotContent::sanitizeHtml($request->description) : $request->description;
            $scenario->updated_by = $user_id;
            $scenario->updated_at = now();
            if ($studio) {
                foreach ($this->studioColumns($request, $scenario) as $column => $value) {
                    $scenario->{$column} = $value;
                }
            }
            $scenario->save();

            if ($points !== null) {
                $this->syncPoints($scenario, $points, $sub_institute_id, $user_id, $studio);
            }
            DB::commit();

            if ($studio) {
                return response()->json(['status' => 1, 'message' => 'Scenario saved', 'id' => $scenario->id]);
            }

            return redirect()->route('scenario_based.index', [
                'standard_id' => $request->standard_id,
                'subject_id' => $request->subject_id,
                'chapter_id' => $request->chapter_id
            ])->with('data', ['status' => true, 'message' => 'Scenario updated successfully!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return $studio
                ? response()->json(['status' => 0, 'message' => 'Scenario not found'], 404)
                : redirect()->back()->with('data', ['status' => false, 'message' => 'Scenario not found']);
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->discardUpload($stored);
            Log::error('h5p scenario: update failed', ['scenario' => $id, 'error' => $e->getMessage()]);

            // Never the raw exception text: it can carry SQL.
            return $studio
                ? response()->json(['status' => 0, 'message' => 'We could not save the scenario. Please try again.'], 500)
                : redirect()->back()->with('data', ['status' => false, 'message' => 'We could not save the scenario. Please try again.']);
        }
    }

    // Delete point function (AJAX)
    public function deletePoint(Request $request, $id)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        try {
            $point = H5pScenarioPoint::find($id);
            // A point of another school is a missing point.
            if ($point && ($this->isPlatformAdmin() || in_array((int) $point->sub_institute_id, $this->tenantIds(), true))) {
                $point->delete();
                return response()->json(['success' => true, 'message' => 'Point deleted successfully']);
            }
            return response()->json(['success' => false, 'message' => 'Point not found'], 404);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'We could not delete the point.'], 500);
        }
    }

    public function destroy(Request $request, $id)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $type = $request->type;
        $user_id = session()->get('user_id');

        $delete = false;
        try {
            $scenario = $this->findScenario($id);
            DB::transaction(function () use ($scenario, $user_id, &$delete) {
                H5pScenarioPoint::where('scenario_id', $scenario->id)->update(['deleted_by' => $user_id, 'deleted_at' => now()]);
                if (ScenarioSchema::ready()) {
                    H5pScenarioPointBlock::where('scenario_id', $scenario->id)->update(['deleted_by' => $user_id, 'deleted_at' => now()]);
                }
                $scenario->deleted_by = $user_id;
                $scenario->deleted_at = now();
                $delete = $scenario->save();
            });
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            $delete = false;
        }
        $res['status'] = $delete ? true : false;
        $res['message'] = $delete ? 'Scenario deleted successfully!' : 'Scenario not found!';
        if ($type == "API") {
            return $res;
        }
        return redirect()->route('scenario_based.index', [
            'standard_id' => $request->standard_id,
            'subject_id' => $request->subject_id,
            'chapter_id' => $request->chapter_id
        ])->with('data', $res);
    }

    // ── Media ───────────────────────────────────────────────────────────────

    /** POST scenario_based/media  (teachers): validate by content, store, return the URL to put in a block. */
    public function media(Request $request)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $kind = (string) $request->input('kind');
        if (! isset(ScenarioHotspotContent::UPLOADS[$kind])) {
            return response()->json(['status' => 0, 'message' => 'Choose image, audio or video.'], 422);
        }
        $file = $request->file('file');
        if ($problem = $this->uploadProblem($kind, $file)) {
            return response()->json(['status' => 0, 'message' => $problem], 422);
        }
        $stored = $this->storeUpload($file, 'scenario_'.$kind);

        return response()->json(['status' => 1, 'url' => $stored['url'], 'kind' => $kind]);
    }

    // ── Learner attempts: server grading, progress, completion ──────────────

    /** The node key analytics already knows this table by (`image_hotspot`, see H5PContentAdapter). */
    private function nodeKey(int $scenarioId): string
    {
        return 'image_hotspot:'.$scenarioId;
    }

    /**
     * Every server-written event of this learner on this scenario.
     *
     * @return \Illuminate\Support\Collection<int,TelemetryEvent>
     */
    private function attemptEvents(int $scenarioId, int $learnerId)
    {
        return TelemetryEvent::where('actor_id', $learnerId)
            ->where('object_id', 'like', '%'.$this->nodeKey($scenarioId))
            ->orderBy('id')->get()
            ->filter(fn ($e) => (($e->raw_statement ?? [])['context']['extensions']['scenario_attempt'] ?? false) === true);
    }

    /**
     * One attempt, from its events.
     *
     * @return array{answers:array<int,array{correct:?bool,response:?string}>,viewed:int[],opened:int[],completed:bool}
     */
    private function attemptState($events, string $registration): array
    {
        $state = ['answers' => [], 'viewed' => [], 'opened' => [], 'completed' => false];
        foreach ($events->where('context_id', $registration) as $event) {
            $statement = (array) $event->raw_statement;
            $ext = (array) ($statement['context']['extensions'] ?? []);
            $result = (array) ($statement['result'] ?? []);
            if ($event->verb === 'answered' && isset($ext['block_id'])) {
                $state['answers'][(int) $ext['block_id']] = [
                    'correct' => array_key_exists('success', $result) ? ($result['success'] === null ? null : (bool) $result['success']) : null,
                    'response' => isset($result['response']) ? (string) $result['response'] : null,
                ];
            } elseif ($event->verb === 'attempted') {
                if (isset($ext['point_id'])) {
                    $state['opened'][] = (int) $ext['point_id'];
                }
                if (isset($ext['block_id'])) {
                    $state['viewed'][] = (int) $ext['block_id'];
                }
            } elseif ($event->verb === 'completed') {
                $state['completed'] = true;
            }
        }
        $state['viewed'] = array_values(array_unique($state['viewed']));
        $state['opened'] = array_values(array_unique($state['opened']));

        return $state;
    }

    /** The scenario's points with their blocks as plain arrays, for the pure rules. */
    private function rulePoints(H5pScenario $scenario): array
    {
        $scenario->load('points.blocks');

        return $scenario->points->map(fn ($p) => ['id' => $p->id, 'blocks' => $p->blocks->map(fn ($b) => $b->getAttributes())->all()])->all();
    }

    private function summaryFor(H5pScenario $scenario, array $state): array
    {
        $answers = array_filter(array_map(fn ($a) => $a['correct'], $state['answers']), fn ($c) => $c !== null);

        return ScenarioAssessment::summarise($this->rulePoints($scenario), $answers, $state['viewed'], $state['opened'], (int) $scenario->pass_percentage);
    }

    /** Common start of the three learner endpoints. Returns [scenario, learnerId, events] or a JSON error. */
    private function attemptContext(Request $request, $id, string $registration)
    {
        if (! ScenarioSchema::ready()) {
            return $this->notReady();
        }
        if (! InteractiveVideoAssessment::isValidRegistration($registration)) {
            return response()->json(['status' => 0, 'message' => 'Invalid attempt id.'], 422);
        }
        $scenario = $this->findScenario($id, true);
        $learnerId = (int) session()->get('user_id');
        $events = $this->attemptEvents($scenario->id, $learnerId);
        $known = $events->contains(fn ($e) => $e->context_id === $registration);
        $used = $events->pluck('context_id')->unique()->count();
        if (! ScenarioAssessment::mayStartAttempt(ScenarioAssessment::mode($scenario->mode), (int) $scenario->max_attempts, $used, $known)) {
            return response()->json(['status' => 0, 'message' => 'You have used all your attempts for this activity.'], 403);
        }

        return [$scenario, $learnerId, $events];
    }

    /** Writes a server-built xAPI statement through the pipeline other H5P types use. False if that failed. */
    private function record(H5pScenario $scenario, string $verb, array $result, string $registration, array $extensions, int $learnerId): bool
    {
        $statement = [
            'verb' => ['id' => 'http://adlnet.gov/expapi/verbs/'.$verb],
            'object' => ['id' => $this->nodeKey($scenario->id)],
            'timestamp' => now()->toIso8601String(),
            'context' => [
                'registration' => $registration,
                'extensions' => array_merge([
                    'chapter_id' => $scenario->chapter_id,
                    'subject_id' => $scenario->subject_id,
                    'standard_id' => $scenario->standard_id,
                    'server_graded' => true,
                    'scenario_attempt' => true,
                    'mode' => ScenarioAssessment::mode($scenario->mode),
                ], $extensions),
            ],
            'result' => $result,
        ];

        try {
            app(H5PXapiPipeline::class)->process($statement, $learnerId, null, [
                'chapter_id' => $scenario->chapter_id,
                'subject_id' => $scenario->subject_id,
                'standard_id' => $scenario->standard_id,
                'sub_institute_id' => (int) $scenario->sub_institute_id,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('h5p scenario: could not record a result', ['scenario' => $scenario->id, 'verb' => $verb, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * POST scenario_based/{id}/progress   { registration, point_id, block_id? }
     * A hotspot was opened / a content block was shown. Exploration progress; never a score.
     */
    public function progress(Request $request, $id)
    {
        $data = $request->validate(['registration' => 'required|string', 'point_id' => 'required|integer', 'block_id' => 'nullable|integer']);
        $ctx = $this->attemptContext($request, $id, $data['registration']);
        if ($ctx instanceof \Illuminate\Http\JsonResponse) {
            return $ctx;
        }
        [$scenario, $learnerId, $events] = $ctx;

        $point = H5pScenarioPoint::where('scenario_id', $scenario->id)->find($data['point_id']);
        if (! $point) {
            return response()->json(['status' => 0, 'message' => 'Hotspot not found.'], 404);
        }
        $blockId = null;
        if (! empty($data['block_id'])) {
            $block = H5pScenarioPointBlock::where('point_id', $point->id)->find($data['block_id']);
            if (! $block) {
                return response()->json(['status' => 0, 'message' => 'Block not found.'], 404);
            }
            $blockId = (int) $block->id;
        }

        $state = $this->attemptState($events, $data['registration']);
        $already = in_array($point->id, $state['opened'], true) && ($blockId === null || in_array($blockId, $state['viewed'], true));
        if (! $already) {
            $ext = ['point_id' => (int) $point->id] + ($blockId ? ['block_id' => $blockId] : []);
            $this->record($scenario, 'attempted', [], $data['registration'], $ext, $learnerId);
            $state['opened'][] = (int) $point->id;
            if ($blockId) {
                $state['viewed'][] = $blockId;
            }
        }

        return response()->json(['status' => 1] + $this->learnerSummary($scenario, $state, false));
    }

    /** What a learner may be told about their progress. The exploration numbers and the score stay separate. */
    private function learnerSummary(H5pScenario $scenario, array $state, bool $final): array
    {
        $summary = $this->summaryFor($scenario, $state);
        $mode = ScenarioAssessment::mode($scenario->mode);

        return [
            'mode' => $mode,
            'exploration' => $summary['exploration'],
            'assessment' => $mode === 'assessment' && ! $final
                // While an assessment is running: how many are answered, not how many are right.
                ? ['basis' => $summary['assessment']['basis'], 'scored' => $summary['assessment']['scored'], 'answered' => $summary['assessment']['answered'], 'complete' => $summary['assessment']['complete']]
                : $summary['assessment'],
        ];
    }

    /**
     * POST scenario_based/{id}/answer   { block_id, answer, registration }
     * The server grades; the key is revealed only after the learner has submitted (and, in an assessment, only
     * once the attempt is complete).
     */
    public function answer(Request $request, $id)
    {
        $data = $request->validate(['block_id' => 'required|integer', 'answer' => 'required', 'registration' => 'required|string']);
        $ctx = $this->attemptContext($request, $id, $data['registration']);
        if ($ctx instanceof \Illuminate\Http\JsonResponse) {
            return $ctx;
        }
        [$scenario, $learnerId, $events] = $ctx;

        $block = H5pScenarioPointBlock::where('scenario_id', $scenario->id)->find($data['block_id']);
        if (! $block) {
            return response()->json(['status' => 0, 'message' => 'Question not found.'], 404);
        }
        $row = $block->getAttributes();
        $interaction = ScenarioAssessment::asInteraction($row);
        if (! ScenarioAssessment::isScored($row)) {
            return response()->json(['status' => 0, 'message' => 'This item is not scored.'], 422);
        }
        if (! InteractiveVideoAssessment::isValidAnswer($interaction, $data['answer'])) {
            return response()->json(['status' => 0, 'message' => 'Complete your answer using the listed options.'], 422);
        }

        $mode = ScenarioAssessment::mode($scenario->mode);
        $state = $this->attemptState($events, $data['registration']);
        $prior = $state['answers'][(int) $block->id] ?? null;

        if ($prior !== null && $mode === 'assessment') {
            // Final within an attempt: report what was recorded, record nothing new.
            $correct = $prior['correct'];
            $selected = $prior['response'];
            $already = true;
        } else {
            $correct = InteractiveVideoAssessment::grade($interaction, $data['answer']);
            $selected = trim((string) $data['answer']);
            $already = false;
            $recorded = $this->record($scenario, 'answered', ['success' => $correct, 'response' => $selected], $data['registration'], ['block_id' => (int) $block->id, 'point_id' => (int) $block->point_id], $learnerId);
            if (! $recorded && $mode === 'assessment') {
                // An assessment answer that cannot be recorded would silently not count.
                return response()->json(['status' => 0, 'message' => 'We could not record your answer. Please try again.'], 503);
            }
            $state['answers'][(int) $block->id] = ['correct' => $correct, 'response' => $selected];
            $state['viewed'][] = (int) $block->id;
            $state['opened'][] = (int) $block->point_id;
        }

        $summary = $this->summaryFor($scenario, $state);
        $reveal = ScenarioAssessment::revealPolicy($mode, $summary['assessment']['complete'])['reveal_key'];

        return response()->json([
            'status' => 1,
            'correct' => $correct,
            'details' => ScenarioAssessment::details($row, $selected),
            'correct_answer' => $reveal ? (string) $block->correct_answer : null,
            'feedback' => $correct === null ? null : ($correct ? $block->feedback_correct : $block->feedback_incorrect),
            'selected' => $selected,
            'already_answered' => $already,
            'can_retry' => $mode === 'exploration',
        ] + $this->learnerSummary($scenario, $state, false));
    }

    /**
     * POST scenario_based/{id}/complete   { registration }
     * The score is computed here from the answers this learner recorded in this attempt, never taken from the browser.
     */
    public function complete(Request $request, $id)
    {
        $data = $request->validate(['registration' => 'required|string']);
        $ctx = $this->attemptContext($request, $id, $data['registration']);
        if ($ctx instanceof \Illuminate\Http\JsonResponse) {
            return $ctx;
        }
        [$scenario, $learnerId, $events] = $ctx;

        $mode = ScenarioAssessment::mode($scenario->mode);
        $state = $this->attemptState($events, $data['registration']);
        $summary = $this->summaryFor($scenario, $state);

        $finished = $mode === 'assessment' ? $summary['assessment']['complete'] : $summary['exploration']['done'] === $summary['exploration']['total'] && $summary['exploration']['total'] > 0;
        if (! $finished) {
            return response()->json([
                'status' => 0,
                'completed' => false,
                'message' => $mode === 'assessment' ? 'Finish every required step to complete the assessment.' : 'Open every hotspot to complete this activity.',
            ] + $this->learnerSummary($scenario, $state, false), 422);
        }

        if (! $state['completed']) {
            $result = ['completion' => true];
            $a = $summary['assessment'];
            if ($a['basis'] === 'questions' && $a['scored'] > 0) {
                $result['score'] = ['raw' => $a['correct'], 'max' => $a['scored'], 'scaled' => round($a['correct'] / $a['scored'], 4)];
            } else {
                $result['score'] = ['raw' => $summary['exploration']['done'], 'max' => $summary['exploration']['total'], 'scaled' => round($summary['exploration']['done'] / max(1, $summary['exploration']['total']), 4)];
            }
            $this->record($scenario, 'completed', $result, $data['registration'], [], $learnerId);
        }

        // The attempt is over, so the key may be shown for review.
        $keys = [];
        foreach ($this->rulePoints($scenario) as $p) {
            foreach ($p['blocks'] as $b) {
                if (ScenarioAssessment::isScored($b)) {
                    $keys[(int) $b['id']] = (string) $b['correct_answer'];
                }
            }
        }

        return response()->json(['status' => 1, 'completed' => true, 'answers' => $keys] + $this->learnerSummary($scenario, $state, true));
    }

    // ── AI draft ────────────────────────────────────────────────────────────

    /**
     * POST scenario_based/ai-draft  (teachers; throttled like the other billable generators)
     *
     * Returns a PROPOSAL, saves nothing. Grounded in the chapter's textbook text, concept intelligence and
     * learning objectives. When a picture is attached and the configured model can read images, hotspot positions
     * are suggested; otherwise they are left empty for the teacher to place by hand.
     */
    public function aiDraft(Request $request)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $data = $request->validate([
            'chapter_id' => 'required|integer',
            'title' => 'nullable|string|max:255',
            'hotspots' => 'nullable|integer|min:2|max:'.ScenarioAiDraft::MAX_HOTSPOTS,
            'image' => 'nullable|file',
        ]);
        $tenant = $this->actingTenant($request);

        $chapter = DB::table('chapter_master')->where('id', $data['chapter_id'])->first(['id', 'sub_institute_id']);
        if (! $chapter || (! $this->isPlatformAdmin() && ! empty($chapter->sub_institute_id) && ! in_array((int) $chapter->sub_institute_id, $this->tenantIds(), true))) {
            return response()->json(['status' => 0, 'message' => 'Chapter not found.'], 404);
        }

        $image = $request->file('image');
        if ($image && ($problem = $this->uploadProblem('image', $image))) {
            return response()->json(['status' => 0, 'message' => $problem], 422);
        }

        try {
            $builder = app(\App\Services\StudyDeck\ConceptContextBuilder::class);
            $raw = $builder->load((int) $data['chapter_id'], (int) $tenant);
            $assembled = $builder->assemble($raw);
        } catch (\Throwable $e) {
            Log::error('h5p scenario ai: could not load the chapter context', ['chapter' => $data['chapter_id'], 'error' => $e->getMessage()]);

            return response()->json(['status' => 0, 'message' => 'We could not read this chapter\'s content.'], 422);
        }
        if (trim((string) $assembled['ground_truth']) === '' && empty($assembled['concepts'])) {
            return response()->json(['status' => 0, 'message' => 'This chapter has no textbook content to build from yet.'], 422);
        }

        $prompt = ScenarioAiDraft::prompt(
            (array) $assembled['chapter'],
            $raw['learning_objective'] ?? null,
            (array) $assembled['concepts'],
            (string) $assembled['ground_truth'],
            ['hotspots' => $data['hotspots'] ?? 5, 'title' => $data['title'] ?? '', 'has_image' => (bool) $image]
        );

        try {
            $client = app(\App\Domain\AI\Configuration\AiModelClientFactory::class)->for('content_generation', $tenant);
            $text = (string) $client->chat([
                ['role' => 'system', 'content' => 'You write accurate, age-appropriate school lessons. You only state facts supported by the material you are given. You reply with valid JSON only.'],
                ['role' => 'user', 'content' => $prompt],
            ], null, 8000, 0.4);
        } catch (\Throwable $e) {
            Log::error('h5p scenario ai: model call failed', ['chapter' => $data['chapter_id'], 'error' => $e->getMessage()]);

            return response()->json(['status' => 0, 'message' => 'The AI service did not answer. Please try again.'], 502);
        }

        $draft = ScenarioAiDraft::parse($text);
        if ($draft === null) {
            return response()->json(['status' => 0, 'message' => 'The AI reply could not be used. Please try again.'], 422);
        }

        $positioned = false;
        if ($image) {
            try {
                $reply = $client->analyzeImage(ScenarioAiDraft::positionPrompt(array_column($draft['points'], 'title')), (string) file_get_contents($image->getRealPath()), (string) $image->getMimeType());
                foreach (ScenarioAiDraft::parsePositions((string) $reply, count($draft['points'])) as $i => $pos) {
                    $draft['points'][$i]['x_pct'] = $pos['x'];
                    $draft['points'][$i]['y_pct'] = $pos['y'];
                    $positioned = $positioned || $pos['x'] !== null;
                }
            } catch (\Throwable $e) {
                // Image understanding is optional: the teacher places the hotspots by hand.
                Log::notice('h5p scenario ai: positions not suggested', ['error' => $e->getMessage()]);
            }
        }

        return response()->json([
            'status' => 1,
            'draft' => $draft,
            'positions_suggested' => $positioned,
            'message' => 'Draft ready. Review and edit it before you publish.',
        ]);
    }

  public function getH5pAIScenario(Request $request)
{
    $prompt = $request->input('prompt');
    $imageBase64 = $request->input('image');
    $title = $request->input('title');
    $standard = $request->input('standard');
    $chapter = $request->input('chapter');
    $subject = $request->input('subject');
    
    if (!$prompt && !$imageBase64) {
        return response()->json([
            'status_code' => 0,
            'message' => 'Prompt or image is required',
        ]);
    }

    try {
        // Add educational context to the prompt
        $contextPrompt = $prompt;
        
        if ($standard || $chapter || $subject) {
            $contextPrompt = "Educational Context:\n";
            if ($subject) $contextPrompt .= "- Subject: " . $subject . "\n";
            if ($standard) $contextPrompt .= "- Grade/Standard: " . $standard . "\n";
            if ($chapter) $contextPrompt .= "- Chapter: " . $chapter . "\n";
            $contextPrompt .= "\n" . $prompt;
        }
        
        // Provider, model, key and fallback order come from the school's central AI configuration.
        // (The request's `image` field was never sent to the model and still is not.)
        $generatedText = (string) app(\App\Domain\AI\Configuration\AiModelClientFactory::class)
            ->for('content_generation', session()->get('sub_institute_id'))
            ->chat(
                [
                    ['role' => 'system', 'content' => 'You are an expert educational content creator specializing in creating age-appropriate learning materials. You analyze images and create detailed, accurate educational content. You understand human anatomy, biology, fruits, plants, and various educational subjects. Always return valid JSON responses.'],
                    ['role' => 'user', 'content' => $contextPrompt],
                ],
                null,
                4096,
                0.7
            );

        // Parse the generated text to extract JSON
        $jsonData = null;
        
        // Try to extract JSON from the response
        if (preg_match('/\{[\s\S]*\}/', $generatedText, $matches)) {
            $jsonString = $matches[0];
            $jsonData = json_decode($jsonString, true);
        }
        
        // If JSON parsing failed, try to extract using another method
        if (!$jsonData) {
            // Try to find JSON between triple backticks
            if (preg_match('/```json\s*([\s\S]*?)\s*```/', $generatedText, $matches)) {
                $jsonData = json_decode($matches[1], true);
            }
        }
        
        // If still no JSON, try to parse the entire response as JSON
        if (!$jsonData) {
            $jsonData = json_decode($generatedText, true);
        }
        
        // Validate the structure
        if ($jsonData && isset($jsonData['description']) && isset($jsonData['points'])) {
            return response()->json([
                'status_code' => 1,
                'message' => 'Success',
                'description' => $jsonData['description'],
                'points' => $jsonData['points'],
                'raw_output' => $generatedText
            ]);
        } else {
            // If structure is invalid, create a fallback response
            return response()->json([
                'status_code' => 0,
                'message' => 'AI response format invalid. Expected JSON with description and points.',
                'raw_output' => $generatedText
            ]);
        }
        
    } catch (RequestException|\App\Domain\AI\Support\AiProviderException $e) {
        return response()->json([
            'status_code' => 0,
            'message' => 'API call failed: ' . $e->getMessage(),
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'status_code' => 0,
            'message' => 'Something went wrong: ' . $e->getMessage(),
        ]);
    }
}
}

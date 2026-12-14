<?php

namespace App\Http\Controllers\lms\h5p;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\lms\h5p\H5pInteractiveVideo;
use App\Models\lms\h5p\H5pVideoInteraction;
use App\Models\PAL\TelemetryEvent;
use App\Services\lms\H5P\InteractiveVideoAssessment;
use App\Services\lms\H5P\InteractiveVideoContent;
use App\Services\lms\H5P\InteractiveVideoInteractionCheck;
use App\Services\PAL\H5P\H5PXapiPipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use function App\Helpers\is_mobile;

class H5PInteractiveVideoController extends Controller
{
    // ── Who may do what, and whose data ─────────────────────────────────────

    /** Learners watch and answer; they never author. Rights rows for these routes do not exist, so this cannot rely on them. */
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

    /** A video of the caller's own school, or 404. A video of another school is indistinguishable from a missing one. */
    private function findVideo($id, bool $withInteractions = false): H5pInteractiveVideo
    {
        $query = H5pInteractiveVideo::query();
        if ($withInteractions) {
            $query->with(['interactions' => fn ($q) => $q->orderBy('time')->orderBy('id')]);
        }
        if (! $this->isPlatformAdmin()) {
            $query->whereIn('sub_institute_id', $this->tenantIds() ?: [0]);
        }

        return $query->findOrFail($id);
    }

    private function refuseLearner(Request $request)
    {
        if (! $this->isLearner()) {
            return null;
        }
        $message = 'Only teachers can change interactive videos.';
        if (in_array($request->type, ['API', 'JSON'])) {
            return response()->json(['status' => 0, 'message' => $message], 403);
        }
        abort(403, $message);
    }

    // ── Uploaded file bookkeeping ───────────────────────────────────────────

    /**
     * Stores the upload (DigitalOcean first, local public/h5p_content as the fallback).
     *
     * @return array{url:string,disk:string,path:string}
     */
    private function storeVideoFile($file): array
    {
        $ext = $file->getClientOriginalExtension();
        $newfilename = 'interactiveVideo_' . date('Y-m-d_H-i-s') . '_' . uniqid() . '.' . $ext;

        try {
            // Try to store on DigitalOcean
            $stored = Storage::disk('digitalocean')->putFileAs('public/h5p_content/', $file, $newfilename, 'public');
            if (! $stored) {
                throw new \Exception('DigitalOcean upload failed');
            }

            return [
                'url' => Storage::disk('digitalocean')->url('public/h5p_content/' . $newfilename),
                'disk' => 'digitalocean',
                'path' => 'public/h5p_content/' . $newfilename,
            ];
        } catch (\Exception $e) {
            // Fallback to local storage
            $destinationPath = public_path('/h5p_content/');
            if (! file_exists($destinationPath)) {
                mkdir($destinationPath, 0755, true);
            }
            $file->move($destinationPath, $newfilename);

            return [
                'url' => asset('/h5p_content/' . $newfilename),
                'disk' => 'local',
                'path' => $destinationPath . $newfilename,
            ];
        }
    }

    /** Removes a file this request just uploaded when the request then failed, so nothing is left behind unreferenced. */
    private function discardVideoFile(?array $stored): void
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
            Log::warning('h5p interactive video: could not remove an orphaned upload', ['path' => $stored['path'], 'error' => $e->getMessage()]);
        }
    }

    // ── Authoring ───────────────────────────────────────────────────────────

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $type = $request->type;
        $sub_institute_id = $this->actingTenant($request);

        $res['videolists'] = H5pInteractiveVideo::where(['sub_institute_id' => $sub_institute_id, 'standard_id' => $request->standard_id, 'subject_id' => $request->subject_id, 'chapter_id' => $request->chapter_id])->latest()->get();

        $res['standard_id'] = $request->standard_id;
        $res['subject_id'] = $request->subject_id;
        $res['chapter_id'] = $request->chapter_id;
        // return $res;
        return is_mobile($type, 'lms/h5p/interactiveVideo/index', $res, 'view');
    }

    public function create(Request $request)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $type = $request->type;
        $res['standard_id'] = $request->standard_id;
        $res['subject_id'] = $request->subject_id;
        $res['chapter_id'] = $request->chapter_id;
        return is_mobile($type, 'lms/h5p/interactiveVideo/create', $res, 'view');
    }

    public function store(Request $request)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        // return $request;
        $type = $request->type;
        $sub_institute_id = $this->actingTenant($request);
        // The author is the verified user, not whatever user_id the request body claims.
        $user_id = session()->get('user_id');
        $syear = session()->get('syear');

        if (in_array($type, ['API', 'JSON'])) {
            $syear = $request->syear;

        // Validate the request
        $request->validate([
            'sub_institute_id' => 'required',
            'syear' => 'required',
            'user_id' => 'required',
            'title' => 'required|string|max:255',
            'video_path' => 'required|file|mimes:mp4,mov,avi,mkv,webm|max:1024000',
            'chapter_id' => 'required',
            'subject_id' => 'required',
            'standard_id' => 'required',
            'interactions' => 'required|array|min:1',
            'interactions.*.time' => 'required|numeric|min:0|max:86400',
            'interactions.*.interaction_type' => 'required|in:multiple_choice,true_false,text_input,fill_blanks,drag_words,match_pairs',
            'interactions.*.question' => 'required|string|max:1500',
        ]);

        }

        // A question whose correct answer is not one of its options can never be answered correctly.
        $problems = InteractiveVideoInteractionCheck::problems((array) $request->input('interactions', []));
        if (!empty($problems)) {
            return $this->invalidInteractions($type, $problems);
        }

        // Handle video upload
        $video_path = null;
        $stored = null;
        if ($request->hasFile('video_path')) {
            $stored = $this->storeVideoFile($request->file('video_path'));
            $video_path = $stored['url'];
        }
        // The video row and its interactions are one unit: a failure halfway must not leave a video without questions.
        DB::beginTransaction();
        try {
        // Create video record
        $video = H5pInteractiveVideo::create([
            'standard_id' => $request->standard_id,
            'subject_id' => $request->subject_id,
            'chapter_id' => $request->chapter_id,
            'syear' => $syear,
            'sub_institute_id' => $sub_institute_id,
            'title' => $request->title,
            'video_path' => $video_path,
            'created_by' => $user_id,
            'created_at' => now(),
        ]);

        // Save interactions
        if ($request->interactions && $video) {
            foreach ($request->interactions as $interaction) {
                // Prepare data based on interaction type
                $options = null;
                $correct_answer = null;

                if ($interaction['interaction_type'] == 'multiple_choice') {
                    // Build options array dynamically: {1:"Option 1",2:"Option 2",...}
                    $options = [];
                    if (isset($interaction['options']) && is_array($interaction['options'])) {
                        foreach ($interaction['options'] as $key => $value) {
                            $options[$key + 1] = $value;
                        }
                    }
                    $correct_answer = $interaction['correct_answer'] ?? null;
                } elseif ($interaction['interaction_type'] == 'true_false') {
                    // Build options array: {1:"true",2:"false"}
                    $options = [1 => "true", 2 => "false"];
                    $correct_answer = $interaction['correct_answer'] ?? null;
                } else {
                    // Info card, fill in the blanks, drag the words, match pairs: see InteractiveVideoContent.
                    $built = InteractiveVideoContent::stored($interaction);
                    $options = $built['options'];
                    $correct_answer = $built['correct_answer'];
                }

                H5pVideoInteraction::create([
                    'video_id' => $video->id,
                    'time' => $interaction['time'], // Already converted to seconds in blade
                    'interaction_type' => $interaction['interaction_type'],
                    'question' => $interaction['question'],
                    'options' => $options ? json_encode($options) : null,
                    'correct_answer' => $correct_answer,
                    'created_by' => $user_id,
                    'created_at' => now(),
                ]);
            }
        }
        DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->discardVideoFile($stored);
            throw $e;
        }

        $res['status'] = $video ? 1 : 0;
        $res['message'] = $video ? 'Video created successfully' : 'Video creation failed';

        if ($type == 'API') {
            return response()->json($res);
        }

        return redirect()->route('h5p_interactive_video.index', [
            'chapter_id' => $request->chapter_id,
            'standard_id' => $request->standard_id,
            'subject_id' => $request->subject_id
        ])->with('data', $res);
    }

    public function edit(Request $request, $id)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $type = $request->type;
        $data['video'] = $video = $this->findVideo($id, true);
        $data['chapter_id'] = $data['video']->chapter_id;
        $data['subject_id'] = $data['video']->subject_id;
        $data['standard_id'] = $data['video']->standard_id;
        // return $data;
        if(empty($data['video'])){
            $res['status'] = $video ? 1 : 0;
            $res['message'] = $video ? 'Video not found' : 'Video not found';
            return redirect()->back()->with($res);
        }
        return is_mobile($type, 'lms/h5p/interactiveVideo/edit', $data, 'view');
    }

    public function update(Request $request, $id)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        // return $request;
        $type = $request->type;
        $user_id = session()->get('user_id');
        $syear = session()->get('syear');

        if (in_array($type, ['API', 'JSON'])) {
            $syear = $request->syear;
              // Validate the request
        $request->validate([
            'sub_institute_id' => 'required',
            'user_id' => 'required',
            'syear' => 'required',
            'title' => 'required|string|max:255',
            // Edit keeps the existing URL (string) unless a replacement file is sent.
            'video_path' => $request->hasFile('video_path') ? 'file|mimes:mp4,mov,avi,mkv,webm|max:1024000' : 'required|string',
            'chapter_id' => 'required',
            'subject_id' => 'required',
            'standard_id' => 'required',
            'interactions' => 'required|array|min:1',
            'interactions.*.time' => 'required|numeric|min:0|max:86400',
            'interactions.*.interaction_type' => 'required|in:multiple_choice,true_false,text_input,fill_blanks,drag_words,match_pairs',
            'interactions.*.question' => 'required|string|max:1500',
        ]);
        }

        $problems = InteractiveVideoInteractionCheck::problems((array) $request->input('interactions', []));
        if (!empty($problems)) {
            return $this->invalidInteractions($type, $problems);
        }

        // Resolved before any upload so another school's video (or a missing one) is a 404 that touches nothing.
        $video = $this->findVideo($id);

        // Handle video file upload if new file is provided
       $updateData = [
            'standard_id' => $request->standard_id,
            'subject_id' => $request->subject_id,
            'chapter_id' => $request->chapter_id,
            'syear' => $syear,
            // A video never moves to another school through an edit.
            'title' => $request->title,
            'updated_by' => $user_id,
            'updated_at' => now(),
       ];
        $stored = null;
        if ($request->hasFile('video_path')) {
            $stored = $this->storeVideoFile($request->file('video_path'));
            $updateData['video_path'] = $stored['url'];
        }

        // Old interactions are removed before the new ones are written; without a transaction a failure in between loses them.
        DB::beginTransaction();
        try {
        // Update video record
        $video->update($updateData);

        // Delete old interactions
        $delete = H5pVideoInteraction::where('video_id', $id)->delete();
        // return $request;
        // Save new interactions
        if ($request->interactions) {
            foreach ($request->interactions as $interaction) {
                // Prepare data based on interaction type
                $options = null;
                $correct_answer = null;

                if ($interaction['interaction_type'] == 'multiple_choice') {
                    // Build options array dynamically: {1:"Option 1",2:"Option 2",...}
                    $options = [];
                    if (isset($interaction['options']) && is_array($interaction['options'])) {
                        foreach ($interaction['options'] as $key => $value) {
                            $options[$key + 1] = $value;
                        }
                    }
                    $correct_answer = $interaction['correct_answer'] ?? null;
                } elseif ($interaction['interaction_type'] == 'true_false') {
                    // Build options array: {1:"true",2:"false"}
                    $options = [1 => "true", 2 => "false"];
                    $correct_answer = $interaction['correct_answer'] ?? null;
                } else {
                    // Info card, fill in the blanks, drag the words, match pairs: see InteractiveVideoContent.
                    $built = InteractiveVideoContent::stored($interaction);
                    $options = $built['options'];
                    $correct_answer = $built['correct_answer'];
                }

                H5pVideoInteraction::create([
                    'video_id' => $video->id,
                    'time' => $interaction['time'],
                    'interaction_type' => $interaction['interaction_type'],
                    'question' => $interaction['question'],
                    'options' => $options ? json_encode($options) : null,
                    'correct_answer' => $correct_answer,
                    'updated_by' => $user_id,
                    'updated_at' => now(),
                ]);
            }
        }
        DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            // Only the file this request uploaded goes; the previously stored video is never touched.
            $this->discardVideoFile($stored);
            throw $e;
        }

        $res['status'] = $video ? 1 : 0;
        $res['message'] = $video ? 'Video updated successfully' : 'Video update failed';

        if ($type == 'API') {
            return response()->json($res);
        }

        return redirect()->route('h5p_interactive_video.index', [
            'chapter_id' => $request->chapter_id,
            'standard_id' => $request->standard_id,
            'subject_id' => $request->subject_id
        ])->with('data', $res);
    }

    public function show(Request $request, $id)
    {
        $type = $request->type;
        $res['videos'] = $this->findVideo($id, true);
        $res['chapter_id'] = $request->chapter_id;
        $res['standard_id'] = $request->standard_id;
        $res['subject_id'] = $request->subject_id;

        // JSON clients (the Next.js app, mobile) get a learner's questions without the answers: the answer is
        // revealed by answer() only after the learner has submitted theirs. The Blade page is unchanged.
        if (in_array($type, ['API', 'JSON']) && $this->isLearner()) {
            $res['videos']->interactions->each(fn ($interaction) => $interaction->makeHidden('correct_answer'));
            $res['server_graded'] = true;
        } else {
            $res['server_graded'] = false;
        }
        // return $res['videos'];
        return is_mobile($type, 'lms/h5p/interactiveVideo/show', $res, 'view');
    }

    private function invalidInteractions($type, array $problems)
    {
        if (in_array($type, ['API', 'JSON'])) {
            return response()->json([
                'status' => 0,
                'message' => implode(' ', $problems),
                'errors' => ['interactions' => $problems],
            ], 422);
        }

        return redirect()->back()->withInput()->withErrors(['interactions' => $problems]);
    }

    public function destroy(Request $request, $id)
    {
        if ($denied = $this->refuseLearner($request)) {
            return $denied;
        }
        $type = $request->type;
        $uid = $request->uid ?? null; // Get uid from request

        $video = $this->findVideo($id);

        // Optional: Check if user has permission to delete (if uid is provided)
        if ($uid && $video->created_by != $uid && $video->updated_by != $uid) {
            $res['status'] = 0;
            $res['message'] = 'You do not have permission to delete this video';
            if ($type == 'API') {
                return response()->json($res);
            }
            return redirect()->back()->with('error', 'You do not have permission to delete this video');
        }

        // Delete associated interactions first (due to foreign key constraint); both deletes succeed or neither does.
        $deleted = DB::transaction(function () use ($video, $id) {
            H5pVideoInteraction::where('video_id', $id)->delete();

            return $video->delete();
        });

        $res['status'] = $deleted ? 1 : 0;
        $res['message'] = $deleted ? 'Video deleted successfully' : 'Video deletion failed';

        if ($type == 'API') {
            return response()->json($res);
        }

        // Redirect back with parameters if available
        $params = [];
        if ($request->chapter_id) $params['chapter_id'] = $request->chapter_id;
        if ($request->standard_id) $params['standard_id'] = $request->standard_id;
        if ($request->subject_id) $params['subject_id'] = $request->subject_id;

        if (!empty($params)) {
            return redirect()->route('h5p_interactive_video.index', $params)->with('data', $res);
        }

        return redirect()->route('h5p_interactive_video.index')->with('data', $res);
    }

    // ── Server-side grading and completion ──────────────────────────────────

    /**
     * POST h5p_interactive_video/{id}/answer
     *
     * Grades one answer against the stored key, records the result through the PAL xAPI pipeline under the
     * verified learner, and only then reveals the correct answer. In assessment mode the first answer to a
     * question within an attempt is final.
     */
    public function answer(Request $request, $id)
    {
        $data = $request->validate([
            'interaction_id' => 'required|integer',
            'answer' => 'required',
            'registration' => 'required|string',
            'mode' => 'nullable|in:practice,assessment',
        ]);
        if (! InteractiveVideoAssessment::isValidRegistration($data['registration'])) {
            return response()->json(['status' => 0, 'message' => 'Invalid attempt id.'], 422);
        }

        $video = $this->findVideo($id, true);
        $interaction = $video->interactions->firstWhere('id', (int) $data['interaction_id']);
        if (! $interaction) {
            return response()->json(['status' => 0, 'message' => 'Question not found.'], 404);
        }
        $row = $interaction->getAttributes();
        if (! InteractiveVideoAssessment::isScored($row)) {
            return response()->json(['status' => 0, 'message' => 'This item is not scored.'], 422);
        }
        if (! InteractiveVideoAssessment::isValidAnswer($row, $data['answer'])) {
            return response()->json(['status' => 0, 'message' => 'Complete your answer using the listed options.'], 422);
        }

        $learnerId = (int) session()->get('user_id');
        $mode = $data['mode'] ?? 'practice';
        $prior = $this->attemptAnswers($video->id, $data['registration'], $learnerId)[(int) $interaction->id] ?? null;

        if ($prior !== null && $mode === 'assessment') {
            // Final: report what was recorded, record nothing new.
            return response()->json([
                'status' => 1,
                'correct' => $prior['correct'],
                'correct_answer' => (string) $interaction->correct_answer,
                'selected' => $prior['response'],
                'already_answered' => true,
            ]);
        }

        $correct = InteractiveVideoAssessment::grade($row, $data['answer']);
        $recorded = $this->record($video, 'answered', [
            'success' => $correct,
            'response' => trim((string) $data['answer']),
        ], $data['registration'], ['interaction_id' => (int) $interaction->id, 'mode' => $mode], $learnerId);

        if (! $recorded && $mode === 'assessment') {
            // An assessment answer that cannot be recorded would silently not count.
            return response()->json(['status' => 0, 'message' => 'We could not record your answer. Please try again.'], 503);
        }

        return response()->json([
            'status' => 1,
            'correct' => $correct,
            'correct_answer' => (string) $interaction->correct_answer,
            'selected' => trim((string) $data['answer']),
            'already_answered' => false,
        ]);
    }

    /**
     * POST h5p_interactive_video/{id}/complete
     *
     * The score is computed here from the answers this learner recorded in this attempt, never accepted
     * from the browser. An assessment cannot be completed with a scored question unanswered.
     */
    public function complete(Request $request, $id)
    {
        $data = $request->validate([
            'registration' => 'required|string',
            'mode' => 'nullable|in:practice,assessment',
        ]);
        if (! InteractiveVideoAssessment::isValidRegistration($data['registration'])) {
            return response()->json(['status' => 0, 'message' => 'Invalid attempt id.'], 422);
        }

        $video = $this->findVideo($id, true);
        $learnerId = (int) session()->get('user_id');
        $mode = $data['mode'] ?? 'practice';

        $answers = array_map(fn ($a) => $a['correct'], $this->attemptAnswers($video->id, $data['registration'], $learnerId));
        $rows = $video->interactions->map(fn ($i) => $i->getAttributes())->all();
        $summary = InteractiveVideoAssessment::summarise($rows, array_filter($answers, fn ($c) => $c !== null));

        if ($mode === 'assessment' && ! $summary['complete']) {
            return response()->json([
                'status' => 0,
                'completed' => false,
                'message' => 'Answer every question to finish the assessment.',
                'answered' => $summary['answered'],
                'scored' => $summary['scored'],
            ], 422);
        }

        $alreadyDone = TelemetryEvent::where('actor_id', $learnerId)
            ->where('context_id', $data['registration'])->where('verb', 'completed')
            ->where('object_id', 'like', '%interactive_video:' . $video->id)->exists();
        if (! $alreadyDone) {
            $result = ['completion' => true];
            if ($summary['scored'] > 0) {
                $result['score'] = ['raw' => $summary['correct'], 'max' => $summary['scored'], 'scaled' => round($summary['correct'] / $summary['scored'], 4)];
            }
            $this->record($video, 'completed', $result, $data['registration'], ['mode' => $mode], $learnerId);
        }

        return response()->json([
            'status' => 1,
            'completed' => true,
            'correct' => $summary['correct'],
            'scored' => $summary['scored'],
            'answered' => $summary['answered'],
            'percent' => $summary['percent'],
        ]);
    }

    /**
     * The learner's recorded answers in one attempt, latest per question: interaction id => [correct, response].
     * Read from the existing xAPI telemetry store, scoped to the learner, the attempt and the video.
     *
     * @return array<int,array{correct:?bool,response:?string}>
     */
    private function attemptAnswers(int $videoId, string $registration, int $learnerId): array
    {
        $events = TelemetryEvent::where('actor_id', $learnerId)
            ->where('context_id', $registration)->where('verb', 'answered')
            ->where('object_id', 'like', '%interactive_video:' . $videoId)
            ->orderBy('id')->get();

        $answers = [];
        foreach ($events as $event) {
            $statement = (array) $event->raw_statement;
            $interactionId = $statement['context']['extensions']['interaction_id'] ?? null;
            if ($interactionId === null) {
                continue;
            }
            $result = (array) ($statement['result'] ?? []);
            $answers[(int) $interactionId] = [
                'correct' => array_key_exists('success', $result) ? ($result['success'] === null ? null : (bool) $result['success']) : null,
                'response' => isset($result['response']) ? (string) $result['response'] : null,
            ];
        }

        return $answers;
    }

    /** Writes a server-built xAPI statement through the same pipeline other H5P types use. False if that failed. */
    private function record(H5pInteractiveVideo $video, string $verb, array $result, string $registration, array $extensions, int $learnerId): bool
    {
        $statement = [
            'verb' => ['id' => 'http://adlnet.gov/expapi/verbs/' . $verb],
            'object' => ['id' => 'interactive_video:' . $video->id],
            'timestamp' => now()->toIso8601String(),
            'context' => [
                'registration' => $registration,
                'extensions' => array_merge([
                    'chapter_id' => $video->chapter_id,
                    'subject_id' => $video->subject_id,
                    'standard_id' => $video->standard_id,
                    'server_graded' => true,
                ], $extensions),
            ],
            'result' => $result,
        ];

        try {
            app(H5PXapiPipeline::class)->process($statement, $learnerId, null, [
                'chapter_id' => $video->chapter_id,
                'subject_id' => $video->subject_id,
                'standard_id' => $video->standard_id,
                'sub_institute_id' => (int) $video->sub_institute_id,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('h5p interactive video: could not record a result', ['video' => $video->id, 'verb' => $verb, 'error' => $e->getMessage()]);

            return false;
        }
    }
}

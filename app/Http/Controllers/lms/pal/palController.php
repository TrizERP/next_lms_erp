<?php
 
namespace App\Http\Controllers\lms\pal;
 
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use GenTux\Jwt\GetsJwtToken;
use GenTux\Jwt\Exceptions\NoTokenException;
use function App\Helpers\is_mobile;
use function App\Helpers\getStudents;
use App\Http\Controllers\AJAXController;
use App\Http\Controllers\lms\onlineExamController;
use App\Models\lms\lmsQuestionMasterModel;
use App\Models\lms\lmsOnlineExamAnswerStudent;
// // use App\Models\lms\lmsOnlineExamStudent;
use App\Models\lms\lmsOnlineExamAnswerModel;
use App\Models\lms\lmsOnlineExamModel;
use App\Models\lms\answermasterModel;
use App\Models\lms\lmsQuestionMappingModel;
use App\Models\lms\questionpaperModel;
use App\Models\lms\lmsmappingtypeModel;
use DB;
use App\Models\lms\chapterModel;
use App\Models\lms\contentModel;
use App\Models\lms\contentmappingtypeModel;
use App\Models\lms\topicModel;
use App\Models\school_setup\sub_std_mapModel;
use App\Services\OpenAIService;
use App\Services\PAL\Integration\ConceptImageSearchService;
use App\Services\PAL\Integration\JourneyImageService;
use App\Services\PAL\Integration\PedagogySuggestedContentService;
use App\Services\PAL\Integration\PedagogySuggestedContentExplainer;
use App\Services\PAL\Runtime\BktEngine;
use App\Services\PAL\Intelligence\MisconceptionIntelligenceEngine;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use function App\Helpers\neo4jCreateNode;
use function App\Helpers\neo4jCreateRelationship;
use App\Services\PAL\Questions\ServableQuestions;
use App\Services\PAL\Questions\PalInteractiveAnswers;
use App\Services\PAL\Questions\PalQuestionForms;

class palController extends Controller
{
    use GetsJwtToken;

    /**
     * Resolve the acting student/institute context for this request, without
     * trusting a client-supplied user_id/sub_institute_id outright.
     *
     * - Web (session) callers: always use the session identity; any
     *   client-supplied override is ignored.
     * - Token (API/SPA) callers with no session: require a valid JWT (the
     *   same GenTux token PalApiAuth validates on api/pal/*) and only allow
     *   acting on behalf of another user_id when the token belongs to
     *   staff/admin scoped to that student's own institute.
     *
     * Aborts with 401/403 on failure instead of silently trusting the request.
     */
    private function resolveAuthorizedContext(Request $request): array
    {
        $sessionUserId = session()->get('user_id');
        if (!empty($sessionUserId)) {
            // Two kinds of caller reach this branch, and they are treated
            // differently on purpose.
            //
            // A genuine WEB session (browser cookie, no bearer token) ignores a
            // client-supplied `user_id` entirely — session identity wins, so a
            // logged-in user cannot escalate by editing a query string.
            //
            // An API caller arrives with a bearer token, and SessionMiddleware
            // hydrates a session FROM it. That request is exactly what the
            // ownership rule below was written for, and before this it returned
            // here first — silently ignoring `user_id`. It never leaked one
            // student's data to another (it served the caller their own), but a
            // staff request for a student's data returned the staff member's
            // own, and no cross-user request was ever refused.
            if ($request->bearerToken() === null) {
                return [
                    'student_id' => $sessionUserId,
                    'sub_institute_id' => session()->get('sub_institute_id'),
                    'syear' => $request->get('syear') ?: session()->get('syear'),
                ];
            }

            [$targetStudentId, $subInstituteId] = $this->resolveTargetStudent(
                $request,
                (int) $sessionUserId,
                (bool) session()->get('is_student'),
                (int) session()->get('is_admin'),
                (int) session()->get('user_profile_id'),
                (string) session()->get('sub_institute_id')
            );

            return [
                'student_id' => $targetStudentId,
                'sub_institute_id' => $subInstituteId ?: session()->get('sub_institute_id'),
                'syear' => $request->get('syear') ?: session()->get('syear'),
            ];
        }

        try {
            $jwt = $this->jwtToken($request);
            if (!$jwt->validate()) {
                abort(response()->json(['status' => 0, 'message' => 'Invalid or expired authentication token.'], 401));
            }
            $payload = $jwt->payload();
        } catch (NoTokenException $e) {
            abort(response()->json(['status' => 0, 'message' => 'Authentication token is required.'], 401));
        } catch (\Throwable $e) {
            abort(response()->json(['status' => 0, 'message' => 'Invalid authentication token.'], 401));
        }

        $callerId = (int) ($payload['id'] ?? 0);
        if ($callerId <= 0) {
            abort(response()->json(['status' => 0, 'message' => 'Authentication token is malformed.'], 401));
        }

        [$targetStudentId, $subInstituteId] = $this->resolveTargetStudent(
            $request,
            $callerId,
            !empty($payload['is_student']),
            (int) ($payload['is_admin'] ?? 0),
            (int) ($payload['user_profile_id'] ?? 0),
            (string) ($payload['sub_institute_id'] ?? '')
        );

        return [
            'student_id' => $targetStudentId,
            'sub_institute_id' => $subInstituteId,
            'syear' => $request->get('syear'),
        ];
    }

    /**
     * Which student's data this caller may read, and under which institute.
     *
     * One rule, two identity sources — a hydrated session and a bearer token
     * carry the same facts, and the rule must not depend on which one the
     * request arrived with. It previously lived only on the token path, which
     * is why the session path never enforced it.
     *
     * Aborts 403 rather than returning a flag: every caller of this is about to
     * read a named student's data, and there is no safe way to continue.
     *
     * @return array{0:int, 1:mixed} [targetStudentId, subInstituteId]
     */
    private function resolveTargetStudent(
        Request $request,
        int $callerId,
        bool $isStudent,
        int $isAdmin,
        int $userProfileId,
        string $callerSubInstitute
    ): array {
        $requestedStudentId = $request->get('user_id');
        $targetStudentId = $requestedStudentId ? (int) $requestedStudentId : $callerId;

        // Asking for your own data is always allowed, and is the only path a
        // browser session takes — it sends no user_id.
        if ($targetStudentId === $callerId) {
            return [$targetStudentId, $callerSubInstitute ?: $request->get('sub_institute_id')];
        }

        if ($isStudent) {
            abort(response()->json(['status' => 0, 'message' => 'You can only access your own PAL data.'], 403));
        }

        // `is_admin` is unreliable -- many genuine institute admins have
        // it null in tbluser (same reason ApiSessionHydrator falls back
        // to the profile name, and PalApiAuth falls back to profile
        // parent_id, rather than trusting is_admin alone). Admin-tier
        // profiles (Admin / School admin / Assistant admin / Principal,
        // ...) all chain up to profile id 1 via parent_id.
        $isAdminProfile = $isAdmin >= 1;
        if (!$isAdminProfile && $userProfileId > 0) {
            $profileParentId = DB::table('tbluserprofilemaster')
                ->where('id', $userProfileId)
                ->value('parent_id');
            $isAdminProfile = (int) $profileParentId === 1;
        }
        if (!$isAdminProfile) {
            abort(response()->json(['status' => 0, 'message' => 'You are not authorized to access this student\'s PAL data.'], 403));
        }

        $targetSub = DB::table('tblstudent')->where('id', $targetStudentId)->value('sub_institute_id');
        $callerInstitutes = array_filter(array_map('trim', explode(',', $callerSubInstitute)), 'strlen');

        if ($isAdmin !== 2 && !in_array((string) $targetSub, $callerInstitutes, true)) {
            abort(response()->json(['status' => 0, 'message' => 'This student belongs to a different institute.'], 403));
        }

        return [$targetStudentId, $targetSub];
    }

    /**
     * PAL write-through: persist per-question evidence into pal_assessment_results
     * and recompute the subject-level competency into pal_competencies via the
     * real BKT engine (App\Services\PAL\Runtime\BktEngine), keeping the persisted
     * mastery consistent with the same engine assessmentQuestionController uses
     * on-demand for reporting.
     *
     * pal_assessment_results/pal_competencies were previously dead tables --
     * nothing wrote to them; mastery was only ever computed live, on request,
     * from lms_online_exam_answer. This is the first real write path into them.
     *
     * concept_id is intentionally left null: lms_question_master.concept_id is
     * null for PAL questions today, so mastery is tracked at subject grain
     * until question-to-concept mapping is backfilled (see PalEvidenceRepository
     * doc comments, which record the same gap).
     */
    private function recordPalEvidenceAndMastery(int $studentId, int $subjectId, array $evidence): void
    {
        if ($studentId <= 0 || $subjectId <= 0 || empty($evidence)) {
            return;
        }

        $now = now();

        DB::table('pal_assessment_results')->insert(array_map(function ($item) use ($studentId, $now) {
            return [
                'learner_id' => $studentId,
                'question_id' => $item['question_id'],
                'is_correct' => $item['is_correct'],
                'response_time_ms' => max(0, (int) $item['response_time_ms']),
                'score' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }, $evidence));

        $this->ensurePalSubjectExists($subjectId);

        // Recompute subject mastery from the full historical response sequence,
        // the same way assessmentQuestionController::bktMasteryPercent() does for
        // its on-demand reads, so the persisted value and the live report agree.
        $sequence = DB::table('lms_online_exam_answer as lea')
            ->join('lms_question_master as q', 'q.id', '=', 'lea.question_id')
            ->where('lea.student_id', $studentId)
            ->where('q.subject_id', $subjectId)
            ->whereIn('lea.ans_status', ['right', 'wrong'])
            ->orderBy('lea.created_at')
            ->pluck('lea.ans_status')
            ->map(fn ($status) => ['correct' => $status === 'right'])
            ->all();

        if (empty($sequence)) {
            return;
        }

        $trace = BktEngine::fromSettings([])->trace($sequence);
        // pal_competencies.mastery_score is a 0-100 scale everywhere it's
        // consumed (LearnerStateEngine, RecommendationEngine, gamification,
        // etc. all threshold at 50/70/80/90 and one even does /100 to get
        // back to a 0-1 weight) -- BktEngine::trace() returns 0.0-1.0, so it
        // must be rescaled here, not stored raw.
        $masteryScore = round($trace['mastery'] * 100, 2);

        $existing = DB::table('pal_competencies')
            ->where('learner_id', $studentId)
            ->where('subject_id', $subjectId)
            ->whereNull('concept_id')
            ->first();

        $trend = 'stable';
        if ($existing) {
            if ($masteryScore > (float) $existing->mastery_score) {
                $trend = 'improving';
            } elseif ($masteryScore < (float) $existing->mastery_score) {
                $trend = 'declining';
            }
        }

        $values = [
            'learner_id' => $studentId,
            'subject_id' => $subjectId,
            'concept_id' => null,
            'mastery_score' => $masteryScore,
            'proficiency_trend' => $trend,
            'last_assessed' => $now,
            'updated_at' => $now,
        ];

        if ($existing) {
            DB::table('pal_competencies')->where('id', $existing->id)->update($values);
        } else {
            $values['created_at'] = $now;
            DB::table('pal_competencies')->insert($values);
        }
    }

    /**
     * PAL's own grading-integrity guard. Single/multiple-choice submissions
     * carry correctness as a client-declared "<answer_id>##0_or_1" flag
     * (explode("##", ...)) that the legacy grading path (get_calculate_marks(),
     * $ans_status throughout this method) trusts outright -- a student can
     * submit "##1" for any answer_id and both the displayed score and, before
     * this fix, PAL's own BKT mastery/misconception signal would accept it as
     * genuinely correct with no server-side check.
     *
     * This method is deliberately scoped to PAL's own intelligence only: it
     * feeds $palEvidence/recordMisconceptionOnWrongAnswer/
     * resolveMisconceptionsOnCorrectAnswer, NOT $ans_status itself, so the
     * legacy score/lms_online_exam behavior this controller shares with the
     * rest of the LMS is left exactly as it already was -- fixing that is a
     * separate, system-wide decision outside PAL's scope.
     */
    private function isAnswerCorrectServerSide(?int $answerId): bool
    {
        if (!$answerId) {
            return false;
        }

        return (bool) DB::table('answer_master')
            ->where('id', $answerId)
            ->where('correct_answer', 1)
            ->exists();
    }

    /**
     * Feed a wrong MCQ answer into the misconception intelligence engine. Same
     * logic onlineExamController::recordMisconceptionOnWrongAnswer() uses for
     * the standard exam path -- palController::store() is a separate
     * reimplementation of submission (it does not call onlineExamController's
     * store()), so it never triggered misconception detection at all until now.
     * Never allowed to break submission -- analysis failures are logged and
     * swallowed.
     */
    /**
     * Reassessment half of the misconception loop: nothing in the codebase
     * ever wrote pal_learner_misconceptions.status = 'resolved' (confirmed by
     * grep) -- a misconception stayed "active" forever regardless of whether
     * the learner later answered correctly. A correct answer on the same
     * concept is the reassessment signal; mark any active misconception for
     * that learner+concept resolved rather than leaving it a stale flag.
     */
    private function resolveMisconceptionsOnCorrectAnswer($studentId, $conceptId): void
    {
        if (!$studentId || !$conceptId) {
            return;
        }

        DB::table('pal_learner_misconceptions')
            ->where('learner_id', $studentId)
            ->where('concept_id', $conceptId)
            ->where('status', 'active')
            ->update(['status' => 'resolved', 'updated_at' => now()]);
    }

    private function recordMisconceptionOnWrongAnswer($studentId, $conceptId, $selectedAnswerId, $questionId = null, $subInstituteId = null): void
    {
        if (!$studentId || !$conceptId) {
            return;
        }

        try {
            // This submit path doesn't track per-question timing in a form the
            // engine expects, so a neutral mid-range value is passed rather
            // than 0 -- 0 would misclassify every wrong answer as an
            // "attention slip" in the engine's clustering.
            app(MisconceptionIntelligenceEngine::class)->analyze((int) $studentId, (int) $conceptId, [
                'selected_option' => $selectedAnswerId,
                'time_seconds'    => 15,
                'hint_used'       => false,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Misconception analysis failed on PAL submit: ' . $e->getMessage());
        }

        // Also match the answer against the CURATED library.
        //
        // The call above writes pal_misconceptions, a runtime registry holding
        // 2 rows. The authored library - pal_misconception_library, 3,662 rows
        // with 7,307 correctives - is what the Check/Re-Learn loop actually
        // serves from, and until now nothing on this submit path touched it, so
        // a learner's wrong answers never raised its detection counts and the
        // prevalence signal teachers see was built from the smaller registry
        // alone.
        //
        // Both are kept: the engine's clustering is unchanged, and this adds
        // the signal that was missing. Failures are swallowed for the same
        // reason as above - a learner must never lose a submission to
        // analytics.
        if (!$questionId) {
            return;
        }

        try {
            app(\App\Services\PAL\Content\MisconceptionLibraryService::class)->detectAndRoute(
                (int) $studentId,
                (int) $questionId,
                $selectedAnswerId,
                (int) ($subInstituteId ?? session('sub_institute_id') ?? 0)
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Misconception library routing failed on PAL submit: ' . $e->getMessage());
        }
    }

    /**
     * pal_competencies.subject_id is a real FK to pal_subjects, a taxonomy that
     * is otherwise unpopulated -- nothing else writes to it. Bridge it to the
     * legacy `subject` table by reusing the same id, so the FK is satisfiable
     * without inventing a second id space or a mapping table.
     */
    private function ensurePalSubjectExists(int $subjectId): void
    {
        if (DB::table('pal_subjects')->where('id', $subjectId)->exists()) {
            return;
        }

        $legacySubject = DB::table('subject')->where('id', $subjectId)->first();

        DB::table('pal_subjects')->insertOrIgnore([
            'id' => $subjectId,
            'name' => $legacySubject->subject_name ?? ('Subject ' . $subjectId),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function suggestedContentQuestionIdColumn()
    {
        return 'type_id';
    }

    private function misconceptionQuestionIdColumn()
    {
        return Schema::hasColumn('suggested_content', 'type_id') ? 'type_id' : 'content_id';
    }

    private function misconceptionContentType()
    {
        return 'misconception';
    }

    private function misconceptionContentTypes()
    {
        return [$this->misconceptionContentType(), 'misconcept', 'misconception'];
    }

    private function suggestedContentTextColumn()
    {
        foreach (['generated_content', 'content', 'suggested_content', 'description'] as $column) {
            if (Schema::hasColumn('suggested_content', $column)) {
                return $column;
            }
        }

        return null;
    }

    private function onlyExistingSuggestedContentColumns(array $data)
    {
        foreach (array_keys($data) as $column) {
            if (!Schema::hasColumn('suggested_content', $column)) {
                unset($data[$column]);
            }
        }

        return $data;
    }

    private function suggestedContentTypeAllows($type)
    {
        if (!Schema::hasColumn('suggested_content', 'type') || DB::getDriverName() !== 'mysql') {
            return true;
        }

        $typeColumn = collect(DB::select("SHOW COLUMNS FROM suggested_content WHERE Field = 'type'"))->first();
        $typeDefinition = $typeColumn->Type ?? '';

        return stripos($typeDefinition, 'enum') === false || stripos($typeDefinition, "'" . $type . "'") !== false;
    }

    private function buildMisconceptionSummary($question, $chapterName)
    {
        $questionText = strip_tags($question->question ?? '');
        $correctAnswer = strip_tags($question->correct_answer ?? '');
        $wrongCount = (int) ($question->wrong_count ?? 0);

        return '<p><strong>Chapter:</strong> ' . e($chapterName) . '</p>'
            . '<p><strong>Question:</strong> ' . e($questionText) . '</p>'
            . '<p><strong>Correct Answer:</strong> ' . e($correctAnswer) . '</p>'
            . '<p>This question was answered incorrectly ' . $wrongCount . ' time' . ($wrongCount === 1 ? '' : 's') . '.</p>';
    }

    private function buildMisconceptionAIPrompt($question, $chapterName, $subjectName)
    {
        $questionText = strip_tags($question->question ?? '');
        $correctAnswer = strip_tags($question->correct_answer ?? '');
        $wrongCount = (int) ($question->wrong_count ?? 0);

        return "Create remedial learning content for a student's misconception.\n"
            . "Subject: {$subjectName}\n"
            . "Chapter: {$chapterName}\n"
            . "Question: {$questionText}\n"
            . "Correct answer: {$correctAnswer}\n"
            . "Wrong attempts: {$wrongCount}\n\n"
            . "Write student-friendly content that explains the misconception, the correct concept, a worked example, and 3 short practice questions with answers. "
            . "Return clean HTML only using headings, paragraphs, ordered/unordered lists, and bold text. Do not include apologies or conversational filler.";
    }

    private function generateMisconceptionAIContent($question, $chapterName, $subjectName)
    {
        try {
            $openAIService = new OpenAIService();
            $generatedContent = trim((string) $openAIService->generateContent(
                $this->buildMisconceptionAIPrompt($question, $chapterName, $subjectName),
                0,
                'pal_intelligence'
            ));

            if (!empty($generatedContent)) {
                return $generatedContent;
            }
        } catch (\Throwable $e) {
            \Log::error('Misconception AI provider failed: ' . $e->getMessage(), [
                'question_id' => $question->question_id ?? null,
                'chapter' => $chapterName,
            ]);
        }

        return $this->buildMisconceptionSummary($question, $chapterName);
    }

    private function saveMisconceptionContentHtml($htmlContent, $questionId)
    {
        $directory = public_path('lms_content_file/misconception');
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $fileName = 'misconception_' . $questionId . '_' . time() . '.html';
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>Misconception Content</title>'
            . '<style>body{font-family:Arial,sans-serif;line-height:1.6;padding:24px;color:#1f2937;max-width:960px;margin:auto;}'
            . 'h1,h2,h3{color:#111827;} .content{background:#fff;}</style></head><body><div class="content">'
            . $htmlContent
            . '</div></body></html>';

        file_put_contents($directory . DIRECTORY_SEPARATOR . $fileName, $html);

        return url('lms_content_file/misconception/' . $fileName);
    }

    private function syncMisconceptionContentMappings($contentId, $question)
    {
        if (empty($contentId)) {
            return;
        }

        DB::table('content_mapping_type')->where('content_id', $contentId)->delete();

        if (empty($question->mapping)) {
            return;
        }

        foreach ($question->mapping as $mapping) {
            $mappingTypeId = is_array($mapping) ? ($mapping['type_id'] ?? null) : ($mapping->type_id ?? null);
            $mappingValueId = is_array($mapping) ? ($mapping['value_id'] ?? null) : ($mapping->value_id ?? null);

            if (empty($mappingTypeId) || empty($mappingValueId)) {
                continue;
            }

            contentmappingtypeModel::insert([
                'content_id' => $contentId,
                'mapping_type_id' => $mappingTypeId,
                'mapping_value_id' => $mappingValueId,
            ]);
        }
    }

    private function createMisconceptionContentMaster($question, $chapterId, $chapterName, $subjectName, $studentLevel, $studentId, $subInstituteId, $syear)
    {
        $generatedContent = $this->generateMisconceptionAIContent($question, $chapterName, $subjectName);
        $contentUrl = $this->saveMisconceptionContentHtml($generatedContent, $question->question_id);
        $title = 'Misconception Content';

        $existingContent = contentModel::where('title', $title)
            ->where('chapter_id', $chapterId)
            ->where('topic_id', $question->question_id)
            ->where('sub_institute_id', $subInstituteId)
            ->where('created_by', $studentId)
            ->first();

        $content = [
            'grade_id' => 0,
            'standard_id' => $question->standard_id,
            'subject_id' => $question->subject_id,
            'chapter_id' => $chapterId,
            'topic_id' => $question->question_id,
            'title' => $title,
            'description' => strip_tags($question->question ?? ''),
            'file_folder' => '/lms_content_file',
            'filename' => $contentUrl,
            'url' => $contentUrl,
            'file_type' => 'link',
            'file_size' => 0,
            'show_hide' => 1,
            'sort_order' => 0,
            'meta_tags' => 'misconception',
            'content_category' => 'Misconception Content',
            'created_by' => $studentId,
            'sub_institute_id' => $subInstituteId,
            'basic_advance' => 0,
            'syear' => $syear,
            'created_at' => now(),
        ];

        if (Schema::hasColumn('content_master', 'user_profile_name')) {
            $content['user_profile_name'] = 'student';  
        }

        if ($existingContent) {
            $existingContent->update($content);
            $this->syncMisconceptionContentMappings($existingContent->id, $question);
            return $existingContent->id;
        }

        contentModel::insert($content);
        $contentId = DB::getPDO()->lastInsertId();
        $this->syncMisconceptionContentMappings($contentId, $question);

        return $contentId;
    }

public function index(Request $request){
        $type = $request->type;
        $res['message'] = "no data";
        $ctx = $this->resolveAuthorizedContext($request);
        $student_id = $ctx['student_id'];
        $sub_institute_id = $ctx['sub_institute_id'];
        $syear = $ctx['syear'];

        $studentData = getStudents([$student_id],$sub_institute_id, $syear);
        $ajaxController = new AJAXController;
        $newData=$getSubjectList=$getchapterList=[];

        if(!empty($studentData)){
            $newData = $studentData[$student_id];
            $currentStandard = $studentData[$student_id]['standard_id'];
            $request->merge(['standard_id' => $currentStandard]);
            $getSubjectList=$ajaxController->getSubjectList($request)->original;
            // get chapters list 
            if(!empty($getSubjectList)){
                foreach ($getSubjectList as $subject_id => $subject_name) {
                    $request->merge(['standard_id' => $currentStandard,'subject_id'=>$subject_id]);
                    $getchapterList[$subject_id]=$ajaxController->getChapterList($request)->original;   
                }
            }
        }
        $res['studentDetails'] = $newData;
        $res['subjectList'] =$getSubjectList;
        $res['chapterList'] =$getchapterList;  
        
        // Get PAL exam attempts for this student
        $res['attemptExams'] = questionpaperModel::join('lms_online_exam as loes','loes.question_paper_id','=','question_paper.id')
        ->where('question_paper.created_by',$student_id)->where(['question_paper.sub_institute_id'=>$sub_institute_id])->where('question_paper.exam_type','PAL')->get()->toArray();
        
        $perChapterQuiz = [];
        foreach($res['attemptExams'] as $exam){
            if(!isset($perChapterQuiz[$exam['paper_desc']])){
                $perChapterQuiz[$exam['paper_desc']]=0;
            }
            $perChapterQuiz[$exam['paper_desc']]++;
        }
        $res['perChapterQuiz'] = $perChapterQuiz;

        // Get diagnostic attempts for this student
        $diagnosticAttempts = \App\Models\PAL\DiagnosticAttempt::where('student_id', $student_id)
            ->where('status', 'submitted')
            ->orderByDesc('id')
            ->get()
            ->unique('chapter_id')
            ->keyBy('chapter_id');
        $res['diagnosticAttempts'] = $diagnosticAttempts;

        // Calculate chapter count per subject and total counts
        $subjectChapterCounts = [];
        $totalChapters = 0;
        foreach ($getchapterList as $subject_id => $chapters) {
            $count = count($chapters);
            $subjectChapterCounts[$subject_id] = $count;
            $totalChapters += $count;
        }
        $res['subjectChapterCounts'] = $subjectChapterCounts;
        $res['totalSubjects'] = count($getSubjectList);
        $res['totalChapters'] = $totalChapters;

        return is_mobile($type, 'lms/pal/show', $res, "view");        
    }
    
    /**
     * Get Student Result API - Returns student level based on their exam performance
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */

  private function getMisconceptionQuestions($student_id, $chapter_id)
{
    $data = DB::select("
        SELECT 
            q.id as question_id,
            q.question_title as question,
            q.standard_id,
            q.subject_id,
            q.chapter_id,
            GROUP_CONCAT(DISTINCT am.answer) as correct_answer,
            COUNT(*) as wrong_count
        FROM lms_online_exam_answer_student lea
        JOIN lms_question_master q ON q.id = lea.question_id
        LEFT JOIN answer_master am 
            ON am.question_id = q.id AND am.correct_answer = 1
        JOIN question_paper qp ON qp.id = lea.question_paper_id
        WHERE lea.student_id = ?
        AND lea.ans_status = 'wrong'
        AND qp.paper_desc = ?
        GROUP BY q.id, q.question_title, q.standard_id, q.subject_id, q.chapter_id
    ", [$student_id, $chapter_id]);

    // Get mapping type and mapping value for each question only
    foreach ($data as &$question) {
        $mappingData = lmsQuestionMappingModel::select(
            'lms_question_mapping.questionmaster_id',
            't.name as type_name', 
            't.id as type_id',
            't1.name as value_name', 
            't1.id as value_id'
        )
        ->join('lms_mapping_type as t', 't.id', '=', 'lms_question_mapping.mapping_type_id')
        ->join('lms_mapping_type as t1', 't1.id', '=', 'lms_question_mapping.mapping_value_id')
        ->where(['questionmaster_id' => $question->question_id])
        ->get()
        ->toArray();
        
        $question->mapping = $mappingData;
    }

    return $data;
}

  public function misconception(Request $request)
{
    $chapter_id = $request->chapter_id;
    $ctx = $this->resolveAuthorizedContext($request);
    $student_id = $ctx['student_id'];
    $sub_institute_id = $ctx['sub_institute_id'];
    $syear = $ctx['syear'];

    $data = $this->getMisconceptionQuestions($student_id, $chapter_id);
    $questionIds = array_map(function ($question) {
        return $question->question_id;
    }, $data);
    $generatedQuestionIds = [];
    $contentIdColumn = $this->suggestedContentQuestionIdColumn();

    if (!empty($questionIds)) {
        $generatedQuestionIds = DB::table('suggested_content')
            ->join('content_master as cm', 'cm.id', '=', 'suggested_content.' . $contentIdColumn)
            ->where('suggested_content.type', $this->misconceptionContentType())
            ->where('student_id', $student_id)
            ->where('suggested_content.sub_institute_id', $sub_institute_id)
            ->where('suggested_content.syear', $syear)
            ->whereIn('cm.title', array_map(function ($questionId) {
                return 'Misconception Content';
            }, $questionIds))
            ->pluck('cm.title')
            ->map(function ($title) {
                return (int) str_replace('Misconception Content ', '', $title);
            })
            ->toArray();
    }

    foreach ($data as &$question) {
        $question->content_generated = in_array((int) $question->question_id, $generatedQuestionIds);
    }

    return response()->json([
        'status' => 1,
        'data' => $data
    ]);
}

public function generateMisconceptionContent(Request $request)
{
    $chapter_id = $request->input('chapter_id');
    $ctx = $this->resolveAuthorizedContext($request);
    $student_id = $ctx['student_id'];
    $sub_institute_id = $ctx['sub_institute_id'];
    $syear = $ctx['syear'];

    if (empty($chapter_id)) {
        return response()->json(['status' => 0, 'message' => 'Chapter is required']);
    }

    $questions = $this->getMisconceptionQuestions($student_id, $chapter_id);

    if (empty($questions)) {
        return response()->json(['status' => 0, 'message' => 'No wrong questions found for this chapter']);
    }

    if (!$this->suggestedContentTypeAllows($this->misconceptionContentType())) {
        return response()->json([
            'status' => 0,
            'message' => "Run php artisan migrate first. suggested_content.type enum does not allow '" . $this->misconceptionContentType() . "'.",
        ]);
    }

    $contentIdColumn = $this->suggestedContentQuestionIdColumn();
    $studentLevel = $this->getCurrentLevelForChapter($student_id, $sub_institute_id, $chapter_id);

    $generatedCount = 0;
    $skippedCount = 0;
    $failed = [];

    $chapterNameColumn = Schema::hasColumn('chapter_master', 'chapter_name') 
        ? 'chapter_name' 
        : (Schema::hasColumn('chapter_master', 'name') ? 'name' : 'id');
    
    $chapterName = DB::table('chapter_master')
        ->where('id', $chapter_id)
        ->value($chapterNameColumn) ?? '';

    $subjectName = DB::table('sub_std_map')
        ->where('standard_id', $questions[0]->standard_id ?? null)
        ->where('subject_id', $questions[0]->subject_id ?? null)
        ->where('sub_institute_id', $sub_institute_id)
        ->value('display_name') ?? '';

    foreach ($questions as $question) {
        try {
            $contentId = $this->createMisconceptionContentMaster(
                $question,
                $chapter_id,
                $chapterName,
                $subjectName,
                $studentLevel,
                $student_id,
                $sub_institute_id,
                $syear
            );

            $updatedRows = DB::table('suggested_content')
                ->whereIn('type', $this->misconceptionContentTypes())
                ->where($contentIdColumn, $question->question_id)
                ->where('student_id', $student_id)
                ->where('sub_institute_id', $sub_institute_id)
                ->where('syear', $syear)
                ->update($this->onlyExistingSuggestedContentColumns([
                    $contentIdColumn => $contentId,
                    'type' => $this->misconceptionContentType(),
                    'student_level' => $studentLevel,
                    'content_visited' => 0,
                    'standard_id' => $question->standard_id,
                    'subject_id' => $question->subject_id,
                    'chapter_id' => $chapter_id,
                    'updated_at' => now(),
                ]));

            if ($updatedRows > 0) {
                $generatedCount++;
                continue;
            }

            $exists = DB::table('suggested_content')
                ->where('type', $this->misconceptionContentType())
                ->where($contentIdColumn, $contentId)
                ->where('student_id', $student_id)
                ->where('sub_institute_id', $sub_institute_id)
                ->where('syear', $syear)
                ->exists();

            if ($exists) {
                $skippedCount++;
                continue;
            }

            $insertData = [
                'type' => $this->misconceptionContentType(),
                $contentIdColumn => $contentId,
                'student_level' => $studentLevel,
                'content_visited' => 0,
                'standard_id' => $question->standard_id,
                'subject_id' => $question->subject_id,
                'chapter_id' => $chapter_id,
                'sub_institute_id' => $sub_institute_id,
                'syear' => $syear,
                'student_id' => $student_id,
                'created_by' => $student_id,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            $insertData = $this->onlyExistingSuggestedContentColumns($insertData);

            \Log::info('Inserting into suggested_content', [
                'question_id' => $question->question_id,
                'content_id_column' => $contentIdColumn,
                'content_id' => $contentId,
            ]);

            DB::table('suggested_content')->insert($insertData);
            $generatedCount++;
            
        } catch (\Throwable $e) {
            \Log::error('Misconception AI content generation failed: ' . $e->getMessage(), [
                'question_id' => $question->question_id,
                'chapter_id' => $chapter_id,
                'error_type' => get_class($e)
            ]);
            $failed[] = $question->question_id;
        }
    }

    $status = empty($failed) ? 1 : (($generatedCount > 0) ? 1 : 0);
    $message = "Generated: $generatedCount, Skipped: $skippedCount";
    
    if (!empty($failed)) {
        $message .= ", Failed: " . count($failed) . " questions";
    } else {
        $message .= " - All successful!";
    }

    return response()->json([
        'status' => $status,
        'message' => $message,
        'generated' => $generatedCount,
        'skipped' => $skippedCount,
        'failed' => $failed,
    ]);
}
    public function getStudentResult(Request $request)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $student_id = $ctx['student_id'];
        $sub_institute_id = $ctx['sub_institute_id'];
        $syear = $ctx['syear'];

        // Get the latest PAL exam result for the student
        $latestExam = DB::table('lms_online_exam_student as loes')
            ->join('question_paper as qp', 'qp.id', '=', 'loes.question_paper_id')
            ->where('loes.student_id', $student_id)
            ->where('qp.exam_type', 'PAL')
            ->where('qp.sub_institute_id', $sub_institute_id)
            ->orderBy('loes.created_at', 'DESC')
            ->first();

        $studentLevel = null;
        $studentLevelId = null;

        if ($latestExam) {
            // Calculate performance percentage
            $totalQuestions = $latestExam->total_right + $latestExam->total_wrong;
            $percentage = $totalQuestions > 0 ? ($latestExam->total_right / $totalQuestions) * 100 : 0;

            // Determine student level based on performance
            // Easy: < 40%, Medium: 40-70%, Hard: > 70%
            if ($percentage < 40) {
                $studentLevel = 'easy';
            } elseif ($percentage < 70) {
                $studentLevel = 'medium';
            } else {
                $studentLevel = 'hard';
            }

            // Get the level id from lms_mapping_type table
            $levelMapping = lmsmappingtypeModel::where('name', $studentLevel)
                // ->where('sub_institute_id', $sub_institute_id)
                ->first();

            if ($levelMapping && $levelMapping->id) {
                $studentLevelId = $levelMapping->id;
            } else {
                // If level not found, get default "easy" level id
                $easyLevel = lmsmappingtypeModel::where('name', 'easy')
                    ->where('sub_institute_id', $sub_institute_id)
                    ->first();
                $studentLevelId = $easyLevel ? $easyLevel->id : null;
            }
        } else {
            // No previous exam, default to easy level
            $studentLevel = 'easy';
            $easyLevel = lmsmappingtypeModel::where('name', 'easy')
                // ->where('sub_institute_id', $sub_institute_id)
                ->first();
            $studentLevelId = $easyLevel ? $easyLevel->id : null;
        }

        return response()->json([
            'status' => 1,
            'message' => 'Success',
            'student_level' => $studentLevel,
            'student_level_id' => $studentLevelId,
            'latest_exam' => $latestExam
        ]);
    }

    /**
     * Get the next level based on current student level
     * 
     * @param string $currentLevel
     * @return string
     */
    private function getNextLevel($currentLevel)
    {
        $levelMap = [
            'easy' => 'medium',
            'medium' => 'hard',
            'hard' => 'hard'
        ];

        return $levelMap[$currentLevel] ?? 'medium';
    }

    private function formatLevelLabel($level)
    {
        return ucfirst(strtolower((string) $level));
    }

    private function deduplicateContentData(array $contentData)
    {
        $seenContentIds = [];
        $deduplicated = [];

        foreach ($contentData as $chapterId => $categories) {
            foreach ($categories as $category => $contents) {
                foreach ($contents as $content) {
                    $contentType = is_array($content)
                        ? ($content['content_type'] ?? $content['type'] ?? $category)
                        : ($content->content_type ?? $content->type ?? $category);

                    if ($contentType === 'misconception_content') {
                        $contentId = is_array($content)
                            ? ($content['question_id'] ?? $content['generated_content'] ?? $content['id'] ?? null)
                            : ($content->question_id ?? $content->generated_content ?? $content->id ?? null);
                    } else {
                        $contentId = is_array($content)
                            ? ($content['id'] ?? $content['content_id'] ?? $content['filename'] ?? $content['title'] ?? $content['content_title'] ?? null)
                            : ($content->id ?? $content->content_id ?? $content->filename ?? $content->title ?? $content->content_title ?? null);
                    }

                    $dedupeKey = $contentType . ':' . $contentId;

                    if (empty($contentId) || isset($seenContentIds[$dedupeKey])) {
                        continue;
                    }

                    $seenContentIds[$dedupeKey] = true;
                    $deduplicated[$chapterId][$category][] = $content;
                }
            }
        }

        return $deduplicated;
    }

    /**
     * Get level ID from lms_mapping_type by level name
     * 
     * @param string $levelName
     * @param int $subInstituteId
     * @return int|null
     */
  private function getLevelId($levelName, $subInstituteId)
    {
        $level = lmsmappingtypeModel::where('name', $levelName)
            // ->where('sub_institute_id', $subInstituteId)
 ->where('parent_id', 9)
            ->first();

        return $level ? $level->id : null;
    }

    private function getCurrentLevelForChapter($studentId, $subInstituteId, $chapterId)
    {
        $latestExam = DB::table('lms_online_exam as loes')
            ->join('question_paper as qp', 'qp.id', '=', 'loes.question_paper_id')
            ->where('loes.student_id', $studentId)
            ->where('qp.exam_type', 'PAL')
            ->where('qp.sub_institute_id', $subInstituteId)
            ->where('qp.paper_desc', $chapterId)
            ->orderBy('loes.created_at', 'DESC')
            ->first();

        if (!$latestExam) {
            return 'easy';
        }

        $totalQuestions = $latestExam->total_right + $latestExam->total_wrong;
        $percentage = $totalQuestions > 0 ? ($latestExam->total_right / $totalQuestions) * 100 : 0;

        if ($percentage < 40) {
            return 'easy';
        }

        if ($percentage < 70) {
            return 'medium';
        }

        return 'hard';
    }

    private function getRandomPalQuestions($subInstituteId, $standardId, $subjectId, $chapterId, $limit = 10, array $levelIds = [], array $excludeQuestionIds = [])
    {
        // NO JOIN ON `answer_master`. There used to be one, and it was
        // redundant even then -- `ServableQuestions` already tests for options
        // with an EXISTS, and the join's only other effect was to multiply a
        // question by its option count, which is what the `distinct()` below
        // was undoing.
        //
        // It is now actively wrong: an INNER join excludes every question with
        // no options at all, which is exactly the set the constraint below was
        // widened to admit. A blank or a match-the-following would have been
        // dropped here before the servability rule ever saw it, and the
        // widening would have looked like it did nothing.
        //
        // `distinct()` stays, because the difficulty join further down still
        // multiplies a question mapped at more than one level.
        $query = DB::table('lms_question_master as lqm')
            ->select('lqm.*')
            ->distinct()
            ->where('lqm.sub_institute_id', $subInstituteId)
            ->where('lqm.standard_id', $standardId)
            ->where('lqm.subject_id', $subjectId)
            ->where('lqm.chapter_id', $chapterId);

        // Answerability, not the type label, decides what PAL may serve: this
        // admits assertion & reason and CBE items (4 options, 1 marked answer)
        // that the old `question_type_id = 1` test hid, and excludes type-1 rows
        // that have a single option and nothing to choose between.
        //
        // It now also admits the forms whose answer is TYPED rather than
        // chosen -- a blank, a value, a pair to match. Those carry no
        // `answer_master` rows at all, so the options-only rule could never
        // reach them however many the chapter held, and a PAL Test could only
        // ever be multiple choice. They are drawn on the same standard: a
        // stored model answer to mark against, and a form the client has a
        // player for. See `PalQuestionForms::constrainPlayable`.
        (new PalQuestionForms())->constrainPlayable($query, 'lqm.id');

        if (!empty($levelIds)) {
            $query->join('lms_question_mapping as lm', 'lqm.id', '=', 'lm.questionmaster_id')
                ->whereIn('lm.mapping_value_id', $levelIds);
        }

        if (!empty($excludeQuestionIds)) {
            $query->whereNotIn('lqm.id', $excludeQuestionIds);
        }

        return $query->inRandomOrder()
            ->take($limit)
            ->get()
            ->toArray();
    }

    /**
     * The drawn questions, as the PAL Test client needs them.
     *
     * WHY THIS IS MORE THAN AN ID AND A STEM NOW. The PAL Test renders every
     * question as the H5P activity its form calls for -- Blanks for a blank,
     * a matching activity for match-the-following, a single choice set for an
     * MCQ -- and the client picks that player from the question's own recorded
     * form. Sending only the id and the stem is what forced every question,
     * whatever it was, to be drawn as radio buttons.
     *
     * Nothing here is authored or converted. The extra fields are read off the
     * question that already exists; `lms_question_master` stays the one copy.
     */
    private function formatPalQuestionList(array $questions)
    {
        $questionList = [];
        $forms = (new PalQuestionForms())->describe(
            array_map(fn ($question) => $question->id, $questions)
        );

        foreach ($questions as $k => $v) {
            $questionList[$k]['question_id'] = $v->id;
            $questionList[$k]['question_text'] = $v->question_title;

            // Merged rather than assigned key by key so a field added to the
            // projection reaches the client without a second edit here.
            $questionList[$k] = array_merge($questionList[$k], $forms[(int) $v->id] ?? []);
        }

        return $questionList;
    }

    private function getMixedLevelQuestionList($subInstituteId, $standardId, $subjectId, $chapterId)
    {
        $levelIds = [
            'easy' => $this->getLevelId('easy', $subInstituteId),
            'medium' => $this->getLevelId('medium', $subInstituteId),
            'hard' => $this->getLevelId('hard', $subInstituteId),
        ];

        $distribution = [
            'easy' => 4,
            'medium' => 3,
            'hard' => 3,
        ];

        $questions = [];
        $selectedQuestionIds = [];

        foreach ($distribution as $levelName => $limit) {
            if (empty($levelIds[$levelName])) {
                continue;
            }

            $levelQuestions = $this->getRandomPalQuestions(
                $subInstituteId,
                $standardId,
                $subjectId,
                $chapterId,
                $limit,
                [$levelIds[$levelName]],
                $selectedQuestionIds
            );

            foreach ($levelQuestions as $question) {
                $questions[] = $question;
                $selectedQuestionIds[] = $question->id;
            }
        }

        $remaining = 10 - count($questions);
        if ($remaining > 0) {
            $mappedLevelIds = array_values(array_filter($levelIds));
            $fillQuestions = $this->getRandomPalQuestions(
                $subInstituteId,
                $standardId,
                $subjectId,
                $chapterId,
                $remaining,
                $mappedLevelIds,
                $selectedQuestionIds
            );

            foreach ($fillQuestions as $question) {
                $questions[] = $question;
                $selectedQuestionIds[] = $question->id;
            }
        }

        $remaining = 10 - count($questions);
        if ($remaining > 0) {
            $fillQuestions = $this->getRandomPalQuestions(
                $subInstituteId,
                $standardId,
                $subjectId,
                $chapterId,
                $remaining,
                [],
                $selectedQuestionIds
            );

            foreach ($fillQuestions as $question) {
                $questions[] = $question;
            }
        }

        shuffle($questions);

        return $this->formatPalQuestionList($questions);
    }


    public function create(Request $request){
        $type = $request->type;
        $grade_id = $res['grade_id'] = $request->grade_id;
        $standard_id = $res['standard_id'] = $request->standard_id;
        $subject_id = $res['subject_id']= $request->subject_id;
        $chapter_id = $res['chapter_id']= $request->chapter_id;
        $enrollment_no = $res['enrollment_no'] = $request->enrollment_no;
        $res['message'] = "no data";

        $ctx = $this->resolveAuthorizedContext($request);
        $student_id = $ctx['student_id'];
        $sub_institute_id = $ctx['sub_institute_id'];
        $syear = $ctx['syear'];

        $attemptedChapterQuizCount = questionpaperModel::where('created_by', $student_id)
            ->where('sub_institute_id', $sub_institute_id)
            ->where('exam_type', 'PAL')
            ->where('paper_desc', $chapter_id)
            ->count();

        if ($attemptedChapterQuizCount == 0) {
            $questionList = $this->getMixedLevelQuestionList($sub_institute_id, $standard_id, $subject_id, $chapter_id);
        } else {
            $currentLevel = $this->getCurrentLevelForChapter($student_id, $sub_institute_id, $chapter_id);
            $nextLevel = $this->getNextLevel($currentLevel);
            $selectedLevelId = $this->getLevelId($nextLevel, $sub_institute_id);
            $randomQuestions = $this->getRandomPalQuestions(
                $sub_institute_id,
                $standard_id,
                $subject_id,
                $chapter_id,
                10,
                $selectedLevelId ? [$selectedLevelId] : []
            );

            $questionList = $this->formatPalQuestionList($randomQuestions);
        }

        // $questionList = lmsQuestionMasterModel::where(['sub_institute_id'=>$sub_institute_id,'standard_id'=>$standard_id,'subject_id'=>$subject_id,'chapter_id'=>$chapter_id])->take(10)->orderBy('id','DESC')->get()->toArray();
        $answer=[];
        $existQusetion = [];
        if(empty($questionList)){
             // Use level-based question fetching with the provided query
            $fallbackLevelId = $attemptedChapterQuizCount == 0 ? null : ($selectedLevelId ?? null);
            $randomQuestions = $this->getRandomPalQuestions(
                $sub_institute_id,
                $request->standard_id,
                $request->subject_id,
                $request->chapter_id,
                10,
                $fallbackLevelId ? [$fallbackLevelId] : []
            );

            // If no questions found with the selected level, fallback to any questions
            if (empty($randomQuestions)) {
                $randomQuestions = $this->getRandomPalQuestions(
                    $sub_institute_id,
                    $request->standard_id,
                    $request->subject_id,
                    $request->chapter_id
                );
            }

            $questionList = $this->formatPalQuestionList($randomQuestions);
        }
        // echo "<pre>";print_r($questionList);exit;

        if(!empty($questionList)){
            $filteredQuestions = [];
        foreach ($questionList as $key => $val) {
            if(!in_array($val['question_id'],$existQusetion)){
                $answer_arr = answermasterModel::where([
                    "question_id"      => $val['question_id'],
                    "sub_institute_id" => $sub_institute_id,
                ])->get()->toArray();
                foreach ($answer_arr as $anskey => $ansval) {
                    $answer[$val['question_id']][] = $ansval;
                }

                // A question with no options used to be dropped here, and that
                // was right while the only thing the client could draw was
                // radio buttons. It is wrong now: a fill-in-the-blank, a
                // numerical response and a match-the-following are answered by
                // TYPING, not by choosing, so they carry no `answer_master`
                // rows and would be silently discarded after being drawn --
                // leaving a short paper, or an empty one on a chapter whose
                // questions are mostly of those forms.
                //
                // The test is the same one the draw applied: a question stays
                // if it has options to choose between, or if its form is
                // answered another way and it carries a model answer to be
                // marked against.
                $hasOptions = count($answer_arr) > 0;
                $isTypedAnswer = in_array(
                    $val['question_type_code'] ?? '',
                    PalQuestionForms::TYPED_ANSWER_CODES,
                    true
                ) && trim((string) ($val['model_answer'] ?? '')) !== '';

                if ($hasOptions || $isTypedAnswer) {
                    $filteredQuestions[] = $val;
                }
                $existQusetion[]=$val['question_id'];
            }
        }
         $questionList = $filteredQuestions;
        
        // Check if we have any questions with answers after filtering
        if(empty($questionList)){
            $res['status_code'] = 0;
            $res['message'] = 'Questions Not Found';
            return is_mobile($type, 'pal.index', $res, "redirect");exit;
        }
        // echo "<pre>";print_r($answer);exit;
    }else{
        $res['status_code'] = 0;
        $res['message'] = 'Questions Not Found';
        return is_mobile($type, 'pal.index', $res, "redirect");exit;      
    }
    
        // echo "<pre>";print_r($questionList);exit;
        
        $res['question_arr'] = $questionList;
        $res['answer_arr'] = $answer;        
        $res['questionpaper_data']['total_marks'] = 10;
        $res['questionpaper_data']['time_allowed'] = 20;
        $res['questionpaper_data']['paper_name'] = "PAL Test";        
        // send request to python file 
        // echo "<pre>";print_r($res['question_arr']);exit;
        return is_mobile($type, 'lms/pal/exam', $res, "view");                
    }

/**
 * Increment content_visited count when student views a content
 *
 * @param Request $request
 * @return \Illuminate\Http\JsonResponse
 */
public function incrementContentVisit(Request $request)
{
    $ctx = $this->resolveAuthorizedContext($request);
    $student_id = $ctx['student_id'];
    $sub_institute_id = $ctx['sub_institute_id'];
    $syear = $ctx['syear'];

    $content_id = $request->input('content_id');
    $standard_id = $request->input('standard_id');
    $subject_id = $request->input('subject_id');
    $chapter_id = $request->input('chapter_id');
    $content_type = $request->input('content_type', 'pal_content');

    $contentIdColumn = $content_type === $this->misconceptionContentType()
        ? $this->suggestedContentQuestionIdColumn()
        : 'type_id';

    try {
        $updated = DB::table('suggested_content')
            ->where('type', $content_type)
            ->where($contentIdColumn, $content_id)
            ->where('student_id', $student_id)
            ->where('standard_id', $standard_id)
            ->where('subject_id', $subject_id)
            ->where('chapter_id', $chapter_id)
            ->where('sub_institute_id', $sub_institute_id)
            ->where('syear', $syear)
            ->increment('content_visited');

        if ($updated) {
            // Get updated count
            $newCount = DB::table('suggested_content')
                ->where('type', $content_type)
                ->where($contentIdColumn, $content_id)
                ->where('student_id', $student_id)
                ->value('content_visited');

            // Real engagement-event producer (added 2026-10-10). A student
            // just opened a piece of PAL-suggested content — for the default
            // `content_type` ('pal_content') `$content_id` IS a
            // `content_master.id` (confirmed: palController's own
            // `getPedagogySuggestedContent` joins `suggested_content.type_id`
            // onto `content_master.id` and returns `cm.*`, which is exactly
            // the `id` this frontend call sends back here). Logged alongside
            // the existing `suggested_content.content_visited` increment
            // above, not instead of it — see lms_student_engagement's live
            // sync trigger / EngagementGraphProjection for what reads this.
            if ($content_type === 'pal_content' && $content_id) {
                try {
                    DB::table('lms_student_engagement')->insert([
                        'student_id' => $student_id,
                        'sub_institute_id' => $sub_institute_id,
                        'activity_type' => 'content_view',
                        'activity_id' => $content_id,
                        'time_spent_seconds' => 0,
                        'started_at' => now(),
                        'completed_at' => now(),
                        'metadata' => json_encode([
                            'source' => 'pal_suggested_content',
                            'standard_id' => $standard_id,
                            'subject_id' => $subject_id,
                            'chapter_id' => $chapter_id,
                        ]),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } catch (\Exception $e) {
                    // Engagement logging must never break the visit counter
                    // the rest of this response already depends on.
                    Log::error('Error logging content_view engagement: ' . $e->getMessage());
                }
            }

            return response()->json([
                'status' => 1,
                'message' => 'Content visit recorded',
                'content_visited' => $newCount
            ]);
        }

        return response()->json([
            'status' => 0,
            'message' => 'Content record not found'
        ]);

    } catch (\Exception $e) {
        Log::error('Error incrementing content_visited: ' . $e->getMessage());
        return response()->json([
            'status' => 0,
            'message' => 'Error recording visit'
        ]);
    }
}
    public function store(Request $request){
        $ctx = $this->resolveAuthorizedContext($request);
        $user_id = $ctx['student_id'];
        $sub_institute_id = $ctx['sub_institute_id'];
        $syear = $ctx['syear'];
        $grade_id = $request->grade_id;
        $standard_id = $request->standard_id;
        $subject_id= $request->subject_id;
        $paper_name= $request->paper_name; 
        $chapter_name = $request->chapter_name;
        $date = date('Y-m-d H:i:s');     
        $allowed_time = $request->questionpaper_time;  
        $total_marks = $request->total_marks;
        $submittedQuestionIds = $request->get('question_ids', []);
        $question_ids = implode(',', $submittedQuestionIds);
        $total_question = $request->total_question;
        // echo "<pre>";print_r($request->all());exit;
        $res['message']='failed to submit';
        // first add question paper
        $getChaptername = DB::table('chapter_master')->where('id',$request->chapter_id)->where('sub_institute_id',$sub_institute_id)->first();
        
        $questionPaperDetails = [
            'grade_id'=>$grade_id,
            'standard_id'=>$standard_id,
            'subject_id'=>$subject_id,
            'paper_name'=>$paper_name,
            'paper_desc'=>$request->chapter_id, // to count quiz it is used as chapter_id only in PAL
            'timelimit_enable'=>1,
            'time_allowed' =>$allowed_time,
            'total_marks' =>$total_marks,
            'total_ques'=>$total_question,
            'question_ids' =>$question_ids,
            'shuffle_question' =>1,
            'attempt_allowed' =>0,
            'show_feedback'=>1,
            'show_hide' =>1,
            'result_show_ans' =>1,
             'created_by'=>$user_id,
            'sub_institute_id'=>$sub_institute_id,
            'exam_type'=>'PAL',
        ];
        // $check_exists = DB::table('question_paper')->where($questionPaperDetails)->first();
        // if(empty($check_exists)){
            $questionPaperDetails['open_date'] = now();
            $questionPaperDetails['created_on'] = now();
            $questionPaperDetails['close_date'] = now();
            $questionPaperId = DB::table('question_paper')->insertGetId($questionPaperDetails);
        // echo "<pre>";print_r($questionPaperId);exit;
        
        $controller = new onlineExamController;
        $result = $controller->get_calculate_marks($request);

        // Answers with no `answer_master` row behind them: a typed blank, a
        // value, a matched pair. See `PalInteractiveAnswers` for why they
        // cannot travel on `answer_multiple` and what is and is not trusted.
        //
        // READ HERE, not down with `$answer_single` and its siblings: those
        // are read further down this method, after the marks have already been
        // calculated, and this channel has to be in hand before the block
        // below tops those marks up.
        $answer_interactive = PalInteractiveAnswers::readAll($request->get('answer_interactive'));

        // The verdicts for the typed-answer questions, resolved BEFORE they
        // are counted or recorded, so the marks, the stored rows and the
        // mastery evidence all read the same decision.
        //
        // The server re-derives what it honestly can -- a one-word or
        // short-phrase model answer is compared here rather than taken on
        // trust -- and falls back to the player's verdict when the stored
        // answer is prose nothing can mark as a string.
        $interactiveVerdicts = [];
        foreach ($answer_interactive as $interactiveQuestionId => $interactiveAnswer) {
            $serverVerdict = PalInteractiveAnswers::verify(
                (int) $interactiveQuestionId,
                $interactiveAnswer['response'],
                $interactiveAnswer['max_score']
            );
            $interactiveVerdicts[$interactiveQuestionId] = $serverVerdict ?? $interactiveAnswer['client_correct'];
        }

        // `get_calculate_marks()` is shared with the standard online exam and
        // knows nothing about this channel, so the totals are topped up here
        // rather than by widening a method three other controllers call.
        $interactiveRight = count(array_filter($interactiveVerdicts));
        $result['total_right_ans'] += $interactiveRight;
        $result['total_wrong_ans'] += count($interactiveVerdicts) - $interactiveRight;
        $result['obtain_marks'] += $controller->get_obtain_marks(
            array_keys(array_filter($interactiveVerdicts))
        );
        // echo "<pre>";print_r($result);exit;
        $answer_single = $request->get('answer_single');
        $answer_multiple = $request->get('answer_multiple');
        $answer_narrative = $request->get('answer_narrative');
        $attemptTimes = $request->get('attempt_time', []);
        $submittedQuestionIds = array_values(array_unique(array_filter($submittedQuestionIds)));
        $totalQuestions = (int) ($total_question ?: count($submittedQuestionIds));
        $answeredQuestionIds = [];

        if (is_array($answer_single)) {
            $answeredQuestionIds = array_merge($answeredQuestionIds, array_keys(array_filter($answer_single)));
        }

        if (is_array($answer_multiple)) {
            foreach ($answer_multiple as $questionId => $answerIds) {
                if (!empty($answerIds)) {
                    $answeredQuestionIds[] = $questionId;
                }
            }
        }

        if (is_array($answer_narrative)) {
            $answeredQuestionIds = array_merge($answeredQuestionIds, array_keys(array_filter($answer_narrative)));
        }

        $answeredQuestionIds = array_merge($answeredQuestionIds, array_keys($answer_interactive));

        $answeredQuestionIds = array_values(array_unique(array_map('strval', $answeredQuestionIds)));
        $attemptedQuestions = count($answeredQuestionIds);
        $skippedQuestions = max(0, $totalQuestions - $attemptedQuestions);
        $totalTimeSpent = 0;

        if (is_array($attemptTimes)) {
            foreach ($attemptTimes as $attemptTime) {
                $totalTimeSpent += max(0, (int) $attemptTime);
            }
        }

        $accuracyRate = $attemptedQuestions > 0
            ? round(((int) $result['total_right_ans'] / $attemptedQuestions) * 100, 2)
            : 0;
        $skipRate = $totalQuestions > 0
            ? round(($skippedQuestions / $totalQuestions) * 100, 2)
            : 0;
        $avgTime = $attemptedQuestions > 0
            ? round($totalTimeSpent / $attemptedQuestions, 2)
            : 0;
        $idealTime = 30;
        $maxTime = 120;
        $timePenalty = max(0, ($avgTime - $idealTime) / ($maxTime - $idealTime));
        $timePenalty = min($timePenalty, 1.0);
        $struggleScore = round((
            ((1 - ($accuracyRate / 100)) * 0.45)
            + (($skipRate / 100) * 0.35)
            + ($timePenalty * 0.20)
        ) * 100, 2);

        $hasOnlineExamMetrics = Schema::hasColumn('lms_online_exam', 'accuracy_rate')
            && Schema::hasColumn('lms_online_exam', 'skip_rate')
            && Schema::hasColumn('lms_online_exam', 'avg_time');
        $hasOnlineExamStruggleScore = Schema::hasColumn('lms_online_exam', 'struggle_score');

        //START Insert into lms_online_exam table
        $online_exam = [
            'student_id'        => $user_id,
            'question_paper_id' => $questionPaperId,
            'total_right'       => $result['total_right_ans'],
            'total_wrong'       => $result['total_wrong_ans'],
            'obtain_marks'      => $result['obtain_marks'],
            'start_time'        => $request->get('hid_session_quiz') ?? now(),
            'created_at'        => now(),
        ];

        if ($hasOnlineExamMetrics) {
            $online_exam['accuracy_rate'] = $accuracyRate;
            $online_exam['skip_rate'] = $skipRate;
            $online_exam['avg_time'] = $avgTime;
        }

        if ($hasOnlineExamStruggleScore) {
            $online_exam['struggle_score'] = $struggleScore;
        }

        lmsOnlineExamModel::insert($online_exam);
        $online_exam_id = DB::getPDO()->lastInsertId();
        //END Insert into lms_online_exam table

        //START Insert into lms_online_exam_answer table
        $answeredStudentQuestionIds = [];
        $getAttemptTime = function ($questionId) use ($attemptTimes) {
            $attemptTime = is_array($attemptTimes) && isset($attemptTimes[$questionId]) ? (int) $attemptTimes[$questionId] : 0;
            return max(0, $attemptTime);
        };
        $hasAttemptTimeColumn = Schema::hasColumn('lms_online_exam_answer_student', 'attempt_time');
        $insertStudentAnswer = function (array $answerData) use ($hasAttemptTimeColumn) {
            if (!$hasAttemptTimeColumn) {
                unset($answerData['attempt_time']);
            }

            lmsOnlineExamAnswerStudent::create($answerData);
        };
        $rightInterest=[];
        // Evidence for the PAL write-through (pal_assessment_results / pal_competencies
        // below) -- one entry per actually-answered question. Skipped questions are
        // deliberately excluded: a question the student never attempted is not
        // evidence of a misconception, and counting it would corrupt mastery.
        $palEvidence = [];
        // Concept lookup for misconception detection below -- one query instead
        // of one per wrong answer (mirrors onlineExamController::store()).
        $answeredForConceptLookup = array_merge(
            is_array($answer_single) ? array_keys($answer_single) : [],
            is_array($answer_multiple) ? array_keys($answer_multiple) : []
        );
        $conceptByQuestionId = empty($answeredForConceptLookup)
            ? collect()
            : lmsQuestionMasterModel::whereIn('id', $answeredForConceptLookup)->pluck('concept_id', 'id');
        // echo "<pre>";print_r($answer_single);exit;
        if (is_array($answer_single)) {
            foreach ($answer_single as $single_question_id => $single_answer_ids) {
                $ans_status = "wrong";
                $single_ans_arr = explode("##", $single_answer_ids);
                $interset = $request->interestValue[$single_question_id] ?? '';
                if(!isset($rightInterest[$interset])){
                    $rightInterest[$interset]=0;
                }
                if ($single_ans_arr[1] == 1) {
                    $ans_status = "right";
                    // interset mapped type
                    $rightInterest[$interset] += 1;
                }
                // PAL's own mastery/misconception signal is server-verified
                // against answer_master, independent of $ans_status above
                // (which stays client-declared, matching the legacy scoring
                // behavior this fix deliberately leaves untouched -- see
                // isAnswerCorrectServerSide()).
                $serverVerifiedCorrect = $this->isAnswerCorrectServerSide((int) $single_ans_arr[0]);
                $single = [
                    'question_paper_id' => $questionPaperId,
                    'online_exam_id'    => $online_exam_id,
                    'student_id'        => $user_id,
                    'question_id'       => $single_question_id,
                    'answer_id'         => $single_ans_arr[0],
                    'ans_status'        => $ans_status,
                    'created_at'        => now(),
                ];
                lmsOnlineExamAnswerModel::insert($single);
                $insertStudentAnswer([
                    'question_paper_id' => $questionPaperId,
                    'online_exam_id'    => $online_exam_id,
                    'student_id'        => $user_id,
                    'question_id'       => $single_question_id,
                    'answer_id'         => $single_ans_arr[0],
                    'ans_status'        => $ans_status,
                    'attempt_time'      => $getAttemptTime($single_question_id),
                ]);
                $answeredStudentQuestionIds[] = $single_question_id;
                $palEvidence[] = [
                    'question_id' => $single_question_id,
                    'is_correct' => $serverVerifiedCorrect,
                    'response_time_ms' => $getAttemptTime($single_question_id) * 1000,
                ];
                if (!$serverVerifiedCorrect) {
                    $this->recordMisconceptionOnWrongAnswer(
                        $user_id,
                        $conceptByQuestionId->get($single_question_id),
                        $single_ans_arr[0] ?? null,
                        $single_question_id,
                        $sub_institute_id ?? null
                    );
                } else {
                    $this->resolveMisconceptionsOnCorrectAnswer($user_id, $conceptByQuestionId->get($single_question_id));
                }
            }
        }

        if (is_array($answer_multiple)) {
            foreach ($answer_multiple as $multiple_question_id => $multiple_answer_ids) {
                if (is_array($multiple_answer_ids))//Insert MCQ Answers
                {
                    foreach ($multiple_answer_ids as $key => $val) {
                        $ans_status = "wrong";
                        $multiple_ans_arr = explode("##", $val);
                        $interset = $request->interestValue[$multiple_question_id] ?? '';
                     
                        if(!isset($rightInterest[$interset])){
                            $rightInterest[$interset]=0;
                        }
                        if ($multiple_ans_arr[1] == 1) {
                            $ans_status = "right";
                            // interset mapped type
                            $rightInterest[$interset] += 1;
                        }
                        $serverVerifiedCorrect = $this->isAnswerCorrectServerSide((int) $multiple_ans_arr[0]);
                        $multiple = [
                            'question_paper_id' => $questionPaperId,
                            'online_exam_id'    => $online_exam_id,
                            'student_id'        => $user_id,
                            'question_id'       => $multiple_question_id,
                            'answer_id'         => $multiple_ans_arr[0],
                            'ans_status'        => $ans_status,
                            'created_at'        => now(),                                                
                        ];
                        lmsOnlineExamAnswerModel::insert($multiple);
                        $insertStudentAnswer([
                            'question_paper_id' => $questionPaperId,
                            'online_exam_id'    => $online_exam_id,
                            'student_id'        => $user_id,
                            'question_id'       => $multiple_question_id,
                            'answer_id'         => $multiple_ans_arr[0],
                            'ans_status'        => $ans_status,
                            'attempt_time'      => $getAttemptTime($multiple_question_id),
                        ]);
                        $answeredStudentQuestionIds[] = $multiple_question_id;
                        $palEvidence[] = [
                            'question_id' => $multiple_question_id,
                            'is_correct' => $serverVerifiedCorrect,
                            'response_time_ms' => $getAttemptTime($multiple_question_id) * 1000,
                        ];
                        if (!$serverVerifiedCorrect) {
                            $this->recordMisconceptionOnWrongAnswer(
                                $user_id,
                                $conceptByQuestionId->get($multiple_question_id),
                                $multiple_ans_arr[0] ?? null,
                                $multiple_question_id,
                                $sub_institute_id ?? null
                            );
                        } else {
                            $this->resolveMisconceptionsOnCorrectAnswer($user_id, $conceptByQuestionId->get($multiple_question_id));
                        }
                    }
                }
            }
        }

        if (is_array($answer_narrative)) {
            foreach ($answer_narrative as $narrative_question_id => $narrative_answer_ids) {
                $ans_status = "right";
                if(!isset($rightInterest[$interset])){
                    $rightInterest[$interset]=0;
                }
                $rightInterest[$interset] += 1;
                $narrative = [
                    'question_paper_id' => $questionPaperId,
                    'online_exam_id'    => $online_exam_id,
                    'student_id'        => $user_id,
                    'question_id'       => $narrative_question_id,
                    'narrative_answer'  => $narrative_answer_ids,
                    'ans_status'        => $ans_status,
                    'created_at'        => now(),
                ];
                lmsOnlineExamAnswerModel::insert($narrative);
                $insertStudentAnswer([
                    'question_paper_id' => $questionPaperId,
                    'online_exam_id'    => $online_exam_id,
                    'student_id'        => $user_id,
                    'question_id'       => $narrative_question_id,
                    'narrative_answer'  => $narrative_answer_ids,
                    'ans_status'        => $ans_status,
                    'attempt_time'      => $getAttemptTime($narrative_question_id),
                ]);
                $answeredStudentQuestionIds[] = $narrative_question_id;
                $palEvidence[] = [
                    'question_id' => $narrative_question_id,
                    'is_correct' => $ans_status === 'right',
                    'response_time_ms' => $getAttemptTime($narrative_question_id) * 1000,
                ];
            }
        }

        // Typed-answer questions: recorded with a null `answer_id`, because
        // there is genuinely no `answer_master` row to name, and the
        // learner's own response in `narrative_answer` so the result screen
        // can show what they wrote instead of a highlighted option.
        //
        // NOT routed through the narrative branch above, which marks every
        // answer 'right' on the grounds that prose cannot be marked. These CAN
        // be marked -- against the question's own stored answer -- and pushing
        // them down that path would hand every learner full marks for typing
        // anything at all.
        foreach ($answer_interactive as $interactiveQuestionId => $interactiveAnswer) {
            $isCorrect = (bool) ($interactiveVerdicts[$interactiveQuestionId] ?? false);
            $ans_status = $isCorrect ? 'right' : 'wrong';

            $interactive = [
                'question_paper_id' => $questionPaperId,
                'online_exam_id'    => $online_exam_id,
                'student_id'        => $user_id,
                'question_id'       => $interactiveQuestionId,
                'narrative_answer'  => $interactiveAnswer['response'],
                'ans_status'        => $ans_status,
                'created_at'        => now(),
            ];
            lmsOnlineExamAnswerModel::insert($interactive);
            $insertStudentAnswer([
                'question_paper_id' => $questionPaperId,
                'online_exam_id'    => $online_exam_id,
                'student_id'        => $user_id,
                'question_id'       => $interactiveQuestionId,
                'narrative_answer'  => $interactiveAnswer['response'],
                'ans_status'        => $ans_status,
                'attempt_time'      => $getAttemptTime($interactiveQuestionId),
            ]);
            $answeredStudentQuestionIds[] = $interactiveQuestionId;
            $palEvidence[] = [
                'question_id' => $interactiveQuestionId,
                'is_correct' => $isCorrect,
                'response_time_ms' => $getAttemptTime($interactiveQuestionId) * 1000,
            ];

            // Misconception detection with no distractor to name: the concept
            // and the verdict are what it has. Passing null rather than
            // inventing an answer id keeps "they got this concept wrong" true
            // and "they chose THIS wrong option" absent, which is the honest
            // shape of a typed answer.
            $interactiveConceptId = lmsQuestionMasterModel::where('id', $interactiveQuestionId)->value('concept_id');
            if (!$isCorrect) {
                $this->recordMisconceptionOnWrongAnswer($user_id, $interactiveConceptId, null);
            } else {
                $this->resolveMisconceptionsOnCorrectAnswer($user_id, $interactiveConceptId);
            }
        }

        foreach (array_diff($submittedQuestionIds, array_unique($answeredStudentQuestionIds)) as $unansweredQuestionId) {
            $insertStudentAnswer([
                'question_paper_id' => $questionPaperId,
                'online_exam_id'    => $online_exam_id,
                'student_id'        => $user_id,
                'question_id'       => $unansweredQuestionId,
                'ans_status'        => 'wrong',
                'attempt_time'      => $getAttemptTime($unansweredQuestionId),
            ]);
        }

        $this->recordPalEvidenceAndMastery((int) $user_id, (int) $subject_id, $palEvidence);

        // Neo4j Assessment Node
         neo4jCreateNode(
            'Assessment',
            [
                'assId' => (int)$questionPaperId,
                'sub_institute_id' => (int)$sub_institute_id
            ],
            [
                'displayLabel' => 'Assessment:' . $paper_name,
                'exam_type' => 'pal',
                'paper_name' => $paper_name,
                'total_marks' => (float)$total_marks,
                'standard_id' => (int)$standard_id,
                'subject_id' => (int)$subject_id,
                'grade_id' => (int)$grade_id,
                'question_ids' => $question_ids,
                'total_ques' => (int)$total_question
            ]
        );

    // ================= RESULT NODE =================
    // Result Node (using original online_exam_id from line 384)
    neo4jCreateNode(
        'Result',
        ['resultId' => (int)$online_exam_id, 'student_id' => (int)$user_id],
        [
            'question_paper_id' => (int)$questionPaperId,
            'total_right' => (int)$result['total_right_ans'],
            'total_wrong' => (int)$result['total_wrong_ans'],
            'obtain_marks' => (int)$result['obtain_marks'],
            'displayLabel' => 'Result:' . $result['obtain_marks']
        ]
    );

    // ================= RELATIONSHIPS =================
    neo4jCreateRelationship(
        'Result',
        ['resultId' => (int)$online_exam_id],
        'FOR_ASSESSMENT',
        'Assessment',
        ['assId' => (int)$questionPaperId]
    );

    neo4jCreateRelationship(
        'Student',
        ['student_id' => (int)$user_id],
        'HAS_RESULT',
        'Result',
        ['resultId' => (int)$online_exam_id]
    );

    neo4jCreateRelationship(
        'Assessment',
        ['assId' => (int)$questionPaperId],
        'ASSESSES_CHAPTER',
        'Chapter',
        ['chId' => (int)$request->chapter_id]
    );

    // ================= ✅ MASTERS RELATION =================
    try {

        $records = DB::select("
            SELECT 
                r.obtain_marks,
                a.total_marks,
                a.paper_desc as chapter_id
            FROM lms_online_exam r
            JOIN question_paper a ON a.id = r.question_paper_id
            WHERE r.student_id = ? AND a.total_marks > 0
        ", [$user_id]);

        $chapterWise = [];

        foreach ($records as $row) {

            $chId = $row->chapter_id;
            if (!$chId) continue;

            $ratio = $row->obtain_marks / $row->total_marks;

            if (!isset($chapterWise[$chId])) {
                $chapterWise[$chId] = ['total' => 0, 'count' => 0];
            }

            $chapterWise[$chId]['total'] += $ratio;
            $chapterWise[$chId]['count']++;
        }

        foreach ($chapterWise as $chId => $data) {

            $avg = $data['total'] / $data['count'];
            $score = round($avg * 100);

            neo4jCreateRelationship(
                'Student',
                ['student_id' => (int)$user_id],
                'MASTERS',
                'Chapter',
                ['chId' => (int)$chId],
                ['proficiency_score' => (int)$score]
            );
        }

        \Log::info('✅ MASTERS created', ['student_id' => $user_id]);

    } catch (\Exception $e) {
        \Log::error('❌ MASTERS ERROR', ['message' => $e->getMessage()]);
    }

        $res['message'] = "Exam submitted";
        return redirect()->route('pal.show',[$questionPaperId,"online_exam_id"=> $online_exam_id,"rightInterest"=>$rightInterest]);
    
    }

    public function storeMasterySuggestedContent(Request $request)
    {
        $student_id = session()->get('user_id');
        $sub_institute_id = session()->get('sub_institute_id');
        $syear = session()->get('syear');

        $masteryResults = $request->input('mastery_results', []);
        $standard_id = $request->input('standard_id');
        $subject_id = $request->input('subject_id');
        $chapter_id = $request->input('chapter_id');

        if (empty($masteryResults)) {
            return response()->json(['status' => 0, 'message' => 'No mastery data provided']);
        }

        $insertedCount = 0;
        $hasContentUserProfile = \Illuminate\Support\Facades\Schema::hasColumn('content_master', 'user_profile_name');

        foreach ($masteryResults as $result) {
            $concept_id = $result['concept_id'] ?? null;
            $mastery_level = $result['mastery_level'] ?? 0;

            if (!$concept_id) continue;

            // Determine student level based on mastery
            $studentLevel = 'medium';
            if ($mastery_level < 40) {
                $studentLevel = 'easy'; // Weak/Needs practice
            } elseif ($mastery_level < 70) {
                $studentLevel = 'medium'; // Average/Developing
            } else {
                $studentLevel = 'hard'; // Strong/Mastered
            }

            // Get the level ID
            $levelMapping = DB::table('lms_mapping_type')->where('name', $studentLevel)->first();
            if (!$levelMapping) continue;

            $studentLevelId = $levelMapping->id;

            // Find content for this concept and level
            $contentList = DB::table('content_master as cm')
                ->join('content_mapping_type as cmt', 'cmt.content_id', '=', 'cm.id')
                ->where('cmt.mapping_value_id', $studentLevelId)
                ->where('cm.chapter_id', $chapter_id)
                ->when($hasContentUserProfile, function ($query) {
                    $query->where(function ($profileQuery) {
                        $profileQuery->whereNull('cm.user_profile_name')
                            ->orWhereRaw("LOWER(cm.user_profile_name) != 'student'");
                    });
                })
                ->where(function ($query) use ($concept_id) {
                    // Try to match the concept to topic_id
                    // If the concept mapping logic changes, update this condition
                    $query->where('cm.topic_id', $concept_id)
                          ->orWhere('cm.subtopic_id', $concept_id)
                          ->orWhereNull('cm.topic_id')
                          ->orWhere('cm.topic_id', '0'); 
                })
                ->select('cm.id')
                ->get();

            // Insert into suggested_content if not exists
            foreach ($contentList as $content) {
                $exists = DB::table('suggested_content')
                    ->where('type', 'pal_content')
                    ->where('type_id', $content->id)
                    ->where('student_id', $student_id)
                    ->where('chapter_id', $chapter_id)
                    ->exists();

                if (!$exists) {
                    DB::table('suggested_content')->insert([
                        'type' => 'pal_content',
                        'type_id' => $content->id,
                        'student_id' => $student_id,
                        'student_level' => $studentLevel,
                        'content_visited' => 0,
                        'standard_id' => $standard_id,
                        'subject_id' => $subject_id,
                        'chapter_id' => $chapter_id,
                        'sub_institute_id' => $sub_institute_id,
                        'syear' => $syear,
                        'created_by' => $student_id,
                        'created_at' => now()
                    ]);
                    $insertedCount++;
                }
            }
        }

        return response()->json([
            'status_code' => 1,
            'message' => "Content stored successfully",
            'inserted' => $insertedCount
        ]);
    }

    public function suggestedContent(Request $request)
{
    $requestedLevel = $request->input('student_level');

     // ================= GET SESSION DATA =================
     $type = $request->input('type');
     $ctx = $this->resolveAuthorizedContext($request);
     $student_id = $ctx['student_id'];
     $sub_institute_id = $ctx['sub_institute_id'];
     $syear = $ctx['syear'];
    if (!$requestedLevel) {

        $latestExam = DB::table('lms_online_exam as loes')
            ->join('question_paper as qp', 'qp.id', '=', 'loes.question_paper_id')
            ->where('loes.student_id', $student_id)
            ->where('qp.exam_type', 'PAL')
            ->where('qp.sub_institute_id', $sub_institute_id)
            ->orderBy('loes.created_at', 'DESC')
            ->first();

        if ($latestExam) {
            $totalQuestions = $latestExam->total_right + $latestExam->total_wrong;
            $percentage = $totalQuestions > 0 ? ($latestExam->total_right / $totalQuestions) * 100 : 0;

            if ($percentage < 40) {
                $studentLevel = 'easy';
            } elseif ($percentage < 70) {
                $studentLevel = 'medium';
            } else {
                $studentLevel = 'hard';
            }
        } else {
            $studentLevel = 'easy';
        }

    } else {
        $studentLevel = $requestedLevel;
    }

    // ================= SPECIAL RULE =================
    // easy → medium
    if ($studentLevel == 'easy') {
        $studentLevel = 'medium';
    }

    // ================= GET LEVEL ID =================
    $levelMapping = lmsmappingtypeModel::where('name', $studentLevel)->first();
    $studentLevelId = $levelMapping ? $levelMapping->id : null;

    // ================= MERGE REQUEST =================
    $request->merge([
        'student_level' => $studentLevel,
        'student_level_id' => $studentLevelId
    ]);

    // ================= GET DATA =================
    $data = $this->getData($request);

    $res['sub_institute_id'] = $sub_institute_id;

    // ================= MAPPING =================
    $lms_mapping_type = DB::table('lms_mapping_type')
        ->where('status', '=', 1)
        ->where('parent_id', '=', 0)
        ->where(function ($q) use ($request) {
            $q->where('globally', '=', 1)
              ->orWhere('chapter_id', $request->get('chapter_id'));
        })
        ->where(function ($q) use ($request) {
            $q->where('topic_id', '=', 0)
              ->orWhere('topic_id', $request->get('topic_id'));
        })
        ->where('element_id','content_library')
        ->get()->toArray();

    $lms_mapping_type = json_decode(json_encode($lms_mapping_type), true);

    $lms_mapping_Values = [];
    foreach ($lms_mapping_type as $key => $value) {
        $lms_mapping_Values[$value['name']] = DB::table('lms_mapping_type')
            ->where('status', '=', 1)
            ->where('parent_id', '=', $value['id'])
            ->get()->toArray();
    }

    // ================= FINAL RESPONSE =================
    $res['status_code'] = 1;
    $res['message'] = "SUCCESS";
    $res['data'] = $data['chapter_data'];
    $res['content_data'] = $this->deduplicateContentData($data['content_data']);
    $res['grade'] = $data['basic_ids']['grade_id'];
    $res['standard'] = $data['basic_ids']['standard_id'];
    $res['subject'] = $data['basic_ids']['subject_id'];
    $res['subject_name'] = $data['basic_ids']['subject_name'];
    $res['show_content'] = $data['basic_ids']['add_content'];
    $res['lms_mapping_type'] = $lms_mapping_type;
    $res['lms_mapping_Values'] = $lms_mapping_Values;
    $res['mapped_type'] = $request->mapping_type;
    $res['mapped_value'] = $request->mapped_value;

    // ✅ IMPORTANT
    $res['student_level'] = $this->formatLevelLabel($studentLevel);
    $res['student_level_id'] = $studentLevelId;

    if ($isAjax) {
        return response()->json($res);
    }

     return is_mobile($type, 'lms/pal/suggested_content', $res, "view");
 }    

     /**
      * Get suggested content from the suggested_content table for a chapter
      * 
      * @param Request $request
      * @return \Illuminate\Http\JsonResponse
      */
    /**
     * Get pedagogy-engine driven suggested content for a chapter.
     */
    public function getPedagogySuggestedContent(Request $request, PedagogySuggestedContentService $pedagogyContent)
    {
        $type = $request->input('type');
        $isAjax = $request->ajax() || $type === 'AJAX';
        $ctx = $this->resolveAuthorizedContext($request);
        $student_id = $ctx['student_id'];
        $sub_institute_id = $ctx['sub_institute_id'];
        $syear = $ctx['syear'];

        $result = $pedagogyContent->getSuggestions([
            'learner_id' => (int) $student_id,
            'chapter_id' => (int) $request->input('chapter_id'),
            'standard_id' => (int) $request->input('standard_id'),
            'subject_id' => (int) $request->input('subject_id'),
            'grade_id' => $request->input('grade_id'),
            'sub_institute_id' => (int) $sub_institute_id,
            'syear' => $syear,
            'student_level' => $request->input('student_level'),
            'device_type' => $request->input('device_type', 'desktop'),
        ]);

        if ($isAjax || $type == 'API') {
            return response()->json($result);
        }

        return is_mobile($type, 'lms/pal/suggested_content', $result, 'view');
    }

    public function getPedagogySuggestedContentExplanation(Request $request, PedagogySuggestedContentExplainer $explainer)
    {
        $ctx = $this->resolveAuthorizedContext($request);

        $result = $explainer->explain(
            (int) $ctx['student_id'],
            (int) $ctx['sub_institute_id'],
            $request->filled('chapter_id') ? (int) $request->input('chapter_id') : null,
            $request->filled('audit_log_id') ? (int) $request->input('audit_log_id') : null
        );

        return response()->json([
            'status_code' => 1,
            'status' => 1,
            'explanation_status' => $result['status'],
            'explanation' => $result['explanation'],
            'message' => $result['message'],
            'evidence' => $result['evidence'],
            'audit_log_id' => $result['audit_log_id'],
        ]);
    }

     public function getSuggestedContent(Request $request)
     {
         $type = $request->input('type');
         $isAjax = $request->ajax() || $request->input('type') === 'AJAX';
         $ctx = $this->resolveAuthorizedContext($request);
         $student_id = $ctx['student_id'];
         $sub_institute_id = $ctx['sub_institute_id'];
         $syear = $ctx['syear'];

         // Fallback to session if values not found
         if(empty($sub_institute_id)) $sub_institute_id = session()->get('sub_institute_id');
         if(empty($student_id)) $student_id = session()->get('user_id');
         if(empty($syear)) $syear = session()->get('syear');

         $standard_id = $request->input('standard_id');
         $subject_id = $request->input('subject_id');
         $chapter_id = $request->input('chapter_id');
         $grade_id = $request->input('grade_id');
         $hasContentUserProfile = Schema::hasColumn('content_master', 'user_profile_name');

         $selectColumns = array_merge(contentModel::columnsWithoutVideoData('cm'), ['sc.student_level']);
         if (Schema::hasColumn('suggested_content', 'content_visited')) {
             $selectColumns[] = 'sc.content_visited';
         }

         // Get suggested content from the suggested_content table
         $suggestedContent = DB::table('suggested_content as sc')
        ->join('content_master as cm', 'cm.id', '=', 'sc.type_id')
        ->where('sc.type', 'pal_content')
        ->when($hasContentUserProfile, function ($query) {
            $query->where(function ($profileQuery) {
                $profileQuery->whereNull('cm.user_profile_name')
                    ->orWhereRaw("LOWER(cm.user_profile_name) != 'student'");
            });
        })
        ->where('sc.student_id', $student_id)
        ->where('sc.standard_id', $standard_id)
        ->where('sc.subject_id', $subject_id)
        ->when($chapter_id, function ($query) use ($chapter_id) {
            $query->where('cm.chapter_id', $chapter_id);
        })
        ->where('sc.sub_institute_id', $sub_institute_id)
        ->where('sc.syear', $syear)
        ->select($selectColumns)
        ->get()
        ->toArray();

         $this->attachContentMappings($suggestedContent);

         // Format the data similar to the suggestedContent method's content_data
         $content_data = [];
         if (!empty($suggestedContent)) {
             foreach ($suggestedContent as $content) {
                 $content->student_level = $this->formatLevelLabel($content->student_level);
                 $content->teacher_content_category = $content->content_category;
                 $content->content_type = 'teacher_content';
                 $content_data[$content->chapter_id]['Teacher Content'][] = $content;
             }
         }

         $contentIdColumn = $this->suggestedContentQuestionIdColumn();
         $misconceptionSelectColumns = array_merge(contentModel::columnsWithoutVideoData('cm'), ['sc.student_level']);
         if (Schema::hasColumn('suggested_content', 'content_visited')) {
             $misconceptionSelectColumns[] = 'sc.content_visited';
         }

         $misconceptionContent = DB::table('suggested_content as sc')
             ->join('content_master as cm', 'cm.id', '=', 'sc.' . $contentIdColumn)
             ->where('sc.type', $this->misconceptionContentType())
             ->when($hasContentUserProfile, function ($query) {
                 $query->whereRaw("LOWER(cm.user_profile_name) = 'student'");
             })
             ->where('sc.student_id', $student_id)
             ->where('sc.standard_id', $standard_id)
             ->where('sc.subject_id', $subject_id)
             ->where('sc.sub_institute_id', $sub_institute_id)
             ->where('sc.syear', $syear)
             ->when($chapter_id, function ($query) use ($chapter_id) {
                 $query->where(function ($chapterQuery) use ($chapter_id) {
                     $chapterQuery->where('cm.chapter_id', $chapter_id)
                         ->orWhere('sc.chapter_id', $chapter_id);
                 });
             })
             ->select($misconceptionSelectColumns)
             ->orderBy('sc.id', 'desc')
             ->get()
             ->toArray();

         $this->attachContentMappings($misconceptionContent);

         if (!empty($misconceptionContent)) {
             foreach ($misconceptionContent as $item) {
                 $item->student_level = $this->formatLevelLabel($item->student_level);
                 $item->teacher_content_category = $item->content_category ?: 'Misconception Content';
                 $item->content_type = 'misconception_content';
                 $content_data[$item->chapter_id]['Misconception Content'][] = $item;
             }
         }

         // Get chapter data for the chapter (to get chapter name, etc.)
        //  $chapterData = chapterModel::where('id', $chapter_id)
        //      ->where('sub_institute_id', $sub_institute_id)
        //      ->first();

         $res['status_code'] = 1;
         $res['message'] = "SUCCESS";
         $res['content_data'] = $this->deduplicateContentData($content_data);
        //  $res['chapter_data'] = $chapterData ? [$chapterData->toArray()] : [];
         $res['grade'] = $grade_id;
         $res['standard'] = $standard_id;
         $res['subject'] = $subject_id;
         $res['subject_name'] = DB::table('sub_std_map')
             ->where('standard_id', $standard_id)
             ->where('subject_id', $subject_id)
             ->where('sub_institute_id', $sub_institute_id)
             ->value('display_name');

         if ($isAjax) {
             return response()->json($res);
         }

         return is_mobile($type, 'lms/pal/suggested_content', $res, "view");
     }

     private function attachContentMappings(&$contents)
     {
         if (empty($contents)) {
             return;
         }

         $contentIds = [];
         foreach ($contents as $content) {
             $contentIds[] = is_array($content) ? ($content['id'] ?? null) : ($content->id ?? null);
         }
         $contentIds = array_values(array_filter(array_unique($contentIds)));

         if (empty($contentIds)) {
             return;
         }

         $mappingRows = DB::table('content_mapping_type as cmt')
             ->join('lms_mapping_type as t', 't.id', '=', 'cmt.mapping_type_id')
             ->join('lms_mapping_type as t1', 't1.id', '=', 'cmt.mapping_value_id')
             ->whereIn('cmt.content_id', $contentIds)
             ->select(
                 'cmt.content_id',
                 't.name as type_name',
                 't.id as type_id',
                 't1.name as value_name',
                 't1.id as value_id'
             )
             ->get()
             ->groupBy('content_id');

         foreach ($contents as &$content) {
             $contentId = is_array($content) ? ($content['id'] ?? null) : ($content->id ?? null);
             $mapping = isset($mappingRows[$contentId]) ? $mappingRows[$contentId]->values()->toArray() : [];

             if (is_array($content)) {
                 $content['mapping'] = $mapping;
             } else {
                 $content->mapping = $mapping;
             }
         }
     }

     public function storeSuggestedContent(Request $request)
{
    $student_id = session()->get('user_id');
    $contentData = $request->content_data;

    if(empty($contentData)){
        return response()->json(['status' => 0, 'message' => 'No content found']);
    }

    $studentLevel = strtolower($request->student_level ?? 'medium');
    $sub_institute_id = $request->sub_institute_id ?? session()->get('sub_institute_id');
    $standard_id = $request->standard_id;
    $subject_id = $request->subject_id;
    $chapter_id = $request->chapter_id;
    $syear = $request->syear;

    foreach($contentData as $chapterId => $categories){
        foreach($categories as $category => $contents){
            foreach($contents as $content){

                if(empty($content)) continue;

                $contentId = $content['id'] ?? null;

                if (empty($contentId)) {
                    continue;
                }

                $exists = DB::table('suggested_content')
                    ->where('type', 'pal_content')
                    ->where('type_id', $contentId)
                    ->where('student_id', $student_id)
                    ->where('standard_id', $standard_id)
                    ->where('subject_id', $subject_id)
                    ->where('chapter_id', $chapter_id)
                    ->where('sub_institute_id', $sub_institute_id)
                    ->where('syear', $syear)
                    ->exists();

                if ($exists) {
                    continue;
                }

                DB::table('suggested_content')->insert([
                    'type' => 'pal_content',
                    'type_id' => $contentId,
                    'student_id' => $student_id,
                    'student_level' => $studentLevel,
                    'content_visited' => 0,  // ADD THIS LINE
                    'standard_id' => $standard_id,
                    'subject_id' => $subject_id,
                    'chapter_id' => $chapter_id,
                    'sub_institute_id' => $sub_institute_id,
                    'syear' => $syear,
                    'created_by' => $student_id,
                    'created_at' => now()
                ]);
            }
        }
    }

    return response()->json([
        'status' => 1,
        'message' => 'Content Stored Successfully'
    ]);
}

public function getData($request)
    {
        if($request->has('preload_lms')){
            $sub_institute_id = 1;
            $year = DB::table('academic_year')->where('sub_institute_id',$sub_institute_id)->get()->toArray();
            $syear =$year[0]->syear;
            $user_profile_name = 1;
        }else{
            $sub_institute_id = $request->session()->get('sub_institute_id');
            $syear = $request->session()->get('syear');
            $user_profile_name = $request->session()->get('user_profile_name');
        }

        $getIsLms = DB::table('school_setup')
            ->where('Id', $sub_institute_id)
            ->value('is_Lms');

        $extra_where = array();
        if ($user_profile_name == "Student") {
            $extra_where['chapter_master.show_hide'] = "1";
            $content_where['content_master.show_hide'] = '1';
        }

        $subject_id = $request->input('subject_id');
        $standard_id = $request->input('standard_id');
        $data['chapter_data'] = array();
        $hasContentUserProfile = Schema::hasColumn('content_master', 'user_profile_name');

        $data['chapter_data'] = chapterModel::select('chapter_master.*',
            DB::raw('COUNT(content_master.id) as total_content,sum(if(content_category = "Triz", 1, 0)) AS total_triz_content,
        sum(if(content_category = "OER", 1, 0)) AS total_OER_content'))
            ->leftjoin('content_master', function ($join) use ($hasContentUserProfile) {
                $join->on('content_master.chapter_id', '=', 'chapter_master.id');
                if ($hasContentUserProfile) {
                    $join->where(function ($query) {
                        $query->whereNull('content_master.user_profile_name')
                            ->orWhereRaw("LOWER(content_master.user_profile_name) != 'student'");
                    });
                }
            })
            ->where(function ($query) use ($getIsLms, $sub_institute_id) {
                if ($getIsLms == 'Y') {
                    $query->where('chapter_master.sub_institute_id', '1')
                        ->orWhere('chapter_master.sub_institute_id', $sub_institute_id);
                } else {
                    $query->Where('chapter_master.sub_institute_id', $sub_institute_id);
                }
            })
            ->where('chapter_master.subject_id', $subject_id)
            ->where('chapter_master.standard_id', $standard_id)
            ->where($extra_where)
            ->groupBy('chapter_master.id')
            ->orderBy('chapter_master.sort_order')
            ->get();

        $data['basic_ids'] = sub_std_mapModel::select('standard.grade_id', 'sub_std_map.subject_id',
            'sub_std_map.standard_id',
            'sub_std_map.display_name as subject_name', 'sub_std_map.add_content')
            ->join('standard', 'standard.id', '=', 'sub_std_map.standard_id')
            ->where(function ($query) use ($getIsLms, $sub_institute_id) {
                if ($getIsLms == 'Y') {
                    $query->where('sub_std_map.sub_institute_id', '1')
                        ->orWhere('sub_std_map.sub_institute_id', $sub_institute_id);
                }
            })
            ->where('sub_std_map.subject_id', $subject_id)
            ->where('sub_std_map.standard_id', $standard_id)
            ->get()->toArray();

        $content_data = contentModel::select(contentModel::columnsWithoutVideoData())
    ->where(function ($query) use ($getIsLms, $sub_institute_id) {
        if ($getIsLms == 'Y') {
            $query->where('content_master.sub_institute_id', '1')
                ->orWhere('content_master.sub_institute_id', $sub_institute_id);
        } else {
            $query->where('content_master.sub_institute_id', $sub_institute_id);
        }
    })
    ->where('content_master.subject_id', $subject_id)
    ->where('content_master.standard_id', $standard_id)
    ->where('content_master.chapter_id', $request->chapter_id) // ✅ ADD THIS
    ->when($hasContentUserProfile, function ($query) {
        $query->where(function ($profileQuery) {
            $profileQuery->whereNull('content_master.user_profile_name')
                ->orWhereRaw("LOWER(content_master.user_profile_name) != 'student'");
        });
    })
    ->where(function ($query) {
        $query->whereNull('content_master.topic_id')
            ->orWhere('content_master.topic_id', '0');
    })
     ->when($request->student_level_id, function ($query) use ($request) {
         $query->join('content_mapping_type as cmt', 'cmt.content_id', '=', 'content_master.id')
               ->where('cmt.mapping_value_id', $request->student_level_id);
     }) // ✅ ADD THIS (LEVEL FILTER)
     // Note: Using JOIN for level filter means only content mapped to this level is returned.
     // If no content is found, the level mapping in content_mapping_type table may need to be set up.
    ->get()
    ->toArray();

        $this->attachContentMappings($content_data);

        $content_data_array =[];
        $mappedVals = explode(',',$request->mapped_value);

        if (!empty($content_data)) {
            foreach ($content_data as $content) {
               if(isset($mappedVals[0]) && $mappedVals[0] != ''){

    $exists = DB::table('content_mapping_type')
        ->where('content_id', $content['id'])
        ->whereIn('mapping_value_id', $mappedVals)
        ->exists();

    if($exists){
        $content_data_array[$content['chapter_id']][$content['content_category']][] = $content;
    }

} else {
    $content_data_array[$content['chapter_id']][$content['content_category']][] = $content;
}
            }
            foreach ($content_data_array as $chapter_id => &$chapter_content) {
                
                if (!isset($chapter_content['Flash Cards'])) {
                    $chapter_content['Flash Cards'] =$flash =DB::table('lms_flashcard')
                    ->where(['chapter_id' => $chapter_id, 'sub_institute_id' => $sub_institute_id, 'status' => 1])
                    ->get()
                    ->toArray();
                }
                if (!isset($chapter_content['Mindmap'])) {
                    $chapter_content['Mindmap'] = array();
                }
                if (!isset($chapter_content['Virtual Lab'])) {
                    $chapter_content['Virtual Lab'] = array();
                }
            }
        }
        $data['content_data'] = $content_data_array;

        $data['basic_ids'] = $data['basic_ids'][0];

        return $data;
    }
    public function show(Request $request, $id)
    {
        $questionpaper_id = $id;

        $type = $request->input('type');
        $ctx = $this->resolveAuthorizedContext($request);
        $user_id = $ctx['student_id'];
        $sub_institute_id = $ctx['sub_institute_id'];
        $online_exam_id = $request->get('online_exam_id');
        $data['user_id'] = $online_exam_id;

        $data['questionpaper_data'] = questionpaperModel::find($questionpaper_id)->toArray();

        //Get all questions subject wise        
        $question_ids = explode(",", $data['questionpaper_data']['question_ids']);
        $data['question_arr'] = lmsQuestionMasterModel::whereIn("id", $question_ids)->get()->toArray();

        $lmsmapping = array();
        $answer = array();
        foreach ($data['question_arr'] as $key => $val) {
            $answer_arr = answermasterModel::where([
                "question_id"      => $val['id'],
                "sub_institute_id" => $sub_institute_id,
            ])->get()->toArray();
            if (count($answer_arr) > 0) {
                foreach ($answer_arr as $anskey => $ansval) {
                    $answer[$val['id']][] = $ansval;
                }
            }

            $lmsquestionmapping_arr = lmsQuestionMappingModel::select('lms_question_mapping.questionmaster_id',
                't.name as type_name', 't.id as type_id'
                , 't1.name as value_name', 't1.id as value_id')
                ->join('lms_mapping_type as t', 't.id', 'lms_question_mapping.mapping_type_id')
                ->join('lms_mapping_type as t1', 't1.id', 'lms_question_mapping.mapping_value_id')
                ->where(["questionmaster_id" => $val['id']])
                ->get()->toArray();
            if (count($lmsquestionmapping_arr) > 0) {
                foreach ($lmsquestionmapping_arr as $lkey => $lval) {
                    if (!isset($lmsmapping[$val['id']][$lval['type_name']])) {
                        $lmsmapping[$val['id']][$lval['type_name']] = [];
                    }

                    if (!in_array($lval['value_name'], $lmsmapping[$val['id']][$lval['type_name']])) {
                        $lmsmapping[$val['id']][$lval['type_name']][] = $lval['value_name'];
                    }
                }
            }
        }

        $data['mapping_arr'] = $lmsmapping;
        $data['answer_arr'] = $answer;
        
        // $data['online_exam_data'] =DB::SELECT("SELECT * FROM lms_online_exam  where id ='$online_exam_id' and student_id=95634 AND question_paper_id = '$user_id'");

        $onlineExamData = lmsOnlineExamModel::where([
            'id'=>$online_exam_id,'student_id'=>$user_id
        ])->get()->toArray();
        $data['online_exam_data'] = $onlineExamData[0] ?? $onlineExamData;
        
        // Calculate student level based on performance
        $totalQuestions = $data['online_exam_data']['total_right'] + $data['online_exam_data']['total_wrong'];
        $percentage = $totalQuestions > 0 ? ($data['online_exam_data']['total_right'] / $totalQuestions) * 100 : 0;
        if ($percentage < 40) {
            $data['online_exam_data']['student_level'] = 'easy';
        } elseif ($percentage < 70) {
            $data['online_exam_data']['student_level'] = 'medium';
        } else {
            $data['online_exam_data']['student_level'] = 'hard';
        }

        // $online_answer_data = lmsOnlineExamAnswerModel::where(['online_exam_id'=>$online_exam_id,'student_id'=>$user_id])->get()->toArray();
        // foreach($online_answer_data as $key => $val)
        // {
        //     $data['online_answer_data'][$val['question_id']][] = $val; 
        // }

        // `right_wrong` is re-derived by comparing the chosen answer_master
        // ids against the correct ones -- which only works for an answer that
        // IS a set of ids. A typed answer (a blank, a value, a matched pair)
        // is stored as text with no answer_id, so every one of them would
        // compare unequal and come back 'wrong' however the learner did.
        //
        // `chose_options` distinguishes the two, and a typed answer reports
        // the `ans_status` that `store()` already resolved for it -- against
        // the question's own model answer where that was possible. Recomputing
        // it here is not an option: the model answer is not in this join, and
        // the verdict was settled at submission time.
        $online_answer_data = DB::select("SELECT a.*, GROUP_CONCAT(am.id) AS actual_answer,q.question_type_id,q.multiple_answer,
                (
                CASE 
                WHEN a.chose_options = 0 THEN a.ans_status
                WHEN question_type_id = 2 THEN IF(given_answer is null,'wrong','right') 
                WHEN question_type_id = 1 AND multiple_answer = 0 THEN IF(given_answer=GROUP_CONCAT(am.id),'right','wrong') 
                WHEN question_type_id = 1 AND multiple_answer = 1 THEN IF(given_answer=GROUP_CONCAT(am.id),'right','wrong') 
                END
                ) AS right_wrong 
                FROM (
                SELECT question_id,ans_status, IFNULL(narrative_answer, GROUP_CONCAT(answer_id)) AS given_answer,
                       IF(COUNT(answer_id) > 0, 1, 0) AS chose_options
                FROM lms_online_exam_answer
                WHERE online_exam_id = '".$online_exam_id."' AND student_id = '".$user_id."'
                GROUP BY question_id) AS a
                INNER JOIN lms_question_master q ON q.id = a.question_id and q.status = 1
                LEFT JOIN answer_master am ON a.question_id = am.question_id AND correct_answer = 1
                GROUP BY am.question_id,a.question_id
            ");
        //dd($online_answer_data);
        foreach ($online_answer_data as $key => $val) {
            $data['online_answer_data'][$val->question_id]['RIGHT_WRONG'] = $val->right_wrong;
            $data['online_answer_data'][$val->question_id]['ACTUAL_ANSWER'] = $val->actual_answer;
            $data['online_answer_data'][$val->question_id]['GIVEN_ANSWER'] = $val->given_answer;
            // So the result screen can tell "chose option 9002" from "typed
            // Paris" and render the right one, rather than trying to read a
            // sentence as a list of answer ids.
            $data['online_answer_data'][$val->question_id]['CHOSE_OPTIONS'] = (int) $val->chose_options;
        }
        //dd($online_answer_data);
       
        $type = $request->input('type');
        $data['status_code'] = 1;
        $data['message'] = "SUCCESS";
        $data['rightInterest'] = $request->rightInterest;
        $data['exam_type'] = 'PAL';
        // echo "<pre>";print_r($data);exit;
        return is_mobile($type, 'lms/online_exam_result', $data, "view");
    }

    // =========================================================================
    // PAL SUBJECT DIAGNOSTIC (Web Flow)
    // =========================================================================

    /**
     * Show subjects available for diagnostic.
     */
    public function diagnosticSubjects(Request $request)
    {
        $type = $request->input('type');
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];
        $subInstituteId = $ctx['sub_institute_id'];
        $syear = $ctx['syear'];

        // The chapters this learner can actually see, sourced exactly as the
        // PAL Subjects screen sources them: chapter_master, scoped to the
        // tenant and the learner's standard. Reading chapter ids off the
        // question bank instead would list ~1,250 chapters, of which only the
        // 147 in chapter_master have a name to show.
        $studentData = getStudents([$studentId], $subInstituteId, $syear);
        $standardId = $studentData[$studentId]['standard_id'] ?? null;

        $chapters = DB::table('chapter_master as cm')
            ->join('subject as s', 's.id', '=', 'cm.subject_id')
            ->where('cm.sub_institute_id', $subInstituteId)
            ->when($standardId, fn ($q) => $q->where('cm.standard_id', $standardId))
            ->orderBy('s.subject_name')
            ->orderBy('cm.sort_order')
            ->get(['cm.id as chapter_id', 'cm.chapter_name', 'cm.subject_id', 's.subject_name']);

        // ONE grouped query for every chapter on the page - see McqPool.
        $availability = \App\Services\PAL\Questions\McqPool::availability(
            $chapters->pluck('chapter_id')->all(),
            $subInstituteId
        );

        $latestAttempts = \App\Models\PAL\DiagnosticAttempt::latestSubmittedByChapter($studentId);

        $grouped = [];

        foreach ($chapters as $chapter) {
            $stats = $availability[$chapter->chapter_id] ?? ['easy' => 0, 'medium' => 0, 'hard' => 0, 'total' => 0];
            $attempt = $latestAttempts[$chapter->chapter_id] ?? null;

            $grouped[$chapter->subject_id]['subject_id'] = $chapter->subject_id;
            $grouped[$chapter->subject_id]['subject_name'] = $chapter->subject_name;
            $grouped[$chapter->subject_id]['chapters'][] = [
                'chapter_id' => $chapter->chapter_id,
                'name' => $chapter->chapter_name,
                'available' => $stats,
                // A chapter with no MCQs is shown disabled rather than hidden,
                // so the gap reads as "not ready yet", not a missing topic.
                'servable' => ($stats['total'] ?? 0) > 0,
                'has_diagnostic' => $attempt !== null,
                'level' => $attempt?->level,
                'percentage' => $attempt !== null ? (float) $attempt->percentage : null,
                'attempt_number' => $attempt?->attempt_number,
                'last_attempt_id' => $attempt?->id,
                'last_attempted_at' => $attempt?->submitted_at,
            ];
        }

        $res = [
            'status_code' => 1,
            'message' => 'Success',
            'subjects' => array_values($grouped),
            'student_id' => $studentId,
        ];

        return is_mobile($type, 'lms/pal/diagnostic-subjects', $res, 'view');
    }

    /**
     * Start a diagnostic attempt for a CHAPTER.
     */
    public function diagnosticStart(Request $request, $chapterId)
    {
        $type = $request->input('type');
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];
        $subInstituteId = $ctx['sub_institute_id'];
        $syear = $ctx['syear'];
        $standardId = $request->input('standard_id');
        // An explicit retake request bypasses the "already attempted" gate
        // and forces a fresh draw. Never implicit - a bare GET on this
        // route must never silently start a second paper over a result the
        // learner hasn't seen yet.
        $forceNew = $request->boolean('retake');

        // subject_id and standard_id are resolved from the chapter inside the
        // service; passing them here only overrides that.
        $diagnosticService = app(\App\Services\PAL\Diagnostic\DiagnosticService::class);
        $result = $diagnosticService->start($studentId, (int) $chapterId, $subInstituteId, $syear, null, $standardId, $forceNew);

        if (($result['status'] ?? null) === 'already_attempted') {
            $res = [
                'status_code' => 1,
                'message' => 'You have already attempted this diagnostic.',
                // Named attempt_status, NOT status: is_mobile() overwrites
                // any 'status' key with strtoupper(status_code) for
                // type=API/JSON responses, which would silently clobber
                // this discriminator.
                'attempt_status' => 'already_attempted',
                'attempt_id' => null,
                'chapter_id' => (int) $chapterId,
                'questions' => [],
                'previous_attempt' => $result['previous_attempt'],
                'student_id' => $studentId,
            ];

            return is_mobile($type, 'lms/pal/diagnostic-already-attempted', $res, 'view');
        }

        if ($result['attempt_id'] === null) {
            $message = match ($result['reason']) {
                'no_mcq_questions_available' => 'There are no multiple-choice questions available for this chapter yet.',
                'insufficient_mcq_questions' => 'This chapter does not have enough multiple-choice questions for a diagnostic yet.',
                default => 'Could not start diagnostic.',
            };

            // A redirect is meaningless to the SPA - it would follow it and get
            // the chapter picker back as a 200, reading as success. The machine
            // `reason` travels with the message so the UI can explain WHY this
            // chapter is unavailable rather than just failing to open it.
            if ($type === 'API' || $type === 'JSON') {
                return is_mobile($type, null, [
                    'status_code' => 0,
                    'message' => $message,
                    'reason' => $result['reason'],
                    'attempt_id' => null,
                    'chapter_id' => (int) $chapterId,
                    'questions' => [],
                    'selection_report' => $result['selection_report'],
                ], 'view');
            }

            return redirect()->route('pal.diagnostic.subjects')->with('error', $message);
        }

        // Render the diagnostic exam view
        $res = [
            'status_code' => 1,
            'message' => 'Success',
            'attempt_id' => $result['attempt_id'],
            'chapter_id' => $chapterId,
            'questions' => $result['questions'],
            'selection_report' => $result['selection_report'],
            'student_id' => $studentId,
            'time_allowed' => 30, // minutes for 15 questions
            // 'new' | 'resumed' - 'already_attempted' never reaches here, it
            // returns above. Named attempt_status, not status - see the
            // comment on the already_attempted branch above for why.
            'attempt_status' => $result['status'] ?? 'new',
            // True when this is an unfinished attempt being handed back rather
            // than a new paper, with the count already answered on it. The UI
            // needs both to say so instead of implying a fresh start.
            'resumed' => $result['resumed'] ?? false,
            'answered' => $result['answered'] ?? 0,
        ];

        return is_mobile($type, 'lms/pal/diagnostic-exam', $res, 'view');
    }

    /**
     * Submit a diagnostic attempt.
     */
    public function diagnosticSubmit(Request $request, $attemptId)
    {
        $type = $request->input('type');
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];

        $attempt = \App\Models\PAL\DiagnosticAttempt::find($attemptId);
        if (!$attempt || (int) $attempt->student_id !== (int) $studentId) {
            abort(403, 'Unauthorized');
        }

        $answers = $request->input('answers', []);
        $diagnosticService = app(\App\Services\PAL\Diagnostic\DiagnosticService::class);
        $result = $diagnosticService->submit($attempt, $answers);

        // Hand the scored paper to the Adaptive Learning Engine so the stages
        // after this one start from what was just measured instead of probing
        // the same concepts again. Wrapped because this is a hand-off, not part
        // of scoring: the attempt is already durable in pal_diagnostic_response
        // and a learner must never lose a submitted paper to it. Idempotent -
        // see DiagnosticEsoBridge.
        $handoff = ['published' => false, 'reason' => 'not_attempted'];

        try {
            $handoff = app(\App\Services\PAL\Plan\DiagnosticEsoBridge::class)
                ->publish($attempt->refresh(), $ctx['sub_institute_id']);
        } catch (\Throwable $e) {
            \Log::warning('PAL diagnostic submitted but the ESO hand-off failed', [
                'attempt_id' => $attempt->id,
                'student_id' => $studentId,
                'error' => $e->getMessage(),
            ]);
            $handoff = ['published' => false, 'reason' => 'handoff_failed'];
        }

        // submit() already returns the scored result. The session path throws it
        // away and re-reads it on the result screen, which is fine for a browser
        // redirect but useless to an API caller: the SPA would have to make a
        // second round trip to learn what it just scored. Hand it back directly.
        if ($type === 'API' || $type === 'JSON') {
            return is_mobile($type, null, [
                'status_code' => 1,
                'message' => 'Success',
                'attempt_id' => (int) $attempt->id,
                'result' => $result,
                'adaptive_handoff' => $handoff,
                'student_id' => $studentId,
            ], 'view');
        }

        return redirect()->route('pal.diagnostic.result', ['attemptId' => $attemptId]);
    }

    /**
     * Show diagnostic result.
     */
    public function diagnosticResult(Request $request, $attemptId)
    {
        $type = $request->input('type');
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];

        $attempt = \App\Models\PAL\DiagnosticAttempt::with('responses')->find($attemptId);
        if (!$attempt || (int) $attempt->student_id !== (int) $studentId) {
            abort(403, 'Unauthorized');
        }

        $diagnosticService = app(\App\Services\PAL\Diagnostic\DiagnosticService::class);
        $result = $diagnosticService->result($attempt);

        $res = [
            'status_code' => 1,
            'message' => 'Success',
            'attempt' => $attempt,
            'result' => $result,
            'student_id' => $studentId,
        ];

        return is_mobile($type, 'lms/pal/diagnostic-result', $res, 'view');
    }

    /**
     * Show diagnostic history for a chapter.
     */
    public function diagnosticHistory(Request $request, $chapterId)
    {
        $type = $request->input('type');
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];

        $attempts = \App\Models\PAL\DiagnosticAttempt::query()
            ->forStudent($studentId)
            ->forChapter($chapterId)
            ->submitted()
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $chapter = DB::table('chapter_master')->where('id', $chapterId)->first();

        $res = [
            'status_code' => 1,
            'message' => 'Success',
            'chapter_id' => $chapterId,
            'chapter_name' => $chapter->chapter_name ?? 'Chapter ' . $chapterId,
            'attempts' => $attempts,
            'student_id' => $studentId,
        ];

        return is_mobile($type, 'lms/pal/diagnostic-history', $res, 'view');
    }

    // =========================================================================
    // PAL ADAPTIVE LEARNING (Web Flow)
    // =========================================================================

    /**
     * Show concepts available for adaptive learning for a subject.
     */
    public function adaptiveConcepts(Request $request, $chapterId)
    {
        $type = $request->input('type');
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];
        $subInstituteId = $ctx['sub_institute_id'];

        $analyzer = app(\App\Services\PAL\Adaptive\ConceptPerformanceAnalyzer::class);
        $result = $analyzer->forChapter($studentId, (int) $chapterId, $subInstituteId);

        $chapter = DB::table('chapter_master')->where('id', $chapterId)->first();

        $res = [
            'status_code' => 1,
            'message' => 'Success',
            'chapter_id' => $chapterId,
            'chapter_name' => $chapter->chapter_name ?? 'Chapter ' . $chapterId,
            'subject_id' => $chapter->subject_id ?? null,
            'concepts' => $result['concepts'],
            'has_diagnostic' => $result['has_diagnostic'],
            'diagnostic_level' => $result['level'],
            'attempt_id' => $result['attempt_id'],
            'availability' => $result['availability'],
            'student_id' => $studentId,
        ];

        return is_mobile($type, 'lms/pal/adaptive-concepts', $res, 'view');
    }

    /**
     * Show adaptive questions for a concept.
     */
    public function adaptiveQuestions(Request $request, $conceptId)
    {
        $type = $request->input('type');
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];
        $subInstituteId = $ctx['sub_institute_id'];
        // Five per concept is the product rule, so it is enforced here rather
        // than trusted from the query string: a caller may ask for FEWER (a
        // shorter warm-up) but never more.
        $limit = max(1, min(
            (int) $request->input('limit', \App\Services\PAL\Adaptive\AdaptiveLearningService::DEFAULT_LIMIT),
            \App\Services\PAL\Adaptive\AdaptiveLearningService::DEFAULT_LIMIT
        ));

        $adaptiveService = app(\App\Services\PAL\Adaptive\AdaptiveLearningService::class);
        $result = $adaptiveService->questions($studentId, (int) $conceptId, $subInstituteId, $limit);

        if (($result['reason'] ?? null) === 'unknown_concept') {
            abort(404, 'Unknown concept.');
        }

        $concept = DB::table('lms_concept')->where('id', $conceptId)->first();

        $res = [
            'status_code' => 1,
            'message' => 'Success',
            'concept_id' => $conceptId,
            'concept_name' => $concept->name ?? 'Concept ' . $conceptId,
            'chapter_id' => $concept->chapter_id ?? null,
            'items' => $result['items'],
            'difficulty' => $result['difficulty'],
            'exhausted' => $result['exhausted'],
            'progress' => $result['progress'],
            'rule_fired' => $result['rule_fired'] ?? null,
            'rationale' => $result['rationale'] ?? null,
            'concept_exact' => $result['concept_exact'] ?? false,
            'recycled' => $result['recycled'] ?? false,
            'student_id' => $studentId,
        ];

        return is_mobile($type, 'lms/pal/adaptive-exam', $res, 'view');
    }

    /**
     * Submit an adaptive answer.
     */
    public function adaptiveAnswer(Request $request)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];
        $subInstituteId = $ctx['sub_institute_id'];

        $conceptId = $request->input('concept_id');
        $questionId = $request->input('question_id');
        $answerMasterId = $request->input('answer_master_id');

        $adaptiveService = app(\App\Services\PAL\Adaptive\AdaptiveLearningService::class);
        $result = $adaptiveService->recordAnswer($studentId, (int) $conceptId, $subInstituteId, (int) $questionId, $answerMasterId ? (int) $answerMasterId : null);

        return response()->json($result);
    }

    /**
     * Show adaptive progress for a concept.
     */
    public function adaptiveProgress(Request $request, $conceptId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];

        $adaptiveService = app(\App\Services\PAL\Adaptive\AdaptiveLearningService::class);
        $result = $adaptiveService->progress($studentId, (int) $conceptId);

        return response()->json($result);
    }

    /**
     * Stage 6 - the learning material for one concept.
     *
     * ---------------------------------------------------------------------
     * WHY THIS EXISTS RATHER THAN A STEP PARAMETER ON nextAction()
     * ---------------------------------------------------------------------
     * The "Learn it" button used to link at /pal/eso?conceptId=N, which asks
     * the engine what to do next and renders whatever comes back - so it could
     * not keep its promise, and routinely opened practice instead of a lesson.
     *
     * The fix is NOT to let the client ask nextAction() for a particular step.
     * That endpoint writes state (it stamps taught_at) and logs exactly one
     * decision per call; letting the caller choose the step would let the
     * client advance the learner through the engine.
     *
     * So this is a separate, strictly READ-ONLY view of the same content the
     * teach screen serves. It stamps nothing, logs nothing and moves nobody -
     * a learner can re-read a lesson as often as they like, and the engine
     * remains the only thing that can move them forward.
     */
    public function learnContent(Request $request, $conceptId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];
        $subInstituteId = (int) $ctx['sub_institute_id'];

        $concept = DB::table('lms_concept')->where('id', $conceptId)->first(['id', 'name', 'chapter_id']);

        if ($concept === null) {
            return response()->json(['status' => 0, 'message' => 'Unknown concept.', 'reason' => 'unknown_concept'], 404);
        }

        // Resolved BEFORE the node check on purpose. Videos hang off the concept
        // and the rest off the chapter, so neither needs an ESO node — a concept
        // with no guided-learning node can still have plenty to read, and the
        // early return used to hide all of it.
        $resources = app(\App\Services\PAL\Content\ConceptLearningResourceService::class)
            ->forConcept((int) $conceptId, (int) $concept->chapter_id, $subInstituteId);

        // Correctives already routed to this learner for this concept by
        // MisconceptionLibraryService (fired at practice-submit time via
        // PracticeOutcomeService::detect()) but not yet marked resolved.
        // learnContent() is a pure read with no knowledge of that history on
        // its own, so without this the Learn screen would show only generic
        // material even when the engine already knows exactly what tripped
        // the learner up.
        $exposures = \App\Models\PAL\LearnerContentExposure::forLearnerConcept($studentId, (int) $conceptId)
            ->where('content_type', 'corrective')
            // resolved is NULL until recordOutcome() runs, then true/false -
            // "outstanding" is anything that isn't a confirmed success.
            ->where(fn ($q) => $q->whereNull('resolved')->orWhere('resolved', false))
            ->orderByDesc('served_at')
            ->get(['corrective_id', 'misconception_tag', 'served_at']);

        $correctives = \App\Models\PAL\MisconceptionCorrective::whereIn('id', $exposures->pluck('corrective_id')->filter()->unique())
            ->get(['id', 'title', 'body', 'media_url', 'format'])
            ->keyBy('id');

        $misconceptions = $exposures
            ->map(function ($exposure) use ($correctives) {
                $corrective = $correctives->get($exposure->corrective_id);
                if ($corrective === null) {
                    return null;
                }

                return [
                    'misconception_tag' => $exposure->misconception_tag,
                    'title' => $corrective->title,
                    'body' => $corrective->body,
                    'media_url' => $corrective->media_url,
                    'format' => $corrective->format,
                    'served_at' => $exposure->served_at,
                ];
            })
            ->filter()
            ->values();

        // The concept's nodes, cheapest first: a K node is the natural thing to
        // teach, and the resolver is node-scoped.
        $node = \App\Models\PAL\ConceptNode::query()
            ->forConcept((int) $conceptId)
            ->forTenant($subInstituteId)
            ->orderByRaw("FIELD(node_type, 'K', 'A', 'S')")
            ->orderBy('id')
            ->first();

        if ($node === null) {
            return response()->json([
                // status 1: there is no guided lesson, but the material below is
                // real and readable. Reporting this as a failure made the screen
                // render an error over content it was holding.
                'status' => 1,
                'message' => 'Guided learning is not set up for this concept yet.',
                'reason' => 'no_eso_nodes',
                'concept_id' => (int) $conceptId,
                'concept_name' => $concept->name,
                'chapter_id' => (int) $concept->chapter_id,
                'node_id' => null,
                'node_type' => null,
                'attempt' => 0,
                'content' => null,
                'resources' => $resources,
                'misconceptions' => $misconceptions,
                'student_id' => $studentId,
            ]);
        }

        // The learner's real state if they have one, otherwise a TRANSIENT
        // instance. Never stateFor(), which creates rows eagerly - a read must
        // not bring a learner into existence on the engine's books.
        $state = \App\Models\Eso\LearnerNodeState::where('student_id', (int) $studentId)
            ->where('node_id', $node->id)
            ->first()
            ?? new \App\Models\Eso\LearnerNodeState([
                'student_id' => (int) $studentId,
                'node_id' => (int) $node->id,
                'sub_institute_id' => $subInstituteId,
                'cfu_attempts' => 0,
            ]);

        $resolver = app(\App\Services\Eso\EsoLearningContentResolver::class);

        // A learner who has already failed a check should re-read the variant
        // they were moved on to, not the one that did not land.
        $content = (int) $state->cfu_attempts > 0
            ? $resolver->forReteach($node, $state, $subInstituteId)
            : $resolver->forTeach($node, $state, $subInstituteId);

        // `content` is left exactly as it was: it is what the ESO teach step
        // serves and what the engine's own variant ladder chose, so it stays the
        // lead item. `resources` is purely additive, so a client reading only
        // `content` is unaffected.
        return response()->json([
            'status' => 1,
            'message' => 'Success',
            'concept_id' => (int) $conceptId,
            'concept_name' => $concept->name,
            'chapter_id' => (int) $concept->chapter_id,
            'node_id' => (int) $node->id,
            'node_type' => $node->node_type,
            'attempt' => (int) $state->cfu_attempts,
            // Null is an ordinary outcome, not an error: most concepts on this
            // estate have nothing authored. The screen says so rather than
            // inventing material.
            'content' => $content,
            'resources' => $resources,
            'misconceptions' => $misconceptions,
            'student_id' => $studentId,
        ]);
    }

    /**
     * "Learn this concept visually" — one openly-licensed educational image
     * for this concept, picked live from Openverse, no human review gate
     * (see ConceptImageSearchService's own note on why this differs from
     * concept videos' CONTENT LAW C4/C5 approval pipeline).
     *
     * Read-only and side-effect-free, same as learnContent(): a repeat visit
     * to the same concept re-serves the cached pick rather than searching
     * again (see ConceptImageSearchService::search()'s own cache).
     *
     * Response shape is the frontend's contract, not this controller's usual
     * {status, message, ...} envelope — {success, image, query} either way,
     * never a 4xx/5xx for "no image found", so the frontend can tell "this
     * concept has no usable image right now" apart from "the request itself
     * failed" without inspecting an HTTP status.
     */
    public function learnConceptImage(Request $request, $conceptId)
    {
        $concept = DB::table('lms_concept')
            ->where('id', $conceptId)
            ->first(['id', 'name', 'chapter_id', 'subject_id', 'standard_id']);

        if ($concept === null) {
            return response()->json(['success' => false, 'image' => null, 'query' => null], 404);
        }

        $chapter = DB::table('chapter_master')
            ->where('id', (int) ($concept->chapter_id ?? 0))
            ->first(['chapter_name', 'subject_id', 'standard_id']);

        $subjectId = (int) ($concept->subject_id ?? ($chapter->subject_id ?? 0));
        $standardId = (int) ($concept->standard_id ?? ($chapter->standard_id ?? 0));

        // The frontend already has this concept's authored description on
        // screen (Learn already fetched it via learnContent()) — passed
        // through rather than re-resolved, so this endpoint needs no second
        // join to get real vocabulary from it.
        $description = trim((string) $request->query('description', ''));

        $query = app(ConceptImageSearchService::class)->queryFor(
            (string) $concept->name,
            $chapter->chapter_name ?? null,
            $description !== '' ? $description : null,
            $subjectId > 0 ? (string) DB::table('subject')->where('id', $subjectId)->value('subject_name') : null,
            $standardId > 0 ? (string) DB::table('standard')->where('id', $standardId)->value('name') : null,
        );

        $result = app(ConceptImageSearchService::class)->bestImageFor($query);

        if ($result === null) {
            return response()->json(['success' => false, 'image' => null, 'query' => $query]);
        }

        $image = $result['image'];

        return response()->json([
            'success' => true,
            'image' => [
                'url' => $image['url'],
                'thumbnail_url' => $image['thumbnail_url'],
                'title' => $image['title'],
                'source_url' => $image['source_url'],
                'creator' => $image['creator'],
                'license' => $image['license'],
                'attribution' => $image['attribution'],
            ],
            'query' => $result['query'],
        ]);
    }

    /**
     * The image-based "Your Journey" map — one openly-licensed picture per
     * journey stage, searched live from this learner's own subject, chapter
     * and concept (see JourneyImageService).
     *
     * CHAPTER OR CONCEPT, EITHER ALONE
     *
     * `chapter_id` and `concept_id` are both optional and both sufficient. The
     * diagnostic exam screen only knows its chapter; a Learn or Feedback
     * screen only knows its concept. Neither is made to go and fetch the
     * other's id first — the service resolves the missing half itself (a
     * concept carries its `chapter_id`, a chapter carries its `subject_id`),
     * which is what lets one image-map component sit behind the journey rail
     * on every PAL screen without each screen first resolving anything.
     *
     * Read-only and side-effect-free, like learnConceptImage() above and for
     * the same reason: the whole map is cached server-side, so re-opening it
     * costs a cache read rather than ten searches.
     *
     * The response shape is deliberately `{success, subject, chapter, concept,
     * poster, stages}` and never a 4xx/5xx for "no image found" — including
     * when neither id resolves at all. A missing picture is an ordinary
     * outcome the frontend renders as an icon tile, and it must be
     * distinguishable from "the request itself failed" without the frontend
     * having to inspect an HTTP status.
     */
    public function journeyImages(Request $request)
    {
        $chapterId = (int) $request->query('chapter_id', 0);
        $conceptId = (int) $request->query('concept_id', 0);

        return response()->json(app(JourneyImageService::class)->forContext(
            $chapterId > 0 ? $chapterId : null,
            $conceptId > 0 ? $conceptId : null,
        ));
    }

    /**
     * "I have read the lesson" - the one thing on the Learn screen that moves.
     *
     * ---------------------------------------------------------------------
     * WHY THIS IS A POST, WHEN learnContent() IS DELIBERATELY READ-ONLY
     * ---------------------------------------------------------------------
     * learnContent() stays a pure read, so a learner may re-open a lesson as
     * often as they like. But reading it is a real event, and until the engine
     * is told, `taught_at` stays null - so the very next resolve serves `teach`
     * again. That is what put a second, redundant lesson screen (one video)
     * between the Learn page and practice: the learner had just read everything,
     * and the engine had no way of knowing.
     *
     * The split is the point. GET never mutates; this POST does, and only when
     * the learner explicitly says they are done reading.
     *
     * ---------------------------------------------------------------------
     * WHY IT DOES NOT WRITE taught_at ITSELF
     * ---------------------------------------------------------------------
     * Stamping the column here would skip teachAction()'s own logging and its
     * variant bookkeeping, and would put a second author on a field the engine
     * owns. Instead this asks the engine for the next action: when the node has
     * not been taught, nextAction() resolves to `teach` and stamps `taught_at`
     * as part of doing so. One call, one decision-log row, and the engine
     * remains the only thing that writes its own state.
     *
     * ---------------------------------------------------------------------
     * WHAT THE RESPONSE IS, AND WHAT IT IS NOT
     * ---------------------------------------------------------------------
     * `acknowledged_action` is the action this call SERVED - normally `teach`,
     * because serving teach is what stamps `taught_at`. It is emphatically NOT
     * where the learner goes next, and a client that routed on it would land
     * straight back on the lesson screen this endpoint exists to skip.
     *
     * The client navigates to the engine screen and lets it resolve afresh; by
     * then `taught_at` is set, so the engine answers `practice` on its own. That
     * also keeps D0's diagnostic diversion and D2's prerequisite gate working,
     * which a hardcoded "go to practice" would have silently overridden.
     */
    public function learnAcknowledge(Request $request, $conceptId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];
        $subInstituteId = (int) $ctx['sub_institute_id'];

        $concept = DB::table('lms_concept')->where('id', $conceptId)->first(['id', 'chapter_id']);

        if ($concept === null) {
            return response()->json(['status' => 0, 'message' => 'Unknown concept.', 'reason' => 'unknown_concept'], 404);
        }

        $node = \App\Models\PAL\ConceptNode::query()
            ->forConcept((int) $conceptId)
            ->forTenant($subInstituteId)
            ->first();

        if ($node === null) {
            // Nothing to acknowledge and nothing for the engine to move: the
            // concept has no guided-learning node. Reported so the client sends
            // the learner to practice rather than into an engine that has no
            // opinion about them.
            return response()->json([
                'status' => 1,
                'message' => 'This concept has no guided-learning node.',
                'reason' => 'no_eso_nodes',
                'concept_id' => (int) $conceptId,
                'chapter_id' => (int) $concept->chapter_id,
                'acknowledged_action' => null,
                'taught' => false,
                'student_id' => $studentId,
            ]);
        }

        $next = app(\App\Services\Eso\EsoPolicyService::class)
            ->nextAction($studentId, (int) $conceptId, $subInstituteId);

        return response()->json([
            'status' => 1,
            'message' => 'Success',
            'concept_id' => (int) $conceptId,
            'chapter_id' => (int) $concept->chapter_id,
            // The action this call SERVED, for logs and tests. Not a routing
            // instruction - see the note above.
            'acknowledged_action' => [
                'action' => $next['action'] ?? null,
                'node_id' => $next['node_id'] ?? null,
                'rule_fired' => $next['rule_fired'] ?? null,
            ],
            // Whether ANY of the concept's nodes is now on the engine's books
            // as taught.
            //
            // Across all of them, not just the one resolved above: the engine
            // walks the concept's nodes in its own order and may well have
            // taught a different one, so checking a single node would report
            // false while teaching had plainly happened.
            //
            // False is a legitimate answer, not a failure. A learner with no
            // prior state gets D0 - the engine requires the chapter diagnostic
            // before it teaches anything - so nothing is stamped and the client
            // is right to hand over to the engine, which then explains itself.
            'taught' => \App\Models\Eso\LearnerNodeState::where('student_id', (int) $studentId)
                ->whereIn('node_id', \App\Models\PAL\ConceptNode::query()
                    ->forConcept((int) $conceptId)
                    ->forTenant($subInstituteId)
                    ->pluck('id'))
                ->whereNotNull('taught_at')
                ->exists(),
            'student_id' => $studentId,
        ]);
    }

    /**
     * Stage 10 - mastery across a chapter, concept by concept.
     *
     * A pure read that reconciles the BKT estimate, the engine's own verdict
     * and what the question bank can actually prove. See MasteryOverviewService.
     */
    public function masteryOverview(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);

        $overview = app(\App\Services\PAL\Plan\MasteryOverviewService::class)
            ->forChapter($ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id']);

        return response()->json([
            'status' => 1,
            'message' => 'Success',
            'mastery' => $overview,
            'student_id' => $ctx['student_id'],
        ]);
    }

    /**
     * Application Lab - one personalised practical activity for a chapter.
     *
     * POST because each call asks the model for a NEW activity. It reads the
     * learner's journey evidence and writes nothing back to it; see
     * ApplicationLabService. Identity and view-as scoping are the same as every
     * other PAL read: resolveAuthorizedContext().
     */
    public function applicationLabGenerate(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);

        $result = app(\App\Services\PAL\ApplicationLab\ApplicationLabService::class)->generate(
            $ctx['student_id'],
            (int) $chapterId,
            $ctx['sub_institute_id'],
            [
                'completed_steps' => $request->input('completed_steps', []),
                'practice_analysis' => $request->input('practice_analysis', []),
            ]
        );

        return response()->json(['status' => 1, 'message' => 'Success', 'student_id' => $ctx['student_id']] + $result);
    }

    /**
     * Application Lab: what the student has studied, and whether the whole chapter is open to them (GET).
     * The first step of the Application Lab: the student chooses the scope of their activity from this.
     */
    public function applicationLabScope(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);

        return response()->json(['status' => 1, 'student_id' => $ctx['student_id']]
            + app(\App\Services\PAL\ExplanationLab\ExplanationLabService::class)->scopeOptions($ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id']));
    }

    /**
     * The scope an Application Lab request is about, checked on the server: only concepts the student has
     * studied, and the whole chapter only when every concept in it has been studied. The browser's choice is
     * a request, not a fact. Returns the scope, or a JSON error response.
     *
     * @return array<string,mixed>|\Illuminate\Http\JsonResponse
     */
    private function applicationLabScopeFor(Request $request, array $ctx, int $chapterId)
    {
        $resolved = app(\App\Services\PAL\ExplanationLab\ExplanationLabService::class)->resolveScope(
            $ctx['student_id'], $chapterId, $ctx['sub_institute_id'],
            ['type' => $request->input('scope_type'), 'concepts' => (array) $request->input('scope_concepts', [])]
        );

        return $resolved['ok']
            ? $resolved['scope']
            : response()->json(['status' => 1, 'ready' => false, 'reason' => $resolved['reason'], 'message' => $resolved['message'], 'persisted' => false, 'record' => null, 'concepts' => []]);
    }

    /** Application Lab, student-created activity: real pictures for a word the student typed (GET ?q=). */
    public function creationPictures(Request $request)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $result = app(\App\Services\PAL\ApplicationLab\StudentPictureSearch::class)->search($ctx['student_id'], (string) $request->input('q', ''));

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab, student-created activity: concepts in the scope and the saved creation (GET). */
    public function creationCurrent(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }

        return response()->json(['status' => 1, 'student_id' => $ctx['student_id']]
            + app(\App\Services\PAL\ApplicationLab\StudentCreationService::class)->current($ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'], $scope));
    }

    /** Application Lab, student-created activity: save (POST, body: creation_json, fresh=1 to start another). */
    public function creationSave(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $result = app(\App\Services\PAL\ApplicationLab\StudentCreationService::class)->save(
            $ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('creation_json', '{}'), true), $scope, $request->boolean('fresh')
        );

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab, student-created activity: submit once and mark (POST, body: creation_json). */
    public function creationSubmit(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $result = app(\App\Services\PAL\ApplicationLab\StudentCreationService::class)->submit(
            $ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('creation_json', '{}'), true), $scope
        );

        return response()->json(['status' => 1] + $result);
    }

    /**
     * Application Lab: which experiment each card offers THIS student, for the scope they chose (GET).
     *
     * Chosen from the student's own studied concepts (the scope), the approved design labs and 3D missions of the chapter, and what
     * they have already done, so that: several labs per chapter are supported; a whole-chapter experiment only opens with a
     * whole-chapter scope (which needs every concept studied); the two cards never show the same experiment; a finished
     * experiment is not repeated while another suitable one exists; and with nothing new the answer says so. Finished work is only listed
     * here (history), never changed. The marker's key is removed from the design lab.
     */
    public function labSelection(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $chapter = (int) $chapterId;
        $sub = (int) $ctx['sub_institute_id'];
        $builder = app(\App\Services\PAL\ApplicationLab\ExperimentBuilderService::class);

        $designModels = \App\Services\PAL\ApplicationLab\ExperimentModelCatalogue::labsForChapter($chapter, $sub);
        $designLabs = array_map(fn ($m) => ['key' => $m['id'], 'title' => $m['title'], 'version' => $m['version'], 'concepts' => $m['concepts'], 'scope_level' => $m['scope_level']], $designModels);
        $missions = \App\Services\PAL\ApplicationLab\VirtualLabCatalogue::forChapter($chapter);
        $missionLabs = array_values(array_map(fn ($m) => ['key' => $m['id'], 'title' => $m['title'], 'concepts' => $m['concepts'] ?? [], 'scope_level' => $m['scope_level'] ?? 'concepts'], $missions));

        $history = array_merge($builder->history($ctx['student_id'], $chapter, $sub), app(\App\Services\PAL\ApplicationLab\VirtualLabService::class)->history($ctx['student_id'], $chapter));
        $current = $builder->current($ctx['student_id'], $chapter, $sub, $scope)['record'] ?? null;
        $scopeDesign = ($current !== null && ! empty($current['creation']['modelId'])) ? ['key' => $current['creation']['modelId'], 'status' => $current['status']] : null;
        // Work saved before history was indexed (cache mode) is still this student's: it is counted, not forgotten.
        if ($scopeDesign !== null && count(array_filter($history, fn ($h) => $h['format'] === 'design' && $h['key'] === $scopeDesign['key'] && $h['status'] === $scopeDesign['status'] && $h['scope_key'] === 'x:'.$scope['key'])) === 0) {
            $history[] = ['format' => 'design', 'key' => $scopeDesign['key'], 'status' => $scopeDesign['status'], 'scope_key' => 'x:'.$scope['key'], 'scope_label' => $scope['label'], 'score' => $current['evaluation']['score_percent'] ?? null, 'finished_at' => $current['submitted_at'] ?? null];
        }

        $pick = \App\Services\PAL\LabSpec\LabSelector::select($designLabs, $missionLabs, $scope, $history, $scopeDesign);

        $design = null;
        if ($pick['design'] !== null) {
            $pinned = $pick['design']['state'] === 'in_progress' ? (int) ($current['creation']['specVersion'] ?? 0) : 0;
            $lab = \App\Services\PAL\ApplicationLab\ExperimentModelCatalogue::get($pick['design']['key'], $pinned > 0 ? $pinned : null, $sub);
            if ($lab !== null) {
                $design = ['key' => $lab['id'], 'version' => $lab['version'], 'state' => $pick['design']['state'], 'spec' => \App\Services\PAL\LabSpec\LabSpecRepository::studentView($lab['spec'])];
            }
        }
        $titles = [];
        foreach ($designLabs as $l) {
            $titles[$l['key']] = $l['title'];
        }
        foreach ($missionLabs as $l) {
            $titles[$l['key']] = $l['title'];
        }

        return response()->json([
            'status' => 1,
            'scope' => ['type' => $scope['type'], 'label' => $scope['label']],
            'design' => $design,
            'mission' => $pick['mission'] === null ? null : ['key' => $pick['mission']['key'], 'title' => $pick['mission']['title'], 'state' => $pick['mission']['state']],
            'shared' => $pick['shared'],
            'more_design' => $pick['more_design'],
            'more_mission' => $pick['more_mission'],
            'design_note' => $design === null ? $pick['design_note'] : null,
            'mission_note' => $pick['mission_note'],
            'history' => array_map(fn ($h) => [
                'format' => $h['format'], 'key' => $h['key'], 'title' => $titles[$h['key']] ?? $h['key'], 'status' => $h['status'],
                'score' => $h['score'], 'scope_label' => $h['scope_label'], 'finished_at' => $h['finished_at'],
            ], array_values(array_filter($history, fn ($h) => in_array($h['status'], ['submitted', 'evaluated'], true)))),
        ]);
    }

    /**
     * Application Lab, virtual lab: the APPROVED lab specification for the chapter, as a student may see it (GET).
     * The marker's key (what the experiment should show, and why) is removed here and never leaves the server.
     * A chapter with no approved lab answers with lab = null, and the guided design form is used instead.
     */
    public function labSpecCurrent(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $lab = \App\Services\PAL\LabSpec\LabSpecRepository::approvedForChapter((int) $chapterId, (int) $ctx['sub_institute_id']);
        if ($lab === null) {
            return response()->json(['status' => 1, 'lab' => null]);
        }
        return response()->json(['status' => 1, 'lab' => ['version' => $lab['version'], 'spec' => \App\Services\PAL\LabSpec\LabSpecRepository::studentView($lab['spec'])]]);
    }

    /** Application Lab, Design Your Own Experiment as a virtual lab: concepts in the scope and the saved design (GET). */
    public function builderCurrent(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }

        return response()->json(['status' => 1, 'student_id' => $ctx['student_id']]
            + app(\App\Services\PAL\ApplicationLab\ExperimentBuilderService::class)->current($ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'], $scope, (string) $request->input('lab', '') ?: null));
    }

    /** Application Lab, virtual experiment lab: save (POST, body: creation_json, fresh=1 to start another). */
    public function builderSave(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $result = app(\App\Services\PAL\ApplicationLab\ExperimentBuilderService::class)->save(
            $ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('creation_json', '{}'), true), $scope, $request->boolean('fresh')
        );

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab, virtual experiment lab: submit once and mark (POST, body: creation_json). */
    public function builderSubmit(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $result = app(\App\Services\PAL\ApplicationLab\ExperimentBuilderService::class)->submit(
            $ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('creation_json', '{}'), true), $scope
        );

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab, Design Your Own Experiment: concepts in the scope and the saved design (GET). */
    public function designCurrent(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }

        return response()->json(['status' => 1, 'student_id' => $ctx['student_id']]
            + app(\App\Services\PAL\ApplicationLab\ExperimentDesignService::class)->current($ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'], $scope));
    }

    /** Application Lab, Design Your Own Experiment: save (POST, body: creation_json, fresh=1 to start another). */
    public function designSave(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $result = app(\App\Services\PAL\ApplicationLab\ExperimentDesignService::class)->save(
            $ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('creation_json', '{}'), true), $scope, $request->boolean('fresh')
        );

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab, Design Your Own Experiment: submit once and mark (POST, body: creation_json). */
    public function designSubmit(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $result = app(\App\Services\PAL\ApplicationLab\ExperimentDesignService::class)->submit(
            $ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('creation_json', '{}'), true), $scope
        );

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab, AI-generated activity: the current challenge for the chosen scope (GET). */
    public function explanationLabCurrent(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }

        return response()->json(['status' => 1, 'student_id' => $ctx['student_id']]
            + app(\App\Services\PAL\ExplanationLab\ExplanationLabService::class)->current($ctx['student_id'], (int) $chapterId, $scope['key']));
    }

    /** Application Lab, AI-generated activity: generate for the chosen scope (POST; fresh=1 asks for a new one). */
    public function explanationLabGenerate(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $result = app(\App\Services\PAL\ExplanationLab\ExplanationLabService::class)->generate(
            $ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'], $scope, $request->boolean('fresh')
        );

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab, AI-generated activity: save the workspace and reflection (POST, body: workspace_json). */
    public function explanationLabSave(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $result = app(\App\Services\PAL\ExplanationLab\ExplanationLabService::class)->save(
            $ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('workspace_json', '{}'), true), $scope['key']
        );

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab, AI-generated activity: submit once and mark (POST, body: workspace_json). */
    public function explanationLabSubmit(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $scope = $this->applicationLabScopeFor($request, $ctx, (int) $chapterId);
        if ($scope instanceof \Illuminate\Http\JsonResponse) {
            return $scope;
        }
        $result = app(\App\Services\PAL\ExplanationLab\ExplanationLabService::class)->submit(
            $ctx['student_id'], (int) $chapterId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('workspace_json', '{}'), true), $scope['key']
        );

        return response()->json(['status' => 1] + $result);
    }

    /** 3D Virtual Lab (Application Lab): the learner's saved lab for the chapter (GET). */
    public function virtualLabCurrent(Request $request, $chapterId, $labId)
    {
        $ctx = $this->resolveAuthorizedContext($request);

        return response()->json(['status' => 1, 'student_id' => $ctx['student_id']]
            + app(\App\Services\PAL\ApplicationLab\VirtualLabService::class)->current($ctx['student_id'], (int) $chapterId, (string) $labId));
    }

    /** 3D Virtual Lab: save progress (POST, body: progress_json). */
    public function virtualLabSave(Request $request, $chapterId, $labId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $result = app(\App\Services\PAL\ApplicationLab\VirtualLabService::class)->save(
            $ctx['student_id'], (int) $chapterId, (string) $labId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('progress_json', '{}'), true)
        );

        return response()->json(['status' => 1] + $result);
    }

    /** 3D Virtual Lab: submit once and mark (POST, body: progress_json). */
    public function virtualLabSubmit(Request $request, $chapterId, $labId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $result = app(\App\Services\PAL\ApplicationLab\VirtualLabService::class)->submit(
            $ctx['student_id'], (int) $chapterId, (string) $labId, $ctx['sub_institute_id'],
            (array) json_decode((string) $request->input('progress_json', '{}'), true)
        );

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab: the learner's latest activity for the chapter (GET). */
    public function applicationLabCurrent(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $service = app(\App\Services\PAL\ApplicationLab\ApplicationLabService::class);

        return response()->json(['status' => 1, 'student_id' => $ctx['student_id']] + $service->current($ctx['student_id'], (int) $chapterId));
    }

    /** Application Lab: save the working copy (POST, body: activity_id, response_json). */
    public function applicationLabSave(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $result = app(\App\Services\PAL\ApplicationLab\ApplicationLabService::class)->saveProgress(
            $ctx['student_id'], (int) $chapterId, (int) $request->input('activity_id'),
            (array) json_decode((string) $request->input('response_json', '{}'), true)
        );

        return response()->json(['status' => 1] + $result);
    }

    /** Application Lab: submit once and evaluate (POST, body: activity_id, response_json). */
    public function applicationLabSubmit(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $result = app(\App\Services\PAL\ApplicationLab\ApplicationLabService::class)->submit(
            $ctx['student_id'], (int) $chapterId, (int) $request->input('activity_id'),
            (array) json_decode((string) $request->input('response_json', '{}'), true),
            $ctx['sub_institute_id']
        );

        return response()->json(['status' => 1] + $result);
    }

    /**
     * Stage 11 - what is due back for recall, and what is coming.
     *
     * Reports learner_node_state.next_review_at; it never schedules. The
     * retention ladder is EsoPolicyService's, and stays there.
     */
    public function recallQueue(Request $request)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $chapterId = $request->input('chapter_id');

        $queue = app(\App\Services\PAL\Plan\MasteryOverviewService::class)
            ->recallQueue(
                $ctx['student_id'],
                $ctx['sub_institute_id'],
                $chapterId !== null && $chapterId !== '' ? (int) $chapterId : null
            );

        return response()->json([
            'status' => 1,
            'message' => 'Success',
            'recall' => $queue,
            'student_id' => $ctx['student_id'],
        ]);
    }

    /**
     * The read-only learning plan for a chapter (stage 5).
     *
     * GET only, and there is no companion write route: the plan is derived
     * from stored evidence on every read and owns no table, so there is
     * nothing for a learner to edit. See LearningPlanService.
     */
    public function learningPlan(Request $request, $chapterId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];
        $subInstituteId = $ctx['sub_institute_id'];

        $plan = app(\App\Services\PAL\Plan\LearningPlanService::class)
            ->forChapter($studentId, (int) $chapterId, $subInstituteId);

        return response()->json([
            'status' => 1,
            'message' => 'Success',
            'plan' => $plan,
            'editable' => false,
            'student_id' => $studentId,
        ]);
    }

    /**
     * Concept Diagnostic Result - where the learner stands on one concept
     * after adaptive practice, and whether they may progress.
     *
     * A pure read, derived from stored answers every time it is called, so it
     * cannot drift from the evidence. See AdaptiveLearningService::conceptResult().
     */
    public function adaptiveConceptResult(Request $request, $conceptId)
    {
        $ctx = $this->resolveAuthorizedContext($request);
        $studentId = $ctx['student_id'];
        $subInstituteId = $ctx['sub_institute_id'];

        // Closing out a practice set does two things the read alone cannot:
        // it publishes the answers to the shared mastery ledger (practice
        // previously never reached BKT at all) and decides the single next
        // step. Both are idempotent, so refreshing this screen is safe.
        $outcome = app(\App\Services\PAL\Adaptive\PracticeOutcomeService::class)
            ->complete($studentId, (int) $conceptId, $subInstituteId);

        $result = $outcome['result'];

        if (($result['reason'] ?? null) === 'unknown_concept') {
            return response()->json([
                'status' => 0,
                'message' => 'Unknown concept.',
                'reason' => 'unknown_concept',
            ], 404);
        }

        return response()->json([
            'status' => 1,
            'message' => 'Success',
            'result' => $result,
            // What the learner should do next, and why. One action, decided
            // server-side - see PracticeOutcomeService::decide().
            'next' => $outcome['next'],
            'misconception' => $outcome['misconception']['misconception'] ?? null,
            'evidence_published' => $outcome['published'],
            'student_id' => $studentId,
        ]);
    }

    public function palreport(Request $request){
        $type = $request->type;
        $ctx = $this->resolveAuthorizedContext($request);
        $sub_institute_id = $ctx['sub_institute_id'];
        $syear = $ctx['syear'];

            $data = DB::table('question_paper as q')
            // ->join('lms_online_exam_student as l', 'l.question_paper_id', '=', 'q.id')
            ->join('lms_online_exam as l', 'l.question_paper_id', '=', 'q.id')
            ->join('tblstudent as t', 't.id', '=', 'l.student_id')
            ->join('tblstudent_enrollment as te', function ($join) {
                $join->on('te.student_id', '=', 't.id')
                     ->on('te.syear', '=', 'q.syear');
            })
            ->join('standard as s', 's.id', '=', 'te.standard_id')
            ->join('division as d', 'd.id', '=', 'te.section_id')
            ->where('q.sub_institute_id', $sub_institute_id)
            ->where('q.syear', $syear)
            ->where('q.exam_type', 'PAL')
            ->select(
                't.first_name',
                't.middle_name',
                't.last_name',
                's.name as standard',
                'd.name as division',
                DB::raw("DATE_FORMAT(l.start_time, '%d-%m-%Y %h:%i:%s') as start_time"),
                DB::raw("CONCAT(l.obtain_marks,'/',(l.total_right+l.total_wrong)) as grade")
            )
            ->orderBy('l.start_time', 'desc')
            ->get()->toArray();
            // echo "<pre>";print_r($res);exit;
        //}

        if (empty($data)) {
            $res['status'] = 0;
            $res['message'] = "No Data Found";
        } else {
            $res['data'] = $data;
            $res['status'] = 1;
            $res['message'] = "Success";
        }
        return is_mobile($type, "lms/pal/palreport", $res, "view");
    }
}

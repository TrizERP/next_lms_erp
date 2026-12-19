<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\lms\questionpaperController;
use App\Models\lms\answermasterModel;
use App\Models\lms\lmsmappingtypeModel;
use App\Models\lms\lmsQuestionMappingModel;
use App\Models\lms\lmsQuestionMasterModel;
use App\Models\lms\questionpaperModel;
use App\Models\school_setup\sub_std_mapModel;
use App\Models\school_setup\subjectModel;
use App\Models\student\tblstudentEnrollmentModel;
use App\Services\QuestionPapers\PaperChapterResolver;
use App\Support\LearnerContentScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ApiQuestionPaperController extends Controller
{
    private function applyIndexFilters($query, Request $request)
    {
        $filters = [
            'grade_id' => $request->input('grade_id', $request->input('grade')),
            'standard_id' => $request->input('standard_id', $request->input('standard')),
            'subject_id' => $request->input('subject_id', $request->input('subject')),
            'exam_type' => $request->input('exam_type'),
        ];

        foreach ($filters as $column => $value) {
            if (is_array($value)) {
                $value = array_values(array_filter($value, function ($item) {
                    return $item !== null && $item !== '';
                }));

                if (!empty($value)) {
                    $query->whereIn("question_paper.$column", $value);
                }

                continue;
            }

            if ($value !== null && $value !== '') {
                $query->where("question_paper.$column", $value);
            }
        }

        // A paper has no chapter column of its own; its chapters are those of the questions it lists in question_ids.
        // This only narrows a result set the caller's own scope (tenant, year, teacher timetable) already produced.
        $chapterIds = array_values(array_filter(
            array_map('intval', (array) $request->input('chapter_id', [])),
            fn ($id) => $id > 0
        ));

        if (!empty($chapterIds)) {
            $query->whereExists(function ($sub) use ($chapterIds) {
                $sub->select(DB::raw(1))
                    ->from('lms_question_master as lqm')
                    ->whereRaw("FIND_IN_SET(lqm.id, REPLACE(question_paper.question_ids, ' ', '')) > 0")
                    ->whereIn('lqm.chapter_id', $chapterIds);
            });
        }

        return $query;
    }

    public function index(Request $request): JsonResponse
    {
        $sub_institute_id = $request->input('sub_institute_id');
        $syear = $request->input('syear');
        $user_profile_name = $request->input('user_profile_name');
        $user_id = $request->input('user_id');
        $exam_type = strtolower((string) $request->input('exam_type', ''));

        // Who is asking comes from the verified token, not from the profile name / user id in the request: a student
        // could otherwise name another student's id, and a teacher a colleague's.
        $identity = LearnerContentScope::identity($request);
        if ($identity !== null) {
            $user_id = $identity['user_id'];
            if ($identity['is_student']) {
                $user_profile_name = 'Student';
            }
        }

        if (!$sub_institute_id || !$syear) {
            return response()->json([
                'status_code' => 0,
                'message' => 'Missing required parameters: sub_institute_id and syear are required'
            ], 422);
        }

        $getIsLms = DB::table('school_setup')
            ->where('Id', $sub_institute_id)
            ->value('is_Lms');

        $sub_institute_id_by_lms = ($getIsLms == 'Y') ?
            "(question_paper.sub_institute_id = 1 or question_paper.sub_institute_id = $sub_institute_id)" :
            "question_paper.sub_institute_id = $sub_institute_id";

        if (strtoupper($user_profile_name) == "STUDENT") {
            $student_id = $user_id;
            $stu_data = tblstudentEnrollmentModel::select('standard_id')->where([
                'student_id' => $student_id,
                'syear' => $syear,
            ])->first();

            if (!$stu_data) {
                return response()->json([
                    'status_code' => 1,
                    'message' => 'SUCCESS',
                    'data' => []
                ], 200);
            }

            $student_standard_id = $stu_data->standard_id;

            $questionpaper_data = questionpaperModel::select(
                'question_paper.*',
                'standard.name as standard_name',
                'academic_section.title as grade_name',
                'ssm.display_name as subject_name',
                DB::raw('count(lms_online_exam.id) as total_attempt'),
                DB::raw('date_format(open_date, "%Y-%m-%d") as open_date'),
                DB::raw('date_format(close_date, "%Y-%m-%d") as close_date'),
                DB::raw('if(now() between open_date and close_date, "yes", "no") as active_exam')
            )
            ->join('standard', 'standard.id', '=', 'question_paper.standard_id')
            ->join('tblstudent_enrollment as se', function ($join) use ($student_id, $syear, $sub_institute_id) {
                $join->where('se.student_id', $student_id)
                    ->where('se.syear', $syear)
                    ->where('se.sub_institute_id', $sub_institute_id);
            })
            ->join('academic_section', 'academic_section.id', '=', 'question_paper.grade_id')
            ->join('sub_std_map as ssm', function ($join) use ($sub_institute_id) {
                $join->on('ssm.subject_id', '=', 'question_paper.subject_id')
                    ->on('ssm.standard_id', '=', 'se.standard_id')
                    ->where('ssm.sub_institute_id', $sub_institute_id);
            })
            ->leftJoin('lms_online_exam', function ($join) use ($student_id) {
                $join->on('lms_online_exam.question_paper_id', '=', 'question_paper.id')
                    ->where('lms_online_exam.student_id', $student_id);
            })
            ->whereRaw($sub_institute_id_by_lms)
            ->where('question_paper.syear', $syear)
            ->where('standard.id', $student_standard_id)
            ->when($exam_type !== '', function ($query) use ($exam_type) {
                $query->where('question_paper.exam_type', $exam_type);
            }, function ($query) {
                $query->where('question_paper.exam_type', 'online');
            })
            ->where(function ($query) use ($sub_institute_id, $syear, $student_id) {
                $query->where('ssm.elective_subject', '!=', 'Yes')
                    ->orWhereIn('ssm.subject_id', function ($inQuery) use ($sub_institute_id, $syear, $student_id) {
                        $inQuery->select('sos.subject_id')
                            ->from('student_optional_subject as sos')
                            ->where('sos.sub_institute_id', $sub_institute_id)
                            ->where('sos.syear', $syear)
                            ->where('sos.student_id', $student_id);
                    });
            })
            ->tap(function ($query) use ($request) {
                $this->applyIndexFilters($query, $request);
            })
            ->groupBy('question_paper.id')
            ->get();
        } elseif (in_array(strtolower(trim((string) $user_profile_name)), ['teacher', 'lms teacher'], true)) {
            $questionpaper_data = questionpaperModel::select('question_paper.*',
                'standard.name as standard_name',
                'academic_section.title as grade_name',
                'subject.subject_name',
                DB::raw('date_format(open_date,"%Y-%m-%d") as open_date,
                date_format(close_date,"%Y-%m-%d") as close_date,
                if(now() between open_date and close_date,"yes","no") as active_exam'))
            ->join('standard', function($join) {
                $join->on('standard.id', '=', 'question_paper.standard_id');
            })
            ->whereRaw($sub_institute_id_by_lms)
            ->join('academic_section', 'academic_section.id', '=', 'question_paper.grade_id')
            ->leftJoin('subject', 'subject.id', '=', 'question_paper.subject_id')
            ->where('question_paper.syear', $syear)
            // Every paper of a standard + subject the teacher is timetabled for, whoever created it, plus the teacher's own
            // papers. This used to be created_by alone, so a colleague's exam on the same subject never showed up.
            ->where(function ($mine) use ($user_id, $syear, $sub_institute_id) {
                $mine->where('question_paper.created_by', $user_id)
                    ->orWhereExists(function ($teaches) use ($user_id, $syear, $sub_institute_id) {
                        $teaches->select(DB::raw(1))
                            ->from('timetable as tt')
                            ->whereColumn('tt.standard_id', 'question_paper.standard_id')
                            ->whereColumn('tt.subject_id', 'question_paper.subject_id')
                            ->where('tt.teacher_id', $user_id)
                            ->where('tt.syear', $syear)
                            ->where('tt.sub_institute_id', $sub_institute_id);
                    })
                    // Some schools assign subject teachers on tbluser.subject_ids
                    // without a timetable row. Include those subjects as well so
                    // both online and offline papers are available for evaluation.
                    ->orWhereExists(function ($assigned) use ($user_id, $sub_institute_id) {
                        $assigned->select(DB::raw(1))
                            ->from('tbluser as teacher_user')
                            ->where('teacher_user.id', $user_id)
                            ->where('teacher_user.sub_institute_id', $sub_institute_id)
                            ->whereRaw("FIND_IN_SET(CAST(question_paper.subject_id AS CHAR), REPLACE(COALESCE(teacher_user.subject_ids, ''), ' ', '')) > 0")
                            ->whereExists(function ($mapping) use ($sub_institute_id) {
                                $mapping->select(DB::raw(1))
                                    ->from('sub_std_map as teacher_subject_map')
                                    ->whereColumn('teacher_subject_map.standard_id', 'question_paper.standard_id')
                                    ->whereColumn('teacher_subject_map.subject_id', 'question_paper.subject_id')
                                    ->where('teacher_subject_map.sub_institute_id', $sub_institute_id);
                            });
                    });
            })
            ->tap(function ($query) use ($request) {
                $this->applyIndexFilters($query, $request);
            })
            ->orderBy('question_paper.id', 'desc')
            ->get();
        } else {
            $questionpaper_data = questionpaperModel::select('question_paper.*',
                'standard.name as standard_name',
                'academic_section.title as grade_name',
                'subject.subject_name',
                DB::raw('date_format(open_date,"%Y-%m-%d") as open_date,
                date_format(close_date,"%Y-%m-%d") as close_date,
                if(now() between open_date and close_date,"yes","no") as active_exam'))
            ->join('standard', function($join) {
                $join->on('standard.id', '=', 'question_paper.standard_id');
            })
            ->whereRaw($sub_institute_id_by_lms)
            ->join('academic_section', 'academic_section.id', '=', 'question_paper.grade_id')
            ->leftJoin('subject', 'subject.id', '=', 'question_paper.subject_id')
            ->where('question_paper.syear', $syear)
            ->tap(function ($query) use ($request) {
                $this->applyIndexFilters($query, $request);
            })
            ->orderBy('question_paper.id', 'desc')
            ->get();
        }

        return response()->json([
            'status_code' => 1,
            'message' => 'SUCCESS',
            'data' => $questionpaper_data
        ], 200);
    }

    public function store(Request $request): JsonResponse
    {
        $sub_institute_id = $request->input('sub_institute_id');
        $syear = $request->input('syear');
        $user_id = $request->input('user_id');

        $open_date = $request->input('open_date') ? date('Y-m-d H:i:s', strtotime($request->input('open_date'))) : null;
        $close_date = $request->input('close_date') ? date('Y-m-d 23:59:59', strtotime($request->input('close_date'))) : null;

        $question_ids = $request->input('question_ids') ? implode(",", $request->input('question_ids')) : '';

        $questionpaper = [
            'grade_id' => $request->input('grade'),
            'standard_id' => $request->input('standard'),
            'subject_id' => $request->input('subject'),
            'paper_name' => $request->input('paper_name'),
            'paper_desc' => $request->input('paper_desc'),
            'open_date' => $open_date,
            'close_date' => $close_date,
            'timelimit_enable' => $request->input('timelimit_enable') ?? '',
            'time_allowed' => $request->input('time_allowed'),
            'total_ques' => $request->input('total_ques'),
            'total_marks' => $request->input('total_marks'),
            'question_ids' => $question_ids,
            'shuffle_question' => $request->input('shuffle_question') ?? '',
            'attempt_allowed' => $request->input('attempt_allowed'),
            'show_feedback' => $request->input('show_feedback') ?? '',
            'show_hide' => $request->input('show_hide') ?? '',
            'result_show_ans' => $request->input('result_show_ans') ?? '',
            'created_by' => $user_id,
            'sub_institute_id' => $sub_institute_id,
            'syear' => $syear,
            'exam_type' => $request->input('exam_type'),
        ];

        // Homework and assignment papers must carry a valid chapter; nothing is saved otherwise.
        $chapter = PaperChapterResolver::resolve(
            $questionpaper['exam_type'], $request->input('chapter_id'), $request->input('question_ids'),
            $questionpaper['standard_id'], $questionpaper['subject_id'], $sub_institute_id
        );
        if (! $chapter['ok']) {
            return response()->json(['status_code' => 0, 'message' => $chapter['message'], 'code' => $chapter['code']], 422);
        }
        if ($chapter['chapter_id'] && PaperChapterResolver::columnExists()) {
            $questionpaper['chapter_id'] = $chapter['chapter_id'];
        }

        $questionpaper_id = questionpaperModel::insertGetId($questionpaper);

        // Render and store the paper's PDF, exactly as the legacy web create
        // flow does. This is the step that brings the stored original into
        // existence: a paper is authored from its question rows, rendered once
        // here, and from then on that file *is* the paper -- what a teacher
        // previews, what a student opens, and what `lms_assignment.exam_pdf`
        // points at. Without it the row is created with a well-formed PDF name
        // and no file behind it, so every screen that offers the paper hands out
        // a dead link; that is why papers created through this API since the
        // Next frontend took over have none.
        //
        // Wrapped, and only logged, for the same reason the web flow wraps it:
        // a paper the teacher has just authored must not be lost because the
        // renderer failed. `lms:backfill-question-pdfs` can fill a gap later.
        try {
            (new questionpaperController())->generatePDF([
                'sub_institute_id' => $sub_institute_id,
                'syear' => $syear,
            ], $questionpaper_id);
        } catch (\Throwable $e) {
            Log::error("ApiQuestionPaperController::store PDF generation failed for paper {$questionpaper_id}: {$e->getMessage()}");
        }

        return response()->json([
            'status_code' => 1,
            'message' => 'Question-Paper Added Successfully',
            'id' => $questionpaper_id
        ], 200);
    }

    public function show(Request $request, $id): JsonResponse
    {
        $sub_institute_id = $request->input('sub_institute_id');

        $questionpaper = questionpaperModel::find($id);

        if (!$questionpaper) {
            return response()->json([
                'status_code' => 0,
                'message' => 'Question paper not found'
            ], 404);
        }

        $question_ids = explode(",", $questionpaper->question_ids);
        $question_arr = lmsQuestionMasterModel::whereIn("id", $question_ids)->get()->toArray();

        $answer = [];
        foreach ($question_arr as $key => $val) {
            $answer_arr = answermasterModel::where("question_id", $val['id'])->get()->toArray();
            if (count($answer_arr) > 0) {
                foreach ($answer_arr as $anskey => $ansval) {
                    $answer[$val['id']][] = $ansval;
                }
            }
        }

        return response()->json([
            'status_code' => 1,
            'message' => 'SUCCESS',
            'data' => array_merge($questionpaper->toArray(), [
                'question_arr' => $question_arr,
                'answer_arr' => $answer
            ])
        ], 200);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $sub_institute_id = $request->input('sub_institute_id');
        $syear = $request->input('syear');
        $user_id = $request->input('user_id');
        $question_ids = $request->input('questions') ? implode(",", $request->input('questions')) : '';

        $questionpaper = [
            'grade_id' => $request->input('grade'),
            'standard_id' => $request->input('standard'),
            'subject_id' => $request->input('subject'),
            'paper_name' => $request->input('paper_name'),
            'paper_desc' => $request->input('paper_desc'),
            'timelimit_enable' => $request->input('timelimit_enable') ?? '',
            'time_allowed' => $request->input('time_allowed'),
            'total_ques' => $request->input('total_ques'),
            'total_marks' => $request->input('total_marks'),
            'question_ids' => $question_ids,
            'shuffle_question' => $request->input('shuffle_question') ?? '',
            'attempt_allowed' => $request->input('attempt_allowed'),
            'show_feedback' => $request->input('show_feedback') ?? '',
            'show_hide' => $request->input('show_hide') ?? '',
            'result_show_ans' => $request->input('result_show_ans') ?? '',
            'created_by' => $user_id,
            'sub_institute_id' => $sub_institute_id,
            'syear' => $syear,
            'exam_type' => $request->input('exam_type'),
        ];

        // Keep the chapter mapping in step with the questions on every edit. An edit that switches a paper to a
        // non-homework/assignment type leaves any stored chapter alone.
        $chapter = PaperChapterResolver::resolve(
            $questionpaper['exam_type'], $request->input('chapter_id'), $request->input('questions'),
            $questionpaper['standard_id'], $questionpaper['subject_id'], $sub_institute_id
        );
        if (! $chapter['ok']) {
            return response()->json(['status_code' => 0, 'message' => $chapter['message'], 'code' => $chapter['code']], 422);
        }
        if ($chapter['chapter_id'] && PaperChapterResolver::columnExists()) {
            $questionpaper['chapter_id'] = $chapter['chapter_id'];
        }

        $open_date = $request->input('open_date');
        if ($open_date) {
            $questionpaper['open_date'] = date('Y-m-d H:i:s', strtotime($open_date));
        }

        $close_date = $request->input('close_date');
        if ($close_date) {
            $questionpaper['close_date'] = date('Y-m-d 23:59:59', strtotime($close_date));
        }

        $updated = questionpaperModel::where("id", $id)->update($questionpaper);

        if ($updated) {
            try {
                (new questionpaperController())->generatePDF([
                    'sub_institute_id' => $sub_institute_id,
                    'syear' => $syear,
                ], $id);
            } catch (\Throwable $e) {
                Log::error("ApiQuestionPaperController::update PDF generation failed for paper {$id}: {$e->getMessage()}");
            }

            return response()->json([
                'status_code' => 1,
                'message' => 'Question-Paper Updated Successfully'
            ], 200);
        }

        return response()->json([
            'status_code' => 0,
            'message' => 'Question-Paper Update Failed'
        ], 200);
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $deleted = questionpaperModel::where(["id" => $id])->delete();

        if ($deleted) {
            return response()->json([
                'status_code' => 1,
                'message' => 'Question-Paper Deleted Successfully'
            ], 200);
        }

        return response()->json([
            'status_code' => 0,
            'message' => 'Question-Paper Failed Delete'
        ], 200);
    }

    public function search(Request $request): JsonResponse
    {
        $sub_institute_id = $request->input('sub_institute_id');
        $user_id = $request->input('user_id');
        $user_profile_name = $request->input('user_profile_name');

        $grade = $request->input('grade');
        $subject = $request->input('subject');
        $standard = $request->input('standard');
        $search_chapter = $request->input('search_chapter', []);
        $search_topic = $request->input('search_topic', []);
        $search_mapping_type = $request->input('search_mapping_type', []);
        $search_mapping_value = $request->input('search_mapping_value', []);

        if (!$subject || !$standard) {
            return response()->json([
                'status_code' => 0,
                'message' => 'Missing required parameters: standard and subject are required'
            ], 422);
        }

        $sub_institute_id_for_query = $sub_institute_id ?? 0;

        $getIsLms = $sub_institute_id ? DB::table('school_setup')
            ->where('Id', $sub_institute_id)
            ->value('is_Lms') : null;

        $sub_institute_id_by_lms = ($getIsLms == 'Y') ?
            "(qm.sub_institute_id = 1 or qm.sub_institute_id = $sub_institute_id_for_query)" :
            "qm.sub_institute_id = $sub_institute_id_for_query";

        $extra = "";
        if (!empty($search_chapter)) {
            $search_chapter = is_array($search_chapter) ? array_filter($search_chapter) : [$search_chapter];
            if (!empty($search_chapter)) {
                $extra .= " AND qm.chapter_id IN (" . implode(",", $search_chapter) . ")";
            }
        }

        if (!empty($search_topic)) {
            $search_topic = is_array($search_topic) ? array_filter($search_topic) : [$search_topic];
            if (!empty($search_topic)) {
                $extra .= " AND qm.topic_id IN (" . implode(",", $search_topic) . ")";
            }
        }

        $sql = "SELECT qm.id,question_title,points,t.question_type,
            ifnull(GROUP_CONCAT(DISTINCT(am.answer)),'-') AS correct_answer,c.chapter_name,c.sort_order,
            tm.name as topic_name,GROUP_CONCAT(lqm.mapping_type_id) as mapping_type,GROUP_CONCAT(lqm.mapping_value_id) as mapping_value
            FROM lms_question_master qm
            INNER JOIN question_type_master t ON t.id = qm.question_type_id
            INNER JOIN chapter_master c ON c.id = qm.chapter_id
            LEFT JOIN topic_master tm ON tm.id = qm.topic_id
            LEFT JOIN lms_question_mapping lqm ON lqm.questionmaster_id = qm.id
            LEFT JOIN answer_master am ON am.question_id = qm.id AND correct_answer=1
            WHERE qm.standard_id = ? AND qm.subject_id = ? AND qm.status = 1
            AND $sub_institute_id_by_lms $extra
            GROUP BY qm.id
            ORDER BY c.chapter_name";

        $questionData = DB::select($sql, [$standard, $subject]);
        $questionData = json_decode(json_encode($questionData), true);

        foreach ($questionData as $key => $val) {
            $lmsquestionmapping_arr = lmsQuestionMappingModel::select(
                    'lms_question_mapping.questionmaster_id',
                    't.name as type_name',
                    't.id as type_id',
                    't1.name as value_name',
                    't1.id as value_id'
                )
                ->join('lms_mapping_type as t', 't.id', 'lms_question_mapping.mapping_type_id')
                ->join('lms_mapping_type as t1', 't1.id', 'lms_question_mapping.mapping_value_id')
                ->where(["questionmaster_id" => $val['id']])
                ->get()
                ->toArray();

            if (count($lmsquestionmapping_arr) > 0) {
                $mapping_html = "";
                $i = 1;
                foreach ($lmsquestionmapping_arr as $lkey => $lval) {
                    $mapping_html .= $i++ . ") " . $lval['type_name'] . " - " . $lval['value_name'] . "<br><br>";
                }
                $questionData[$key]['LMS_MAPPING_DATA'] = $mapping_html;
            } else {
                $questionData[$key]['LMS_MAPPING_DATA'] = "";
            }
        }

        $stdData = [];
        if ($user_profile_name == 'Teacher') {
            $wherecondition = [
                't.sub_institute_id' => $sub_institute_id,
                't.teacher_id' => $user_id,
                't.subject_id' => $subject
            ];
            if ($standard != "") {
                $wherecondition['t.standard_id'] = $standard;
            }

            $stdData = subjectModel::from("timetable as t")
                ->select('sst.display_name', 'sst.subject_id')
                ->join('subject as s', 's.id', '=', 't.subject_id')
                ->join("sub_std_map as sst", function ($join) {
                    $join->on("sst.subject_id", "=", "s.id")
                        ->on("sst.standard_id", "=", "t.standard_id");
                })
                ->where($wherecondition)
                ->groupBy('sst.id')
                ->orderBy('sst.display_name')
                ->get()
                ->toArray();
        } else {
            $subInstWhere = $sub_institute_id ? "(sub_institute_id = $sub_institute_id OR sub_institute_id = 1)" : "1 = 1";
            $stdData = DB::select("SELECT * FROM sub_std_map WHERE standard_id = ? AND subject_id = ? AND $subInstWhere ORDER BY display_name", [$standard, $subject]);
            $stdData = json_decode(json_encode($stdData), true);
        }

        $chapters = DB::table('chapter_master')
            ->where([
                'subject_id' => $subject,
                'standard_id' => $standard,
            ])
            ->when($sub_institute_id, function ($query) use ($sub_institute_id) {
                return $query->where("sub_institute_id", $sub_institute_id);
            })
            ->get()
            ->toArray();

        $chapter_ids = is_array($search_chapter) ? $search_chapter : [];

        $topics = [];
        if (!empty($chapter_ids)) {
            $topics = DB::table('topic_master')
                ->whereIn("chapter_id", $chapter_ids)
                ->when($sub_institute_id, function ($query) use ($sub_institute_id) {
                    return $query->where(['sub_institute_id' => $sub_institute_id]);
                })
                ->get()
                ->toArray();
        }

        $lms_mapping = lmsmappingtypeModel::select('*')
            ->where(['globally' => '1', 'parent_id' => '0'])
            ->get()
            ->toArray();

        $mapping_values = [];
        if (!empty($search_mapping_type)) {
            $mapping_values = DB::table('lms_mapping_type')
                ->select(['id', 'name'])
                ->whereIn("parent_id", $search_mapping_type)
                ->where(['status' => '1'])
                ->get()
                ->toArray();
        }

        return response()->json([
            'status_code' => 1,
            'message' => 'Success',
            'grade_id' => $grade,
            'standard_id' => $standard,
            'subject_id' => $subject,
            'chapter_id' => $chapter_ids,
            'topic_id' => $search_topic,
            'map_type' => $search_mapping_type,
            'map_value' => $search_mapping_value,
            'subjects' => array_map(function($item) { return (array)$item; }, $stdData),
            'questionData' => $questionData,
            'chapters' => array_map(function($item) { return (array)$item; }, $chapters),
            'lms_mapping_type' => $lms_mapping
        ], 200);
    }

    public function getMappingTypes(Request $request): JsonResponse
    {
        $parent_id = $request->input('parent_id');

        $mapping_types = lmsmappingtypeModel::select('*')
            ->where(['parent_id' => $parent_id, 'status' => '1'])
            ->orWhere(function($query) use ($parent_id) {
                $query->where('parent_id', $parent_id)->where('globally', '1');
            })
            ->get()
            ->toArray();

        return response()->json([
            'status_code' => 1,
            'data' => $mapping_types
        ], 200);
    }

    /**
     * The roots a stored paper can legitimately live under.
     *
     * Two writers put files in "QuestionPaper", and they name the same
     * directory only on a host where `php artisan storage:link` has been run.
     * `questionpaperController::generatePDF` (and `lms:backfill-question-pdfs`)
     * write through `public_path('storage/...')`;
     * `LmsAssignmentApiController::uploadHomework` writes through
     * `storeAs('public/QuestionPaper', ...)`, i.e. `storage/app/public/...`. On
     * a developer machine the symlink exists, so both names resolve to one
     * directory and every paper is found. On a server deployed without it they
     * are two directories, and a reader that knows only one of them reports a
     * present file as missing -- which is exactly why this endpoint answered
     * "No PDF is stored for this question paper." in production while the same
     * paper opened locally.
     *
     * Reading from both roots is safe in a way that writing to both would not
     * be: what is served is still the stored original, byte for byte.
     */
    private static function paperRoots(): array
    {
        $roots = [
            public_path('storage/QuestionPaper'),
            storage_path('app/public/QuestionPaper'),
        ];

        // Where the symlink does exist the two paths are the same directory;
        // keep one entry rather than stat it twice.
        $unique = [];
        foreach ($roots as $root) {
            $key = is_dir($root) ? (realpath($root) ?: $root) : $root;
            $unique[$key] = $root;
        }

        return array_values($unique);
    }

    /**
     * Where `$filename` actually is, or null when no root holds it.
     *
     * The second pass is a case-insensitive scan. The name itself is built from
     * the row's own columns so its case is fixed, but the directory it landed
     * in was created by whichever writer got there first, and Linux -- unlike
     * the Windows machines these papers are authored on -- distinguishes
     * `QuestionPaper` from `questionpaper`. A file found under a differently
     * cased name is still the stored original and is served as such.
     */
    private function locateStoredPaper(string $filename): ?string
    {
        $roots = self::paperRoots();

        foreach ($roots as $root) {
            $path = $root.DIRECTORY_SEPARATOR.$filename;
            if (is_file($path)) {
                return $path;
            }
        }

        $wanted = strtolower($filename);

        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }

            foreach ((scandir($root) ?: []) as $entry) {
                $path = $root.DIRECTORY_SEPARATOR.$entry;
                if (strtolower($entry) === $wanted && is_file($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * Render the paper's missing file, and say what stopped it if anything did.
     *
     * Returns null when the render was attempted without throwing; otherwise a
     * short reason for the caller to put in its 404. Both outcomes are logged,
     * because a render failing here is a server problem (an unwritable storage
     * directory, a paper whose question rows are gone) that a teacher staring
     * at a 404 cannot act on.
     *
     * A paper with no `question_ids` is not rendered at all: there is nothing
     * to put on the page, and an empty PDF served as the paper would be worse
     * than an honest 404 -- a teacher would assign a blank document to a class.
     */
    private function renderMissingPaper($paper): ?string
    {
        if (trim((string) $paper->question_ids) === '') {
            Log::warning("ApiQuestionPaperController::pdf paper {$paper->id} has no stored PDF and no question_ids to render one from.");

            return 'The paper has no questions, so there is nothing to render.';
        }

        try {
            (new questionpaperController())->generatePDF([
                'sub_institute_id' => $paper->sub_institute_id,
                'syear' => $paper->syear,
            ], $paper->id);
        } catch (\Throwable $e) {
            Log::error("ApiQuestionPaperController::pdf on-demand render failed for paper {$paper->id}: {$e->getMessage()}");

            return $e->getMessage();
        }

        Log::info("ApiQuestionPaperController::pdf rendered the missing PDF for paper {$paper->id} on demand.");

        return null;
    }

    /**
     * The stored PDF of one question paper, served byte for byte.
     *
     * When the file exists this is a file server and nothing else. The bytes on
     * disk are what the caller receives -- no conversion, no compression, no
     * substitution -- so whatever images, tables, signatures or handwriting the
     * stored file carries arrive exactly as they were saved. A stored paper is
     * never re-rendered on top of.
     *
     * When the file does *not* exist it is rendered once, here, and kept. That
     * is not a substitute document, which an earlier version of this comment
     * warned against: `{id}_{sub_institute_id}_{syear}.pdf` has exactly one
     * writer in the whole codebase, `questionpaperController::generatePDF`, and
     * that renderer reads the same `question_ids` rows it would have read at
     * create time. Uploads never take this name -- `uploadHomework` names its
     * files itself -- so there is no hand-made original a render could
     * displace. Rendering now reproduces the missing original rather than
     * inventing a plausible one.
     *
     * It is needed because papers authored before the create flow started
     * rendering (and any whose render failed at the time) have a well-formed
     * file name and no file behind it. That is the whole difference between a
     * developer machine, where the paper was authored and its file is therefore
     * on disk, and the server, where the same row has never had one -- the
     * split that kept paper 7877 opening locally and 404ing in production.
     * `lms:backfill-question-pdfs` closes the same gap in bulk from a shell;
     * this closes it for whoever opens the paper first. Only that first request
     * pays for the render.
     *
     * It exists rather than a bare link to `/storage/QuestionPaper/<name>` for
     * two reasons, neither of which touches the bytes: `lms-assignment/exam-papers`
     * derives that name from the row's own columns whether or not a file was ever
     * saved, so the raw path answers a missing file with Laravel's styled HTML 404
     * page -- which, inside a viewer, reads as a corrupt PDF rather than an absent
     * one; and the explicit `application/pdf` + `inline` headers are what let a
     * browser's own viewer open it in place, with its zoom and download controls,
     * instead of prompting a download.
     */
    public function pdf(Request $request, $id)
    {
        $paper = questionpaperModel::find($id);

        if (!$paper) {
            return response()->json([
                'status_code' => 0,
                'message' => 'Question paper not found.',
            ], 404);
        }

        // The same name the assign flow records in `lms_assignment.exam_pdf`, so
        // the file a teacher previews here is the file a student later opens.
        $filename = "{$paper->id}_{$paper->sub_institute_id}_{$paper->syear}.pdf";
        $path = $this->locateStoredPaper($filename);
        $renderError = null;

        // Missing on this host or cached from an older render lacking Indic/Hindi font glyphs: render cleanly now.
        if ($path === null || \App\Services\Lms\QuestionPaperPdfRenderer::needsRegeneration($paper, $path)) {
            $renderError = $this->renderMissingPaper($paper);
            $path = $this->locateStoredPaper($filename);
        }

        if ($path === null) {
            return response()->json([
                'status_code' => 0,
                'message' => 'No PDF is stored for this question paper, and it could not be rendered.',
                'file' => 'QuestionPaper/'.$filename,
                // Which directories were looked in, and why the render produced
                // nothing, so a deployment problem is diagnosable from the
                // response instead of only from a shell on the server.
                'searched' => self::paperRoots(),
                'reason' => $renderError ?? 'The renderer reported success but wrote no file.',
            ], 404);
        }

        // Symfony's BinaryFileResponse streams the file untouched and honours
        // Range requests, which is what lets a viewer page through a large
        // paper instead of waiting for the whole of it.
        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }
}

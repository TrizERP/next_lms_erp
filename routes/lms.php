<?php


use App\Http\Controllers\front_desk\book_list\book_listController;
use App\Http\Controllers\lms\assignment\annotateAssignmentController;
use App\Http\Controllers\lms\assignment\assignmentController;
use App\Http\Controllers\lms\assignment\assignmentSubmissionController;
use App\Http\Controllers\lms\bulk_chapter_uploadController;
use App\Http\Controllers\lms\chapterController;
use App\Http\Controllers\lms\contentController;
use App\Http\Controllers\lms\counselling\counselling_questionmasterController;
use App\Http\Controllers\lms\counselling\counsellingExamController;
use App\Http\Controllers\lms\counselling\lmsCounsellingController;
use App\Http\Controllers\lms\counselling\MBTIController;
use App\Http\Controllers\lms\courseController;
use App\Http\Controllers\lms\flashcard\flashcardController;
use App\Http\Controllers\lms\gammaController;
use App\Http\Controllers\lms\leaderboard\lbMasterController;
use App\Http\Controllers\lms\lessonplan\lms_lessonplanController;
use App\Http\Controllers\lms\lms_apiController;
use App\Http\Controllers\lms\lms_contentCategoryController;
use App\Http\Controllers\lms\lmsActivityStreamController;
use App\Http\Controllers\lms\lmsCommunicationController;
use App\Http\Controllers\lms\lmsDoubtController;
use App\Http\Controllers\lms\lmsDoubtConversationController;
use App\Http\Controllers\lms\lmsexamController;
use App\Http\Controllers\lms\lmsLeaderboardController;
use App\Http\Controllers\lms\lmsmappingController;
use App\Http\Controllers\lms\lmsPortfolioController;
use App\Http\Controllers\lms\lmsSocialCollabrotiveController;
use App\Http\Controllers\lms\lmsVirtualClassroomController;
use App\Http\Controllers\lms\locategoryController;
use App\Http\Controllers\lms\loindicatorController;
use App\Http\Controllers\lms\lomasterController;
use App\Http\Controllers\lms\onlineExamController;
use App\Http\Controllers\lms\questionmasterController;
use App\Http\Controllers\lms\questionpaperController;
use App\Http\Controllers\lms\reports\examWiseProgressReportController;
use App\Http\Controllers\lms\reports\studentReportController;
use App\Http\Controllers\lms\subtopicController;
use App\Http\Controllers\lms\teacher_resource\lms_teacherResourceController;
use App\Http\Controllers\lms\topicController;
use App\Http\Controllers\lms\questionWiseReportController;
use App\Http\Controllers\bazar\bulkUploadSheetController;
use App\Http\Controllers\bazar\bulkUploadedReportController;
use App\Http\Controllers\lms\pal\palController;
use App\Http\Controllers\lms\pal\PalFlowAdminController;
use App\Http\Controllers\lms\pal\PalLabStudioController;
use App\Http\Controllers\lms\pal\PalContentController;
use App\Http\Controllers\lms\virtualclassroomController;
use App\Http\Controllers\school_setup\sub_std_mapController;
use App\Http\Controllers\lms\lmsDashboardController;
use App\Http\Controllers\lms\lmsCurriculumController;
use App\Http\Controllers\lms\lmsSyllabusController;
use App\Http\Controllers\lms\content_library\contentLibraryController;
use App\Http\Controllers\lms\curriculum\curriculumLessonplanController;
use App\Http\Controllers\lms\library\skillLibraryController;
use App\Http\Controllers\lms\library\H5PController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\lms\h5p\H5PIndexController;
use App\Http\Controllers\lms\h5p\H5PQuestionBankController;
use App\Http\Controllers\lms\h5p\H5PScenarioController;
use App\Http\Controllers\lms\h5p\H5PMCQController;
use App\Http\Controllers\lms\h5p\H5PInteractiveVideoController;
use App\Http\Controllers\lms\h5p\H5PBlanksController;
use App\Http\Controllers\lms\h5p\H5PDragTextController;
use App\Http\Controllers\lms\h5p\H5PMarkTheWordsController;
use App\Http\Controllers\lms\h5p\H5pFlashcardController;
use App\Http\Controllers\lms\h5p\H5PDragDropController;
use App\Http\Controllers\lms\h5p\H5PImageHotspotsController;
use App\Http\Controllers\lms\h5p\H5PMemoryGameController;
use App\Http\Controllers\lms\h5p\H5PCoursePresentationController;
use App\Http\Controllers\lms\h5p\H5PArithmeticQuizController;
use App\Http\Controllers\lms\h5p\H5PSingleChoiceSetController;
use App\Http\Controllers\lms\h5p\H5PTrueFalseController;
use App\Http\Controllers\lms\h5p\H5PBranchingScenarioController;
use App\Http\Controllers\lms\nextAPI\chapterMasterController;
use App\Http\Controllers\lms\nextAPI\lmsCurriculumController as newCurricuumController;

Route::group(['prefix' => 'lms', 'middleware' => ['session', 'menu', 'logRoute','check_permissions']], function () {
    Route::get('o-net-data-category',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'index'])->name('o-net-data-category.index');
    Route::get('o-net-data-list',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'ONetDataTable'])->name('o-net-data-table.show-list');
    Route::get('o-net-data-list-details',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'ONetDataTableListDetails'])->name('o-net-data-table.show-list-details');
    Route::get('o-net-data-category/show',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'showCategoryWiseData'])->name('o-net-data.show-category');
    Route::get('o-net-data-category/show-occupation-detail',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'showCategoryWiseOccupationData'])->name('o-net-data.show-occupation-detail');
    Route::get('o-net-data-category/show-occupation-detail-list',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'showCategoryWiseOccupationDataList'])->name('o-net-data.show-occupation-detail-list');
    Route::get('o-net-data-category/show-occupation-detail-list-summary',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'showCategoryWiseOccupationDataListSummary'])->name('o-net-data.show-occupation-detail-list-summary');

    Route::get('career_counselling',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'career_counselling'])->name('career_counselling');
    Route::get('career_counselling_education',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'career_counselling_education'])->name('career_counselling_education');
    Route::get('career_counselling_knowing-yourself',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'career_counselling_ky'])->name('career_counselling_knowing-yourself');
    Route::get('career_report',[\App\Http\Controllers\lms\ONetOnlineDataController::class,'career_report'])->name('career_report');

    Route::resource('chapter_master', chapterController::class);
    Route::resource('course_master', courseController::class);
    Route::resource('topic_master', topicController::class);
    Route::resource('subtopic_master', subtopicController::class);
    Route::get('chapter_search', [chapterController::class, 'chapter_search'])->name('chapter_search');
    Route::resource('content_master', contentController::class);
    Route::get('create_content_master', [contentController::class, 'createChapter'])->name('create_content_master');
    Route::post('store_content_master', [contentController::class, 'storeChapter'])->name('store_content_master');
    Route::post('gamma_content_master', [contentController::class, 'storeGammaContent'])->name('gamma_content_master');

    Route::resource('virtual_classroom_master', virtualclassroomController::class);

    Route::get('ajax_SubjectwiseChapter', [contentController::class, 'ajax_SubjectwiseChapter'])->name('ajax_SubjectwiseChapter');
    Route::get('ajax_ChapterwiseTopic', [contentController::class, 'ajax_ChapterwiseTopic'])->name('ajax_ChapterwiseTopic');

    Route::get('ajax_ChapterwiseLOmaster', [lomasterController::class, 'ajax_ChapterwiseLOmaster'])->name('ajax_ChapterwiseLOmaster');

    Route::resource('lmsdashboard', lmsDashboardController::class);
    Route::get('lmsdashboard_teacher', [lmsDashboardController::class,'teacherIndex'])->name('teacherIndex');
    
    Route::resource('lo_master', lomasterController::class);

    Route::resource('lo_indicator', loindicatorController::class);

    Route::resource('lo_category', locategoryController::class);

    Route::resource('skill_library',skillLibraryController::class);
    
    Route::get('skill_library/{id}/delete', [skillLibraryController::class, 'destroy']);
    Route::get('skill_library/{id}/show', [skillLibraryController::class, 'show']);

    // multi delete questions
    Route::get('multi_delete_questions', [questionmasterController::class, 'ajax_multiDeleteQuestion'])->name('multi_delete_questions');

    Route::get('ajax_chapterDependencies', [chapterController::class, 'ajax_chapterDependencies'])->name('ajax_chapterDependencies');
    Route::get('ajax_topicDependencies', [topicController::class, 'ajax_topicDependencies'])->name('ajax_topicDependencies');
    Route::get('ajax_questionDependencies', [questionmasterController::class, 'ajax_questionDependencies'])
        ->name('ajax_questionDependencies');
    Route::get('ajax_subStdMappingDependencies', [sub_std_mapController::class, 'ajax_subStdMappingDependencies'])
        ->name('ajax_subStdMappingDependencies');
    Route::get('ajax_questionpaperDependencies', [questionpaperController::class, 'ajax_questionpaperDependencies'])
        ->name('ajax_questionpaperDependencies');

    Route::get('ajax_SubjectwiseLoCategory', [locategoryController::class, 'ajax_SubjectwiseLoCategory'])
        ->name('ajax_SubjectwiseLoCategory');
    Route::get('ajax_LoMasterwiseLoIndicator', [loindicatorController::class, 'ajax_LoMasterwiseLoIndicator'])
        ->name('ajax_LoMasterwiseLoIndicator');

    Route::resource('question_master', questionmasterController::class);
    Route::get('question_mapped_value', [questionmasterController::class, 'getMappedValue'])->name('question_mapped_value');

    Route::post('ajaxdestroyanswer_master', [questionmasterController::class, 'ajaxdestroyanswer_master'])->name('ajaxdestroyanswer_master');
    Route::get('question_chapter_master', [questionmasterController::class, 'indexChapter'])->name('question_chapter_master');

    Route::resource('question_paper', questionpaperController::class);
    Route::post('question_paper/search', [questionpaperController::class,'search']);
    
    // AI Question Paper Generator Routes
    Route::get('generate_ai_questionpaper', [questionpaperController::class, 'generateAIPaper'])->name('generate_ai_questionpaper');
    Route::post('generate_ai_questionpaper', [questionpaperController::class, 'generateAIPaper']);
    Route::post('ai_paper/validate_questions', [questionpaperController::class, 'validateQuestionAvailability'])->name('ai_paper.validate_questions');
    Route::post('ai_paper/preview', [questionpaperController::class, 'previewAIPaper'])->name('ai_paper.preview');
    Route::post('ai_paper/save', [questionpaperController::class, 'saveAIPaper'])->name('ai_paper.save');
    Route::get('ai_paper/get_mapping_types', [questionpaperController::class, 'getMappingTypes'])->name('ai_paper.get_mapping_types');
    Route::post('ai_paper/export_pdf', [questionpaperController::class, 'exportAIPaperPDF'])->name('ai_paper.export_pdf');
    Route::post('ai_paper/export_html', [questionpaperController::class, 'exportAIPaperHTML'])->name('ai_paper.export_html');
    
    Route::resource('bulk_chapter_upload', bulk_chapter_uploadController::class);
    Route::get('ajax_SubjectwiseQuestion', [questionpaperController::class, 'ajax_SubjectwiseQuestion'])->name('ajax_SubjectwiseQuestion');

    // PAL Learning Flow administration.
    //
    // Same ordering rule as the diagnostic routes below: this MUST stay above
    // Route::resource('pal', ...) or the resource swallows /lms/pal/flow and
    // hands it to pal.show as $pal = 'flow'.
    //
    // Not a learner surface. The controller refuses students outright, and only
    // admins and the profiles in config/pal_flow.php guards.writer_profiles may
    // change anything - staff may look.
    Route::get('pal/flow', [PalFlowAdminController::class, 'index'])->name('pal.flow');
    // Lab Studio: teachers and admins prepare, preview and approve the virtual labs students use in the Application Lab.
    // Every handler refuses students (403). Above the pal resource, like pal/flow, or it swallows these paths.
    Route::get('pal/lab-studio/chapter/{chapterId}', [PalLabStudioController::class, 'index'])->whereNumber('chapterId')->name('pal.labStudio.index');
    Route::get('pal/lab-studio/lab', [PalLabStudioController::class, 'show'])->name('pal.labStudio.show');
    Route::post('pal/lab-studio/validate', [PalLabStudioController::class, 'validateSpec'])->name('pal.labStudio.validate');
    Route::post('pal/lab-studio/generate', [PalLabStudioController::class, 'generate'])->name('pal.labStudio.generate');
    Route::post('pal/lab-studio/save', [PalLabStudioController::class, 'save'])->name('pal.labStudio.save');
    Route::post('pal/lab-studio/approve/{id}', [PalLabStudioController::class, 'approve'])->whereNumber('id')->name('pal.labStudio.approve');
    Route::post('pal/lab-studio/reject/{id}', [PalLabStudioController::class, 'reject'])->whereNumber('id')->name('pal.labStudio.reject');
    Route::post('pal/flow', [PalFlowAdminController::class, 'assign'])->name('pal.flow.assign');

    // PAL Subject Diagnostic → Adaptive Learning (Web Routes)
    //
    // These MUST stay above Route::resource('pal', ...) below. The resource
    // registers GET pal/{pal}, and Laravel matches in registration order, so a
    // resource registered first swallows /lms/pal/diagnostic and hands it to
    // pal.show as $pal = 'diagnostic'. The whereNumber('pal') on the resource
    // guards the same thing from the other end.
    //
    // The diagnostic is CHAPTER scoped: a learner sits 15 MCQs drawn from one
    // chapter, and the resulting level drives adaptive practice on the concepts
    // belonging to that chapter.
    Route::get('pal/diagnostic', [palController::class, 'diagnosticSubjects'])->name('pal.diagnostic.subjects');
    Route::get('pal/diagnostic/chapter/{chapterId}', [palController::class, 'diagnosticStart'])->whereNumber('chapterId')->name('pal.diagnostic.start');
    Route::post('pal/diagnostic/attempt/{attemptId}/submit', [palController::class, 'diagnosticSubmit'])->whereNumber('attemptId')->name('pal.diagnostic.submit');
    Route::get('pal/diagnostic/attempt/{attemptId}/result', [palController::class, 'diagnosticResult'])->whereNumber('attemptId')->name('pal.diagnostic.result');
    Route::get('pal/diagnostic/history/{chapterId}', [palController::class, 'diagnosticHistory'])->whereNumber('chapterId')->name('pal.diagnostic.history');

    Route::get('pal/adaptive/chapter/{chapterId}', [palController::class, 'adaptiveConcepts'])->whereNumber('chapterId')->name('pal.adaptive.concepts');
    Route::get('pal/adaptive/concept/{conceptId}', [palController::class, 'adaptiveQuestions'])->whereNumber('conceptId')->name('pal.adaptive.questions');
    Route::post('pal/adaptive/answer', [palController::class, 'adaptiveAnswer'])->name('pal.adaptive.answer');
    Route::get('pal/adaptive/progress/{conceptId}', [palController::class, 'adaptiveProgress'])->whereNumber('conceptId')->name('pal.adaptive.progress');
    Route::get('pal/adaptive/concept-result/{conceptId}', [palController::class, 'adaptiveConceptResult'])->whereNumber('conceptId')->name('pal.adaptive.conceptResult');

    // Stage 5 of the journey. GET only, and deliberately so: the plan is a
    // projection over stored evidence, not a stored document, so there is
    // nothing for a learner to edit and no write route to reach.
    Route::get('pal/plan/chapter/{chapterId}', [palController::class, 'learningPlan'])->whereNumber('chapterId')->name('pal.plan.chapter');

    // Stages 10 and 11. Both are pure reads: mastery reconciles what is already
    // stored, and the recall queue reports the engine's own next_review_at
    // rather than scheduling anything itself.
    Route::get('pal/mastery/chapter/{chapterId}', [palController::class, 'masteryOverview'])->whereNumber('chapterId')->name('pal.mastery.chapter');
    Route::get('pal/recall', [palController::class, 'recallQueue'])->name('pal.recall.queue');

    // Application Lab: generates one personalised practical activity. Reads the
    // journey, writes nothing to it. Above the pal resource like its siblings.
    Route::post('pal/application-lab/chapter/{chapterId}', [palController::class, 'applicationLabGenerate'])->whereNumber('chapterId')->name('pal.applicationLab.generate');
    // Application Lab, step 1: what the student has studied and whether the whole chapter is open.
    Route::get('pal/application-lab/scope/chapter/{chapterId}', [palController::class, 'applicationLabScope'])->whereNumber('chapterId')->name('pal.applicationLab.scope');

    // Application Lab, activity 2: the student creates their own demonstration.
    Route::get('pal/application-lab/pictures', [palController::class, 'creationPictures'])->name('pal.applicationLab.creation.pictures');
    Route::get('pal/application-lab/creation/chapter/{chapterId}', [palController::class, 'creationCurrent'])->whereNumber('chapterId')->name('pal.applicationLab.creation.current');
    Route::post('pal/application-lab/creation/chapter/{chapterId}/save', [palController::class, 'creationSave'])->whereNumber('chapterId')->name('pal.applicationLab.creation.save');
    Route::post('pal/application-lab/creation/chapter/{chapterId}/submit', [palController::class, 'creationSubmit'])->whereNumber('chapterId')->name('pal.applicationLab.creation.submit');
    Route::get('pal/application-lab/lab-selection/chapter/{chapterId}', [palController::class, 'labSelection'])->whereNumber('chapterId')->name('pal.applicationLab.labSelection');
    Route::get('pal/application-lab/lab-spec/chapter/{chapterId}', [palController::class, 'labSpecCurrent'])->whereNumber('chapterId')->name('pal.applicationLab.labSpec');
    Route::get('pal/application-lab/builder/chapter/{chapterId}',[palController::class, 'builderCurrent'])->whereNumber('chapterId')->name('pal.applicationLab.builder.current');
    Route::post('pal/application-lab/builder/chapter/{chapterId}/save', [palController::class, 'builderSave'])->whereNumber('chapterId')->name('pal.applicationLab.builder.save');
    Route::post('pal/application-lab/builder/chapter/{chapterId}/submit', [palController::class, 'builderSubmit'])->whereNumber('chapterId')->name('pal.applicationLab.builder.submit');
    Route::get('pal/application-lab/design/chapter/{chapterId}',[palController::class, 'designCurrent'])->whereNumber('chapterId')->name('pal.applicationLab.design.current');
    Route::post('pal/application-lab/design/chapter/{chapterId}/save', [palController::class, 'designSave'])->whereNumber('chapterId')->name('pal.applicationLab.design.save');
    Route::post('pal/application-lab/design/chapter/{chapterId}/submit', [palController::class, 'designSubmit'])->whereNumber('chapterId')->name('pal.applicationLab.design.submit');

    // Explanation-style generated demonstration, now the Application Lab's activity 1.
    Route::get('pal/explanation-lab/chapter/{chapterId}', [palController::class, 'explanationLabCurrent'])->whereNumber('chapterId')->name('pal.explanationLab.current');
    Route::post('pal/explanation-lab/chapter/{chapterId}/generate', [palController::class, 'explanationLabGenerate'])->whereNumber('chapterId')->name('pal.explanationLab.generate');
    Route::post('pal/explanation-lab/chapter/{chapterId}/save', [palController::class, 'explanationLabSave'])->whereNumber('chapterId')->name('pal.explanationLab.save');
    Route::post('pal/explanation-lab/chapter/{chapterId}/submit', [palController::class, 'explanationLabSubmit'])->whereNumber('chapterId')->name('pal.explanationLab.submit');

    // 3D Virtual Lab (inside the Application Lab step). Same identity rules; own table.
    Route::get('pal/virtual-lab/chapter/{chapterId}/{labId}', [palController::class, 'virtualLabCurrent'])->whereNumber('chapterId')->where('labId', '[a-z0-9_]+')->name('pal.virtualLab.current');
    Route::post('pal/virtual-lab/chapter/{chapterId}/{labId}/save', [palController::class, 'virtualLabSave'])->whereNumber('chapterId')->where('labId', '[a-z0-9_]+')->name('pal.virtualLab.save');
    Route::post('pal/virtual-lab/chapter/{chapterId}/{labId}/submit', [palController::class, 'virtualLabSubmit'])->whereNumber('chapterId')->where('labId', '[a-z0-9_]+')->name('pal.virtualLab.submit');
    Route::get('pal/application-lab/chapter/{chapterId}', [palController::class, 'applicationLabCurrent'])->whereNumber('chapterId')->name('pal.applicationLab.current');
    Route::post('pal/application-lab/chapter/{chapterId}/save', [palController::class, 'applicationLabSave'])->whereNumber('chapterId')->name('pal.applicationLab.save');
    Route::post('pal/application-lab/chapter/{chapterId}/submit', [palController::class, 'applicationLabSubmit'])->whereNumber('chapterId')->name('pal.applicationLab.submit');

    // Stage 6. Strictly read-only: it serves the same material the engine's
    // teach screen does, but stamps nothing and moves nobody. That is what lets
    // "Learn it" reliably open a lesson without letting the client drive the
    // engine - see palController::learnContent().
    Route::get('pal/learn/concept/{conceptId}', [palController::class, 'learnContent'])->whereNumber('conceptId')->name('pal.learn.concept');

    // "Learn this concept visually" — a live, openly-licensed image pick for
    // this concept (see palController::learnConceptImage() / ConceptImageSearchService).
    // GET and side-effect-free for the same reason learnContent() is: opening
    // the Learn page never mutates anything, only acknowledging it does.
    Route::get('pal/learn/concept/{conceptId}/image', [palController::class, 'learnConceptImage'])->whereNumber('conceptId')->name('pal.learn.concept.image');

    // POST, because it is the one thing on the Learn screen that changes state:
    // it tells the engine the lesson was read, so the next resolve stops serving
    // `teach` and the learner is not shown a second lesson screen they have
    // already worked through.
    Route::post('pal/learn/concept/{conceptId}/read', [palController::class, 'learnAcknowledge'])->whereNumber('conceptId')->name('pal.learn.acknowledge');

    // The image-based "Your Journey" map -- one live, openly-licensed picture
    // per journey stage, searched from this learner's own subject/chapter/
    // concept (see JourneyImageService). GET and side-effect-free for the same
    // reason learnContent() is; the whole map is cached server-side. Both ids
    // are optional and either one alone is enough, because a concept screen
    // knows its concept and a chapter screen knows its chapter.
    Route::get('pal/journey/images', [palController::class, 'journeyImages'])->name('pal.journey.images');

    // palController
    Route::resource('pal', palController::class)->whereNumber('pal');
    Route::get('palreport',[palController::class,'palreport'])->name('palreport.index');
    Route::get('suggested-content', [palController::class, 'suggestedContent'])->name('pal.suggestedContent');
    Route::get('get-suggested-content', [palController::class, 'getSuggestedContent'])->name('pal.getSuggestedContent');
    Route::post('store-mastery-suggested-content', [palController::class, 'storeMasterySuggestedContent'])->name('pal.storeMasterySuggestedContent');
    Route::get('pedagogy-suggested-content', [palController::class, 'getPedagogySuggestedContent'])->name('pal.pedagogySuggestedContent');
    Route::get('pedagogy-suggested-content/explanation', [palController::class, 'getPedagogySuggestedContentExplanation'])->name('pal.pedagogySuggestedContent.explanation');
    Route::post('misconception/generate-content', [palController::class, 'generateMisconceptionContent'])->name('pal.misconception.generateContent');

    // PAL V4 Content Intelligence Layer — authoring / review screens.
    // Session-based twin of the JWT API in routes/pal_api.php; both write through
    // ContentMetadataService, so the CONTENT LAW checks are identical either way.
    // Route names are what checkPermission matches against tblmenumaster.link,
    // so they must stay in sync with pal:sync-content-menu.
    Route::get('pal-content', [PalContentController::class, 'index'])->name('pal_content.index');
    Route::get('pal-content/review', [PalContentController::class, 'review'])->name('pal_content.review');
    Route::post('pal-content/review/update', [PalContentController::class, 'updateMetadata'])->name('pal_content.updateMetadata');
    Route::post('pal-content/review/transition', [PalContentController::class, 'transition'])->name('pal_content.transition');
    Route::get('pal-content/misconceptions', [PalContentController::class, 'misconceptions'])->name('pal_content.misconceptions');
    Route::post('pal-content/misconceptions/approve', [PalContentController::class, 'approveMisconception'])->name('pal_content.approveMisconception');
    Route::post('pal-content/correctives/approve', [PalContentController::class, 'approveCorrective'])->name('pal_content.approveCorrective');

    Route::get('ajax_LMS_MappingValue', [contentController::class, 'ajax_LMS_MappingValue'])->name('ajax_LMS_MappingValue');

    Route::get('course_search', [courseController::class, 'course_search'])->name('course_search');

    Route::get('ajax_LMS_StandardwiseSubject', [questionpaperController::class, 'ajax_LMS_StandardwiseSubject'])->name('ajax_LMS_StandardwiseSubject');

    Route::resource('lmsmapping', lmsmappingController::class);
    Route::resource('lmsexam', lmsexamController::class);
    Route::resource('lmsActivityStream', lmsActivityStreamController::class);
    Route::resource('lmsCommunication', lmsCommunicationController::class);
    Route::resource('lmsSocialCollabrotive', lmsSocialCollabrotiveController::class);
    Route::resource('lmsVirtualClassroom', lmsVirtualClassroomController::class);
    Route::resource('lmsPortfolio', lmsPortfolioController::class);
    Route::resource('lmsLeaderboard', lmsLeaderboardController::class);

    Route::get('ajax_AddLMS_MappingFromContent', [lmsmappingController::class, 'ajax_AddLMS_MappingFromContent'])
        ->name('ajax_AddLMS_MappingFromContent');
    Route::resource('online_exam', onlineExamController::class);
    Route::get('online_exam_attempt', [onlineExamController::class, 'online_exam_attempt'])->name('online_exam_attempt');

    Route::get('ajax_LMS_SubjectwiseChapter', [lmsPortfolioController::class, 'ajax_LMS_SubjectwiseChapter'])
        ->name('ajax_LMS_SubjectwiseChapter');

    Route::get('ajax_LMS_SubjectwiseChapterForBooklist', [book_listController::class, 'ajax_LMS_SubjectwiseChapterForBooklist'])
        ->name('ajax_LMS_SubjectwiseChapterForBooklist');

    Route::get('ajax_LMS_ChapterwiseTopic', [lmsPortfolioController::class, 'ajax_LMS_ChapterwiseTopic'])->name('ajax_LMS_ChapterwiseTopic');

    Route::post('ajax_lmsPortfolio_feedback', [lmsPortfolioController::class, 'ajax_lmsPortfolio_feedback'])->name('ajax_lmsPortfolio_feedback');

    Route::resource('lmsDoubt', lmsDoubtController::class);
    Route::resource('lmsCounselling', lmsCounsellingController::class);
    Route::resource('lmsCounsellingQuestion', counselling_questionmasterController::class);
    Route::post('ajaxdestroycounsellinganswer_master', [counselling_questionmasterController::class, 'ajaxdestroycounsellinganswer_master'])
        ->name('ajaxdestroycounsellinganswer_master');
    Route::resource('lmsCounsellingExam', counsellingExamController::class);

    Route::get('lmsIndustryListing', [lmsCounsellingController::class, 'lmsIndustryListing'])->name('lmsIndustryListing');
    Route::get('lmsIndustryListing/careersInIndustry/{id}', [lmsCounsellingController::class, 'careersInIndustry'])->name('lmsIndustryListing.careersInIndustry');
    Route::get('lmsIndustryListing/careersInIndustry/careerReport/{id}', [lmsCounsellingController::class, 'careerReport'])->name('lmsIndustryListing.careersInIndustry.careerReport');
    Route::get('lmsIndustryListing/careersInIndustry/careerReport/resources/{id}/{title}', [lmsCounsellingController::class, 'resources'])->name('lmsIndustryListing.careersInIndustry.careerReport.resources');

    Route::resource('lmsMBTIPaper', MBTIController::class);

    Route::get('ajax_getQuestionList', [onlineExamController::class, 'ajax_getQuestionList'])->name('ajax_getQuestionList');

    Route::resource('lmsDoubtConversation', lmsDoubtConversationController::class);

    Route::resource('lb_master', lbMasterController::class);

    Route::resource('lmsAssignment', assignmentController::class);

    Route::resource('lmsAssignment_submission', assignmentSubmissionController::class);

    Route::resource('lmsAnnotate_assignment', annotateAssignmentController::class);

    Route::resource('lmsStudent_report', studentReportController::class);

    Route::resource('lmsExamwise_progress_report', examWiseProgressReportController::class);
    Route::get('ajax_LMS_SubjectWiseExam', [examWiseProgressReportController::class, 'ajax_LMS_SubjectWiseExam'])
        ->name('ajax_LMS_SubjectWiseExam');

    Route::resource('lms_lessonplan', lms_lessonplanController::class);
    Route::get('ajax_Timetable', [lms_lessonplanController::class, 'ajax_Timetable'])->name('ajax_Timetable');
     Route::GET('ajax_daywisedata', 'lms\lessonplan\lms_lessonplanController@ajax_DayWiseData')->name('ajax_daywisedata');
    Route::GET('ajax_contentmasterdata', 'lms\lessonplan\lms_lessonplanController@ajax_contentMasterData')->name('ajax_contentmasterdata');
    Route::GET('ajax_questionpaperdata', 'lms\lessonplan\lms_lessonplanController@ajax_questionPaperData')->name('ajax_questionpaperdata');
    Route::GET('ajax_daywisedata', 'lms\lessonplan\lms_lessonplanController@ajax_DayWiseData')->name('ajax_daywisedata');

    Route::get('ajax_getTeacher', [lms_lessonplanController::class, 'ajax_getTeacher'])->name('ajax_getTeacher');
    Route::get('get_chat_data', [lms_lessonplanController::class, 'getChatOutput'])->name('get_chat_data');    
    
Route::get('questionReport', [questionWiseReportController::class, 'index'])->name('question_wise_report');
Route::post('show_question_wise_report',
    [questionWiseReportController::class, 'show_question_wise_report'])->name('show_question_wise_report');
    Route::resource('lms_content_category', lms_contentCategoryController::class);

    Route::get('ajax_getYouTubeSuggestion', [contentController::class, 'ajax_getYouTubeSuggestion'])->name('ajax_getYouTubeSuggestion');

    Route::resource('lms_teacherResource', lms_teacherResourceController::class);

    Route::resource('lms_flashcard', flashcardController::class);
    Route::resource('lms_gamma_ppt', gammaController::class);

    // Route::get('ajax_SaveAnnotations', 'lms\assignment\annotateAssignmentController@ajax_SaveAnnotations')->name('ajax_SaveAnnotations');

    Route::resource('subjectwise_graph', chapterController::class);
    Route::resource('lms_curriculum', lmsCurriculumController::class);
    Route::resource('lms_syllabus', lmsSyllabusController::class);
    Route::resource('content_library', contentLibraryController::class);
    Route::resource('curriculum_lessonplan', curriculumLessonplanController::class);
    Route::get('getMapVals', [contentLibraryController::class,'getMapVals'])->name('getMapVals');
    Route::get('searchContent', [contentLibraryController::class,'getSearchedContent'])->name('searchContent');
    //Route::get('questionReport', 'student\questionWiseReportController@index')->name('question_wise_report');
    //Route::post('show_question_wise_report', 'student\questionWiseReportController@show_question_wise_report')->name('show_question_wise_report');
    // H5p Library
    Route::resource('h5p',H5PController::class);
});

Route::controller(lms_apiController::class)->group(function () {
    Route::post('/studentVirtualClassroomAPI', 'studentVirtualClassroomAPI')->middleware('mobile.identity:student');
    Route::post('/studentPortfolioAPI', 'studentPortfolioAPI')->middleware('mobile.identity:student');
    Route::post('/studentSocialCollabrativeAPI', 'studentSocialCollabrativeAPI')->middleware('mobile.identity:student');
    Route::post('/studentSubjectAPI', 'studentSubjectAPI')->middleware('mobile.identity:student');
    Route::post('/studentContentAPI', 'studentContentAPI')->middleware('mobile.identity:student');
    Route::post('/studentQuestionPaperListAPI', 'studentQuestionPaperListAPI')->middleware('mobile.identity:student');
    Route::post('/studentQuestionPaperAPI', 'studentQuestionPaperAPI')->middleware('mobile.identity:student');
    Route::post('/studentAssessmentAPI', 'studentAssessmentAPI')->middleware('mobile.identity:student');
    Route::post('/studentTransportAPI', 'studentTransportAPI')->middleware('mobile.identity:student');
    Route::post('/studentLeaderBoardAPI', 'studentLeaderBoardAPI')->middleware('mobile.identity:student');
    Route::post('/studentActivityStreamAPI', 'studentActivityStreamAPI')->middleware('mobile.identity:student');
    Route::post('/studentBookListAPI', 'studentBookListAPI')->middleware('mobile.identity:student');
    Route::post('/studentSyllabusAPI', 'studentSyllabusAPI')->middleware('mobile.identity:student');
    Route::post('/studentQuestionPaperSaveAPI', 'studentQuestionPaperSaveAPI')->middleware('mobile.identity:student');
    Route::post('/studentAssessmentDetailAPI', 'studentAssessmentDetailAPI')->middleware('mobile.identity:student');
    Route::post('/lmsCategorywiseSubjectAPI', 'lmsCategorywiseSubjectAPI');
    Route::post('/trizStandardAPI', 'trizStandardAPI');
});

Route::group(['prefix' => 'bazar', 'middleware' => ['session', 'menu', 'logRoute','check_permissions']], function () {
    Route::resource('bulk_upload_sheet', bulkUploadSheetController::class);
    Route::get('bulk_position_data', [bulkUploadSheetController::class, 'bulk_position_data'])->name('bulk_position_data');
    Route::post('store_position_data', [bulkUploadSheetController::class, 'store_position_data'])->name('store_position_data');
    Route::get('bulk_margin_data', [bulkUploadSheetController::class, 'bulk_margin_data'])->name('bulk_margin_data');
    Route::post('store_margin_data', [bulkUploadSheetController::class, 'store_margin_data'])->name('store_margin_data');
    Route::get('bulk_pnl_data', [bulkUploadSheetController::class, 'bulk_pnl_data'])->name('bulk_pnl_data');
    Route::post('store_pnl_data', [bulkUploadSheetController::class, 'store_pnl_data'])->name('store_pnl_data');

    Route::resource('bazar_report', bulkUploadedReportController::class);
    Route::post('show_bazar_report', [bulkUploadedReportController::class, 'show_bazar_report'])->name('show_bazar_report');
});

// Also sat outside any session/check_permissions group - see note above.
Route::middleware(['session', 'menu', 'logRoute', 'check_permissions'])->group(function () {
    Route::get('/upcoming', [lmsActivityStreamController::class, 'upcomingActivity'])->name('upcoming');
    Route::get('/today', [lmsActivityStreamController::class, 'todayActivity'])->name('today');
    Route::get('/recent', [lmsActivityStreamController::class, 'recentActivity'])->name('recent');
});
Route::get('careerExplore', [lmsCounsellingController::class, 'careerExplore']);
Route::get('careerExploreResult', [lmsCounsellingController::class, 'careerExploreResult']);
Route::get('careerCluster', [lmsCounsellingController::class, 'careerCluster']);
Route::get('allOccupation', [lmsCounsellingController::class, 'allOccupation']);
Route::get('OccupationDetails', [lmsCounsellingController::class, 'OccupationDetails']);
Route::get('getInstituteData', [lmsCounsellingController::class, 'getInstituteData']);
Route::get('getCourseData', [lmsCounsellingController::class, 'getCourseData']);
Route::get('getEmployerData', [lmsCounsellingController::class, 'getEmployerData']);
Route::get('ExploreSector', [lmsCounsellingController::class, 'ExploreSector']);
Route::get('ExpertAdvice', [lmsCounsellingController::class, 'ExpertAdvice']);
Route::get('intrestQuestions', [lmsCounsellingController::class, 'intrestQuestions']);
Route::get('intrestResults', [lmsCounsellingController::class, 'intrestResults']);
Route::get('intrestJobzone', [lmsCounsellingController::class, 'intrestJobzone']);
Route::get('intrestCareers', [lmsCounsellingController::class, 'intrestCareers']);
Route::get('/api/get-curriculum-list', [lmsSyllabusController::class, 'getCurriculums']);
Route::get('intrestEnterScore', [lmsCounsellingController::class, 'intrestEnterScore'])->name('intrestEnterScores');
Route::get('intrestArea', [lmsCounsellingController::class, 'intrestArea']);
Route::get('matchProfile', [lmsCounsellingController::class, 'matchProfile']);

// Career certainty (CI-GUIDE-DEV-001, Group A). Only 'session' — this hydrates
// student identity from the JWT so the endpoint can trust student_id server-side;
// 'menu'/'check_permissions' are skipped since this module has no menu entry yet.
Route::middleware(['session'])->group(function () {
    Route::get('studentAspiration', [lmsCounsellingController::class, 'studentAspiration']);
    Route::post('studentAspiration', [lmsCounsellingController::class, 'saveStudentAspiration']);
    // Career ambition (CI-GUIDE-DEV-001, Career Awareness Level-3) — free-text
    // ambition capture, mirrors career certainty's pattern.
    Route::get('studentAmbition', [lmsCounsellingController::class, 'studentAmbition']);
    Route::post('studentAmbition', [lmsCounsellingController::class, 'saveStudentAmbition']);
    // Career alignment (CI-GUIDE-DEV-001 Group D1) — GET only, so no CSRF
    // exemption needed (VerifyCsrfToken never checks GET/HEAD/OPTIONS).
    Route::get('careerAlignment', [lmsCounsellingController::class, 'careerAlignment']);
    // Career originality (CI-GUIDE-DEV-001, Career Awareness Level-3) —
    // free-text originality capture, mirrors career ambition's pattern.
    Route::get('studentOriginality', [lmsCounsellingController::class, 'studentOriginality']);
    Route::post('studentOriginality', [lmsCounsellingController::class, 'saveStudentOriginality']);
    // Phase-1 Career Intelligence (evidence-first UI). GET only, same reasoning.
    Route::get('studentCareerEvidence', [lmsCounsellingController::class, 'studentCareerEvidence']);
    // Knowledge-Based Career Recommendation Engine — additive, dynamic
    // knowledge-vs-occupation matching. GET only, same reasoning.
    Route::get('careerRecommendation', [\App\Http\Controllers\lms\counselling\CareerRecommendationController::class, 'recommend']);
    // Career Counselling — AI counsellor narrative (CaiCoreService
    // evaluation + real concept-mastery state). GET only, same reasoning.
    Route::get('careerCounsellingNarrative', [\App\Http\Controllers\lms\counselling\CareerCounsellingNarrativeController::class, 'narrate']);
    // Career Counseling staff mentor match. Suggestions are tenant-scoped and
    // read-only; the crosswalk (HR-confirmed skill -> O*NET element mapping)
    // is role-gated in the controller (read: administrator, hr_manager,
    // hr_executive, executive, auditor; write: administrator, hr_manager,
    // hr_executive). Dormant until s_users_skills_onet_map is migrated.
    Route::get('careerMentorSuggestions', [\App\Http\Controllers\lms\counselling\CareerMentorController::class, 'suggestions'])->middleware('throttle:30,1');
    Route::get('careerMentorCrosswalk', [\App\Http\Controllers\lms\counselling\CareerMentorController::class, 'crosswalk'])->middleware('throttle:30,1');
    Route::post('careerMentorCrosswalk', [\App\Http\Controllers\lms\counselling\CareerMentorController::class, 'save'])->middleware('throttle:20,1');
    Route::delete('careerMentorCrosswalk/{id}', [\App\Http\Controllers\lms\counselling\CareerMentorController::class, 'destroy'])->whereNumber('id')->middleware('throttle:20,1');
});
Route::post('/ai/processData',[contentController::class,'processAIData'])->name('ai.processData')->middleware('session');
Route::post('/ai/generateLessonPlan', [contentController::class, 'generateLessonPlan'])->name('ai.generateLessonPlan')->middleware('session');
Route::post('/ai/generateLessonPlanNew', [contentController::class, 'generateLessonPlanNew'])->name('ai.generateLessonPlanNew')->middleware('session');
Route::post('/ai/generateSportsData', [contentController::class, 'generateSportsData'])->name('ai.generateSportsData')->middleware('session');
Route::post('/ai/generateSlides', [contentController::class, 'generateSlides'])->name('ai.generateSlides')->middleware('session');
Route::post('/ai/generateKAABSlides', [contentController::class, 'generateKAABSlides'])->name('ai.generateKAABSlides')->middleware('session');
Route::post('/ai/generateGammaStyleSlide', [contentController::class, 'generateGammaStyleSlide'])->name('ai.generateGammaStyleSlide')->middleware('session');
Route::post('/ai/generateGammaPresentation', [contentController::class, 'generateGammaPresentation'])->name('ai.generateGammaPresentation')->middleware('session');
Route::post('/ai/getGammaPresentationStatus', [contentController::class, 'getGammaPresentationStatus'])->name('ai.getGammaPresentationStatus')->middleware('session');
Route::post('/generate-gamma-pdf', [contentController::class, 'generateGammaPDF'])->name('generate-gamma-pdf')->middleware('session');
Route::post('/paraphraseNew', [ParaphraseController::class, 'paraphrase']);
Route::post('/set-book-session',[contentController::class,'setBookSession'])->name('set-book-session');

Route::get('/download-File', [contentLibraryController::class, 'downloadFile'])->name('downloadFile');

// This group sat outside any session/check_permissions middleware, so
// type=API callers never got JWT-verified (see HydratesLegacyApiSession).
Route::prefix('h5p')->middleware(['session', 'menu', 'logRoute', 'check_permissions'])->group(function () {
    /*
    | Every H5P type, served its questions from lms_question_master.
    |
    | Declared FIRST in this group because it is a literal segment: leaving it
    | after the resources would let a resource's show route (GET <prefix>/{id})
    | claim it as an id named "question_bank".
    |
    | One endpoint rather than one per type -- which forms a type can carry is
    | a table in QuestionBankSource, not a controller.
    */
    Route::get('question_bank/{h5pType}', [H5PQuestionBankController::class, 'index'])
        ->name('h5p.question_bank');

    Route::resource('html_contents',H5PIndexController::class);
    // Scenario popup hotspots. Literal segments are declared BEFORE the resource so `media` / `ai-draft` are never read
    // as an id; the {id} ones never compete with the resource's verbs.
    Route::post('scenario_based/media', [H5PScenarioController::class, 'media'])->name('scenario_based.media');
    // Billable (one or two model calls): same spend control as the other generators.
    Route::post('scenario_based/ai-draft', [H5PScenarioController::class, 'aiDraft'])
        ->middleware('throttle.contentgen:6,10')
        ->name('scenario_based.ai_draft');
    Route::post('scenario_based/{id}/progress', [H5PScenarioController::class, 'progress'])->whereNumber('id')->name('scenario_based.progress');
    Route::post('scenario_based/{id}/answer', [H5PScenarioController::class, 'answer'])->whereNumber('id')->name('scenario_based.answer');
    Route::post('scenario_based/{id}/complete', [H5PScenarioController::class, 'complete'])->whereNumber('id')->name('scenario_based.complete');
    Route::resource('scenario_based',H5PScenarioController::class);
    Route::resource('h5p_mcq',H5PMCQController::class);
    Route::resource('h5p_interactive_video',H5PInteractiveVideoController::class);
    // Server-side grading + completion of interactive video answers (learners). Declared after the resource so the
    // static `answer` / `complete` segments never compete with {h5p_interactive_video}.
    Route::post('h5p_interactive_video/{id}/answer', [H5PInteractiveVideoController::class, 'answer'])->whereNumber('id')->name('h5p_interactive_video.answer');
    Route::post('h5p_interactive_video/{id}/complete', [H5PInteractiveVideoController::class, 'complete'])->whereNumber('id')->name('h5p_interactive_video.complete');
    Route::resource('h5p_flashacard',H5pFlashcardController::class);

    // Drag and Drop (H5P.DragQuestion).
    //
    // The four routes below are declared BEFORE the resource on purpose: the
    // resource's `show` is GET h5p_drag_drop/{id}, which would otherwise
    // swallow `import` and `media` as ids named "import" and "media".
    Route::post('h5p_drag_drop/import', [H5PDragDropController::class, 'import'])->name('h5p_drag_drop.import');
    Route::post('h5p_drag_drop/media', [H5PDragDropController::class, 'media'])->name('h5p_drag_drop.media');
    Route::get('h5p_drag_drop/{id}/export', [H5PDragDropController::class, 'export'])
        ->whereNumber('id')->name('h5p_drag_drop.export');
    Route::post('h5p_drag_drop/{id}/publish', [H5PDragDropController::class, 'publish'])
        ->whereNumber('id')->name('h5p_drag_drop.publish');
    Route::resource('h5p_drag_drop', H5PDragDropController::class);

    // Text-passage types: Drag the Words, Fill in the Blanks, Mark the Words.
    //
    // Same ordering rule as drag and drop above -- the non-id routes are
    // declared BEFORE each resource, or the resource's `show`
    // (GET <prefix>/{id}) swallows `import` and `media` as ids named
    // "import" and "media".
    //
    // The three families point at three ten-line subclasses of one controller;
    // they are separate route names because each is its own list, its own
    // library and its own card on the H5P hub.
    foreach ([
        'h5p_drag_text' => H5PDragTextController::class,
        'h5p_blanks' => H5PBlanksController::class,
        'h5p_mark_the_words' => H5PMarkTheWordsController::class,
    ] as $prefix => $controller) {
        Route::post($prefix . '/import', [$controller, 'import'])->name($prefix . '.import');
        Route::post($prefix . '/media', [$controller, 'media'])->name($prefix . '.media');
        Route::get($prefix . '/{id}/export', [$controller, 'export'])
            ->whereNumber('id')->name($prefix . '.export');
        Route::post($prefix . '/{id}/publish', [$controller, 'publish'])
            ->whereNumber('id')->name($prefix . '.publish');
        Route::post($prefix . '/{id}/duplicate', [$controller, 'duplicate'])
            ->whereNumber('id')->name($prefix . '.duplicate');
        Route::resource($prefix, $controller);
    }

    // Branching Scenario: generation and its source list.
    //
    // Literal segments, so they are declared BEFORE the loop below for the
    // same reason `import` and `media` are: the resource's `show`
    // (GET h5p_branching_scenario/{id}) would otherwise claim `sources` as an
    // id. Neither writes anything -- `generate` returns a draft for review and
    // saving it is the ordinary store().
    Route::get('h5p_branching_scenario/sources', [H5PBranchingScenarioController::class, 'sources'])
        ->name('h5p_branching_scenario.sources');
    // Billable (several model calls), so it shares the content-generation spend
    // control: at most 4 a user every 10 minutes. A teacher reviewing and
    // regenerating a scenario stays inside that; a runaway loop does not.
    Route::post('h5p_branching_scenario/generate', [H5PBranchingScenarioController::class, 'generate'])
        ->middleware('throttle.contentgen:4,10')
        ->name('h5p_branching_scenario.generate');

    /*
    | 2026-09-21 vertical: Image Hotspots, Memory Game, Course Presentation,
    | Arithmetic Quiz.
    |
    | Same ordering rule as every H5P type above -- the non-id routes are
    | declared BEFORE each resource, or the resource's `show`
    | (GET <prefix>/{id}) swallows `import` and `media` as ids named
    | "import" and "media".
    |
    | All four share H5PContentTypeController, so the route SHAPE is identical
    | and is written once. `media` is the one exception: an arithmetic quiz
    | has no media, so routing an upload endpoint for it would advertise a
    | capability the controller refuses.
    */
    foreach ([
        'h5p_image_hotspots' => [H5PImageHotspotsController::class, 'media' => true],
        'h5p_memory_game' => [H5PMemoryGameController::class, 'media' => true],
        'h5p_course_presentation' => [H5PCoursePresentationController::class, 'media' => true],
        'h5p_arithmetic_quiz' => [H5PArithmeticQuizController::class, 'media' => false],

        /*
        | Added in the second 2026-09-21 vertical. They join this loop rather
        | than getting one of their own because they share the same base
        | controller and therefore the same route shape exactly -- a second
        | identical loop would be a second place for the ordering rule above
        | to be got wrong.
        |
        | Single Choice Set has no media: a question is a sentence and a list
        | of sentences, so routing an upload endpoint would advertise a
        | capability the controller refuses. True/False does, because a
        | statement about a diagram needs the diagram.
        */
        'h5p_single_choice_set' => [H5PSingleChoiceSetController::class, 'media' => false],
        'h5p_true_false' => [H5PTrueFalseController::class, 'media' => true],

        // 2026-10-10. Pictures on a start screen, a step and a choice's feedback.
        'h5p_branching_scenario' => [H5PBranchingScenarioController::class, 'media' => true],
    ] as $prefix => $spec) {
        $controller = $spec[0];

        Route::post($prefix . '/import', [$controller, 'import'])->name($prefix . '.import');

        if ($spec['media']) {
            Route::post($prefix . '/media', [$controller, 'media'])->name($prefix . '.media');
        }

        Route::get($prefix . '/{id}/export', [$controller, 'export'])
            ->whereNumber('id')->name($prefix . '.export');
        Route::post($prefix . '/{id}/publish', [$controller, 'publish'])
            ->whereNumber('id')->name($prefix . '.publish');
        Route::post($prefix . '/{id}/duplicate', [$controller, 'duplicate'])
            ->whereNumber('id')->name($prefix . '.duplicate');

        Route::resource($prefix, $controller);
    }
});
Route::post('get-h5p-ai-output', [H5PIndexController::class, 'getH5pAIOutput'])->name('get-h5p-ai-output');
Route::post('get-h5p-ai-scenario', [H5PScenarioController::class, 'getH5pAIScenario'])->name('get-h5p-ai-scenario');
    Route::get('suggested-content', [palController::class, 'suggestedContent'])->name('pal.suggestedContent');

Route::group(['middleware' => ['session', 'menu', 'logRoute', 'check_permissions']], function () {
    Route::resource('lms/new_chapter_master', chapterMasterController::class);
    Route::resource('lms/new_curriculum', newCurricuumController::class);
});


// use App\Http\Controllers\lms\GraphController;
// use App\Http\Controllers\lms\RecommendationController;
// use App\Http\Controllers\lms\GraphControllerNew;


// Route::get('/get-students', [GraphControllerNew::class, 'getStudents']);
// Route::get('/get-related-data/{nodeId}', [GraphControllerNew::class, 'getRelatedData']);
// Route::get('/get-chapters-for-subject/{subjectId}', [GraphControllerNew::class, 'getChaptersForSubject']);
// Route::get('/get-questions-for-chapter/{chapterId}', [GraphControllerNew::class, 'getQuestionsForChapter']);
// Route::get('/recommendations', [RecommendationController::class, 'getRecommendations']);
// Route::get('/graph-data', [GraphController::class, 'getGraphData']);
// Route::get('/graph-data-learning-path', [GraphController::class, 'getLearningPath']);

// Route::get('/welcome', function () {
//     return view('welcomenew');
// });
// Route::get('/dashboard', function () {
//     return view('recommend');
// });
Route::prefix('lms/api/teacher_resource')->middleware('session')->group(function () {
    Route::get('/', [\App\Http\Controllers\lms\teacher_resource\TeacherResourceApiController::class, 'index']);
    Route::get('{id}', [\App\Http\Controllers\lms\teacher_resource\TeacherResourceApiController::class, 'show']);
    Route::post('store', [\App\Http\Controllers\lms\teacher_resource\TeacherResourceApiController::class, 'store']);
    Route::post('update/{id}', [\App\Http\Controllers\lms\teacher_resource\TeacherResourceApiController::class, 'update']);
    Route::post('delete/{id}', [\App\Http\Controllers\lms\teacher_resource\TeacherResourceApiController::class, 'destroy']);
});


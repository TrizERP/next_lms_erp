<?php

use App\Http\Controllers\AJAXController;
use App\Http\Controllers\api\NewLMS_ApiController;
use App\Http\Controllers\api\NewLMS_StudentApiController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\CkeditorFileUploadController;
use App\Http\Controllers\dashboardController;
use App\Http\Controllers\easy_com\send_birthday_notification\send_birthday_notification_controller;
use App\Http\Controllers\loginController;
use App\Http\Controllers\school_setup\batchController;
use App\Http\Controllers\school_setup\changePasswordController;
use App\Http\Controllers\school_setup\chapterController;
use App\Http\Controllers\school_setup\classteacherController;
use App\Http\Controllers\school_setup\classteacherReportController;
use App\Http\Controllers\school_setup\classwisetimetableController;
use App\Http\Controllers\school_setup\dashboardSettingController;
use App\Http\Controllers\school_setup\divisionCapacityMasterController;
use App\Http\Controllers\school_setup\erpstatusController;
use App\Http\Controllers\school_setup\facultywisetimetableController;
use App\Http\Controllers\school_setup\lessonplanningController;
use App\Http\Controllers\school_setup\lessonplanningReportController;
use App\Http\Controllers\school_setup\periodController;
use App\Http\Controllers\school_setup\proxyController;
use App\Http\Controllers\school_setup\proxyReportController;
use App\Http\Controllers\school_setup\schoolController;
use App\Http\Controllers\school_setup\std_divController;
use App\Http\Controllers\school_setup\sub_std_mapController;
use App\Http\Controllers\school_setup\subject1Controller;
use App\Http\Controllers\school_setup\teacherdailyReportController;
use App\Http\Controllers\school_setup\teachertransferController;
use App\Http\Controllers\school_setup\timetableController;
use App\Http\Controllers\school_setup\todaysproxyReportController;
use App\Http\Controllers\school_setup\topicController;
use App\Http\Controllers\school_setup\workflowController;
use App\Http\Controllers\school_setup\subjectElectiveController;
use App\Http\Controllers\school_setup\mapTeacherController;
use App\Http\Controllers\school_setup\docStdMappingController;
use App\Http\Controllers\signupController;
use App\Http\Controllers\institute_detail;
use App\Http\Controllers\normClatureController;
use App\Http\Controllers\lms\questionWiseReportController;
use App\Http\Controllers\template_result\TemplateResult;
use App\Http\Controllers\tourController;
use App\Http\Controllers\used_storage_graphController;
use App\Http\Controllers\UserFormbuilderController;
use App\Models\general_dataModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Import\ImportController;
use App\Http\Controllers\Import\questionExcelDownloadController;
use App\Http\Controllers\leave\ApplyLeaveController;
use App\Http\Controllers\leave\HolidayController;
use App\Http\Controllers\leave\LeaveController;
use App\Http\Controllers\leave\LeaveTypeController;
use App\Http\Controllers\Payroll\PayrollController;
use App\Http\Controllers\HRMS\HrmsController;
use App\Http\Controllers\library\BookController;
use App\Http\Controllers\library\LibraryReportController;
use App\Http\Controllers\sqaa\sqaa_controller;
use App\Http\Controllers\sqaa\sqaaReportController;
use App\Http\Controllers\sqaa\sqaaScoreReportController;
use App\Http\Controllers\leave\LeaveAuthorisationController;
use App\Http\Controllers\leave\leave_report\LeaveReportController;
use App\Http\Controllers\leave\leave_summary_report\LeaveSummaryReportController;
use App\Http\Controllers\superAdminController;
use App\Http\Controllers\WhatsappController;
use App\Http\Controllers\oldDocumentTransfer;
use App\Http\Controllers\reuirementController;
use App\Http\Controllers\ChatbotController;
use App\Http\Controllers\lms\chapterController as LmsChapterController;
use App\Http\Controllers\library\itemVerificationController;
use App\Http\Controllers\library\itemScanController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\library\LostandDamage;
use App\Http\Controllers\neo4jGraph\GraphController;
use App\Http\Controllers\neo4jGraph\StudentResultGraphController;
use App\Services\Neo4jService;
use App\Http\Controllers\lms\pal\palController;
use App\Http\Controllers\lms\assessmentQuestionController;
use App\Http\Controllers\lms\pedagogyEngineController;
use App\Http\Controllers\FileController;

// ============================================================
// Dedicated responsive HTML viewer for AI-generated presentations, notes, activities, remedial, assessments
Route::get('/lms-content-view/{id}', [\App\Http\Controllers\api\ApiLmsCourseController::class, 'viewContent'])->whereNumber('id');
Route::get('/api/lms-content-view/{id}', [\App\Http\Controllers\api\ApiLmsCourseController::class, 'viewContent'])->whereNumber('id');

// PHASE 4: PEDAGOGY ENGINE ROUTES
// ============================================================

// Suggested Content with Pedagogy Engine

// Other pedagogy routes...
Route::get('/lms/student-profile', [PedagogyEngineController::class, 'buildStudentProfile'])->name('student.profile');
Route::get('/lms/forgetting-curve', [PedagogyEngineController::class, 'getForgettingCurve'])->name('forgetting.curve')->middleware('api.session');
Route::post('/lms/update-forgetting-curve', [PedagogyEngineController::class, 'updateForgettingCurve'])->name('update.forgetting.curve')->middleware('session');
Route::get('/lms/class-insights', [PedagogyEngineController::class, 'generateClassInsights'])->name('class.insights');
Route::get('/lms/teacher-dashboard', [PedagogyEngineController::class, 'teacherDashboard'])->name('teacher.dashboard');
Route::get('/lms/knowledge-graph', [PedagogyEngineController::class, 'buildKnowledgeGraph'])->name('knowledge.graph');
Route::get('/lms/concept-prerequisites', [PedagogyEngineController::class, 'getConceptPrerequisites'])->name('concept.prerequisites')->middleware('api.session');
Route::get('/lms/recommend-content', [PedagogyEngineController::class, 'recommendContent'])->name('recommend.content');
Route::post('/lms/track-content-view', [PedagogyEngineController::class, 'trackContentView'])->name('track.content.view')->middleware('session');
Route::get('/lms/pedagogy-recommendations', [PedagogyEngineController::class, 'getPedagogyRecommendations'])->name('pedagogy.recommendations')->middleware('api.session');


// PHASE 3: Adaptive Practice Routes
// ============================================================
// PHASE 3: ADAPTIVE PRACTICE ROUTES - FIXED
// ============================================================

// Generate Adaptive Practice
Route::get('/lms/adaptive-practice', [App\Http\Controllers\lms\assessmentQuestionController::class, 'generateAdaptivePractice'])
    ->name('adaptive.practice');

// Submit Practice (POST)
Route::post('/lms/submit-practice', [App\Http\Controllers\lms\assessmentQuestionController::class, 'submitPractice'])
    ->name('submit.practice');

// Generate Diagnostic (onboarding) Assessment
Route::get('/lms/diagnostic-assessment', [App\Http\Controllers\lms\assessmentQuestionController::class, 'generateDiagnosticAssessment'])
    ->name('diagnostic.assessment');

// Submit Diagnostic Assessment (POST)
Route::post('/lms/submit-diagnostic-assessment', [App\Http\Controllers\lms\assessmentQuestionController::class, 'submitDiagnosticAssessment'])
    ->name('submit.diagnostic.assessment');

// Prerequisite gate status for a chapter's concepts
Route::get('/lms/chapter-gate', [App\Http\Controllers\lms\assessmentQuestionController::class, 'getChapterGate'])
    ->name('chapter.gate');

// Practice History
Route::get('/lms/practice-history', [App\Http\Controllers\lms\assessmentQuestionController::class, 'getPracticeHistory'])
    ->name('practice.history');

// Spaced Repetition
Route::get('/lms/spaced-repetition', [App\Http\Controllers\lms\assessmentQuestionController::class, 'getSpacedRepetition'])
    ->name('spaced.repetition')->middleware('api.session');

// ============================================================
// Dedicated responsive HTML viewer for AI-generated presentations, notes, activities, remedial, assessments
Route::get('/lms-content-view/{id}', [\App\Http\Controllers\api\ApiLmsCourseController::class, 'viewContent'])->whereNumber('id');
Route::get('/api/lms-content-view/{id}', [\App\Http\Controllers\api\ApiLmsCourseController::class, 'viewContent'])->whereNumber('id');

// PHASE 4: PEDAGOGY ENGINE ROUTES
// ============================================================

Route::get('/lms/pedagogy-suggested-content', [App\Http\Controllers\lms\PedagogyEngineController::class, 'getPedagogySuggestedContent'])
    ->name('pedagogy.suggested.content');

Route::post('/lms/store-suggested-content', [App\Http\Controllers\lms\PedagogyEngineController::class, 'storeSuggestedContent'])
    ->name('store.suggested.content');

Route::get('/neo4j-test', function (Neo4jService $neo4j) {
    return $neo4j->testConnection();
});

Route::get('/student-results/{stuId}', function ($stuId) {
    return view('student-result-graph', compact('stuId'));
});

Route::get('/avionics-graph', [GraphController::class, 'showAvionicsGraph']);
Route::get('/graph-view', function () {
    return view('graph-view');
});
use App\Http\Controllers\agenticAI\createAgentController;
use App\Http\Controllers\agenticAI\agentLibraryController;
use App\Http\Controllers\agenticAI\agentRunLogController;
use App\Http\Controllers\agenticAI\agentAnalyticController;
use App\Http\Controllers\agenticAI\agentReflectionController;
use App\Http\Controllers\agenticAI\agentDashboardController;
use App\Http\Controllers\agenticAI\multiAgentController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

if (isset($_REQUEST['sub_institute_id']) && $_REQUEST['sub_institute_id'] != '') {
/*    $sub_institute_id = $_REQUEST['sub_institute_id'];

    $get_general_data = general_dataModel::where(['sub_institute_id' => $sub_institute_id])->get()->toArray();

    if (count($get_general_data) > 0) {
        $loginpage_link = $get_general_data[0]['fieldvalue'];
        $loginpage_logo = $get_general_data[1]['fieldvalue'];
        $loginpage_title = $get_general_data[2]['fieldvalue'];
        $loginpage_description = $get_general_data[3]['fieldvalue'];
        $loginpage_favicon = $get_general_data[4]['fieldvalue'];
        $loginpage_backgrond = $get_general_data[5]['fieldvalue'];

        session(['loginpage_link' => $loginpage_link]);
        session(['loginpage_logo' => $loginpage_logo]);
        session(['loginpage_title' => $loginpage_title]);
        session(['loginpage_description' => $loginpage_description]);
        session(['loginpage_favicon' => $loginpage_favicon]);
        session(['loginpage_backgrond' => $loginpage_backgrond]);
    }
*/
	$sub_institute_id = $_REQUEST['sub_institute_id'];

	$get_general_data = general_dataModel::where(['sub_institute_id' => $sub_institute_id,'type' => 'cms'])->get()->toArray();

	if (count($get_general_data) > 0) {
	    foreach ($get_general_data as $data) {
	        if (isset($data['fieldvalue'])) {
	            switch ($data['fieldname']) {
	                case 'loginpage_link':
	                    session(['loginpage_link' => $data['fieldvalue']]);
	                    break;
	                case 'loginpage_logo':
	                    session(['loginpage_logo' => $data['fieldvalue']]);
	                    break;
	                case 'loginpage_title':
	                    session(['loginpage_title' => $data['fieldvalue']]);
	                    break;
	                case 'loginpage_description':
	                    session(['loginpage_description' => $data['fieldvalue']]);
	                    break;
	                case 'loginpage_favicon':
	                    session(['loginpage_favicon' => $data['fieldvalue']]);
	                    break;
	                case 'loginpage_backgrond':
	                    session(['loginpage_backgrond' => $data['fieldvalue']]);
	                    break;
	                default:
	                    // handle unknown fieldname
	                    break;
	            }
	        }
	    }
	}

} else {
}

Route::get('/', function (Request $request) {
    $user_id = $request->session()->get('user_id');
    $expire_date = $request->session()->get('expire_date');

    if (!empty($user_id) ) {
        if($expire_date == null){
            return redirect()->route('dashboard');
        }else{
            return redirect()->route('setup-institute-details');
        }
        
    } else {
        return view('login');
    }
})->name('home');

// Redeems a mobile web-handoff ticket and starts a real browser session.
// Intentionally outside the `session` middleware group: that middleware
// redirects anyone without a session to the login page, and arriving here
// without one is the whole point. See MobileWebBridgeController.
Route::get('/mobile-bridge/enter', [\App\Http\Controllers\MobileWebBridgeController::class, 'enter'])->name('mobile.bridge.enter');

//PAYROLL SYSTEM
Route::group([ 'middleware' => ['session', 'menu', 'logRoute','check_permissions']], function () {
    
    Route::get('/whatsapp-user-details', [WhatsappController::class, 'whatsapp_user_details'])->name('whatsapp_user_details.index');
    Route::get('/whatsapp-user-details/create', [WhatsappController::class, 'whatsappUserDetailsCreate'])->name('whatsapp_user_details.create');
    Route::get('/whatsapp-user-details/create/{id}', [WhatsappController::class, 'whatsappUserDetailsCreate']);
    Route::post('/whatsapp-user-details/store', [WhatsappController::class, 'whatsappUserDetailsStore'])->name('whatsapp_user_details.store');
    Route::delete('/whatsapp-user-details/destroy/{id}', [WhatsappController::class, 'whatsappUserDetailsDestroy'])->name('whatsapp_user_details.destroy');

    Route::get('/whatsapp-send-messages', [WhatsappController::class, 'whatsapp_send_messages'])->name('whatsapp_send_messages.index');
    Route::get('/whatsapp-send-messages/create', [WhatsappController::class, 'index'])->name('whatsapp_send_message.create');
    Route::get('/whatsapp-send-messages/add', [WhatsappController::class, 'create'])->name('send_whatsapp_message.create');

    Route::get('/whatsapp-send-messages/create/{id}', [WhatsappController::class, 'whatsappSendMessageCreate']);
    Route::post('/whatsapp-send-messages/store', [WhatsappController::class, 'whatsappSendMessageStore'])->name('send_whatsapp_message.store');
    Route::post('/whatsapp-send-reply-messages/store', [WhatsappController::class, 'whatsappSendReplyMessageStore'])->name('send_whatsapp_reply_message.store');

    Route::delete('/whatsapp-send-messages/destroy/{id}', [WhatsappController::class, 'whatsappSendMessageDestroy'])->name('whatsapp_send_message.destroy');
    Route::get('/whatsapp-sent-generate-report', [WhatsappController::class, 'whatsappSentGenerateReport'])->name('whatsapp_send_messages.generate_report');
    Route::post('/whatsapp-sent-generate-show-report', [WhatsappController::class, 'whatsappSentGenerateReportDetails'])->name('whatsapp_sent_generate_report_details');
Route::get('/whatsapp-show-reply/{wid}', [WhatsappController::class, 'whatsappShowReply'])->name('whatsapp_show_reply');

    Route::resource('sqaa_master', sqaa_controller::class);
    Route::resource('sqaa_score_report', sqaaScoreReportController::class);
    Route::resource('sqaa_report_master', sqaaReportController::class);
    Route::get('sqaa_document_report', [sqaaReportController::class,'sqaaDocReport'])->name('sqaa_document_report.index');
    Route::get('sqaa_report_master/{id}/edit', [sqaaReportController::class, 'edit'])->name('sqaa_report_master.edit');
    Route::put('sqaa_report_master/{id}', [sqaaReportController::class, 'update'])->name('sqaa_report_master.update');
    Route::get('setup-institute-details', [dashboardController::class, 'setup_details'])->name('setup-institute-details');

    Route::get('get-level', [sqaa_controller::class,'get_level'])->name('get-level'); 
    Route::get('gen-pdf', [sqaa_controller::class,'edit_gen_pdf'])->name('gen-pdf');
    Route::post('gen-pdf-down', [sqaa_controller::class,'edit_gen_pdf'])->name('gen-pdf-down');    
    Route::post('unlink-file', [sqaa_controller::class,'unlink_file'])->name('unlink-file');
    
    Route::POST('download-pdf', [sqaa_controller::class,'generatePdf'])->name('download-pdf');     
    
    Route::resource('questionExcelDownload', questionExcelDownloadController::class);
    Route::get('check_multilogin', [loginController::class,'check_multilogins'])->name('check_multilogin');
    
});

Route::middleware(['session', 'check_permissions'])->group(function () {
    Route::get('/import-data',[ImportController::class,'getImport'])->name('import.data');
    Route::get('/marks-import',[ImportController::class,'Import']);
    Route::post('/custom_import_parse', [ImportController::class,'customParseImport'])->name('custom_import_parse');
    Route::post('/import_parse', [ImportController::class,'parseImport'])->name('import_parse');
    Route::post('/import_parse_fields', [ImportController::class,'matchFields'])->name('update.match_fields');
    Route::post('/import_process', [ImportController::class,'processImport'])->name('import_process');
});

Route::any('/knowledge-base', [dashboardController::class, 'knowledge_base'])->name('knowledge_base')->middleware('session', 'menu');

Route::any('/knowledge-base-detail/{id}/{title}', [dashboardController::class, 'knowledge_base_detail'])->name('knowledge_base_detail')->middleware('session', 'menu');

Route::get('dashboard', [dashboardController::class, 'index'])->name('dashboard')->middleware('session', 'menu', 'logRoute');
Route::get('dashboard/communication-details', [dashboardController::class, 'getCommunicationDetails'])->name('dashboard.communication.details')->middleware('session');
// add by uma 
Route::resource('norm-clature', normClatureController::class)->middleware('session');
Route::resource('add-institute-details', institute_detail::class)->middleware('session');

// From Build
Route::get('formbuilder/list', [UserFormbuilderController::class, 'index'])->name('formbuild.list')->middleware('session', 'menu', 'logRoute');
Route::get('formbuilder/create', [UserFormbuilderController::class, 'formbuilder'])->name('formbuild.create')->middleware('session', 'menu', 'logRoute');
Route::post('saveformbuild/{id?}', [UserFormbuilderController::class, 'saveformbuilder'])->name('saveformbuild')->middleware('session', 'menu', 'logRoute');
Route::get('formbuilder/edit/{id?}', [UserFormbuilderController::class, 'editformbuilder'])->name('formbuild.edit')->middleware('session', 'menu', 'logRoute');
Route::get('formbuilder/delete/{id?}', [UserFormbuilderController::class, 'deleteformbuilder'])->name('formbuild.delete')->middleware('session', 'menu', 'logRoute');
Route::get('getformbuilder/{name?}', [UserFormbuilderController::class, 'getformbuilder'])->name('getformbuild');
Route::get('apiGetformbuilder/{name?}', [UserFormbuilderController::class, 'Apigetformbuilder'])->name('getformbuild');

# submit form
Route::post('submit_form_data', [UserFormbuilderController::class, 'submitFrom'])->name('submit_form_data');

# view form
Route::get('view_form/{id}/{chapter_id?}', [UserFormbuilderController::class, 'viewForm'])->name('view_form');

# Display form view table
Route::get('displayForm', [UserFormbuilderController::class, 'displayFormDataRecord']);

//End From Build

Route::get('chart_dashboard', [dashboardController::class, 'chart'])->name('chart_dashboard')->middleware('session', 'menu', 'logRoute');

Route::get('schoolList', [dashboardController::class, 'schoolList'])->name('schoolList');

Route::get('siteMap', [dashboardController::class, 'siteMap'])->name('siteMap')->middleware('session', 'menu', 'logRoute');

Route::any('login', [loginController::class, 'index'])->name('login');
Route::any('signup', [signupController::class, 'index'])->name('signup')->middleware('throttle:20,1');
//Route::get('aftersignuplogin', 'loginController@aftersignuplogin');

Route::any('superAdmin', [superAdminController::class, 'index'])->name('superAdmin')->middleware(['session', 'super.admin']);
Route::post('superAdmin-store', [superAdminController::class, 'store'])->name('superAdmin.store')->middleware(['session', 'super.admin']);

Route::any('ajaxMenuSession', [loginController::class, 'ajaxMenuSession'])->name('ajaxMenuSession');

Route::any('/logout', [loginController::class, 'logout']);

Route::any('/profileAPI', [loginController::class, 'profileAPI'])->middleware('session');

Route::any('/tourUpdate', [tourController::class, 'index'])->name('tourUpdate');

Route::get('/implementation', [tourController::class, 'implementation'])->name('implementation')->middleware('session', 'menu', 'logRoute');
Route::get('/Onboarding', [tourController::class, 'Onboarding'])->name('Onboarding')->middleware('session', 'menu', 'logRoute');
Route::get('/implementation_1', [tourController::class, 'implementation_1'])->name('implementation_1')->middleware('session', 'menu', 'logRoute');
Route::get('/implementation_2', [tourController::class, 'implementation_2'])->name('implementation_2')->middleware('session', 'menu', 'logRoute');
Route::get('/skip_implementation', [tourController::class, 'skipImplementation'])->name('skip_implementation')->middleware('session', 'menu', 'logRoute');

Route::get('ajax_SaveDynamicDashboardMenu', [dashboardSettingController::class, 'ajax_SaveDynamicDashboardMenu'])->name('ajax_SaveDynamicDashboardMenu');

// Harshad Start
Route::group(['prefix' => 'student', 'middleware' => ['session', 'menu', 'logRoute','check_permissions']], function () {
    Route::get('studentresult', [TemplateResult::class, 'index']);
    Route::post('studentresult_show', [TemplateResult::class, 'show_result'])->name('studentresult.show');
    Route::get('result_show/{arr?}', [TemplateResult::class, 'result_show'])->name('result.show');
});
// Harshad End


Route::group(['prefix' => 'school_setup', 'middleware' => ['session', 'menu', 'logRoute','check_permissions']], function () {
    Route::resource('add_school', schoolController::class);
    Route::resource('std_div_map', std_divController::class);
    Route::resource('division_capacity_master', divisionCapacityMasterController::class);
    Route::resource('subject_master', subject1Controller::class);
    Route::resource('chapter_master', chapterController::class);
    Route::get('ajax_StandardwiseSubject', [chapterController::class, 'StandardwiseSubject'])->name('ajax_StandardwiseSubject');
    Route::resource('topic_master', topicController::class);
    Route::resource('sub_std_map', sub_std_mapController::class);
    Route::resource('period_master', periodController::class);
    Route::resource('map_teacher', mapTeacherController::class);

    Route::get('ajax_wk_modulewise_fields', [workflowController::class, 'wk_modulewise_fields'])->name('ajax_wk_modulewise_fields');
    Route::post('ajax_wk_savemail', [workflowController::class, 'wk_savemail'])->name('ajax_wk_savemail');
    Route::post('ajax_wk_saveupdatequery', [workflowController::class, 'wk_saveupdatequery'])->name('ajax_wk_saveupdatequery');
    Route::post('ajax_wk_savesms', [workflowController::class, 'wk_savesms'])->name('ajax_wk_savesms');

    Route::resource('batch_master', batchController::class);
    Route::post('ajaxdestroybatch_master', [batchController::class, 'ajaxdestroy'])->name('ajaxdestroybatch_master');
    Route::get('ajax_StandardwiseDivision', [batchController::class, 'StandardwiseDivision'])->name('ajax_StandardwiseDivision');

    Route::resource('timetable', timetableController::class);
    Route::get('ajax_AcademicwiseStandard', [timetableController::class, 'AcademicwiseStandard'])->name('ajax_AcademicwiseStandard');
    Route::post('ajax_getTimetable', [timetableController::class, 'getTimetable'])->name('ajax_getTimetable');

    Route::post('insert_data', [subject1Controller::class, 'insert_data'])->name('insert_data');

    // Route::post('/school_setup/subject_master/insert_data','school_setup\subject1Controller@insert_data');

    Route::resource('classwisetimetable', classwisetimetableController::class);
    Route::post('ajax_getClasswiseTimetable', [classwisetimetableController::class, 'getClasswiseTimetable'])
        ->middleware('api.session')
        ->name('ajax_getClasswiseTimetable');
    Route::post('ajax_getClasswiseTimetableApi', [classwisetimetableController::class, 'getClasswiseTimetableApi'])
        ->middleware('api.session')
        ->name('ajax_getClasswiseTimetableApi');
    Route::get('ajax_Batch_Timetable', [timetableController::class, 'getBatchTimetable'])->name('ajax_Batch_Timetable');

    Route::get('ajax_New_Standard_Div', [timetableController::class, 'getNewStandardDiv'])->name('ajax_New_Standard_Div');

    Route::get('ajax_Delete_Timetable', [timetableController::class, 'deleteTimetable'])->name('ajax_Delete_Timetable');

    Route::get('ajax_Mapping_Teachers', [timetableController::class, 'getMappingTeachers'])->name('ajax_Mapping_Teachers');

    // New JSON API endpoints backing the Next.js Create Timetable page.
    Route::post('ajax_getTimetableSections', [timetableController::class, 'getSectionsApi'])
        ->middleware('api.session')->name('ajax_getTimetableSections');
    Route::post('ajax_getTimetableStandards', [timetableController::class, 'getStandardsApi'])
        ->middleware('api.session')->name('ajax_getTimetableStandards');
    Route::post('ajax_getTimetableDivisions', [timetableController::class, 'getDivisionsApi'])
        ->middleware('api.session')->name('ajax_getTimetableDivisions');
    Route::post('ajax_getTimetableGrid', [timetableController::class, 'getTimetableGridApi'])
        ->middleware('api.session')->name('ajax_getTimetableGrid');
    Route::post('ajax_saveTimetableEntry', [timetableController::class, 'saveTimetableEntryApi'])
        ->middleware('api.session')->name('ajax_saveTimetableEntry');
    Route::post('ajax_deleteTimetableEntry', [timetableController::class, 'deleteTimetableEntryApi'])
        ->middleware('api.session')->name('ajax_deleteTimetableEntry');

    Route::resource('proxy_master', proxyController::class);

    Route::post('ajax_getproxyperiod', [proxyController::class, 'getproxyperiod'])->name('ajax_getproxyperiod');
    Route::resource('facultywisetimetable', facultywisetimetableController::class);
    Route::post('ajax_getFacultywiseTimetable', [facultywisetimetableController::class, 'getFacultywiseTimetable'])
        ->middleware('api.session')
        ->name('ajax_getFacultywiseTimetable');
    Route::post('ajax_getFacultywiseTimetableApi', [facultywisetimetableController::class, 'getFacultywiseTimetableApi'])
        ->middleware('api.session')
        ->name('ajax_getFacultywiseTimetableApi');

    Route::resource('proxy_report', proxyReportController::class);
    Route::post('ajax_getproxyreport', [proxyReportController::class, 'getproxyreport'])->name('ajax_getproxyreport');

    Route::resource('todays_proxy_report', todaysproxyReportController::class);

    Route::resource('classteacher', classteacherController::class);
    Route::resource('classteacherReport', classteacherReportController::class);

    Route::resource('teachertransfer', teachertransferController::class);

    Route::resource('teacher_daily_report', teacherdailyReportController::class);
    Route::post('ajax_getTeacherDailyReport', [teacherdailyReportController::class, 'getTeacherDailyReport'])->name('ajax_getTeacherDailyReport');

    Route::resource('lessonplanning', lessonplanningController::class);
    Route::get('ajax_getlp_subject', [lessonplanningController::class, 'getSubjectData'])->name('ajax_getlp_subject');
    Route::get('ajax_getlp_division', [lessonplanningController::class, 'getDivisionData'])->name('ajax_getlp_division');

    Route::resource('lessonplanningReport', lessonplanningReportController::class);

    Route::get('google-analytics-summary', array('as' => 'google-analytics-summary', 'uses' => 'school_setup\HomeController@getAnalyticsSummary'));

    Route::Resource('used_storage_graph', used_storage_graphController::class);

    Route::Resource('subject_elective', subjectElectiveController::class);   
    Route::get('optional_subject', [subjectElectiveController::class,'getOptionalSubject'])->name('optional_subject');   

    Route::resource('document_standard_mapping', docStdMappingController::class);

});
Route::post('get_proxy_master', [proxyController::class, 'getproxydata']);
Route::get('school_setup/ajax_getTeacherDailyDetailsReport', [teacherdailyReportController::class, 'getTeacherDailyDetailsReport'])->name("ajax_getTeacherDailyDetailsReport");

Route::post('/teacherTimetableAPI', [facultywisetimetableController::class, 'teacherTimetableAPI']);
Route::post('/studentTimetableAPI', [classwisetimetableController::class, 'studentTimetableAPI']);

Route::get('ajax_load_rightSideMenu', [AJAXController::class, 'ajax_load_rightSideMenu'])->name('ajax_load_rightSideMenu');
Route::get('ajax_load_helpguide', [AJAXController::class, 'ajax_load_helpguide'])->name('ajax_load_helpguide');

Route::post('ajax_sendmail', [AJAXController::class, 'ajax_sendmail'])->name('ajax_sendmail');

Route::post('collectsct', [AJAXController::class, 'collectsct'])->name('collectsct');

Route::get('studentLists', [AJAXController::class, 'studentLists'])->name('studentLists');

Route::get('ckeditor/create', [CkeditorFileUploadController::class, 'create'])->name('ckeditor.create')->middleware('session');
Route::post('ckeditor', [CkeditorFileUploadController::class, 'store'])->name('uploadimage')->middleware('session');

// Route::get('exception/index', 'ExceptionController@index');

//Auth::routes();

// Route::get('/home', 'HomeController@index')->name('home');

// Forgot Password Routes
Route::get('forget-password', [ForgotPasswordController::class, 'showForgetPasswordForm'])->name('forget.password.get');
Route::post('forget-password', [ForgotPasswordController::class, 'submitForgetPasswordForm'])->name('forget.password.post')->middleware('throttle:5,1');
Route::get('reset-password/{token}/{email}', [ForgotPasswordController::class, 'showResetPasswordForm'])->name('reset.password.get');
Route::post('reset-password', [ForgotPasswordController::class, 'submitResetPasswordForm'])->name('reset.password.post')->middleware('throttle:10,1');


Route::post('NewLMS_temp_signup', [NewLMS_ApiController::class, 'NewLMS_temp_signup'])->name("NewLMS_temp_signup")->middleware('throttle:20,1');
Route::post('NewLMS_signup', [NewLMS_ApiController::class, 'NewLMS_signup'])->name("NewLMS_signup")->middleware('throttle:20,1');
Route::get('Resend_otp', [NewLMS_ApiController::class, 'Resend_otp'])->name("Resend_otp")->middleware('throttle:3,10');
Route::post('preload-institute', [NewLMS_ApiController::Class, 'Preload_institute'])->name("preload-institute")->middleware('throttle:20,1');
Route::post('add-institute', [NewLMS_ApiController::Class, 'add_institute'])->name("add-institute")->middleware('throttle:20,1');

Route::post('NewLMS_temp_signup_student', [NewLMS_StudentApiController::class, 'NewLMS_temp_signup_student'])->name("NewLMS_temp_signup_student")->middleware('throttle:20,1');
Route::post('NewLMS_signup_student', [NewLMS_StudentApiController::class, 'NewLMS_signup_student'])->name("NewLMS_signup_student")->middleware('throttle:20,1');


Route::get('get_trizStandard', [signupController::class, 'get_trizStandard'])->name("get_trizStandard");

Route::post('searching_menu', [AJAXController::class, 'searchMenu'])->name("searching_menu");
Route::post('get_search_url', [AJAXController::class, 'get_search_url'])->name("get_search_url")->middleware('session');


// send birthday notification
Route::get('send_birthday_notification',
    [send_birthday_notification_controller::class, 'send_birthday_notification'])->name('send_birthday_notification')->middleware('throttle:2,60');

// Question Wise Report
Route::get('/questionReport', [questionWiseReportController::class, 'index'])->name('question_wise_report');
Route::post('/show_question_wise_report',
    [questionWiseReportController::class, 'show_question_wise_report'])->name('show_question_wise_report');

// Admin Authorization (Show Result)
Route::GET('result_admin_permission', 'result\result_admin_permission\ResultAdminPermissionController@index')->name('result_admin_permission');
Route::POST('show_result_admin_permission', 'result\result_admin_permission\ResultAdminPermissionController@show_result_admin_permission')->name('show_result_admin_permission');
Route::POST('allow_admin_permission', 'result\result_admin_permission\ResultAdminPermissionController@allow_admin_permission')->name('allow_admin_permission');


// create result excel
Route::get('download_create_result', 'result\MarkUploadController@index');
Route::post('generate_create_result_excel', 'result\MarkUploadController@create')->name('create-excel');
Route::get('upload_create_result', 'result\MarkUploadController@store')->name('upload_create_result');

// Frontend-polled (user checks their own payment's status) - needs `session`
// so check_permissions sees a real, JWT-hydrated identity for type=API calls.
Route::get('fetch_payment_status', 'fees\online_fees\online_fees_collect_controller@razorpay_fetch_payment_status')->middleware(['session', 'check_permissions']);
Route::get('icici_fetch_payment_status', 'fees\online_fees\online_fees_collect_controller@icici_fetch_payment_status')->middleware(['session', 'check_permissions']);
Route::get('hdfc_fetch_payment_status', 'fees\online_fees\online_fees_collect_controller@hdfc_fetch_payment_status')->middleware(['session', 'check_permissions']);
Route::get('payphi_fetch_payment_status', 'fees\online_fees\online_fees_collect_controller@payphi_fetch_payment_status')->middleware(['session', 'check_permissions']);
Route::get('orange_pg_fetch_payment_status', 'fees\online_fees\online_fees_collect_controller@orange_pg_fetch_payment_status')->middleware(['session', 'check_permissions']);
Route::group(['middleware' => ['session', 'menu', 'logRoute','check_permissions']], function () {
    Route::resource('leave-type', LeaveTypeController::class);
    Route::resource('holiday', HolidayController::class);
    Route::resource('leave-apply', ApplyLeaveController::class);
    Route::post('/get-employees', [ApplyLeaveController::class, 'getEmployees'])->name('get-employees');
    Route::get('my-leave', [ApplyLeaveController::class,'myLeave'])->name('my-leave');
    Route::post('my-leave-update', [ApplyLeaveController::class,'updateLeave'])->name('my_leave_update');
    Route::get('get-leave', [ApplyLeaveController::class,'getYearwiseleave'])->name('get-leave');
    Route::get('import-leave', [ApplyLeaveController::class,'importLeave'])->name('import-leave');
    Route::post('import-leave', [ApplyLeaveController::class,'importOldLeave'])->name('import-leave');
    Route::get('holiday.weekdays', [HolidayController::class,'getWeekdays'])->name('holiday.weekdays');
    Route::post('holiday.weekdays', [HolidayController::class,'storeWeekdays'])->name('holiday.weekdays');
    
    //Get Holiday Ajax
    Route::get('/getHolidays',[ApplyLeaveController::Class,'getHolidays'])->name('getHolidays');

    //Leave Authorisation
    Route::resource('leave-authorisation', LeaveAuthorisationController::class);
    Route::post('show-leave-authorisation', [LeaveAuthorisationController::class,'leaveAuthorisation'])->name('leave.authorisation.index');
    Route::post('leave-authorisation-store', [LeaveAuthorisationController::class,'leaveAuthorisationStore'])->name('leave.authorisation.store');

    //Leave Report
    Route::get('leave-report', [LeaveReportController::class,'leaveReport'])->name('leave.report');
    Route::post('leave-report-show', [LeaveReportController::class,'leaveReportShow'])->name('leave.report.show');
    Route::post('/get-emp-list', [LeaveReportController::class, 'getEmpLists'])->name('get-emp-list');

    //Leave Summary Report
    Route::get('leave-summary-report', [LeaveSummaryReportController::class,'leaveSummaryReport'])->name('leave.summary.report');
    Route::post('leave-summary-report-show', [LeaveSummaryReportController::class,'leaveSummaryReportShow'])->name('leave.summary.report.show');
    Route::post('/emp-list', [LeaveSummaryReportController::class, 'EmpLists'])->name('emp-list');
    Route::get('leave-summary-report/create', [LeaveSummaryReportController::class,'leaveSummaryReportShow'])->name('leavesummary.create');
    Route::get('leave-list', [LeaveSummaryReportController::class,'leaveLists'])->name('leavelist');

    Route::resource('books', BookController::class);
    Route::post('books/check-title', [BookController::class,'checkTitle'])->name('books.checkTitle');
    // use App\Http\Controllers\library\LostandDamage;
    Route::resource('Lost_and_Damage', LostandDamage::class);
    Route::resource('item_verification_status', itemVerificationController::class); 
    Route::resource('scan_books', itemScanController::class); 
    Route::get('scan_books_remarks', [itemScanController::class,'remarksIndex'])->name('scan_books_remarks.index');
    Route::post('scan_books_remarks/store', [itemScanController::class,'remarksStore'])->name('scan_books_remarks.store');
    Route::get('verified_book_report', [itemScanController::class,'verifiedReport'])->name('verified_report.index');
    Route::get('verified_book_report_pending', [itemScanController::class,'verifyPendingReport'])->name('verifiyPending_report.index');

    Route::get('books/{id}/barcode', [BookController::class,'generateBarcode'])->name('books.barcode');
    Route::get('books/{id}/reutrn', [BookController::class,'returnBook'])->name('books.return');
    Route::post('books/issue', [BookController::class,'issueBook'])->name('books.issue');
    Route::get('books.circulation', [BookController::class,'circulation'])->name('books.circulation');
    Route::get('books/{id}/item', [BookController::class,'item'])->name('books.item');
    Route::delete('books/{id}/item/delete', [BookController::class,'deleteItem'])->name('books.items.destroy');
    Route::get('quick_return', [BookController::class,'QuickReturn'])->name('quick_return.index');
    Route::post('quick_return', [BookController::class,'QuickReturnSearch'])->name('quick_return.create');    
    Route::get('check_issue', [BookController::class,'checkIssue'])->name('check_issue');
    Route::get('check_item_availability', [BookController::class,'checkItemAvailability'])->name('check_item_availability');
    // api
    Route::get('all_book_lists', [BookController::class,'allBookLists'])->name('allBookLists.index');

    Route::resource('library_report', LibraryReportController::class);
    Route::post('show_library_report', [LibraryReportController::class, 'show_library_report'])->name('show_library_report');

    Route::get('book_issue_report', [LibraryReportController::class, 'bookIssueDueReport'])->name('book_issue_report.index');
    Route::post('book_issue_report', [LibraryReportController::class, 'bookIssueDueReportCreate'])->name('book_issue_report.create');    
    
    Route::get('print_barcode', [LibraryReportController::class, 'PrintBarcode'])->name('print_barcode.index');
    Route::post('print_barcode', [LibraryReportController::class, 'PrintBarcodeCreate'])->name('print_barcode.create');
    Route::post('generateBarcodePdf', [LibraryReportController::class, 'generateBarcodePdf'])->name('generateBarcodePdf');
});

// no permission check 
Route::group(['middleware' => ['session', 'menu', 'logRoute']], function () {
    Route::get('setup-institute-details', [dashboardController::class, 'setup_details'])->name('setup-institute-details');
});
Route::group(['prefix' => 'school_setup', 'middleware' => ['session', 'menu', 'logRoute']], function () {
    Route::resource('change_password', changePasswordController::class);
    Route::resource('dashboard_setting', dashboardSettingController::class);
    Route::get('device_check', [changePasswordController::class, 'device_check'])->name('device_check');
    Route::resource('erp_status', erpstatusController::class);
    Route::resource('workflow', workflowController::class);
});

Route::get('privacyPolicy', [dashboardController::class, 'privacyPolicy'])->name('privacyPolicy');
Route::get('termAndCondition', [dashboardController::class, 'termAndCondition'])->name('termAndCondition');
Route::get('otherPolicy', [dashboardController::class, 'otherPolicy'])->name('otherPolicy');
Route::any('check_permissions',[AJAXController::class, 'check_access'])->name('check_permissions');
Route::any('check_access',[AJAXController::class, 'check_access'])->name('check_access');

Route::any('chat',[AJAXController::class, 'chat'])->name('chat')->middleware('session');
Route::post('/lms_chat', [App\Http\Controllers\lms\assessmentQuestionController::class, 'chat'])->name('lms_chat')->middleware('session');
Route::match(['get', 'post'], '/preview_distribution', [App\Http\Controllers\lms\assessmentQuestionController::class, 'previewDistribution'])->name('preview_distribution')->middleware('session');
Route::get('/assessment_question/concepts', [\App\Http\Controllers\lms\assessmentQuestionController::class, 'concepts'])->name('assessment_question.concepts');
Route::post('assessment_question/store', [\App\Http\Controllers\lms\assessmentQuestionController::class, 'store'])->name('assessment_question.store');
Route::any('geminiAI',[AJAXController::class, 'geminiAI'])->name('geminiAI')->middleware('session');
Route::get('lms_data',[AJAXController::class, 'lmsDataApi'])->name('lms_data')->middleware('api.session');
Route::get('table_data',[AJAXController::class, 'lmsDataApi'])->name('table_data')->middleware('api.session');
Route::any('python_timetable',[AJAXController::class, 'pythonTimetable'])->name('python_timetable')->middleware(['session', 'super.admin']);

// Task Management "New Assignment" modal: bare-host legacy endpoints the
// ported frontend calls via its non-`/api` webClient (see
// `app/task-management/_lib/my-tasks-api.ts`'s `legacyGet`/`legacyPostForm`
// doc-comment). `getSupervisor` mirrors hp_erp's bare `/getSupervisor`
// (AJAXController). `/task` mirrors hp_erp's bare `Route::resource('task', ...)`
// (routes/lms.php) - this target's own `taskController` is already
// registered, but only under `frontdesk/task` (routes/frontdesk.php), which
// 404s for the legacy client. Named distinctly from the `frontdesk.*`
// resource's `task.*` names so the two registrations don't collide.
Route::get('getSupervisor', [AJAXController::class, 'getSupervisor'])->name('legacy.getSupervisor')->middleware('api.session');
Route::post('task', [\App\Http\Controllers\frontdesk\taskController::class, 'store'])->name('legacy.task.store')->middleware('api.session');

// to transfer files to digital ocean
Route::post('transferDocs', [oldDocumentTransfer::class, 'storeImagesToDigitalOcean'])->middleware(['session', 'super.admin']);
Route::get('convertDoc',[oldDocumentTransfer::class, 'ConvertBinaryData'])->middleware(['session', 'super.admin']);
Route::get('transport_Onboarding', [tourController::class, 'transportOnboarding'])->name('transportOnboarding');
Route::match(['get', 'post'], '/chatbot', [ChatbotController::class, 'handle'])->middleware('session');
// 03-06-24
Route::resource('requirements', reuirementController::class)->middleware('session');
Route::get('customers_requirement', [reuirementController::class, 'ReportData'])->name('customers_requirement')->middleware(['session', 'super.admin']);
Route::post('/paraphrase',[LmsChapterController::class,'paraphraseContentAjax'])->name('paraphrase.ajax');
Route::post('/paraphrase-file', [LmsChapterController::class, 'paraphraseFile'])->name('paraphrase.file');
Route::post('/flush-session', function () {
    Session::forget('state'); 
    return response()->json(['success' => true]);
});

use App\Http\Controllers\RecommendationController;
use App\Http\Controllers\GraphControllerNew;

Route::get('/get-students', [GraphControllerNew::class, 'getStudents']);
Route::get('/get-related-data/{nodeId}', [GraphControllerNew::class, 'getRelatedData']);
Route::get('/get-chapters-for-subject/{subjectId}', [GraphControllerNew::class, 'getChaptersForSubject']);
Route::get('/get-questions-for-chapter/{chapterId}', [GraphControllerNew::class, 'getQuestionsForChapter']);
Route::get('/get-personalized-learning-path/{studentId}', [GraphControllerNew::class, 'getPersonalizedLearningPath']);
Route::get('/recommendations', [RecommendationController::class, 'getRecommendations']);
// FIXED 2026-09-04. These two resolved to `neo4jGraph\GraphController` (imported at the
// top of this file for /avionics-graph), which has neither method, so both returned 500
// to the two views that fetch them — welcomenew and newD3recommendnew.
// The root App\Http\Controllers\GraphController is the class that owns them.
Route::get('/graph-data', [\App\Http\Controllers\GraphController::class, 'getGraphData']);
Route::get('/graph-data-learning-path', [\App\Http\Controllers\GraphController::class, 'getLearningPath']);
Route::get('/welcome', function () {
    return view('welcomenew');
});
Route::get('/dashboardnew', function () {
    return view('dashboardNeo4j');
})->name('dashboardNeo4j');
Route::get('/new', function () {
    return view('newD3visuals');
});
Route::get('/dashboard_new', function () {
    return view('newD3recommend');
});
// REMOVED 2026-09-04 — Neo4jSyncController and its /sync-neo4j route are gone. It MERGEd on
// NAMES (MERGE (subject:Subject {subject: $subject})), which collapses all 56 tenants into
// shared nodes; the route had been disabled since 2026-08-10 and was never run against the
// live instance. Application writes to the graph go through App\Services\Graph (neo4j:drain).


Route::get('/ChartDashboard', function () {
    return view('reportsnew.welcome');
});


Route::view('bar-chart', 'reportsnew.charts.bar-chart')->name('bar-chart');
Route::view('bubble-chart', 'reportsnew.charts.Bubble-Chart');
Route::view('/doughnut-chart', 'reportsnew.charts.Doughnut-Chart');
Route::view('horizontal-bar-chart', 'reportsnew.charts.horizontalBar-Chart');
Route::view('polar-area-chart', 'reportsnew.charts.PolarArea-Chart');
Route::view('real-time-chart', 'reportsnew.charts.realTime-Chart');
Route::view('scatter-line-chart', 'reportsnew.charts.scatterLineChart');

use App\Http\Controllers\FeesReportController;
Route::get('/fees-report', [FeesReportController::class, 'showReport'])->middleware('check_permissions');
Route::get('/fees-collect-data-hb', [FeesReportController::class, 'gethorizontalBarChartData'])->middleware('check_permissions');
Route::get('/fees-collect-data-b', [FeesReportController::class, 'getBarChartData'])->middleware('check_permissions');
Route::get('/fees-collect-vs-breackoff', [FeesReportController::class, 'getBubbleChartData'])->middleware('check_permissions');
Route::get('/doughnut-chart-data', [FeesReportController::class, 'getDoughnutChartData'])->middleware('check_permissions');
Route::get('/real-time-chart-data', [FeesReportController::class, 'getRealTimeChartData'])->middleware('check_permissions');
Route::get('/scatter-line-chart-data', [FeesReportController::class, 'getScatterLineChartData'])->middleware('check_permissions');
Route::get('/polar-area-chart-data', [FeesReportController::class, 'getPolarAreaChartData'])->middleware('check_permissions');

// MIS Daily Summary Dashboard for Principal / Trustee / Management
use App\Http\Controllers\MIS\MisSummaryController;
Route::get('/mis-summary', [MisSummaryController::class, 'index'])->name('mis.summary')
    ->middleware(['session', 'menu', 'logRoute', 'check_permissions']);

// Today's module wise summary (Fees, Admission, Attendance, Leave, ... ) for the logged in sub-institute
use App\Http\Controllers\report\DailySummaryReportController;
Route::get('daily-summary-report', [DailySummaryReportController::class, 'index'])
    ->name('daily_summary_report')
    ->middleware('session', 'menu', 'logRoute');

use App\Models\ReportDynamic;
Route::get('/get-fields', function (Request $request) {
    $reportType = $request->query('report_type');

    if (!$reportType) {
        return response()->json([
            'x_fields' => [],
            'y_fields' => [],
        ]);
    }

    $reportDynamics = ReportDynamic::where('report_name', $reportType)->get();
    
    $xFieldsArray = [];
    $yFieldsArray = [];
    $reportName = null;
    $dataType = null;
    $sYear = null;
    $countType = null;
    foreach ($reportDynamics as $reportDynamic) {
        if (!$reportName) {
            $reportName = $reportDynamic->report_type;
            $dataType = $reportDynamic->data_type;
            $sYear = $reportDynamic->syear;
            $countType = $reportDynamic->count_type;
        }
        if (isset($reportDynamic->x_fields)) {
            $decodedXFields = json_decode($reportDynamic->x_fields, true);
            if (isset($decodedXFields['fields'])) {
                $xFieldsArray = array_merge($xFieldsArray, $decodedXFields['fields']);
            }
        }
        if (isset($reportDynamic->y_fields)) {
            $decodedYFields = json_decode($reportDynamic->y_fields, true);
            if (isset($decodedYFields['fields'])) {
                $yFieldsArray = array_merge($yFieldsArray, $decodedYFields['fields']);
            }
        }
    }

    return response()->json([
        'x_fields' => array_unique($xFieldsArray),
        'y_fields' => array_unique($yFieldsArray),
        'report_type' => $reportName,
        'data_type' => $dataType,
        'syear' => $sYear,
        'count_type' => $countType
    ]);
});

// Reading the blog is public; writing it needs a login.
// Registered first so that /blogs/create is not swallowed by the public /blogs/{blog} below.
Route::resource('blogs', BlogController::class)->except(['index', 'show'])->middleware('session');
Route::resource('blogs', BlogController::class)->only(['index', 'show']);
// REMOVED 2026-09-04 — DataMigrationController and its /migrate-data route are gone. It keyed
// nodes on NAME via Neo4jService::createOrGetNode and built OFFERS edges with unparameterised
// Cypher; the route had been disabled since 2026-08-10.
// added hills nursey hc
Route::post('getHillsHPCPDF', [AJAXController::class, 'getHillsHPCPDF'])->name('getHillsHPCPDF');

// Route::get('/my-leave', [LeaveSummaryReportController::class, 'MyLeave'])->name('my-leave');

// added by uma for agents 
Route::group(['prefix' => 'agent', 'middleware' => ['session', 'menu', 'logRoute','check_permissions']], function () {
    route::resource('create_agent', createAgentController::class);
    route::resource('agent_library', agentLibraryController::class);
    route::resource('agent_run_log', agentRunLogController::class);
    route::resource('agent_analytic', agentAnalyticController::class);
    route::resource('agent_reflection', agentReflectionController::class);
    route::resource('agent_dashboard', agentDashboardController::class);
    route::resource('multi_agent', multiAgentController::class);
});

route::get('geminiChat', [AJAXController::class, 'geminiChat'])->middleware('session');
Route::get('ajaxQuestionLists', [AJAXController::class, 'ajaxQuestionListsFunction'])->name('ajaxQuestionLists');

Route::get('/suggested-content', [palController::class, 'suggestedContent'])->name('pal.suggested.content');
Route::post('/lms/store-suggested-content', [palController::class, 'storeSuggestedContent'])->name('store.suggested.content');
Route::get('/lms/pedagogy-suggested-content', [\App\Http\Controllers\lms\pal\palController::class, 'getPedagogySuggestedContent'])->name('pal.pedagogy.suggested.content');
Route::get('/lms/misconception', [\App\Http\Controllers\lms\pal\palController::class, 'misconception'])->name('misconception');

// Set Coherence Map — the LMS (Blade) view. Renders through the same services
// the JSON API uses, so the two front-ends can never disagree about a learner's
// readiness. Scope comes from the session's institute, not the query string.
//
// `session` is not optional here. This view extends `lmslayout`, which does
//     $words = explode(" ", Session::get('name'));
//     $name_initial = strtoupper($words[0][0] . $words[1][0]);
// at line 149 — unguarded on both indexes. With no session that is a fatal
// "Uninitialized string offset 0", so an anonymous visitor got a 500 where every
// other page in this file gets a redirect. SessionMiddleware sends them to
// `home` when `user_id` is absent, which is the convention here. (Note the same
// two lines also fatal for any real user whose stored name is a single word —
// `$words[1]` does not exist. Pre-existing, affects every LMS page, not fixed
// here because it is not this feature's to change.)
//
// `menu` populates the sidebar the layout renders. It only works because
// `tblmenumaster` row 604 exists (link = 'coherence.map', parent 531 "New PAL",
// level 3, sort_order 4) alongside three `tblgroupwise_rights` rows for profiles
// 1, 5 and 2067 — the same grant the sibling PAL menus carry. MenuMiddleware
// resolves the current route name against that table and joins it to the rights
// tables, so WITHOUT both the row and the rights the page is reachable by URL
// but invisible in the navigation.
//
// `check_permissions` is deliberately off: it gates on a separate permission
// record that does not exist for this page, and adding the middleware before
// that record would lock out the very reviewers the map is built for.
Route::middleware(['session', 'menu'])->group(function () {
    Route::get('/lms/coherence-map', [\App\Http\Controllers\lms\pal\CoherenceMapWebController::class, 'index'])
        ->name('coherence.map');
    Route::post('/lms/coherence-map/answer', [\App\Http\Controllers\lms\pal\CoherenceMapWebController::class, 'answer'])
        ->name('coherence.map.answer');
    // The drawer payload for one concept — fetched on click rather than shipped
    // for all 118 concepts up front, since content and questions are most of the
    // weight and the user opens one node at a time.
    Route::get('/lms/coherence-map/concept/{conceptId}', [\App\Http\Controllers\lms\pal\CoherenceMapWebController::class, 'concept'])
        ->where('conceptId', '[0-9]+')
        ->name('coherence.map.concept');
});
Route::post('/lms/misconception/generate-content', [\App\Http\Controllers\lms\pal\palController::class, 'generateMisconceptionContent'])->name('misconception.generate.content');
Route::post('/lms/increment-content-visit', [palController::class, 'incrementContentVisit'])->name('increment.content.visit');
Route::group(['middleware' => ['session', 'menu', 'logRoute', 'check_permissions']], function () {
    Route::get('/suggested-content', [palController::class, 'suggestedContent'])->name('pal.suggested.content');
    Route::post('/lms/store-suggested-content', [palController::class, 'storeSuggestedContent'])->name('store.suggested.content');
    Route::get('/lms/pedagogy-suggested-content', [\App\Http\Controllers\lms\pal\palController::class, 'getPedagogySuggestedContent'])->name('pal.pedagogy.suggested.content');
    Route::get('/lms/misconception', [\App\Http\Controllers\lms\pal\palController::class, 'misconception'])->name('misconception');
    Route::post('/lms/misconception/generate-content', [\App\Http\Controllers\lms\pal\palController::class, 'generateMisconceptionContent'])->name('misconception.generate.content');
    Route::post('/lms/increment-content-visit', [palController::class, 'incrementContentVisit'])->name('increment.content.visit');
});
Route::get('/download-folder', [FileController::class, 'downloadFolder'])->middleware(['session', 'super.admin']);

/*
| The AI Journey console used to be served from here as a Blade page. It now lives in
| the Next.js frontend at `app/ai-journey`, which calls the same `/api/ai/*` endpoints
| this application already exposes. Laravel owns the pipeline and the API; it no longer
| renders any part of the AI surface.
|
| The CLI equivalent is unaffected: `php artisan ai:journey` still runs a whole journey
| in the terminal, which is the supported way to exercise the pipeline without a
| browser.
*/

/*
| Local development only: this machine shares the live database but not the uploaded files, so a
| `/storage/...` URL (homework papers, assignment papers, submissions) 404s here. When
| HOMEWORK_REMOTE_FILES_URL names the server that holds the files, send the browser there.
| The route is only reached when the file is not on this disk, and does nothing on a server
| where the variable is unset.
*/
Route::get('storage/{path}', function (string $path) {
    if (str_contains($path, '..')) {
        abort(404);
    }

    // An assignment points at "QuestionPaper/{paper}_{school}_{year}.pdf" the moment it is created,
    // but that PDF is only written when somebody generates it, so the download 404'd on every
    // server. Build it on first request, from the stored paper, and serve it.
    if (preg_match('#^QuestionPaper/(\d+)_(\d+)_(\d+)\.pdf$#', $path, $m)) {
        $paper = \App\Models\lms\questionpaperModel::where('id', (int) $m[1])
            ->where('sub_institute_id', (int) $m[2])
            ->where('syear', (int) $m[3])
            ->first(['id', 'sub_institute_id', 'syear', 'paper_name', 'paper_desc', 'question_ids']);

        if ($paper) {
            $existingFile = null;
            foreach ([public_path('storage/' . $path), storage_path('app/public/' . $path)] as $candidate) {
                if (is_file($candidate)) {
                    $existingFile = $candidate;
                    break;
                }
            }

            if ($existingFile === null || \App\Services\Lms\QuestionPaperPdfRenderer::needsRegeneration($paper, $existingFile)) {
                try {
                    (new \App\Http\Controllers\lms\questionpaperController())->generatePDF([
                        'sub_institute_id' => $paper->sub_institute_id,
                        'syear' => $paper->syear,
                    ], $paper->id);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Question paper PDF could not be generated on request', [
                        'paper_id' => $paper->id,
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            foreach ([public_path('storage/' . $path), storage_path('app/public/' . $path)] as $file) {
                if (is_file($file)) {
                    return response()->file($file, ['Content-Type' => 'application/pdf']);
                }
            }
        }
    }

    $base = rtrim((string) config('ai.homework_remote_files_url', ''), '/');

    if ($base === '') {
        abort(404);
    }

    return redirect()->away($base . '/storage/' . implode('/', array_map('rawurlencode', explode('/', $path))));
})->where('path', '.*');

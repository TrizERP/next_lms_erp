<?php

use App\Http\Controllers\api\apiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\settings\instituteDetailController;
use App\Http\Controllers\neo4jGraph\StudentResultGraphController;
use App\Http\Controllers\StudentGraphController;
use App\Http\Controllers\api\ApiLoginController;
use App\Http\Controllers\api\MenuRightsController;
use App\Http\Controllers\api\ApiLmsCourseController;
use App\Http\Controllers\api\ApiQuestionBankController;
use App\Http\Controllers\api\ApiQuestionPaperController;
use App\Http\Controllers\api\AiSopGenerationController;
use App\Http\Controllers\api\AiPlatformController;
use App\Http\Controllers\api\admissionEnquiryAPIController;
use App\Http\Controllers\api\onlineAdmissionConfirmAPIController;
use App\Http\Controllers\api\admissionRegistrationAPIController;
use App\Http\Controllers\api\ClassTeacherApiController;
use App\Http\Controllers\api\AcademicSetupApiController;
use App\Http\Controllers\api\TransportationApiController;
use App\Http\Controllers\api\GeneralSetupApiController;
use App\Http\Controllers\api\AssessmentBlueprintApiController;
use App\Http\Controllers\api\ExamEvaluationApiController;
use App\Http\Controllers\api\QuestionPaperTemplateApiController;
use App\Http\Controllers\api\TeacherDailyReportApiController;
use App\Http\Controllers\api\UserLogReportApiController;
use App\Http\Controllers\api\InventoryApiController;
use App\Http\Controllers\fees\fees_cancel\feesCancelController;
use App\Http\Controllers\fees\fees_circular\feesCircularController;
use App\Http\Controllers\fees\fees_circular\feesCircularMasterController;
use App\Http\Controllers\api\FeesDashboardApiController;
use App\Http\Controllers\api\ModuleDashboardApiController;
use App\Http\Controllers\api\RoleDashboardApiController;
use App\Http\Controllers\api\RoleWorkspaceApiController;
use App\Http\Controllers\api\DashboardAssistantApiController;
use App\Http\Controllers\api\AdmissionsDashboardApiController;
use App\Http\Controllers\api\StudentsDashboardApiController;
use App\Http\Controllers\api\LibraryDashboardApiController;
use App\Http\Controllers\api\HostelDashboardApiController;
use App\Http\Controllers\api\TransportationDashboardApiController;
use App\Http\Controllers\api\FeesRefundApiController;
use App\Http\Controllers\api\TeacherAssignmentMobileApiController;
use App\Http\Controllers\api\TeacherTimetableApiController;
use App\Http\Controllers\api\TeacherFeeDuesApiController;
use App\Http\Controllers\api\TeacherIcardApiController;
use App\Http\Controllers\api\UserDashboardPreferenceApiController;


// Student Assessment API - Get student assessment data with scores and levels
Route::middleware('api.session')->get('/student-assessment', [StudentGraphController::class, 'getStudentAssessment']);
Route::middleware('api.session')->group(function () { Route::post('teacher/assignments/standards', [TeacherAssignmentMobileApiController::class, 'standards']); Route::post('teacher/assignments/divisions', [TeacherAssignmentMobileApiController::class, 'divisions']); });

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('api.session')->get('/student-results/{stuId}/graph', [StudentResultGraphController::class, 'show']);

// Browser-based monitoring for online LMS exam attempts. Student writes are
// bound to the identity hydrated from the verified JWT; operational reads are
// restricted to staff accounts.
Route::middleware('api.session')->prefix('exam-proctoring')->group(function () {
    Route::post('sessions', [\App\Http\Controllers\api\ExamProctoringApiController::class, 'start']);
    Route::post('sessions/{sessionId}/events', [\App\Http\Controllers\api\ExamProctoringApiController::class, 'recordEvent']);
    Route::put('sessions/{sessionId}/draft', [\App\Http\Controllers\api\ExamProctoringApiController::class, 'saveDraft']);
    Route::get('sessions/{sessionId}/heartbeat', [\App\Http\Controllers\api\ExamProctoringApiController::class, 'heartbeat']);
    Route::post('sessions/{sessionId}/submit', [\App\Http\Controllers\api\ExamProctoringApiController::class, 'submit']);
    Route::post('sessions/{sessionId}/complete', [\App\Http\Controllers\api\ExamProctoringApiController::class, 'complete']);
});
Route::middleware(['api.session', 'staff.only'])->prefix('exam-proctoring')->group(function () {
    Route::get('sessions', [\App\Http\Controllers\api\ExamProctoringApiController::class, 'index']);
    Route::get('sessions/{sessionId}/events', [\App\Http\Controllers\api\ExamProctoringApiController::class, 'events']);
});

Route::post('whats-send-app',function (Request $request) {
    \Illuminate\Support\Facades\Log::info(json_encode($request->all()));
})->middleware('webhook.secret');

Route::post('whats-comming-app',function (Request $request) {
    \Illuminate\Support\Facades\Log::info(json_encode($request->all()));
})->middleware('webhook.secret');

Route::post('update-message',[\App\Http\Controllers\WhatsappController::class,'updateDeliveryStatus'])->middleware('webhook.secret');
Route::post('incoming-message',[\App\Http\Controllers\WhatsappController::class,'incomingMessage'])->middleware('webhook.secret');


Route::controller(apiController::class)->group(function () {
    // Credential and OTP endpoints get a tight per-IP limit on top of the global one, so a
    // 4-6 digit OTP or a password cannot be brute-forced at 1000 attempts a minute.
    Route::post('login', 'login')->middleware('throttle:20,1');
    Route::post('login_hills', 'login_hills')->middleware('throttle:20,1');
    Route::post('check_otp', 'check_otp')->middleware('throttle:10,1');
    Route::post('homescreen', 'homescreen');
    Route::post('teacherlogin', 'teacherlogin')->middleware('throttle:20,1');
    Route::post('teacher_check_otp', 'teacher_check_otp')->middleware('throttle:10,1');
    Route::post('playscreen', 'playscreen');
    Route::post('homescreen', 'homescreen');
    Route::post('gcm_insert', 'gcm_insert');
    // testkey mints a validly signed JWT for a fixed payload with no credentials, which every
    // controller that only checks the signature would accept. Never register it outside dev.
    if (app()->environment(['local', 'testing'])) {
        Route::get('testkey', 'testkey');
    }
});

Route::post('api-login', [ApiLoginController::class, 'login'])->middleware('throttle:20,1')->name('api.api-login');

// Mobile number + mPIN / biometric sign-in for the app (the web login above is untouched). Every route has its
// own throttle bucket; the mPIN itself is also locked per number after repeated failures (see the controller).
Route::prefix('mobile-auth')->controller(\App\Http\Controllers\api\MobileAuthController::class)->group(function () {
    Route::post('status', 'status')->middleware('throttle:30,1,mauth-status');
    Route::post('otp/send', 'sendOtp')->middleware('throttle:6,1,mauth-otp-send');
    Route::post('otp/verify', 'verifyOtp')->middleware('throttle:10,1,mauth-otp-verify');
    Route::post('pin/set', 'setPin')->middleware('throttle:10,1,mauth-pin-set');
    Route::post('pin/login', 'pinLogin')->middleware('throttle:20,1,mauth-pin-login');
    Route::post('device/register', 'registerDevice')->middleware('throttle:10,1,mauth-device-register');
    Route::post('device/login', 'deviceLogin')->middleware('throttle:20,1,mauth-device-login');
    Route::post('device/revoke', 'revokeDevice')->middleware('throttle:10,1,mauth-device-revoke');
    Route::post('select', 'select')->middleware('throttle:30,1,mauth-select');
    // Switching profile while signed in: the caller is the verified token (api.session), not a ticket.
    Route::post('profiles', 'profiles')->middleware(['api.session', 'throttle:30,1,mauth-profiles']);
    Route::post('switch', 'switchProfile')->middleware(['api.session', 'throttle:20,1,mauth-switch']);
});
Route::get('academic-terms', [ApiLoginController::class, 'academicTerms'])->name('api.academic-terms');
// Isolated mobile Own Profile API; legacy profile controllers are unchanged.
Route::middleware('api.session')->get('own-profile', [\App\Http\Controllers\api\OwnProfileApiController::class, 'show']);
// Native mobile shell bootstrap: identity + role menu, all derived from the JWT.
Route::middleware('api.session')->get('mobile/bootstrap', [\App\Http\Controllers\api\MobileBootstrapApiController::class, 'show']);
// The app reports which screens fell back to a legacy call (one log line each; see the controller).
Route::middleware(['api.session', 'throttle:60,1,mobile-client-log'])->post('mobile/client-log', [\App\Http\Controllers\api\MobileClientLogApiController::class, 'store']);
// Menus ticked "Mobile" in web Roles & Access (tblgroupwise_rights / tblindividual_rights .is_mobile).
Route::middleware('api.session')->get('mobile/role-menu', [\App\Http\Controllers\api\MobileRoleMenuApiController::class, 'show']);

// Exchanges the app's JWT for a single-use ticket that opens an ERP web page
// already logged in, for menu rows whose render_type is 'webview'.
// `api.session` validates the JWT and hydrates the session the controller
// reads its identity from -- see MobileWebHandoffApiController.
Route::middleware('api.session')->post('mobile/web-handoff', [\App\Http\Controllers\api\MobileWebHandoffApiController::class, 'create']);

// Redeems a ticket for a page on a TRUSTED CROSS-ORIGIN frontend (e.g.
// lms_k12), returning its identity as JSON instead of a Laravel session
// cookie -- see MobileWebHandoffApiController's class doc. Deliberately
// outside `api.session`: the caller has no session yet, by definition. The
// ticket itself, single-use and short-lived, is what authenticates this
// call, and CORS (config/cors.php) is what lets that other origin's JS call
// it at all.
Route::get('mobile/web-handoff/claims', [\App\Http\Controllers\api\MobileWebHandoffApiController::class, 'claims']);

// Schema for a render_type = 'native_dynamic' menu row -- see
// MobileDynamicPageApiController's class doc for why only the schema is
// served here, not the page's live data.
Route::middleware('api.session')->get('mobile/dynamic-page/{pageKey}', [\App\Http\Controllers\api\MobileDynamicPageApiController::class, 'show']);

// Admin API for configuring native dynamic pages -- authored from the
// lms_k12 Next.js frontend (see MobileDynamicPageAdminApiController's class
// doc), not a Laravel Blade view.
Route::middleware('api.session')->prefix('mobile/dynamic-page-admin')->group(function () {
    Route::get('registry', [\App\Http\Controllers\api\MobileDynamicPageAdminApiController::class, 'registry']);
    Route::get('pages', [\App\Http\Controllers\api\MobileDynamicPageAdminApiController::class, 'index']);
    Route::post('pages', [\App\Http\Controllers\api\MobileDynamicPageAdminApiController::class, 'store']);
    Route::post('pages/{id}', [\App\Http\Controllers\api\MobileDynamicPageAdminApiController::class, 'update']);
    Route::post('pages/{id}/fields', [\App\Http\Controllers\api\MobileDynamicPageAdminApiController::class, 'addField']);
    Route::post('fields/{fieldId}', [\App\Http\Controllers\api\MobileDynamicPageAdminApiController::class, 'updateField']);
    Route::delete('fields/{fieldId}', [\App\Http\Controllers\api\MobileDynamicPageAdminApiController::class, 'deleteField']);
});
Route::middleware('api.session')->prefix('hrms')->group(function () {
    Route::get('today', [\App\Http\Controllers\api\HrmsMobileApiController::class, 'today']);
    Route::post('punch', [\App\Http\Controllers\api\HrmsMobileApiController::class, 'punch']);
    Route::get('attendance', [\App\Http\Controllers\api\HrmsMobileApiController::class, 'attendance']);
    Route::get('leaves', [\App\Http\Controllers\api\HrmsMobileApiController::class, 'leaves']);
});
// check_permissions reads session()->get('user_profile_id'/'sub_institute_id'/'user_id'),
// so api.session (JWT-hydrated session) must run first for type=API requests.
Route::middleware(['api.session', 'check_permissions', 'api.cache:60'])->post('fees-dashboard/summary', [FeesDashboardApiController::class, 'summary']);
// Flat "who owes money" list backing the Outstanding tile's drill-in (see
// FeesDashboardApiController@defaulters and MobileDynamicPageFieldRegistry).
Route::middleware(['api.session', 'check_permissions', 'api.cache:60'])->post('fees-dashboard/defaulters', [FeesDashboardApiController::class, 'defaulters']);
// The Fees dashboard's briefing: position, classes, pace and what to do first. Identity and tenant come from the JWT only.
Route::middleware(['api.session', 'api.cache:60'])->post('fees-dashboard/insights', [FeesDashboardApiController::class, 'insights']);
// The dashboard a module opens on from the main menu (Attendance, Exam, Time Table, Inventory ...), from that module's own read
// tools. Identity, school and year come from the JWT only; the request only names the module. Staff only.
Route::middleware(['api.session', 'staff.only', 'api.cache:60'])->post('module-dashboard/summary', [ModuleDashboardApiController::class, 'summary']);
// Module dashboards (Admissions/Students) — stateless: tenant/year travel in
// the request body and there's no permission check, so no session middleware
// is required.
Route::post('admissions-dashboard/summary', [AdmissionsDashboardApiController::class, 'summary'])->middleware(['api.session', 'api.cache:60']);
Route::post('admissions-dashboard/insights', [AdmissionsDashboardApiController::class, 'insights'])->middleware(['api.session', 'api.cache:60']);
Route::post('students-dashboard/summary', [StudentsDashboardApiController::class, 'summary'])->middleware(['api.session', 'api.cache:60']);
Route::post('students-dashboard/insights', [StudentsDashboardApiController::class, 'insights'])->middleware(['api.session', 'api.cache:60']);
Route::post('library-dashboard/summary', [LibraryDashboardApiController::class, 'summary'])->middleware(['api.session', 'api.cache:60']);
Route::post('library-dashboard/insights', [LibraryDashboardApiController::class, 'insights'])->middleware(['api.session', 'api.cache:60']);
Route::post('hostel-dashboard/summary', [HostelDashboardApiController::class, 'summary'])->middleware(['api.session', 'api.cache:60']);
Route::post('transportation-dashboard/summary', [TransportationDashboardApiController::class, 'summary'])->middleware(['api.session', 'api.cache:60']);
Route::middleware(['api.session', 'staff.only'])->get('transportation/van-summary/students/{t_id}/{t_s_id}', [\App\Http\Controllers\transportation\van_wise_students_detail\van_wise_students_detail_report_controller::class, 'studentsJson']);
// Role-based dashboards (Admin/Teacher/Student) — identity comes only from the
// JWT via ApiSessionHydrator, never from the request body, so a token cannot
// be used to fetch another role's or another user's data.
Route::middleware('api.session')->group(function () {
    Route::post('admin-dashboard/summary', [RoleDashboardApiController::class, 'adminSummary'])->middleware('api.cache:60');
    Route::post('teacher-dashboard/summary', [RoleDashboardApiController::class, 'teacherSummary'])->middleware('api.cache:60');
    Route::post('teacher-timetable/summary', [TeacherTimetableApiController::class, 'summary'])->middleware('api.cache:60');
    Route::post('teacher-fee-dues/summary', [TeacherFeeDuesApiController::class, 'summary'])->middleware('api.cache:60');
    Route::post('student-dashboard/summary', [RoleDashboardApiController::class, 'studentSummary'])->middleware('api.cache:60');
    // Principal / Clerk / Librarian / Store Keeper / Exam Dept / Trustee / Peon ... — the role
    // and its figures are decided server-side from the session, see RoleWorkspaceApiController.
    Route::post('role-workspace/summary', [RoleWorkspaceApiController::class, 'summary'])->middleware('api.cache:60');
    Route::post('role-workspace/fees', [RoleWorkspaceApiController::class, 'fees'])->middleware('api.cache:300');
    Route::post('role-workspace/find-student', [RoleWorkspaceApiController::class, 'findStudent']);
    Route::post('role-workspace/staff-search', [RoleWorkspaceApiController::class, 'staffSearch']);
    Route::post('role-workspace/follow-up', [RoleWorkspaceApiController::class, 'followUp']);
    Route::post('role-workspace/targets', [RoleWorkspaceApiController::class, 'setTarget']);
    // "Tell the dashboard what you want": a chat that shows/hides panels and adds catalog widgets, for the caller only.
    Route::post('role-workspace/assistant', [DashboardAssistantApiController::class, 'assistant'])->middleware('throttle:20,1,dashboard-assistant');
    Route::post('role-workspace/custom-widgets', [DashboardAssistantApiController::class, 'widgets']);
    Route::post('role-workspace/related', [DashboardAssistantApiController::class, 'related'])->middleware('throttle:60,1,dashboard-related');
    Route::post('role-workspace/custom-widgets/remove', [DashboardAssistantApiController::class, 'remove']);
    // Self-service "My ID card" — scoped to the caller's own user_id only,
    // see App\Http\Controllers\api\TeacherIcardApiController::mine().
    Route::post('teacher-icard/mine', [TeacherIcardApiController::class, 'mine']);
    // Per-user dashboard customisation (which KPI cards / charts the caller has
    // hidden). Owner comes from the JWT, so it never affects another user.
    Route::get('dashboard-preferences/{dashboardKey}', [UserDashboardPreferenceApiController::class, 'show'])
        ->where('dashboardKey', UserDashboardPreferenceApiController::KEY_PATTERN);
    Route::put('dashboard-preferences/{dashboardKey}', [UserDashboardPreferenceApiController::class, 'update'])
        ->where('dashboardKey', UserDashboardPreferenceApiController::KEY_PATTERN);
});
Route::middleware('api.session')->prefix('fees-refund')->group(function () {
    Route::post('search', [FeesRefundApiController::class, 'search']);
    Route::post('detail/{studentId}', [FeesRefundApiController::class, 'detail']);
    Route::post('save', [FeesRefundApiController::class, 'save']);
});

// Stateless replacements for the legacy session/Blade ERP migration modules.
// These are deliberately separate from the old controllers so the Next.js
// application never has to manufacture a Laravel session.
Route::get('migration-modules/{module}', [\App\Http\Controllers\api\MigrationModulesApiController::class, 'index']);
Route::post('migration-modules/{module}', [\App\Http\Controllers\api\MigrationModulesApiController::class, 'store']);
Route::delete('migration-modules/{module}/{id}', [\App\Http\Controllers\api\MigrationModulesApiController::class, 'destroy']);
// 12-11-2024
Route::get('crm-whatsapp', [\App\Http\Controllers\WhatsappController::class, 'whatsappCRM'])->withoutMiddleware([Authenticate::class])->name('crm-whatsapp');
Route::get('crm-whatsapp-update', [\App\Http\Controllers\WhatsappController::class, 'updateCRMWhatsappStatus'])->withoutMiddleware([Authenticate::class])->name('updateCRMWhatsappStatus');

// Meta WhatsApp Cloud API delivery receipts. Called by Meta, not by a logged-in user, so it has no session auth; it is protected
// by the verify token (GET) and the app-secret signature (POST) instead. Meta's callback URL: <app url>/api/whatsapp/webhook
Route::get('whatsapp/webhook', [\App\Http\Controllers\WhatsappWebhookController::class, 'verify'])->withoutMiddleware([Authenticate::class])->name('whatsapp.webhook.verify');
Route::post('whatsapp/webhook', [\App\Http\Controllers\WhatsappWebhookController::class, 'receive'])->withoutMiddleware([Authenticate::class])->name('whatsapp.webhook.receive');

// 27-01-2025 only for API
Route::get('/compliance/list',[instituteDetailController::class,'index']);
Route::post('/compliance/create',[instituteDetailController::class,'store']);
Route::post('/compliance/update/{id}',[instituteDetailController::class,'update']);
Route::post('/compliance/delete/{id}',[instituteDetailController::class,'destroy']);
//getmenu rights level wise
Route::post('/menu-rights', [App\Http\Controllers\api\MenuRightsController::class, 'getMenuRightsLevelWise'])->middleware('api.cache:120');
Route::get('/master-menu-rights', [App\Http\Controllers\api\MenuRightsController::class, 'getMasterMenuApi'])->middleware('api.cache:120');

// Per-action permission flags (tracker "Content & LMS Architecture" row 5 / Decision #37).
// Separate from /menu-rights on purpose: that endpoint returns WHICH MENUS EXIST
// (a GROUP_CONCAT of menu ids) and is consumed by every module's sidebar, so it cannot
// answer "may this user create content?" and must not change shape.
// Advisory only - the authoritative check is the `perm:` middleware on the write route.
Route::middleware('lms.auth')->get('/permissions', [App\Http\Controllers\api\PermissionsController::class, 'index']);

// Fees-only: the seven category tabs on the dedicated Fees page. Presentation
// grouping over the module's existing menus — see FeesMenuCategoryApiController.
// check_permissions reads session()->get('user_profile_id'/'sub_institute_id'/'user_id'),
// so api.session (JWT-hydrated session) must run first for type=API requests.
Route::middleware(['api.session', 'check_permissions'])->match(['get', 'post'], 'fees/menu-categories', [App\Http\Controllers\api\FeesMenuCategoryApiController::class, 'index']);

// Teach/Learn-only: the same category-tab pattern as Fees above, over the same
// shared tables (module_name = 'teach_learn') — see TeachLearnMenuCategoryApiController.
Route::middleware(['api.session', 'check_permissions'])->match(['get', 'post'], 'teach-learn/menu-categories', [App\Http\Controllers\api\TeachLearnMenuCategoryApiController::class, 'index']);

// Every other module's category bar, from one endpoint rather than 62 copies of
// the two routes above — see ModuleMenuCategoryApiController. The caller names the
// module by its level-2 tblmenumaster id (preferred; menu names are not unique) or
// by its slug. The registry route lists which modules have a bar at all, so the
// frontend never carries a hardcoded module list that could drift from the rows.
Route::middleware(['api.session', 'check_permissions'])->match(['get', 'post'], 'modules/menu-categories', [App\Http\Controllers\api\ModuleMenuCategoryApiController::class, 'index']);
Route::middleware(['api.session', 'check_permissions'])->match(['get', 'post'], 'modules/menu-categories/registry', [App\Http\Controllers\api\ModuleMenuCategoryApiController::class, 'registry']);

// GET is accepted alongside POST so these can be opened in a browser or curled without
// a body — the handlers read their parameters through $request->input(), which covers
// the query string as well. POST is unchanged, so existing callers are unaffected.
Route::match(['get', 'post'], 'lms-courses', [ApiLmsCourseController::class, 'index']);
Route::match(['get', 'post'], 'lms-courses/search', [ApiLmsCourseController::class, 'search']);
Route::post('lms-chapter-concepts', [ApiLmsCourseController::class, 'getChapterConcepts']);
Route::post('lms-chapters', [ApiLmsCourseController::class, 'chapters']);
Route::post('lms-chapter-content', [ApiLmsCourseController::class, 'chapterContent']);
// Dedicated responsive HTML viewer for AI-generated presentations, notes, activities, remedial, assessments
Route::get('lms-content-view/{id}', [ApiLmsCourseController::class, 'viewContent'])->whereNumber('id');
// The interactive deck behind a chapter's study-deck presentation (read-only; see StudyDeckApiController).
Route::post('lms-study-deck', [\App\Http\Controllers\api\lms\StudyDeckApiController::class, 'show']);
// The same deck's classroom PDF, scoped to the chapter, school and content item named in the request.
Route::post('lms-study-deck/pdf', [\App\Http\Controllers\api\lms\StudyDeckApiController::class, 'pdf']);
// Study-deck pictures live in the database (study_deck_images). A browser <img> cannot send a token, so the picture is
// opened by a signed address that StudyDeckImageUrls issues to a caller that already passed the deck's school check;
// `image-urls` issues the same addresses for a deck the player holds locally (it needs the caller's token).
Route::post('lms-study-deck/image-urls', [\App\Http\Controllers\api\lms\StudyDeckApiController::class, 'imageUrls']);
Route::get('study-deck/images/{id}', [\App\Http\Controllers\api\lms\StudyDeckImageController::class, 'show'])
    ->whereNumber('id')->middleware('signed:relative')->name('study-deck.image');
// The Vocabulary Class flashcard deck a chapter's Classroom Resources list opens (read-only; see VocabularyClassApiController).
Route::post('lms-vocabulary-class', [\App\Http\Controllers\api\lms\VocabularyClassApiController::class, 'show']);
// The interactive Classroom Activity a chapter's Classroom Resources list opens (read-only; see ClassroomActivityApiController).
Route::post('lms-classroom-activity', [\App\Http\Controllers\api\lms\ClassroomActivityApiController::class, 'show']);
Route::post('lms-questions', [ApiLmsCourseController::class, 'getLmsQuestions']);
Route::post('lms-question-bank', [ApiLmsCourseController::class, 'getQuestionBank']);
Route::post('lms-question-bank/create', [ApiLmsCourseController::class, 'createQuestionBank']);
Route::post('lms-question-bank/update', [ApiLmsCourseController::class, 'updateQuestionBank']);
Route::post('lms-question-bank/delete', [ApiLmsCourseController::class, 'deleteQuestionBank']);
Route::post('lms-question-bank/review', [ApiLmsCourseController::class, 'reviewQuestionBank']);
Route::get('question-mapping-levels', [ApiLmsCourseController::class, 'getQuestionMappingLevels']);

// Board-level question bank browser. Additive: lms-question-bank above still
// serves the course-master editor unchanged. These read the richer vocabulary
// that extraction records in lms_question_extraction / question_type_catalog.
Route::match(['get', 'post'], 'question-bank/filters', [ApiQuestionBankController::class, 'filters']);
Route::match(['get', 'post'], 'question-bank/search', [ApiQuestionBankController::class, 'search']);
Route::match(['get', 'post'], 'question-bank/question-types', [ApiQuestionBankController::class, 'questionTypes']);
Route::post('lms-chapters/store', [ApiLmsCourseController::class, 'storeChapter']);
Route::post('lms-create-content', [ApiLmsCourseController::class, 'createContent'])->middleware(['lms.auth', 'perm:lms.content,create']);
Route::post('lms-store-content', [ApiLmsCourseController::class, 'storeContent'])->middleware(['lms.auth', 'perm:lms.content,create']);
Route::post('lms-chapter-content/upload', [ApiLmsCourseController::class, 'uploadContent'])->middleware(['lms.auth', 'perm:lms.content,create']);

// ONE shared content-authoring capability (tracker row 3 / Decision #36): Generate + Upload,
// reused across Classroom Resource, Teacher Workspace and Question Bank via a content-type
// parameter, instead of three separately-built creation flows.
//
// The three legacy authoring routes stay LIVE - the Blade UI and shipped mobile clients
// depend on them. This is an additional front door (strangler step 1), not a replacement.
// Note: the three content-write routes above did gain ['lms.auth','perm:...'] in the same
// change; their URLs, request fields and response bodies are unchanged, but they are no
// longer anonymous once LMS_API_AUTH_ENFORCE is turned on.
// See docs/decisions/2026-09-08-consolidated-content-authoring.md.
Route::middleware(['lms.auth'])->get('lms/content/authoring-vocabulary', [\App\Http\Controllers\api\lms\ContentAuthoringController::class, 'vocabulary']);
Route::middleware(['lms.auth', 'perm:lms.content,create'])->post('lms/content/author', [\App\Http\Controllers\api\lms\ContentAuthoringController::class, 'store']);
Route::post('lms-content-mapping-values', [ApiLmsCourseController::class, 'getContentMappingValues']);
Route::post('lms-store-subject', [ApiLmsCourseController::class, 'storeSubject']);
// Chapter content generation. Historically Gamma (presentations) + Gemini
// (documents); for chapters listed in config('claude.chapter_ids') it is now
// Claude, via App\Services\ContentGenerationService.
//
// This route is unauthenticated and reads sub_institute_id / user_id from the
// request body - it predates api.session and the drawer sends no bearer token.
// throttle.contentgen is a spend cap on top of that, not a substitute for auth.
// The authenticated door is intelligence/content/generate, below.
Route::middleware('throttle.contentgen')->group(function () {
    Route::post('lms/gamma-content-master', [\App\Http\Controllers\lms\contentController::class, 'storeGammaContent']);
});
Route::get('ai-sop', [AiSopGenerationController::class, 'index']);
Route::get('ai-platforms', [AiPlatformController::class, 'index']);
Route::get('ai-sop/department-job-roles', [AiSopGenerationController::class, 'departmentJobRoles']);
Route::post('ai-sop/generate', [AiSopGenerationController::class, 'generate']);
Route::post('ai-sop/store', [AiSopGenerationController::class, 'store']);
Route::post('lms-homework/get-subjects', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'getSubjects']);
Route::post('lms-homework/get-chapters', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'getChapters']);
// Student Homework (assign) + Student Homework Report
Route::post('lms-homework/list', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'index']);
Route::post('lms-homework/store', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'store']);
Route::post('lms-homework/show/{id}', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'show']);
Route::post('lms-homework/update/{id}', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'update']);
Route::post('lms-homework/delete/{id}', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'destroy']);
Route::post('lms-homework/bulk-delete', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'bulkDelete']);
Route::post('lms-homework/students', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'studentsList']);
Route::post('lms-homework/homework-subjects', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'homeworkSubjects']);
// Homework Submission (entry) + Student Homework Submission Report
Route::post('lms-homework/submission-list', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'submissionList']);
Route::post('lms-homework/submission-store', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'submissionStore']);
Route::post('lms-homework/submission-report', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'submissionReport']);
Route::post('lms-homework/ai-status/{id}', [\App\Http\Controllers\api\lms\StudentHomeworkApiController::class, 'aiEvaluationStatus']);

// ------------------------------------------------------------------
// Homework Submissions v2 - multi-file student submission + teacher review
// workflow, built directly on the `homework` table's own submission/review
// columns (status, submission_files, teacher_remarks, ai_*, etc. — see the
// 2026_09_11 migration; no separate submission/file tables). One submission
// per student per homework, overwritable while not yet under review, since
// this row is the same row StudentHomeworkApiController above operates on.
// ------------------------------------------------------------------
Route::middleware('api.session')->group(function () {
    Route::post('lms-homework/detail/{id}', [\App\Http\Controllers\api\lms\HomeworkSubmissionApiController::class, 'detail']);
    Route::post('lms-homework/submission/store', [\App\Http\Controllers\api\lms\HomeworkSubmissionApiController::class, 'submit']);
    Route::post('lms-homework/submission/ai-status/{id}', [\App\Http\Controllers\api\lms\HomeworkSubmissionApiController::class, 'submissionAiStatus']);
    Route::post('lms-homework/submission-file/{id}', [\App\Http\Controllers\api\lms\HomeworkSubmissionApiController::class, 'downloadFile']);
    Route::post('lms-homework/my-submissions', [\App\Http\Controllers\api\lms\HomeworkSubmissionApiController::class, 'mySubmissions']);
});
Route::middleware(['api.session', 'staff.only'])->group(function () {
    Route::post('lms-homework/review-list', [\App\Http\Controllers\api\lms\HomeworkSubmissionApiController::class, 'reviewList']);
    Route::post('lms-homework/review-detail/{id}', [\App\Http\Controllers\api\lms\HomeworkSubmissionApiController::class, 'reviewDetail']);
    Route::post('lms-homework/review-store', [\App\Http\Controllers\api\lms\HomeworkSubmissionApiController::class, 'reviewStore']);
    // Re-run the AI marking on a submission that has not been signed off yet.
    Route::post('lms-homework/review-reprocess/{id}', [\App\Http\Controllers\api\lms\HomeworkSubmissionApiController::class, 'reviewReprocess']);
});

// Generate homework from the question bank (teacher-only lookups feeding
// StudentHomeworkApiController::store()'s source_type = 'question_bank' path).
// Additive; does not touch ApiLmsCourseController or the Exam module.
Route::middleware(['api.session', 'staff.only'])->group(function () {
    Route::post('lms-homework/question-bank/types', [\App\Http\Controllers\api\lms\HomeworkQuestionBankApiController::class, 'questionTypes']);
    Route::post('lms-homework/question-bank/questions', [\App\Http\Controllers\api\lms\HomeworkQuestionBankApiController::class, 'questions']);
});

// ------------------------------------------------------------------
// LMS Assignment / Assignment Submission / Annotate Assignment
// (dedicated LmsAssignmentApiController - token-auth counterparts of the
//  session/blade controllers under App\Http\Controllers\lms\assignment)
// ------------------------------------------------------------------
// Module 1 - Assignment (teacher create)
Route::post('lms-assignment/subjects', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'subjects']);
Route::post('lms-assignment/students', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'students']);
Route::post('lms-assignment/exam-papers', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'examPapers']);
Route::post('lms-assignment/store', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'store']);
Route::post('lms-assignment/list', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'index']);
Route::post('lms-assignment/bulk-delete', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'bulkDelete']);
// Module 2 - Assignment Submission (student upload)
Route::post('lms-assignment/submission-list', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'submissionList']);
Route::post('lms-assignment/submission-store', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'submissionStore']);
Route::post('lms-assignment/ai-status/{id}', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'aiEvaluationStatus']);
// Module 3 - Annotate Assignment (teacher review / grade)
Route::post('lms-assignment/annotate-list', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'annotateList']);
Route::post('lms-assignment/annotate-questions', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'annotateQuestions']);
Route::post('lms-assignment/annotate-store', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'annotateStore']);
// Student side of the Assignment module is deliberately narrow: a student may
// VIEW the assignments given to them and SUBMIT a file against them, nothing
// else. Every other screen -- creating assignments, picking students, reading
// the class-wide list, annotating and grading -- is teacher-side only, so those
// endpoints sit behind `staff.only`, which rejects Student/Parent tokens.
//
// Both groups run `api.session` first: it verifies the bearer JWT and hydrates
// the session from the token payload. That is what `staff.only` reads, and what
// lets the submission endpoints pin themselves to the caller's own student id
// instead of trusting the user_id in the request body.

// Modules 1 & 3 - Assignment (teacher create) and Annotate Assignment (review / grade)
Route::middleware(['api.session', 'staff.only'])->group(function () {
    Route::post('lms-assignment/subjects', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'subjects']);
    Route::post('lms-assignment/students', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'students']);
    Route::post('lms-assignment/exam-papers', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'examPapers']);
    Route::post('lms-assignment/store', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'store']);
    Route::post('lms-assignment/upload-homework', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'uploadHomework']);
    Route::post('lms-assignment/list', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'index']);
    Route::post('lms-assignment/annotate-list', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'annotateList']);
    Route::post('lms-assignment/annotate-questions', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'annotateQuestions']);
    Route::post('lms-assignment/annotate-store', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'annotateStore']);
    Route::post('lms-assignment/reevaluate/{id}', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'reevaluate']);
});

// Module 2 - Assignment Submission (the student's own view + upload screen)
Route::middleware('api.session')->group(function () {
    Route::post('lms-assignment/submission-list', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'submissionList']);
    Route::post('lms-assignment/submission-store', [\App\Http\Controllers\api\lms\LmsAssignmentApiController::class, 'submissionStore']);
});

// ------------------------------------------------------------------
// LMS Engagement - Leader Board + Social & Collaborative
// (K12 rebuild of the legacy Blade modules lms/lmsLeaderboard and
//  lms/lmsSocialCollabrotive. Both are reimplemented as stateless REST APIs in
//  App\Http\Controllers\api\lms; the legacy web controllers and routes are
//  untouched and keep serving the old ERP.)
//
// `api.session` validates the bearer JWT and hydrates the session from the
// verified payload, so tenant (sub_institute_id), user and academic year come
// from the token - never from the request body. Both modules are open to
// students AND staff (that is the legacy behaviour: a student raises a doubt,
// a teacher or a classmate replies), so neither sits behind `staff.only`;
// per-role visibility is enforced inside the services.
// ------------------------------------------------------------------
Route::middleware('api.session')->prefix('lms')->group(function () {
    // Leader Board (read-only - nothing in the ERP writes lb_points).
    Route::get('leaderboard', [\App\Http\Controllers\api\lms\LmsLeaderboardApiController::class, 'index']);
    Route::get('leaderboard/filters', [\App\Http\Controllers\api\lms\LmsLeaderboardApiController::class, 'filters']);
    Route::get('leaderboard/rankings', [\App\Http\Controllers\api\lms\LmsLeaderboardApiController::class, 'rankings']);
    Route::get('leaderboard/{userId}', [\App\Http\Controllers\api\lms\LmsLeaderboardApiController::class, 'show'])
        ->where('userId', '[0-9]+');

    // Student Activity - real per-event engagement history (content viewed,
    // concepts practised, homework submitted), read from `lms_student_engagement`
    // via EngagementReportService. Read-only here too: the writers are the
    // controller actions themselves (incrementContentVisit / submitPractice /
    // HomeworkSubmissionApiController::submit), not this API.
    Route::get('student-engagement', [\App\Http\Controllers\api\lms\StudentEngagementApiController::class, 'index']);
    Route::get('student-engagement/{userId}', [\App\Http\Controllers\api\lms\StudentEngagementApiController::class, 'show'])
        ->where('userId', '[0-9]+');

    // Leader Board Master - the admin points configuration (lb_master).
    // Staff-only: students and parents must not reach the configuration screen.
    Route::middleware('staff.only')->group(function () {
        Route::get('leaderboard-master', [\App\Http\Controllers\api\lms\LmsLeaderboardMasterApiController::class, 'index']);
        Route::post('leaderboard-master', [\App\Http\Controllers\api\lms\LmsLeaderboardMasterApiController::class, 'store']);
        Route::get('leaderboard-master/{id}', [\App\Http\Controllers\api\lms\LmsLeaderboardMasterApiController::class, 'show'])
            ->where('id', '[0-9]+');
        Route::put('leaderboard-master/{id}', [\App\Http\Controllers\api\lms\LmsLeaderboardMasterApiController::class, 'update'])
            ->where('id', '[0-9]+');
        Route::delete('leaderboard-master/{id}', [\App\Http\Controllers\api\lms\LmsLeaderboardMasterApiController::class, 'destroy'])
            ->where('id', '[0-9]+');
    });

    // Social & Collaborative (doubt feed + conversations).
    Route::get('social-collaborative', [\App\Http\Controllers\api\lms\LmsSocialCollaborativeApiController::class, 'index']);
    Route::get('social-collaborative/lookups/subjects', [\App\Http\Controllers\api\lms\LmsSocialCollaborativeApiController::class, 'subjects']);
    Route::get('social-collaborative/lookups/chapters', [\App\Http\Controllers\api\lms\LmsSocialCollaborativeApiController::class, 'chapters']);
    Route::get('social-collaborative/lookups/topics', [\App\Http\Controllers\api\lms\LmsSocialCollaborativeApiController::class, 'topics']);
    Route::get('social-collaborative/{id}', [\App\Http\Controllers\api\lms\LmsSocialCollaborativeApiController::class, 'show'])
        ->where('id', '[0-9]+');
    Route::post('social-collaborative', [\App\Http\Controllers\api\lms\LmsSocialCollaborativeApiController::class, 'store']);
    Route::post('social-collaborative/{id}/comments', [\App\Http\Controllers\api\lms\LmsSocialCollaborativeApiController::class, 'storeComment'])
        ->where('id', '[0-9]+');
});

// ------------------------------------------------------------------
// LMS Result Dashboard - the "Results dashboard" tab beside "Exams" on
// LMS > Test > Exam. Teacher-side only, same gate as the exam screens.
// ------------------------------------------------------------------
Route::middleware(['api.session', 'staff.only'])->group(function () {
    Route::post('lms-result-dashboard/summary', [\App\Http\Controllers\api\lms\LmsResultDashboardApiController::class, 'summary'])->middleware('api.cache:60');
});

Route::controller(admissionEnquiryAPIController::class)->group(function () {
    Route::get('admission_enquiry', 'index');
    Route::post('admission_enquiry', 'store');
    Route::match(['put', 'patch'], 'admission_enquiry/{id}', 'update');
    Route::delete('admission_enquiry/{id}', 'destroy');
});


Route::controller(onlineAdmissionConfirmAPIController::class)->group(function () {
    Route::get('online_admission_confirm', 'index');
    Route::post('online_admission_confirm', 'store');
    Route::get('online_admission_confirm/{id}', 'show');
    Route::match(['put', 'patch'], 'online_admission_confirm/{id}', 'update');
    Route::delete('online_admission_confirm/{id}', 'destroy');
});

Route::controller(admissionRegistrationAPIController::class)->group(function () {
    Route::get('admission_registration', 'index');
    Route::get('admission_registration/{id}/edit', 'edit');
    Route::match(['put', 'patch'], 'admission_registration/{id}', 'update');
    Route::delete('admission_registration/{id}', 'destroy');
    Route::post('admission_student', 'saveStudent');
    Route::get('ajax_getDivision', 'ajax_getDivision');

    // Corrected variants of index()/edit() used by the Admission Without Confirmation
    // Report - see indexWithoutConfirmationReport()/editWithoutConfirmationReport()
    // for why these are new methods/routes rather than edits to the ones above.
    Route::get('admission_without_confirmation_report_v2', 'indexWithoutConfirmationReport');
    Route::get('admission_without_confirmation_report_v2/{id}/edit', 'editWithoutConfirmationReport');
});


// Declared before the apiResource so the two-segment PDF route is read on its
// own terms rather than as a `show` with an odd id. Serves the paper's offline
// PDF, rendering it on demand when the file was never generated.
Route::get('question-paper/{id}/pdf', [ApiQuestionPaperController::class, 'pdf']);
Route::apiResource('question-paper', ApiQuestionPaperController::class);
Route::apiResource('class-teachers', ClassTeacherApiController::class)->except(['show']);
Route::get('user-logs/bootstrap', [UserLogReportApiController::class, 'bootstrap']);
Route::post('user-logs/search', [UserLogReportApiController::class, 'search']);
Route::post('teacher-daily-reports/search', [TeacherDailyReportApiController::class, 'search']);
Route::get('teacher-daily-reports/{teacherId}/details', [TeacherDailyReportApiController::class, 'details']);
Route::get('academic-setup/{module}', [AcademicSetupApiController::class, 'index']);
Route::post('academic-setup/{module}', [AcademicSetupApiController::class, 'store']);
Route::match(['put', 'patch'], 'academic-setup/{module}/{id}', [AcademicSetupApiController::class, 'update']);
Route::delete('academic-setup/{module}/{id}', [AcademicSetupApiController::class, 'destroy']);
// Bulk routes are declared first so they are not shadowed by the {module} rules.
Route::post('transportation-setup/student-mappings/bulk', [TransportationApiController::class, 'bulkStore']);
Route::post('transportation-setup/student-mappings/bulk-delete', [TransportationApiController::class, 'bulkDestroy']);
Route::get('transportation-setup/{module}', [TransportationApiController::class, 'index']);
Route::post('transportation-setup/{module}', [TransportationApiController::class, 'store']);
Route::match(['put', 'patch'], 'transportation-setup/{module}/{id}', [TransportationApiController::class, 'update']);
Route::delete('transportation-setup/{module}/{id}', [TransportationApiController::class, 'destroy']);
Route::get('general-setup/{module}', [GeneralSetupApiController::class, 'index']);
Route::post('general-setup/{module}', [GeneralSetupApiController::class, 'store']);
Route::match(['put', 'patch'], 'general-setup/{module}/{id}', [GeneralSetupApiController::class, 'update']);
Route::delete('general-setup/{module}/{id}', [GeneralSetupApiController::class, 'destroy']);
Route::get('general-setup/{module}/tags', [GeneralSetupApiController::class, 'tags'])->where('module', 'templates');
Route::get('inventory/{module}', [InventoryApiController::class, 'index'])->where('module', '^(?!reports$).+');
Route::get('inventory/reports/{module}', [InventoryApiController::class, 'reportIndex']);
Route::get('inventory/receivables/items', [InventoryApiController::class, 'poItems']);
Route::post('inventory/{module}', [InventoryApiController::class, 'store'])->where('module', '^(?!reports$).+');
Route::post('inventory/receivables/multiple', [InventoryApiController::class, 'saveReceivables']);
Route::match(['put', 'patch'], 'inventory/{module}/{id}', [InventoryApiController::class, 'update'])->where('module', '^(?!reports$).+');
Route::delete('inventory/{module}/{id}', [InventoryApiController::class, 'destroy'])->where('module', '^(?!reports$).+');
Route::post('question-paper/search', [ApiQuestionPaperController::class, 'search']);

// LMS Quiz -- teacher-authored, non-adaptive quizzes (NOT the PAL Adaptive
// Quiz under routes/pal_api.php, which this does not touch). A quiz is a
// `question_paper` row with exam_type='quiz'; QuizAttemptApiController owns
// publishing it and the student attempt lifecycle on top of it. Static
// segments ('attempts', '{id}/attempts') are declared before the trailing
// `quiz/{id}` GET so they are matched on their own terms rather than being
// read as a `show` with an odd id.
Route::get('quiz/attempts', [\App\Http\Controllers\api\QuizAttemptApiController::class, 'history']);
Route::get('quiz/attempts/{attemptId}', [\App\Http\Controllers\api\QuizAttemptApiController::class, 'attemptShow']);
Route::post('quiz/attempts/{attemptId}/submit', [\App\Http\Controllers\api\QuizAttemptApiController::class, 'submitAttempt']);
Route::post('quiz/{id}/attempts', [\App\Http\Controllers\api\QuizAttemptApiController::class, 'startAttempt']);
Route::get('quiz', [\App\Http\Controllers\api\QuizAttemptApiController::class, 'index']);
Route::post('quiz', [\App\Http\Controllers\api\QuizAttemptApiController::class, 'store']);
Route::get('quiz/{id}', [\App\Http\Controllers\api\QuizAttemptApiController::class, 'show']);

// Question paper templates -- the reusable layouts behind LMS > Exam >
// "Question paper templates". Blueprints are stored per school in
// `template_master`; `.../paper/{id}` is the render feed (paper + questions +
// type names + options). The `paper/` route is declared before `{id}` so it is
// not swallowed by it, and ApiQuestionPaperController is left untouched.
Route::get('question-paper-templates/paper/{paperId}', [QuestionPaperTemplateApiController::class, 'paper']);
Route::get('question-paper-templates', [QuestionPaperTemplateApiController::class, 'index']);
Route::get('question-paper-templates/{id}', [QuestionPaperTemplateApiController::class, 'show']);
Route::post('question-paper-templates', [QuestionPaperTemplateApiController::class, 'store']);
Route::match(['put', 'patch', 'post'], 'question-paper-templates/{id}', [QuestionPaperTemplateApiController::class, 'update']);
Route::delete('question-paper-templates/{id}', [QuestionPaperTemplateApiController::class, 'destroy']);

// "Exam Evaluation". Scanned answer sheets -- OMR/MCQ and written answer books
// alike -- read, identified, scored against the paper's marking key, and held
// for a teacher. `sheets/...` is declared before `batches/{id}` and
// `answer-key/{paperId}` is its own prefix, so none of them swallow each other.
// Nothing here writes to the gradebook except `batches/{id}/publish`, and that
// reads teacher-approved marks only.
Route::middleware(['api.session', 'staff.only'])->get('exam-evaluation/worker/status', [ExamEvaluationApiController::class, 'workerStatus']);
Route::middleware(['api.session', 'staff.only'])->post('exam-evaluation/worker/start', [ExamEvaluationApiController::class, 'startWorker']);
Route::get('exam-evaluation/answer-key/{paperId}', [ExamEvaluationApiController::class, 'answerKey']);
Route::get('exam-evaluation/sheets/{id}', [ExamEvaluationApiController::class, 'sheet']);
Route::get('exam-evaluation/sheets/{id}/file', [ExamEvaluationApiController::class, 'file']);
Route::post('exam-evaluation/sheets/{id}/review', [ExamEvaluationApiController::class, 'review']);
Route::post('exam-evaluation/sheets/{id}/preview', [ExamEvaluationApiController::class, 'preview']);
Route::post('exam-evaluation/sheets/{id}/reprocess', [ExamEvaluationApiController::class, 'reprocess']);
Route::delete('exam-evaluation/sheets/{id}', [ExamEvaluationApiController::class, 'destroySheet']);
Route::get('exam-evaluation/batches', [ExamEvaluationApiController::class, 'index']);
Route::post('exam-evaluation/batches', [ExamEvaluationApiController::class, 'store']);
Route::get('exam-evaluation/batches/{id}', [ExamEvaluationApiController::class, 'show']);
Route::post('exam-evaluation/batches/{id}/sheets', [ExamEvaluationApiController::class, 'uploadSheets']);
Route::post('exam-evaluation/batches/{id}/confirm-identities', [ExamEvaluationApiController::class, 'confirmIdentities']);
Route::post('exam-evaluation/batches/{id}/publish', [ExamEvaluationApiController::class, 'publish']);
Route::delete('exam-evaluation/batches/{id}', [ExamEvaluationApiController::class, 'destroy']);

// "Blueprint". The DESIGN of a paper -- chapter weightage, question-type mix,
// competency and difficulty split -- as opposed to `question-paper-templates`,
// which is the LAYOUT of one. The two share a word and nothing else. Reference
// designs (Delhi DoE, CBSE) come from AssessmentBlueprintPresets rather than
// the table; `clone` is how a school turns one into something it can edit.
// `chapters` and `clone` are declared before `{id}` so they are not swallowed.
Route::get('assessment-blueprints/chapters', [AssessmentBlueprintApiController::class, 'chapters']);
// A school's own HPC option lists — who may assess, which activity approaches
// and evidence methods it uses, which Part A sections its cards carry. Absent
// rows mean "follow the published NCERT list", per option type, so a school
// only stores the lists it actually decided to change.
Route::get('assessment-blueprints/hpc-options', [AssessmentBlueprintApiController::class, 'hpcOptions']);
Route::post('assessment-blueprints/hpc-options', [AssessmentBlueprintApiController::class, 'saveHpcOptions']);
Route::post('assessment-blueprints/hpc-options/reset', [AssessmentBlueprintApiController::class, 'resetHpcOptions']);
Route::post('assessment-blueprints/clone', [AssessmentBlueprintApiController::class, 'clone']);
Route::get('assessment-blueprints', [AssessmentBlueprintApiController::class, 'index']);
Route::post('assessment-blueprints', [AssessmentBlueprintApiController::class, 'store']);
Route::get('assessment-blueprints/{id}', [AssessmentBlueprintApiController::class, 'show']);
Route::match(['put', 'patch', 'post'], 'assessment-blueprints/{id}', [AssessmentBlueprintApiController::class, 'update']);
Route::delete('assessment-blueprints/{id}', [AssessmentBlueprintApiController::class, 'destroy']);
// check_permissions reads session()->get('user_profile_id'/'sub_institute_id'/'user_id'),
// so api.session (JWT-hydrated session) must run first for type=API requests.
Route::middleware(['api.session', 'check_permissions'])->post('fees-cancel/search', [feesCancelController::class, 'search']);

// Import Data API - stateless JSON entry points for the Next.js frontend.
// These mirror the legacy web import routes but return JSON instead of HTML.
Route::middleware('api.session')->prefix('import')->group(function () {
    Route::get('tables', [\App\Http\Controllers\api\ImportApiController::class, 'tables']);
    Route::post('parse', [\App\Http\Controllers\api\ImportApiController::class, 'parse']);
    Route::post('process', [\App\Http\Controllers\api\ImportApiController::class, 'process']);
    Route::post('match-fields', [\App\Http\Controllers\api\ImportApiController::class, 'matchFields']);
});

// Fees Circular - stateless JSON entry points for the Next.js frontend.
// Callers must send type=JSON (is_mobile then returns response()->json) plus
// syear/sub_institute_id/user_id, which the controllers seed into session()
// for the downstream fee helpers. api.php does not run StartSession, so
// check_permissions (which reads session()->get('user_profile_id'/etc.))
// needs api.session in front of it to hydrate a session from the JWT first.
Route::middleware(['api.session', 'check_permissions'])->post('fees-circular/filters', [feesCircularController::class, 'index']);
Route::middleware(['api.session', 'check_permissions'])->post('fees-circular/students', [feesCircularController::class, 'showStudent']);
Route::middleware(['api.session', 'check_permissions'])->post('fees-circular/generate', [feesCircularController::class, 'showCircular']);
Route::middleware(['api.session', 'check_permissions'])->post('fees-circular-master', [feesCircularMasterController::class, 'index']);
Route::middleware(['api.session', 'check_permissions'])->post('fees-circular-master/store', [feesCircularMasterController::class, 'store']);
Route::middleware(['api.session', 'check_permissions'])->post('fees-circular-master/{id}/update', [feesCircularMasterController::class, 'update']);
Route::middleware(['api.session', 'check_permissions'])->post('fees-circular-master/{id}/delete', [feesCircularMasterController::class, 'destroy']);

// Intelligence Lesson Plan - Lesson Plan -> Period -> Concepts hierarchy
Route::match(['GET', 'POST'], 'intelligence/lesson-plans', [\App\Http\Controllers\api\lms\IntelligenceLessonPlanApiController::class, 'index']);

// Curriculum Planning - yearly syllabus overview (stats, subject x month grid, upcoming lessons, subject progress)
Route::match(['GET', 'POST'], 'intelligence/curriculum-planning', [\App\Http\Controllers\api\lms\CurriculumPlanningApiController::class, 'index']);

// Curriculum Planning - one chapter's topics, concepts and key concepts. Kept off the
// roll-up above because inlining them for every chapter costs ~0.5MB, nearly all of it
// for chapters nobody opens. Scoped by sub_institute_id inside the controller.
Route::match(['GET', 'POST'], 'intelligence/curriculum-planning/chapter', [\App\Http\Controllers\api\lms\CurriculumPlanningApiController::class, 'chapter']);

// Curriculum Outcomes & Delivery Analytics - EXPECTED -> PLANNED -> DELIVERED ->
// ASSESSED -> ACHIEVED -> GAP chain for one curriculum. Sibling of
// intelligence/curriculum-planning above; scoped by sub_institute_id inside the
// controller, same as that pair of routes (no session middleware).
Route::match(['GET', 'POST'], 'intelligence/curriculum-outcomes', [\App\Http\Controllers\api\lms\CurriculumOutcomesApiController::class, 'index']);
Route::match(['GET', 'POST'], 'intelligence/curriculum-outcomes/outcome', [\App\Http\Controllers\api\lms\CurriculumOutcomesApiController::class, 'outcomeDetail']);

// Monthly Plan - calendar view of scheduled periods for a given month
Route::match(['GET', 'POST'], 'intelligence/monthly-plan', [\App\Http\Controllers\api\lms\MonthlyPlanApiController::class, 'index']);

// Interactions - unified staff/parent/student touchpoint log (calls, meetings, notes, follow-ups)
Route::match(['GET', 'POST'], 'interactions', [\App\Http\Controllers\api\InteractionLogController::class, 'index']);
Route::post('interactions/store', [\App\Http\Controllers\api\InteractionLogController::class, 'store']);
Route::post('interactions/{id}/update', [\App\Http\Controllers\api\InteractionLogController::class, 'update']);

// Lesson Plan detail - periods (+ concepts) for a date range, for the single-lesson detail page
Route::match(['GET', 'POST'], 'intelligence/lesson-plan-detail', [\App\Http\Controllers\api\lms\LessonPlanDetailApiController::class, 'index']);

// Lesson Plan periods - create / edit / delete a scheduled lesson (monthly-plan "Add lesson")
Route::post('intelligence/lesson-plan-periods', [\App\Http\Controllers\api\lms\LessonPlanPeriodApiController::class, 'store']);
Route::post('intelligence/lesson-plan-periods/{id}/update', [\App\Http\Controllers\api\lms\LessonPlanPeriodApiController::class, 'update']);
Route::post('intelligence/lesson-plan-periods/{id}/delete', [\App\Http\Controllers\api\lms\LessonPlanPeriodApiController::class, 'destroy']);

// Lesson Plan lookups - chapter and period-slot options for the "Add lesson" form
Route::match(['GET', 'POST'], 'intelligence/lesson-plan-lookup/chapters', [\App\Http\Controllers\api\lms\LessonPlanLookupApiController::class, 'chapters']);
Route::match(['GET', 'POST'], 'intelligence/lesson-plan-lookup/periods', [\App\Http\Controllers\api\lms\LessonPlanLookupApiController::class, 'periods']);

// Lesson Plan document - read-only view of the static, manually-authored lesson plan
// (lms_lesson_plan / lms_lessonplan_dayswise). NOT part of the AI Lesson Intelligence
// engine above - a separate feature that happens to share the words "lesson plan".
Route::match(['GET', 'POST'], 'lesson-plan-doc', [\App\Http\Controllers\api\lms\LessonPlanDocumentApiController::class, 'show']);

// Lesson Plan document - write side (save) and its lookups (topics, mapping options,
// content/question-paper search for the activity pickers). Sibling to the read route
// above; split into separate controllers so that one's "deliberately read-only"
// docblock stays accurate. `save` carries the same write gate Prayogshala's writes use
// below (api.session + lms.auth + perm:lms.content,create); the lookups stay open to
// any authenticated caller, matching the read route's own posture.
Route::middleware(['api.session', 'lms.auth', 'perm:lms.content,create'])
    ->post('lesson-plan-doc/save', [\App\Http\Controllers\api\lms\LessonPlanDocumentWriteApiController::class, 'save']);
Route::match(['GET', 'POST'], 'lesson-plan-doc/topics', [\App\Http\Controllers\api\lms\LessonPlanDocumentLookupApiController::class, 'topics']);
Route::match(['GET', 'POST'], 'lesson-plan-doc/mapping-options', [\App\Http\Controllers\api\lms\LessonPlanDocumentLookupApiController::class, 'mappingOptions']);
Route::match(['GET', 'POST'], 'lesson-plan-doc/content-search', [\App\Http\Controllers\api\lms\LessonPlanDocumentLookupApiController::class, 'contentSearch']);
Route::match(['GET', 'POST'], 'lesson-plan-doc/question-paper-search', [\App\Http\Controllers\api\lms\LessonPlanDocumentLookupApiController::class, 'questionPaperSearch']);

/*
| Lesson Intelligence - the four-phase lesson-plan generator.
|   Phase 0  capacity     how much teaching time the term actually has
|   Phase 1  macro-plan   chapters spread across the term's weeks
|   Phase 2  meso-plan    concepts placed into dated period slots
|   Phase 3  micro-plan   the LLM-written 5E content for a period
| Phases 0-2 are pure arithmetic and free to re-run; phase 3 costs one DeepSeek
| call per period, so it is only ever triggered explicitly.
*/
Route::prefix('lesson-intelligence')->group(function () {
    // Cascading selection - only combinations that have a real timetable.
    Route::match(['GET', 'POST'], 'dropdowns', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'dropdowns']);
    Route::match(['GET', 'POST'], 'dropdowns/filter', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'dropdownFilter']);

    // Phase 0 - read-only.
    Route::match(['GET', 'POST'], 'capacity', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'capacity']);
    Route::match(['GET', 'POST'], 'calendar-events', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'calendarEvents']);

    // Phase 1.
    Route::match(['GET', 'POST'], 'macro-plan/show', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'showMacroPlan']);
    Route::post('macro-plan', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'storeMacroPlan']);

    // Phase 2.
    Route::match(['GET', 'POST'], 'meso-plan/{planId}/teachers', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'mesoPlanTeachers']);
    Route::match(['GET', 'POST'], 'meso-plan/{planId}/periods', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'mesoPlanPeriods']);
    Route::post('meso-plan/{planId}', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'storeMesoPlan']);

    // Phase 3 - billable.
    Route::post('micro-plan/period/{periodId}', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'storeMicroPlan']);
    Route::post('micro-plan/plan/{planId}/batch', [\App\Http\Controllers\api\lms\LessonIntelligenceApiController::class, 'storeMicroPlanBatch']);
});

// Intelligence Question Generation - MCQ / narrative items via DeepSeek LLM -> lms_question_master
//
// Teacher-side and billable: one call can be ~17 sequential DeepSeek calls that
// write rows into lms_question_master. It therefore runs the full gate:
//   api.session   verifies the bearer JWT and hydrates the session. The tenant
//                 (sub_institute_id) and author (created_by) are read from that
//                 hydrated session, NOT from the request body, so a caller can
//                 no longer write AI questions into another school attributed
//                 to another user.
//   staff.only    rejects Student/Parent tokens.
//   throttle.qgen per-user spend cap (see config/deepseek.php), replacing the
//                 group's throttle:1000,1 which was no limit at all here.
Route::middleware(['api.session', 'staff.only', 'throttle.qgen'])->group(function () {
    Route::post('intelligence/questions/generate', [\App\Http\Controllers\api\lms\IntelligenceQuestionGenerationApiController::class, 'generate']);
});

// Prayogshala - chapter-scoped practical / experiment / activity resources.
// Every route is behind `api.session`: the institute and user come from the verified
// JWT, never from the body (see PrayogshalaApiController). Reads are open to any
// authenticated role so learners can see published activities; writes additionally run
// the same `lms.content` create gate the content upload routes use, plus a role check in
// the controller.
Route::middleware(['api.session'])->prefix('lms/prayogshala')->group(function () {
    $c = \App\Http\Controllers\api\lms\PrayogshalaApiController::class;
    Route::match(['get', 'post'], '/', [$c, 'index']);
    Route::match(['get', 'post'], 'coverage', [$c, 'coverage']);
    Route::get('{id}', [$c, 'show'])->whereNumber('id');
    Route::middleware(['lms.auth', 'perm:lms.content,create'])->group(function () use ($c) {
        // Spends an AI call: a per-user allowance, like question generation.
        Route::post('generate', [$c, 'generate'])->middleware('throttle:20,1');
        Route::post('store', [$c, 'store']);
        Route::post('{id}/update', [$c, 'update'])->whereNumber('id');
        Route::post('{id}/delete', [$c, 'destroy'])->whereNumber('id');
    });
});

// Prayogshala Simulation Learning - 3D / physics simulations linked to curriculum concepts.
// Same gate as the group above: `api.session` takes the tenant and user from the verified JWT, reads are
// open to any authenticated role (a learner sees published simulations through published links only),
// and every write runs `lms.auth` + `perm:lms.content,create` AND is re-checked in the controller: not a
// learner, and the session tenant must be a platform tenant (config lms_content.platform_sub_institute_ids).
// See PrayogshalaSimulationApiController and docs/simulation-learning/CONTRACT.md.
Route::middleware(['api.session'])->prefix('lms/prayogshala/simulations')->group(function () {
    $c = \App\Http\Controllers\api\lms\PrayogshalaSimulationApiController::class;
    Route::get('/', [$c, 'index']);
    Route::middleware(['lms.auth', 'perm:lms.content,create'])->group(function () use ($c) {
        Route::get('limits', [$c, 'limits']);
        Route::get('concepts', [$c, 'concepts']);
        Route::post('assets', [$c, 'uploadAsset'])->middleware('throttle:simulation-assets');
        Route::post('/', [$c, 'store']);
        Route::get('{id}/versions', [$c, 'versions'])->whereNumber('id');
        Route::put('{id}', [$c, 'update'])->whereNumber('id');
        Route::delete('{id}', [$c, 'destroy'])->whereNumber('id');
        Route::post('{id}/restore', [$c, 'restore'])->whereNumber('id');
        Route::put('{id}/links', [$c, 'putLinks'])->whereNumber('id');
        Route::post('{id}/links/{linkId}/review', [$c, 'reviewLink'])->whereNumber(['id', 'linkId']);
    });
    Route::get('{id}', [$c, 'show'])->whereNumber('id');
    Route::get('{id}/assets/{sha256}', [$c, 'asset'])->whereNumber('id')->where('sha256', '[a-f0-9]{64}');
    Route::get('{id}/links', [$c, 'links'])->whereNumber('id');
    Route::post('{id}/progress', [$c, 'progress'])->whereNumber('id');
});

// The question formats a teacher can generate: present in question_type_catalog AND
// implemented in QuestionFormatRegistry. It spends nothing, so it sits behind the
// same session and staff gates as generate but NOT behind throttle.qgen -- listing
// formats must not eat the per-user generation allowance.
Route::middleware(['api.session', 'staff.only'])->group(function () {
    Route::get('intelligence/questions/formats', [\App\Http\Controllers\api\lms\IntelligenceQuestionGenerationApiController::class, 'formats']);
});

// Intelligence Content Generation - chapter content via Claude -> content_master
//
// The authenticated sibling of lms/gamma-content-master. Same service, same
// prompt-from-the-caller contract, but the tenant (sub_institute_id) and author
// (created_by) come from the verified JWT session instead of the request body,
// so a caller cannot write content into another school attributed to another
// user. Point the drawer here once it sends a bearer token.
Route::middleware(['api.session', 'staff.only', 'throttle.contentgen'])->group(function () {
    Route::post('intelligence/content/generate', [\App\Http\Controllers\api\lms\IntelligenceContentGenerationApiController::class, 'generate']);
});

// Semantic Intelligence - read-only chapter intelligence for presentation generators
Route::get('semantic-intelligence', [\App\Http\Controllers\api\lms\SemanticIntelligenceApiController::class, 'index']);
Route::get('semantic-intelligence/{extraction_id}/result', [\App\Http\Controllers\api\lms\SemanticIntelligenceApiController::class, 'show']);
Route::get('semantic-intelligence/rows', [\App\Http\Controllers\api\lms\SemanticIntelligenceApiController::class, 'rows']);

// Concept Intelligence index (tracker "Content & LMS Architecture" row 6 follow-on).
// Read-only projection of the semantic_intelligence blobs, so consumers query a stable
// contract instead of parsing full_intelegance_json themselves. Rebuilt by
// `php artisan lms:project-concept-intelligence`. See
// docs/decisions/2026-09-07-concept-intelligence-evidence-store.md.
Route::get('lms/concept-intelligence/lookup', [\App\Http\Controllers\api\lms\ConceptIntelligenceIndexController::class, 'lookup']);
Route::get('lms/concept-intelligence/{chapterId}/index', [\App\Http\Controllers\api\lms\ConceptIntelligenceIndexController::class, 'show'])->where('chapterId', '[0-9]+');

// Concept Intelligence tab names - renamed per institute, defaults in
// config/lms_concept_intelligence_tabs.php
Route::match(['GET', 'POST'], 'lms/concept-intelligence/tab-labels', [\App\Http\Controllers\api\lms\ConceptIntelligenceTabLabelApiController::class, 'index']);
Route::post('lms/concept-intelligence/tab-labels/update', [\App\Http\Controllers\api\lms\ConceptIntelligenceTabLabelApiController::class, 'update']);
Route::post('lms/concept-intelligence/tab-labels/reset', [\App\Http\Controllers\api\lms\ConceptIntelligenceTabLabelApiController::class, 'reset']);

/*
| Coherence Map - the curriculum graph for the Next.js authoring screen.
|
| Unit -> Chapter -> Topic -> Concept read straight out of MariaDB, plus the
| prerequisite edges between concepts (pal_concept_relations) and between the other
| levels (pal_learning_relations).
|
| NOT the same surface as /api/pal/coherence/*: that one reads Neo4j for the PAL
| learner experience and its node shape is frozen by six shipped call sites. Neo4j
| also carries no Unit and no Topic, which is two of the four levels this screen
| exists to show. See CoherenceMapApiController's docblock.
|
| Reads are gated by `lms.auth` because the tenant must come from the verified token
| (G-SEC-29) rather than a request parameter naming any institute. Writes add
| `perm:lms.curriculum,update` - approving a `requires` edge changes what the ESO
| prerequisite gate lets a learner reach, so it is a curriculum-authoring right and
| not a content-upload one.
*/
Route::middleware('lms.auth')->group(function () {
    Route::get('lms/coherence-map', [\App\Http\Controllers\api\lms\CoherenceMapApiController::class, 'show']);

    // Located by concept rather than by scope, so the map can be re-centred onto
    // a prerequisite that lives in another grade. The client cannot name that
    // scope in advance, so it sends the concept id and the controller resolves it.
    Route::get('lms/coherence-map/concept/{conceptId}', [\App\Http\Controllers\api\lms\CoherenceMapApiController::class, 'showForConcept'])
        ->where('conceptId', '[0-9]+');

    Route::middleware('perm:lms.curriculum,update')->group(function () {
        // Literal segment before the {source}/{id} pair, so "bulk" is never parsed
        // as a relation source.
        Route::post('lms/coherence-map/relations/bulk', [\App\Http\Controllers\api\lms\CoherenceMapApiController::class, 'bulkReview']);
        Route::post('lms/coherence-map/relations', [\App\Http\Controllers\api\lms\CoherenceMapApiController::class, 'storeRelation']);
        Route::patch('lms/coherence-map/relations/{source}/{id}', [\App\Http\Controllers\api\lms\CoherenceMapApiController::class, 'reviewRelation'])
            ->where(['source' => 'concept|learning', 'id' => '[0-9]+']);
        Route::delete('lms/coherence-map/relations/{source}/{id}', [\App\Http\Controllers\api\lms\CoherenceMapApiController::class, 'destroyRelation'])
            ->where(['source' => 'concept|learning', 'id' => '[0-9]+']);
    });
});

Route::get('/departments', [\App\Http\Controllers\HRMS\departmentController::class, 'index']);
Route::get('/departments/create', [\App\Http\Controllers\HRMS\departmentController::class, 'create']);
Route::get('/department-employee-lists', [\App\Http\Controllers\HRMS\departmentController::class, 'departmentEmpLists']);
Route::get('/sub-department-list', [\App\Http\Controllers\HRMS\departmentController::class, 'subDepartmentList']);
Route::get('/department-employee-list', [\App\Http\Controllers\HRMS\departmentController::class, 'departmentEmployeeList']);
Route::get('/departments/hierarchy', [\App\Http\Controllers\HRMS\departmentController::class, 'hierarchy']);

// Department Management API - ported from hp_erp's DepartmentManagementController
// (departments-management resource). Reuses the existing departmentController
// which already owns hrms_departments for this page; hierarchy() above is untouched.
Route::get('/departments-management', [\App\Http\Controllers\HRMS\departmentController::class, 'indexManagement']);
Route::post('/departments-management', [\App\Http\Controllers\HRMS\departmentController::class, 'storeManagement']);
// Literal segments before the /{id} wildcard below, so the router doesn't
// misroute these as show($id='merge')/show($id='reorder').
Route::post('/departments-management/merge', [\App\Http\Controllers\HRMS\departmentController::class, 'merge']);
Route::post('/departments-management/reorder', [\App\Http\Controllers\HRMS\departmentController::class, 'reorder']);
Route::get('/departments-management/export', [\App\Http\Controllers\HRMS\departmentController::class, 'export']);
Route::get('/departments-management/employees', [\App\Http\Controllers\HRMS\departmentController::class, 'employees']);
// Staffing a department: transfer/assign employees in (with an optional
// job role of THIS department), or remove them. Backs DepartmentEmployeesPanel.
Route::post('/departments-management/{id}/employees', [\App\Http\Controllers\HRMS\departmentController::class, 'assignEmployees']);
Route::delete('/departments-management/{id}/employees', [\App\Http\Controllers\HRMS\departmentController::class, 'unassignEmployees']);
Route::get('/departments-management/{id}/impact', [\App\Http\Controllers\HRMS\departmentController::class, 'impact']);
Route::patch('/departments-management/{id}/head', [\App\Http\Controllers\HRMS\departmentController::class, 'setHead']);
Route::match(['put', 'patch'], '/departments-management/{id}', [\App\Http\Controllers\HRMS\departmentController::class, 'updateManagement']);
Route::delete('/departments-management/{id}', [\App\Http\Controllers\HRMS\departmentController::class, 'destroyManagement']);



Route::controller(\App\Http\Controllers\api\UserManagementApiController::class)->group(function () {
    Route::get('users', 'index');
    Route::post('users', 'store');
    Route::get('users/{id}', 'show');
    Route::post('users/{id}', 'update');
    Route::post('users/{id}/deactivate', 'destroy');
    Route::get('user-profiles', 'profiles');
    Route::post('user-profiles', 'storeProfile');
    Route::post('user-profiles/{id}', 'updateProfile');
    Route::post('user-profiles/{id}/delete', 'destroyProfile');
    Route::get('user-reports/bootstrap', 'reportBootstrap');
    Route::post('user-reports/search', 'report');
});

Route::get('groupwise-rights', [\App\Http\Controllers\api\GroupwiseRightsApiController::class, 'index']);
Route::get('groupwise-rights/{profileId}/matrix', [\App\Http\Controllers\api\GroupwiseRightsApiController::class, 'matrix']);
Route::post('groupwise-rights', [\App\Http\Controllers\api\GroupwiseRightsApiController::class, 'store']);

// Roles & Access: module-wise role rights, copy, effective access and change history. Admin only;
// the controller validates the token itself (see RoleAccessApiController).
Route::controller(\App\Http\Controllers\api\RoleAccessApiController::class)->prefix('role-access')->group(function () {
    Route::get('roles', 'roles');
    Route::get('roles/{profileId}/modules', 'modules')->whereNumber('profileId');
    Route::post('roles/{profileId}/rights', 'save')->whereNumber('profileId');
    Route::get('roles/{profileId}/categories', 'categories')->whereNumber('profileId');
    Route::post('roles/{profileId}/categories', 'saveCategories')->whereNumber('profileId');
    Route::get('roles/{profileId}/mobile-modules', [\App\Http\Controllers\api\MobileAppModulesApiController::class, 'show'])->whereNumber('profileId');
    Route::post('roles/{profileId}/mobile-modules', [\App\Http\Controllers\api\MobileAppModulesApiController::class, 'save'])->whereNumber('profileId');
    Route::post('roles/{profileId}/copy/preview', 'copyPreview')->whereNumber('profileId');
    Route::post('roles/{profileId}/copy/apply', 'copyApply')->whereNumber('profileId');
    Route::get('users', 'users');
    Route::get('users/{userId}/effective', 'effective')->whereNumber('userId');
    Route::get('coverage', 'coverage');
    Route::get('history', 'history');
    Route::get('history/{batchId}', 'historyDetail');
    Route::post('history/{batchId}/undo', 'undo');
});
Route::get('individual-rights', [\App\Http\Controllers\api\IndividualRightsApiController::class, 'index']);
Route::get('individual-rights/{profileId}/users', [\App\Http\Controllers\api\IndividualRightsApiController::class, 'users']);
Route::get('individual-rights/{profileId}/{userId}/matrix', [\App\Http\Controllers\api\IndividualRightsApiController::class, 'matrix']);
Route::post('individual-rights', [\App\Http\Controllers\api\IndividualRightsApiController::class, 'store']);
Route::get('mobile-app-rights/bootstrap', [\App\Http\Controllers\api\MobileAppMenuRightsApiController::class, 'bootstrap']);
Route::get('mobile-app-rights/{profileId}/rights', [\App\Http\Controllers\api\MobileAppMenuRightsApiController::class, 'rights']);
Route::post('mobile-app-rights/rights', [\App\Http\Controllers\api\MobileAppMenuRightsApiController::class, 'saveRights']);
Route::get('mobile-app-rights/config', [\App\Http\Controllers\api\MobileAppMenuRightsApiController::class, 'configIndex']);
Route::post('mobile-app-rights/config', [\App\Http\Controllers\api\MobileAppMenuRightsApiController::class, 'createConfig']);
Route::post('mobile-app-rights/config/{id}', [\App\Http\Controllers\api\MobileAppMenuRightsApiController::class, 'updateConfig']);


Route::get('teacher-transfer', [\App\Http\Controllers\api\TeacherTransferApiController::class, 'index']);
Route::post('teacher-transfer', [\App\Http\Controllers\api\TeacherTransferApiController::class, 'store']);

// Complaint module - stateless JSON entry points for the Next.js frontend.
// Kept separate from frontdesk\complaintController, which is unchanged and still
// serves the Blade screens. The delete route is declared before the {id} update
// route so it is not swallowed by it.
Route::get('complaints', [\App\Http\Controllers\api\ComplaintApiController::class, 'index']);
Route::post('complaints', [\App\Http\Controllers\api\ComplaintApiController::class, 'store']);
Route::post('complaints/{id}/delete', [\App\Http\Controllers\api\ComplaintApiController::class, 'destroy']);
Route::post('complaints/{id}', [\App\Http\Controllers\api\ComplaintApiController::class, 'update']);

// Consent module - stateless JSON entry points for the Next.js frontend.
// Kept separate from the App\Http\Controllers\consent controllers, which are
// unchanged and still serve the Blade screens.
Route::get('consents/students', [\App\Http\Controllers\api\ConsentApiController::class, 'students']);
Route::get('consents', [\App\Http\Controllers\api\ConsentApiController::class, 'index']);
Route::post('consents/delete', [\App\Http\Controllers\api\ConsentApiController::class, 'destroy']);
Route::post('consents', [\App\Http\Controllers\api\ConsentApiController::class, 'store']);

// Front desk module - stateless JSON entry points for the Next.js frontend.
// Kept separate from frontdesk\frontdeskController, which is unchanged and still
// serves the Blade screens. Specific sub-routes are declared before the
// catch-all `{id}` routes so they are not swallowed by them.
Route::get('front-desk/report', [\App\Http\Controllers\api\FrontDeskApiController::class, 'report']);
Route::get('front-desk', [\App\Http\Controllers\api\FrontDeskApiController::class, 'index']);

// Photo/Video Gallery module - stateless JSON entry points for the Next.js frontend.
// Kept separate from front_desk\photo_video_gallaryController, which is unchanged
// and still serves the Blade screens. The delete route is declared before the
// {id} update route so it is not swallowed by it.
Route::get('front-desk/photo-video-gallery', [\App\Http\Controllers\api\PhotoVideoGallaryApiController::class, 'index']);
Route::post('front-desk/photo-video-gallery', [\App\Http\Controllers\api\PhotoVideoGallaryApiController::class, 'store']);
Route::post('front-desk/photo-video-gallery/{id}/delete', [\App\Http\Controllers\api\PhotoVideoGallaryApiController::class, 'destroy']);
Route::post('front-desk/photo-video-gallery/{id}', [\App\Http\Controllers\api\PhotoVideoGallaryApiController::class, 'update']);

Route::get('front-desk/{id}', [\App\Http\Controllers\api\FrontDeskApiController::class, 'show']);
Route::post('front-desk', [\App\Http\Controllers\api\FrontDeskApiController::class, 'store']);
Route::post('front-desk/{id}/delete', [\App\Http\Controllers\api\FrontDeskApiController::class, 'destroy']);
Route::post('front-desk/{id}', [\App\Http\Controllers\api\FrontDeskApiController::class, 'update']);

// Petty cash module - stateless JSON entry points for the Next.js frontend.
// Kept separate from the frontdesk PettyCash* controllers, which are unchanged
// and still serve the Blade screens. The literal `heads` and `report` segments
// are declared before the `{id}` routes so they are not swallowed by them.
Route::get('petty-cash/heads', [\App\Http\Controllers\api\PettyCashApiController::class, 'headIndex']);
Route::post('petty-cash/heads', [\App\Http\Controllers\api\PettyCashApiController::class, 'headStore']);
Route::post('petty-cash/heads/{id}/delete', [\App\Http\Controllers\api\PettyCashApiController::class, 'headDestroy']);
Route::post('petty-cash/heads/{id}', [\App\Http\Controllers\api\PettyCashApiController::class, 'headUpdate']);
Route::get('petty-cash/report', [\App\Http\Controllers\api\PettyCashApiController::class, 'report']);
Route::get('petty-cash', [\App\Http\Controllers\api\PettyCashApiController::class, 'index']);
Route::get('petty-cash/{id}', [\App\Http\Controllers\api\PettyCashApiController::class, 'show']);
Route::post('petty-cash', [\App\Http\Controllers\api\PettyCashApiController::class, 'store']);
Route::post('petty-cash/{id}/delete', [\App\Http\Controllers\api\PettyCashApiController::class, 'destroy']);
Route::post('petty-cash/{id}', [\App\Http\Controllers\api\PettyCashApiController::class, 'update']);


/*
|--------------------------------------------------------------------------
| Module-wise onboarding
|--------------------------------------------------------------------------
|
| Guarded by `api.session`, which performs real JWT validation before
| hydrating the legacy session keys. The onboarding surface deliberately does
| NOT use the `session` + `type=API` convention of the older screens: that pair
| short-circuits both SessionMiddleware and checkPermission on caller-supplied
| input. Tenant scope is read from the validated token payload, never from
| request input.
|
| Replaces the Blade screens at /Onboarding and /transport_Onboarding, which
| stay in place for the legacy UI.
|
| Prefix is `onboarding-modules` (not `onboarding`) to avoid colliding with
| the Talent Management /api/onboarding/* group registered in
| routes/talent_management.php. Both groups use the `api.session` middleware
| and are loaded via RouteServiceProvider, but Laravel overwrites the first
| route that matches a given URI with the last one registered — so without a
| unique prefix the Talent Management `GET overview` silently replaces this
| module-wise `GET overview`, feeding the Next.js onboarding frontend a
| KPI/totals payload instead of the modules array it expects.
|
*/
Route::group(['prefix' => 'onboarding-modules', 'middleware' => ['api.session']], function () {
    Route::get('overview', [\App\Http\Controllers\api\OnboardingApiController::class, 'overview']);
    Route::get('modules/{moduleKey}', [\App\Http\Controllers\api\OnboardingApiController::class, 'show']);
    Route::post('steps/{stepId}', [\App\Http\Controllers\api\OnboardingApiController::class, 'updateStep']);
});
// Document Templates module - stateless JSON entry points for the Next.js
// frontend's drag-and-drop template designer (/document-templates). Distinct
// from the legacy `template_master` screens, which are unchanged.
// Literal segments (`merge-fields`, `merge-data`, `preview-students`) are
// declared before the `{id}` routes so they are not swallowed by them, and the
// same holds for `{id}/...` sub-paths against `{id}`.
Route::get('document-templates/merge-fields', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'mergeFields']);
Route::get('document-templates/merge-data', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'mergeData']);
Route::get('document-templates/preview-students', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'previewStudents']);
Route::get('document-templates', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'index']);
Route::get('document-templates/{id}/versions', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'versions']);
Route::get('document-templates/{id}/versions/{version}', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'versionContent']);
Route::get('document-templates/{id}', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'show']);
Route::post('document-templates', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'store']);
Route::post('document-templates/{id}/duplicate', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'duplicate']);
Route::post('document-templates/{id}/restore/{version}', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'restore']);
Route::post('document-templates/{id}/delete', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'destroy']);
Route::post('document-templates/{id}', [\App\Http\Controllers\api\DocumentTemplateApiController::class, 'update']);

// Fields Configuration module - stateless JSON entry points for the Next.js
// frontend. Distinct from the legacy `add_fields` web routes, which are unchanged.
Route::get('fields-configuration', [\App\Http\Controllers\api\CustomFieldApiController::class, 'index']);
Route::post('fields-configuration/update-sort', [\App\Http\Controllers\api\CustomFieldApiController::class, 'updateSortOrder']);
Route::post('fields-configuration', [\App\Http\Controllers\api\CustomFieldApiController::class, 'store']);
Route::get('fields-configuration/{id}', [\App\Http\Controllers\api\CustomFieldApiController::class, 'show']);
Route::post('fields-configuration/{id}', [\App\Http\Controllers\api\CustomFieldApiController::class, 'update']);
Route::post('fields-configuration/{id}/delete', [\App\Http\Controllers\api\CustomFieldApiController::class, 'destroy']);

/*
|--------------------------------------------------------------------------
| HRIT dashboard
|--------------------------------------------------------------------------
| Ported verbatim from hp_erp. These are additive: the legacy web routes
| under routes/hrms.php (HrmsController etc.) are unchanged.
*/
Route::get('/attendance-weekly', [\App\Http\Controllers\api\HRITDashboard\AttendanceApiController::class, 'weeklySummary']);
Route::get('/KPI-HRITDashboard', [\App\Http\Controllers\api\HRITDashboard\AttendanceApiController::class, 'KPI']);
Route::get('/employee-attendance-monthly-report', [\App\Http\Controllers\api\HRITDashboard\AttendanceApiController::class, 'employeeMonthlyReport']);

Route::get('/jobroles-by-department', [\App\Http\Controllers\api\HRITDashboard\JobroleApiController::class, 'getDepartmentWise']);
Route::get('/leave-distribution', [\App\Http\Controllers\api\HRITDashboard\LeaveDistribution::class, 'leaveDistribution']);

/*
|--------------------------------------------------------------------------
| Leave Management API
|--------------------------------------------------------------------------
| Token authenticated endpoints backing the Next.js Leave Management module
| (Dashboard, Leave Requests, Reports, Configuration). Every endpoint is
| scoped by sub_institute_id and the April-March leave year - see
| App\Http\Controllers\api\Leave\Concerns\ResolvesLeaveContext.
| Ported verbatim from hp_erp.
*/
Route::prefix('leave')->group(function () {
    // Dashboard
    Route::get('/dashboard', [\App\Http\Controllers\api\Leave\LeaveDashboardController::class, 'index']);
    Route::get('/trend', [\App\Http\Controllers\api\Leave\LeaveDashboardController::class, 'trend']);
    Route::get('/department-summary', [\App\Http\Controllers\api\Leave\LeaveDashboardController::class, 'departmentSummary']);
    Route::get('/type-distribution', [\App\Http\Controllers\api\Leave\LeaveDashboardController::class, 'typeDistribution']);
    Route::get('/holidays/upcoming', [\App\Http\Controllers\api\Leave\LeaveDashboardController::class, 'upcomingHolidays']);

    // Shared lookups
    Route::get('/options', [\App\Http\Controllers\api\Leave\LeaveOptionsController::class, 'index']);
    Route::get('/balances', [\App\Http\Controllers\api\Leave\LeaveOptionsController::class, 'balances']);

    // Leave requests
    Route::get('/requests', [\App\Http\Controllers\api\Leave\LeaveRequestApiController::class, 'index']);
    Route::post('/requests', [\App\Http\Controllers\api\Leave\LeaveRequestApiController::class, 'store']);
    Route::post('/requests/bulk-decision', [\App\Http\Controllers\api\Leave\LeaveRequestApiController::class, 'bulkDecision']);
    Route::get('/requests/{id}', [\App\Http\Controllers\api\Leave\LeaveRequestApiController::class, 'show'])->whereNumber('id');
    Route::post('/requests/{id}/decision', [\App\Http\Controllers\api\Leave\LeaveRequestApiController::class, 'decision'])->whereNumber('id');
    Route::delete('/requests/{id}', [\App\Http\Controllers\api\Leave\LeaveRequestApiController::class, 'destroy'])->whereNumber('id');

    // Reports
    Route::get('/reports/summary', [\App\Http\Controllers\api\Leave\LeaveReportApiController::class, 'summary']);
    Route::get('/reports/register', [\App\Http\Controllers\api\Leave\LeaveReportApiController::class, 'register']);
    Route::get('/reports/balance', [\App\Http\Controllers\api\Leave\LeaveReportApiController::class, 'balance']);

    // Configuration - leave types
    Route::get('/leave-types', [\App\Http\Controllers\api\Leave\LeaveTypeApiController::class, 'index']);
    Route::post('/leave-types', [\App\Http\Controllers\api\Leave\LeaveTypeApiController::class, 'store']);
    Route::put('/leave-types/{id}', [\App\Http\Controllers\api\Leave\LeaveTypeApiController::class, 'store'])->whereNumber('id');
    Route::patch('/leave-types/{id}/status', [\App\Http\Controllers\api\Leave\LeaveTypeApiController::class, 'toggleStatus'])->whereNumber('id');
    Route::delete('/leave-types/{id}', [\App\Http\Controllers\api\Leave\LeaveTypeApiController::class, 'destroy'])->whereNumber('id');

    // Configuration - holidays and weekly off pattern
    Route::get('/holidays', [\App\Http\Controllers\api\Leave\HolidayApiController::class, 'index']);
    Route::post('/holidays', [\App\Http\Controllers\api\Leave\HolidayApiController::class, 'store']);
    Route::put('/holidays/{id}', [\App\Http\Controllers\api\Leave\HolidayApiController::class, 'update'])->whereNumber('id');
    Route::delete('/holidays/{id}', [\App\Http\Controllers\api\Leave\HolidayApiController::class, 'destroy']);
    Route::get('/weekdays', [\App\Http\Controllers\api\Leave\HolidayApiController::class, 'weekdays']);
    Route::post('/weekdays', [\App\Http\Controllers\api\Leave\HolidayApiController::class, 'storeWeekdays']);

    // Configuration - approval workflow and role access
    Route::get('/workflow', [\App\Http\Controllers\api\Leave\LeaveWorkflowApiController::class, 'workflow']);
    Route::put('/workflow', [\App\Http\Controllers\api\Leave\LeaveWorkflowApiController::class, 'saveWorkflow']);
    Route::get('/roles', [\App\Http\Controllers\api\Leave\LeaveWorkflowApiController::class, 'roles']);
    Route::put('/roles', [\App\Http\Controllers\api\Leave\LeaveWorkflowApiController::class, 'saveRoles']);

    // Distribution - new controller, GET /api/leave-distribution above is
    // untouched and still serves its existing consumers.
    Route::get('/distribution', [\App\Http\Controllers\api\Leave\LeaveDistributionApiController::class, 'index']);
});

/*
|--------------------------------------------------------------------------
| Attendance Management API
|--------------------------------------------------------------------------
| Token authenticated, session free endpoints backing the Next.js Attendance
| Management module (Attendance Tracking + Attendance Reports). Ported
| verbatim from hp_erp. These are additive: the legacy web routes
| hrms-attendance, hrms-attendance-in-time/store, hrms-attendance-out-time/store,
| hrms-attendance-report and get-employees-list still point at
| App\Http\Controllers\HRMS\HrmsController, and /api/attendance-weekly plus
| /api/KPI-HRITDashboard still point at
| App\Http\Controllers\api\HRITDashboard\AttendanceApiController.
*/
Route::prefix('attendance')->group(function () {
    // Self service - my attendance calendar and punches
    Route::get('/my-attendance', [\App\Http\Controllers\api\Attendance\AttendanceTrackingApiController::class, 'myAttendance']);
    Route::post('/punch-in', [\App\Http\Controllers\api\Attendance\AttendanceTrackingApiController::class, 'punchIn']);
    Route::post('/punch-out', [\App\Http\Controllers\api\Attendance\AttendanceTrackingApiController::class, 'punchOut']);

    // Report lookups
    Route::get('/report-filters', [\App\Http\Controllers\api\Attendance\AttendanceReportApiController::class, 'filters']);
    Route::get('/employees', [\App\Http\Controllers\api\Attendance\AttendanceReportApiController::class, 'employees']);
    Route::get('/day-detail', [\App\Http\Controllers\api\Attendance\AttendanceReportApiController::class, 'dayDetail']);
    Route::get('/latest-activity-date', [\App\Http\Controllers\api\Attendance\AttendanceReportApiController::class, 'latestActivityDate']);

    // Dashboard analytics (department + employee scoped)
    Route::get('/weekly-summary', [\App\Http\Controllers\api\Attendance\AttendanceDashboardApiController::class, 'weeklySummary']);
    Route::get('/kpi', [\App\Http\Controllers\api\Attendance\AttendanceDashboardApiController::class, 'kpi']);
});

/*
|--------------------------------------------------------------------------
| Intelligent Document Management System (IDMS) API v1
|--------------------------------------------------------------------------
*/
Route::prefix('v1')->middleware('api.session')->group(function () {
    Route::get('documents', [\App\Http\Controllers\api\v1\DocumentController::class, 'index']);
    Route::post('documents', [\App\Http\Controllers\api\v1\DocumentController::class, 'store']);
    Route::get('documents/curriculum', [\App\Http\Controllers\api\v1\DocumentController::class, 'curriculumIndex']);
    Route::get('documents/{id}/curriculum', [\App\Http\Controllers\api\v1\DocumentController::class, 'showCurriculum']);
    Route::post('documents/{id}/curriculum/approve', [\App\Http\Controllers\api\v1\DocumentController::class, 'approveCurriculum']);
    Route::get('documents/extraction-worker/status', [\App\Http\Controllers\api\v1\TextbookController::class, 'workerStatus']);
    Route::post('documents/extraction-worker/start', [\App\Http\Controllers\api\v1\TextbookController::class, 'startWorker'])->middleware('staff.only');
    Route::get('documents/textbooks', [\App\Http\Controllers\api\v1\TextbookController::class, 'standaloneIndex']);
    Route::get('documents/textbook/targets', [\App\Http\Controllers\api\v1\TextbookController::class, 'targets']);
    Route::get('documents/{id}/textbooks', [\App\Http\Controllers\api\v1\TextbookController::class, 'index']);
    Route::get('documents/{id}/textbook/review', [\App\Http\Controllers\api\v1\TextbookController::class, 'review']);
    Route::put('documents/{id}/textbook/review', [\App\Http\Controllers\api\v1\TextbookController::class, 'saveReview']);
    Route::post('documents/{id}/textbook/target', [\App\Http\Controllers\api\v1\TextbookController::class, 'updateTarget']);
    Route::post('documents/{id}/textbook/extract', [\App\Http\Controllers\api\v1\TextbookController::class, 'extractAsTextbook']);
    Route::post('documents/{id}/textbook/approve', [\App\Http\Controllers\api\v1\TextbookController::class, 'approve']);
    Route::post('documents/{id}/textbook/map-chapter', [\App\Http\Controllers\api\v1\TextbookController::class, 'mapChapter']);
    Route::get('documents/{id}/textbook/tree', [\App\Http\Controllers\api\v1\TextbookController::class, 'tree']);
    Route::post('documents/{id}/textbook/rebuild', [\App\Http\Controllers\api\v1\TextbookController::class, 'rebuild']);
    Route::get('documents/extractions/status', [\App\Http\Controllers\api\v1\DocumentController::class, 'extractionStatusBatch']);
    Route::get('documents/{id}', [\App\Http\Controllers\api\v1\DocumentController::class, 'show']);
    Route::get('documents/{id}/extraction', [\App\Http\Controllers\api\v1\DocumentController::class, 'showExtraction']);
    Route::post('documents/{id}/extraction/cancel', [\App\Http\Controllers\api\v1\DocumentController::class, 'cancelExtraction']);
    Route::post('documents/{id}/extraction/retry', [\App\Http\Controllers\api\v1\DocumentController::class, 'retryExtraction']);
    Route::patch('documents/{id}', [\App\Http\Controllers\api\v1\DocumentController::class, 'update']);
    Route::delete('documents/{id}', [\App\Http\Controllers\api\v1\DocumentController::class, 'destroy']);
    Route::get('trash/documents', [\App\Http\Controllers\api\v1\DocumentController::class, 'trash']);
    Route::post('trash/documents/{id}/restore', [\App\Http\Controllers\api\v1\DocumentController::class, 'restore']);
    Route::delete('trash/documents/{id}', [\App\Http\Controllers\api\v1\DocumentController::class, 'purge']);
    Route::post('documents/{id}/confirm', [\App\Http\Controllers\api\v1\DocumentController::class, 'confirm']);
    Route::post('documents/{id}/tags', [\App\Http\Controllers\api\v1\DocumentController::class, 'updateTags']);
    Route::get('documents/{id}/preview', [\App\Http\Controllers\api\v1\DocumentController::class, 'preview']);
    Route::get('documents/{id}/download', [\App\Http\Controllers\api\v1\DocumentController::class, 'download']);
    Route::get('documents/{id}/versions', [\App\Http\Controllers\api\v1\DocumentController::class, 'getVersions']);
    Route::post('documents/{id}/versions', [\App\Http\Controllers\api\v1\DocumentController::class, 'addVersion']);
    Route::post('documents/{id}/versions/{versionNumber}/restore', [\App\Http\Controllers\api\v1\DocumentController::class, 'restoreVersion']);
    Route::get('documents/{id}/related', [\App\Http\Controllers\api\v1\DocumentController::class, 'related']);

    Route::post('search/parse', [\App\Http\Controllers\api\v1\DocumentController::class, 'parseSearch']);
    Route::get('browse/tree', [\App\Http\Controllers\api\v1\DocumentController::class, 'tree']);
    Route::get('tags', [\App\Http\Controllers\api\v1\DocumentController::class, 'tags']);
    Route::get('audit', [\App\Http\Controllers\api\v1\DocumentController::class, 'audit']);
});

/*
|--------------------------------------------------------------------------
| Image Library API v1
|--------------------------------------------------------------------------
| Real, licensed K-12 pictures with descriptions agents and teachers can search. Hosted as an `Images` tab in the Document
| Library UI but a separate system: own tables, storage and search (see ImageLibraryController). Staff only.
*/
Route::prefix('v1/image-library')->middleware(['api.session', 'staff.only'])->group(function () {
    Route::get('assets', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'index']);
    Route::post('assets', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'store']);
    Route::get('assets/{id}', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'show'])->whereNumber('id');
    Route::patch('assets/{id}', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'update'])->whereNumber('id');
    Route::delete('assets/{id}', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'destroy'])->whereNumber('id');
    Route::post('assets/{id}/review', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'reviewAction'])->whereNumber('id');

    Route::get('facets', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'facets']);
    Route::get('curriculum', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'curriculum']);
    Route::get('topics', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'topics']);
    Route::patch('topics/{topicId}', [\App\Http\Controllers\api\v1\ImageLibraryController::class, 'updateTopic'])->whereNumber('topicId');
});

// ------------------------------------------------------------------
// Capture Class Attendance via photo (Next.js). Stateless counterpart of
// front_desk\classFaceAttendanceController; the Blade routes are unchanged.
// Staff only - students/parents get 403.
// ------------------------------------------------------------------
Route::middleware(['api.session', 'staff.only'])->prefix('face-attendance')->group(function () {
    Route::match(['GET', 'POST'], 'class-options', [\App\Http\Controllers\api\FaceAttendanceApiController::class, 'classOptions']);
    Route::post('capture', [\App\Http\Controllers\api\FaceAttendanceApiController::class, 'capture']);
    Route::post('save', [\App\Http\Controllers\api\FaceAttendanceApiController::class, 'save']);
});

// ------------------------------------------------------------------
// Capture Photo (student reference photos for face attendance, Next.js).
// Stateless counterpart of front_desk\studentFaceAttendanceController; the Blade
// routes are unchanged. Students may list/add their own; search and delete are
// admin-only, enforced in the controller.
// ------------------------------------------------------------------
Route::middleware('api.session')->prefix('capture-photo')->group(function () {
    Route::match(['GET', 'POST'], 'list', [\App\Http\Controllers\api\StudentCapturePhotoApiController::class, 'index']);
    Route::match(['GET', 'POST'], 'students', [\App\Http\Controllers\api\StudentCapturePhotoApiController::class, 'searchStudents']);
    Route::post('store', [\App\Http\Controllers\api\StudentCapturePhotoApiController::class, 'store']);
    Route::post('delete', [\App\Http\Controllers\api\StudentCapturePhotoApiController::class, 'destroy']);
});

// ------------------------------------------------------------------
// Live Admin & Student Support Chat (real-time synchronized)
// ------------------------------------------------------------------
Route::prefix('live-chat')->middleware(['api.session', 'livechat.identity'])->group(function () {
    Route::get('session', [\App\Http\Controllers\AI\AiLiveChatController::class, 'sessionGet']);
    Route::post('session', [\App\Http\Controllers\AI\AiLiveChatController::class, 'sessionPost']);
    Route::get('messages', [\App\Http\Controllers\AI\AiLiveChatController::class, 'messagesGet']);
    Route::post('messages', [\App\Http\Controllers\AI\AiLiveChatController::class, 'messagesPost']);
    Route::get('presence', [\App\Http\Controllers\AI\AiLiveChatController::class, 'presenceGet']);
    Route::post('presence', [\App\Http\Controllers\AI\AiLiveChatController::class, 'presencePost']);
    Route::get('slots', [\App\Http\Controllers\AI\AiLiveChatController::class, 'slotsGet']);
    Route::post('slots', [\App\Http\Controllers\AI\AiLiveChatController::class, 'slotsPost']);
    Route::delete('slots', [\App\Http\Controllers\AI\AiLiveChatController::class, 'slotsDelete']);
    Route::get('bookings', [\App\Http\Controllers\AI\AiLiveChatController::class, 'bookingsGet']);
    Route::post('bookings', [\App\Http\Controllers\AI\AiLiveChatController::class, 'bookingsPost']);
    Route::post('meet', [\App\Http\Controllers\AI\AiLiveChatController::class, 'meetPost']);
});

// Centralized Conversational AI Settings (Voice & Language synchronization across LMS K12, Enterprise, Brain, G2G)
Route::match(['get'], 'ai/conversation/settings', [\App\Http\Controllers\AI\ConversationalSettingsController::class, 'getSettings']);
Route::match(['put', 'post'], 'ai/conversation/settings', [\App\Http\Controllers\AI\ConversationalSettingsController::class, 'saveSettings']);

// Teacher Workspace > Video Generation (see VideoGenerationController): reads for staff, spend/publish behind the content-create gate.
// The media route has no session: a <video> tag cannot send a token, so it opens by a signed, expiring address.
Route::get('lms/video-generation/media/{id}/{kind}', [\App\Http\Controllers\api\lms\VideoGenerationController::class, 'media'])
    ->whereNumber('id')->where('kind', 'video|vtt|srt|poster')->middleware('signed:relative')->name('video-generation.media');
Route::get('lms/content-master/{id}/media', [\App\Http\Controllers\api\lms\VideoGenerationController::class, 'contentMasterMedia'])
    ->whereNumber('id')->name('content-master.media');
Route::middleware(['api.session', 'staff.only'])->prefix('lms/video-generation')->group(function () {
    Route::get('history', [\App\Http\Controllers\api\lms\VideoGenerationController::class, 'history']);
    Route::get('projects/{id}', [\App\Http\Controllers\api\lms\VideoGenerationController::class, 'show'])->whereNumber('id');
});
Route::middleware(['api.session', 'lms.auth', 'perm:lms.content,create'])->prefix('lms/video-generation')->group(function () {
    $c = \App\Http\Controllers\api\lms\VideoGenerationController::class;
    Route::post('generate-plan', [$c, 'generatePlan'])->middleware('throttle:10,1');
    Route::post('projects/{id}/plan', [$c, 'updatePlan'])->whereNumber('id');
    Route::post('projects/{id}/approve-plan', [$c, 'approvePlan'])->whereNumber('id');
    Route::post('projects/{id}/reopen-plan', [$c, 'reopenPlan'])->whereNumber('id');
    Route::post('projects/{id}/retry-plan', [$c, 'retryPlan'])->whereNumber('id')->middleware('throttle:10,1');
    Route::post('projects/{id}/render', [$c, 'render'])->whereNumber('id')->middleware('throttle:10,1');
    Route::post('projects/{id}/publish', [$c, 'publish'])->whereNumber('id');
    Route::post('projects/{id}/unpublish', [$c, 'unpublish'])->whereNumber('id');
    Route::post('projects/{id}/discard', [$c, 'discard'])->whereNumber('id');
});

// Course Presentation pilot: the two choices and a read-only source pre-flight. See CoursePresentationController.
Route::middleware(['api.session', 'staff.only'])->prefix('lms/course-presentation')->group(function () {
    Route::get('options', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'options']);
    Route::get('fit', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'fit']);
    Route::get('workflow', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'workflow']);
    Route::get('preflight', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'preflight']);
    Route::get('status', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'status']);
    Route::get('draft', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'draft']);
    Route::get('preview', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'preview']);
});
// Generating spends a model call and approving stores a presentation, so they sit behind the same content-create gate
// the other generators use (a teacher who may add content), plus an allowance for the spend.
Route::middleware(['api.session', 'lms.auth', 'perm:lms.content,create'])->prefix('lms/course-presentation')->group(function () {
    Route::post('generate', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'generate'])->middleware('throttle:10,1');
    Route::post('approve', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'approve']);
    Route::post('discard', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'discard']);
    // Replacing one slide's picture in a draft that is waiting for review (nothing is regenerated or approved).
    Route::get('draft-image/search', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'draftImageSearch'])->middleware('throttle:30,1');
    Route::post('draft-image/replace', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'draftImageReplace'])->middleware('throttle:20,1');
    Route::post('draft-image/remove', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'draftImageRemove'])->middleware('throttle:20,1');
    Route::get('draft-image/access', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'draftImageAccess']);
    Route::post('draft-image/restore', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'draftImageRestore'])->middleware('throttle:20,1');
    // The same for a presentation that is already approved and stored (pilot chapter only): the change is saved with it.
    Route::get('stored-image/states', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'storedImageStates']);
    Route::get('stored-image/search', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'storedImageSearch'])->middleware('throttle:30,1');
    Route::post('stored-image/replace', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'storedImageReplace'])->middleware('throttle:20,1');
    Route::post('stored-image/restore', [\App\Http\Controllers\api\lms\CoursePresentationController::class, 'storedImageRestore'])->middleware('throttle:20,1');
});

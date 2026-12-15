<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    protected $namespace = 'App\Http\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        parent::boot();

        // Simulation Learning: `throttle:simulation-assets`, 30 uploads of a model, image or HDR sky a minute for each caller.
        RateLimiter::for('simulation-assets', function (Request $request) {
            $bearer = trim((string) $request->bearerToken());

            return Limit::perMinute(30)
                ->by($bearer === '' ? 'sim-assets-ip|' . $request->ip() : 'sim-assets|' . sha1($bearer))
                ->response(fn (Request $request, array $headers) => response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Too many uploads. Wait a minute and try again.',
                    'errors' => ['file' => ['Too many uploads. Wait a minute and try again.']],
                    'problems' => ['Too many uploads. Wait a minute and try again.'],
                ], 429, $headers));
        });
//        $this->configureRateLimiting();
//
//        $this->routes(function () {
//            Route::prefix('api')
//                ->middleware('api')
//                ->namespace($this->namespace)
//                ->group(base_path('routes/api.php'));
//
//            Route::middleware('web')
//                ->namespace($this->namespace)
//                ->group(base_path('routes/web.php'));
//        });
    }

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        $this->mapApiRoutes();

        $this->mapWebRoutes();

        $this->mapUserRoutes();

        $this->mapResultRoutes();

        $this->mapResultApiRoutes();

        $this->mapEasyComApiRoutes();

        $this->mapSettingsRoutes();

        $this->mapStudentRoutes();

        $this->mapHostelRoutes();

        $this->mapVisitorRoutes();

        $this->mapInwardOutwardRoutes();

        $this->mapInventoryRoutes();

        $this->mapConsentRoutes();

        $this->mapPTMRoutes();

        $this->mapFeesRoutes();

        $this->mapCalRoutes();

        $this->mapTrancepotRoutes();

        $this->mapFrontdeskRoutes();

        $this->mapImplementationRoutes();

        $this->mapAdmissionRoutes();

        $this->maplmsRoutes();

        $this->mapTeacherApiRoutes();

        $this->mapAdminApiRoutes();

        $this->mapHrmsRoutes();

        $this->mapSkillRoutes();

        $this->mapCustomModuleApiRoutes();

        $this->mapHostelApiRoutes();

        $this->mapTalentManagementRoutes();

        $this->mapAlumniRoutes();
        $this->mapAlumniPortalRoutes();
        $this->mapPublicFeePayRoutes();
        $this->mapSignupRoutes();

        $this->mapOrganizationManagementRoutes();

        $this->mapTaskManagementRoutes();

        $this->mapCompetencyManagementRoutes();

        $this->mapG2gLmsRoutes();

        $this->mapBrainRoutes();

        $this->mapPlatformRoutes();

        $this->mapDocumentRoutes();

        $this->mapMobilePageBuilderRoutes();
    }

    /**
     * Define the "web" routes for the application.
     *
     * These routes all receive session state, CSRF protection, etc.
     *
     * @return void
     */
    protected function mapWebRoutes()
    {
        Route::middleware('web')
            ->namespace($this->namespace)
            ->group(base_path('routes/web.php'));
    }


    protected function mapCustomModuleApiRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/custom_module.php'));
    }

    protected function mapHostelApiRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/api_hostel.php'));
    }

    /**
     * Stateless REST APIs for the Talent Management module (Next.js frontend),
     * migrated as-is from G2G (hp_erp). See routes/talent_management.php.
     */
    protected function mapTalentManagementRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/talent_management.php'));
    }

    /**
     * Alumni Management APIs (staff side). See routes/alumni.php.
     */
    protected function mapAlumniRoutes()
    {
        // Named limiters, keyed per caller AND per action. A bare `throttle:30,1` keys on IP alone, so every
        // route using one shares a single counter with all other API traffic and starts refusing ordinary use.
        foreach (['alumni-upload' => 30, 'alumni-export' => 20, 'alumni-bulk' => 30, 'alumni-conversion' => 10, 'alumni-import' => 20, 'alumni-send' => 20, 'alumni-pay' => 20] as $name => $perMinute) {
            RateLimiter::for($name, function (Request $request) use ($name, $perMinute) {
                $who = $request->bearerToken() ? sha1((string) $request->bearerToken()) : (string) $request->ip();

                return Limit::perMinute($perMinute)->by($name . '|' . $who);
            });
        }

        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/alumni.php'));
    }

    /**
     * Alumni portal APIs (the alumnus's own side). See routes/alumni_portal.php and section 8 of the alumni plan.
     *
     * Limits are keyed on the email (hashed) AND the address: the frontend relay hides the visitor's address from Laravel, so the
     * email key is what actually protects an account, and the address key is a generous ceiling against floods.
     */
    protected function mapAlumniPortalRoutes()
    {
        $emailKey = fn (Request $r) => sha1(mb_strtolower(trim((string) $r->input('email'))));
        RateLimiter::for('portal-login', fn (Request $r) => [Limit::perMinute(8)->by('login|' . $emailKey($r) . '|' . $r->ip()), Limit::perMinute(300)->by('login-ip|' . $r->ip())]);
        RateLimiter::for('portal-register', fn (Request $r) => [Limit::perHour(3)->by('register|' . $emailKey($r)), Limit::perHour(200)->by('register-ip|' . $r->ip())]);
        RateLimiter::for('portal-reset', fn (Request $r) => [Limit::perHour(5)->by('reset|' . $emailKey($r)), Limit::perHour(200)->by('reset-ip|' . $r->ip())]);
        RateLimiter::for('portal-token', fn (Request $r) => Limit::perMinute(120)->by('token|' . $r->ip()));
        RateLimiter::for('portal-api', fn (Request $r) => Limit::perMinute(120)->by('portal|' . sha1((string) $r->bearerToken())));

        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/alumni_portal.php'));
    }

    /**
     * Self-service institute sign-up for the Next.js frontend (/api/signup/...). See routes/signup.php.
     *
     * The frontend relay hides the visitor's address from Laravel, so the real brakes are keyed on the mobile number (the thing an
     * abuser has to vary to burn SMS credit or guess an OTP); the per-address limit is only a generous flood ceiling.
     */
    protected function mapSignupRoutes()
    {
        $mobile = fn (Request $r) => preg_replace('/\D+/', '', (string) $r->input('mobile'));
        RateLimiter::for('signup-start', fn (Request $r) => [Limit::perHour(5)->by('su-start|' . $mobile($r)), Limit::perMinute(60)->by('su-start-ip|' . $r->ip())]);
        RateLimiter::for('signup-verify', fn (Request $r) => [Limit::perMinute(10)->by('su-verify|' . $mobile($r)), Limit::perMinute(120)->by('su-verify-ip|' . $r->ip())]);
        RateLimiter::for('signup-resend', fn (Request $r) => [Limit::perHour(5)->by('su-resend|' . $mobile($r)), Limit::perMinute(60)->by('su-resend-ip|' . $r->ip())]);
        RateLimiter::for('signup-complete', fn (Request $r) => [Limit::perHour(5)->by('su-complete|' . $mobile($r)), Limit::perMinute(30)->by('su-complete-ip|' . $r->ip())]);

        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/signup.php'));
    }

    /**
     * Login-free fee payment for parents (/api/public-pay/{code}). See routes/public_pay.php.
     *
     * The Next.js relay hides the visitor's address from Laravel, so a per-address limit would throttle every parent together.
     * Limits are keyed on school + mobile number (what an abuser would have to vary to scrape or guess) with a generous
     * ceiling per address as a flood backstop.
     */
    protected function mapPublicFeePayRoutes()
    {
        $who = fn (Request $r) => sha1(mb_strtolower((string) $r->route('code')) . '|' . preg_replace('/\D+/', '', (string) $r->input('mobile')));
        RateLimiter::for('public-pay-school', fn (Request $r) => Limit::perMinute(120)->by('pp-school|' . $r->ip()));
        RateLimiter::for('public-pay-lookup', fn (Request $r) => [Limit::perMinute(5)->by('pp-lookup|' . $who($r)), Limit::perMinute(60)->by('pp-lookup-ip|' . $r->ip())]);
        RateLimiter::for('public-pay-fees', fn (Request $r) => [Limit::perMinute(20)->by('pp-fees|' . $who($r)), Limit::perMinute(300)->by('pp-fees-ip|' . $r->ip())]);
        RateLimiter::for('public-pay-start', fn (Request $r) => [Limit::perMinute(6)->by('pp-start|' . $who($r)), Limit::perMinute(120)->by('pp-start-ip|' . $r->ip())]);

        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/public_pay.php'));
    }

    /**
     * Stateless REST APIs for the Organization Management module (Next.js
     * frontend), migrated as-is from G2G (hp_erp). See
     * routes/organization_management.php. Mirrors mapTalentManagementRoutes().
     */
    protected function mapOrganizationManagementRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/organization_management.php'));
    }

    /**
     * Stateless REST APIs for the Task Management module (Next.js frontend),
     * migrated as-is from G2G (hp_erp). See routes/task_management.php.
     * Mirrors mapTalentManagementRoutes().
     */
    protected function mapTaskManagementRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/task_management.php'));
    }

    /**
     * Stateless REST APIs for Competency Management (Talent Management >
     * Employee Profiles, Certifications, Development & Career Paths), migrated
     * as-is from G2G (hp_erp). See routes/competency_management.php. Mirrors
     * mapTalentManagementRoutes().
     */
    protected function mapCompetencyManagementRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/competency_management.php'));
    }

    /**
     * Stateless REST APIs for the LMS module (Next.js frontend, People &
     * Competency > LMS), migrated as-is from G2G. See routes/g2g_lms.php.
     * Mirrors mapTalentManagementRoutes() / mapCompetencyManagementRoutes().
     * Namespaced App\Http\Controllers\G2gLms\* to stay clearly separate from
     * the existing, untouched native LMS (App\Http\Controllers\lms,
     * routes/lms.php — see maplmsRoutes() below).
     */
    protected function mapG2gLmsRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/g2g_lms.php'));
    }

    /**
     * Define the "api" routes for the application.
     *
     * These routes are typically stateless.
     *
     * @return void
     */
    protected function mapApiRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/api.php'));
    }

    protected function mapUserRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/user.php'));
    }

    protected function mapSettingsRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/settings.php'));
    }

    protected function mapResultRoutes()
    {
        Route::middleware('web')
            ->namespace($this->namespace)
            ->group(base_path('routes/result.php'));
    }

    /**
     * Stateless REST APIs for the Result module (Next.js frontend).
     */
    protected function mapResultApiRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/resultapi.php'));
    }

    /**
     * Stateless REST APIs for the Easy Communication module (Next.js frontend).
     *
     * Separate from the Blade easy_com routes in routes/result.php, which stay
     * on the `web` group so the existing Laravel screens are unaffected.
     */
    protected function mapEasyComApiRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/easycomapi.php'));
    }

    protected function mapStudentRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/student.php'));
    }

    protected function mapHostelRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/hostel_management.php'));
    }

    protected function mapVisitorRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/visitor_management.php'));
    }

    protected function mapInwardOutwardRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/inward_outward.php'));
    }

    protected function mapInventoryRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/inventory.php'));
    }

    protected function mapConsentRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/consent.php'));
    }

    protected function mapPTMRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/ptm.php'));
    }

    protected function mapCalRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/cal.php'));
    }

    protected function mapTrancepotRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/tranceport.php'));
    }

    protected function mapFeesRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/fees.php'));
    }

    protected function mapFrontdeskRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/frontdesk.php'));
    }

    protected function mapImplementationRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/implementation.php'));
    }

    protected function mapAdmissionRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/admission.php'));
    }

    protected function maplmsRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/lms.php'));
    }

    protected function mapTeacherApiRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('mobile.jwt')
            ->group(base_path('routes/teacherapi.php'));
    }

    protected function mapAdminApiRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('mobile.jwt')
            ->group(base_path('routes/adminapi.php'));
    }

    protected function mapHrmsRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/hrms.php'));
    }

    protected function mapSkillRoutes()
    {
        Route::namespace($this->namespace)
            ->middleware('web')
            ->group(base_path('routes/skill.php'));
    }

    protected function mapBrainRoutes()
    {
        Route::prefix('api/brain')
            ->middleware('api')
            ->group(base_path('routes/brain.php'));
    }

    /**
     * Platform services — Communication, Scheduler and Workflow.
     *
     * Mounted the same way as the Brain routes: its own prefix and its own file,
     * so routes/api.php and its 170-odd existing endpoints are untouched. Auth
     * (lms.auth) and per-action rights (perm:) are declared inside the file, next
     * to the verbs they gate, rather than here.
     */
    protected function mapPlatformRoutes()
    {
        Route::prefix('api/platform')
            ->middleware('api')
            ->group(function () {
                require base_path('routes/platform.php');

                // One file per platform service (audit, integrations, engines,
                // reports and dashboard), so a service can be added without
                // editing a shared file.
                foreach (glob(base_path('routes/platform/*.php')) ?: [] as $file) {
                    require $file;
                }
            });
    }

    /**
     * Document module — the read-only aggregation layer over the document
     * sources every other module already owns.
     *
     * Mounted like the Platform and Brain routes: its own prefix, its own file.
     * routes/api.php is untouched, and no existing upload, download or delete
     * path changes. Authentication (api.session) is declared inside the file,
     * next to the endpoints it covers.
     */
    protected function mapDocumentRoutes()
    {
        Route::prefix('api/documents')
            ->middleware('api')
            ->group(base_path('routes/documents.php'));
    }

    /**
     * Custom Mobile Page Builder -- authoring + runtime read for
     * render_type = 'webview' menu rows whose page_source is 'custom'.
     *
     * Mounted like the Platform, Brain and Document routes: its own prefix,
     * its own file. routes/api.php is untouched; `api.session` is declared
     * inside routes/mobile_page_builder.php, next to the endpoints it covers.
     */
    protected function mapMobilePageBuilderRoutes()
    {
        Route::prefix('api/mobile-page-builder')
            ->middleware('api')
            ->group(base_path('routes/mobile_page_builder.php'));
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(1000)->by($request->user()?->id ?: $request->ip());
        });
    }
}

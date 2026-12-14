<?php

use App\Http\Controllers\api\SignupApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Self-service institute sign-up for the Next.js frontend - /api/signup/...
|--------------------------------------------------------------------------
| Registered in RouteServiceProvider::mapSignupRoutes(). Deliberately NOT behind api.session / api.jwt: the visitor has no
| account yet. This is the JSON twin of the Blade flow behind web.php's NewLMS_temp_signup / NewLMS_signup / preload-institute /
| add-institute routes, which stay untouched. The steps run in order: start (sends the OTP) -> verify -> complete.
*/
Route::prefix('signup')->controller(SignupApiController::class)->group(function () {
    Route::post('start', 'start')->middleware('throttle:signup-start');
    Route::post('verify', 'verify')->middleware('throttle:signup-verify');
    Route::post('resend', 'resend')->middleware('throttle:signup-resend');
    Route::post('complete', 'complete')->middleware('throttle:signup-complete');
});

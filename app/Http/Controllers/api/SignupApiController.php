<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\temp_signupModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use function App\Helpers\sendSMS;

/**
 * JSON sign-up for the Next.js frontend. It replaces the Blade-only flow in NewLMS_ApiController (whose JSON branch never
 * returned success after the OTP step) while reusing that controller's INSERT_* provisioning methods, so a new institute is
 * created exactly as it always was.
 *
 * Steps: start -> verify -> complete. `complete` refuses to run unless `verify` succeeded for the same mobile number, which the
 * old Blade flow never enforced server-side.
 */
class SignupApiController extends Controller
{
    private const OTP_TTL_MINUTES = 10;
    private const MAX_OTP_ATTEMPTS = 5;
    private const MAX_RESENDS_PER_HOUR = 3;
    private const VERIFIED_TTL_MINUTES = 30;
    private const MAX_LOGO_BYTES = 2 * 1024 * 1024;

    private const BOARDS = ['GSEB', 'BSEB', 'BSEAP', 'CBSE'];
    // Label the Blade form posted => key the INSERT_* methods read.
    private const SECTIONS = [
        'PRE-PRIMARY' => 'PRE_PRI',
        'PRIMARY' => 'PRI',
        'SECONDARY' => 'SEC',
        'HIGH-SECONDARY' => 'HSEC',
    ];
    private const LOGO_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function start(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'first_name' => ['required', 'string', 'max:100', 'regex:/^([a-zA-Z]+)(\s[a-zA-Z]+)*$/'],
            'last_name' => ['required', 'string', 'max:100', 'regex:/^([a-zA-Z]+)(\s[a-zA-Z]+)*$/'],
            'email' => ['required', 'email', 'max:250'],
            'mobile' => ['required', 'digits:10'],
            'institute_name' => ['required', 'string', 'max:250'],
            'institute_type' => ['required', 'in:school,college'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $mobile = $request->input('mobile');
        $email = $request->input('email');

        // Sign-in is by email and takes the first active match, so a second account on the same email could never be
        // reached (and would sit beside someone else's). The old check only refused when email AND mobile both matched.
        $emailTaken = DB::table('tbluser')->where('email', $email)->where('status', 1)->exists()
            || DB::table('tblstudent')->where('email', $email)->exists();
        if ($emailTaken) {
            return $this->fail('An account with this email already exists. Sign in, or use a different email.', 409);
        }

        $otp = $this->newOtp();

        // Only the account owner's details are kept; institute_type travels with the client and is re-validated in `complete`.
        $row = [
            'user_type' => 'Admin',
            'first_name' => $request->input('first_name'),
            'last_name' => $request->input('last_name'),
            'email' => $email,
            'otp' => $otp,
            'institute_name' => $request->input('institute_name'),
            'syear' => date('Y'),
            'ip_address' => $request->ip(),
        ];
        // Saved before the SMS goes out: the OTP always sits in temp_signup.otp, so staff can read it from the table
        // when the SMS gateway is not set up (the old flow relied on this too).
        temp_signupModel::updateOrCreate(['mobile' => $mobile], $row);
        $this->rememberOtp($mobile);

        if (! $this->sendOtp($mobile, $otp)) {
            return $this->fail('We could not send the OTP. Try again in a moment.', 502);
        }

        return $this->ok('We have sent a 6-digit OTP to your mobile number.');
    }

    public function verify(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'mobile' => ['required', 'digits:10'],
            'otp' => ['required', 'digits:6'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $mobile = $request->input('mobile');
        $row = temp_signupModel::where('mobile', $mobile)->first();

        // One message for "no sign-up in progress", "expired" and "wrong code" so the endpoint does not reveal which numbers are mid-signup.
        $generic = 'That OTP is incorrect or has expired. Check it or request a new one.';
        if (! $row || ! Cache::has($this->issuedKey($mobile))) {
            return $this->fail($generic, 422);
        }

        $attemptsKey = $this->attemptsKey($mobile);
        if ((int) Cache::get($attemptsKey, 0) >= self::MAX_OTP_ATTEMPTS) {
            // Burn the code: five wrong guesses means the next one must be a fresh OTP.
            Cache::forget($this->issuedKey($mobile));

            return $this->fail('Too many incorrect attempts. Request a new OTP.', 429);
        }

        if (! hash_equals((string) $row->otp, (string) $request->input('otp'))) {
            Cache::put($attemptsKey, (int) Cache::get($attemptsKey, 0) + 1, now()->addMinutes(self::OTP_TTL_MINUTES));

            return $this->fail($generic, 422);
        }

        Cache::forget($attemptsKey);
        Cache::forget($this->issuedKey($mobile));
        Cache::put($this->verifiedKey($mobile), true, now()->addMinutes(self::VERIFIED_TTL_MINUTES));

        return $this->ok('Mobile number verified.', [
            'first_name' => $row->first_name,
            'last_name' => $row->last_name,
            'email' => $row->email,
            'institute_name' => $row->institute_name,
        ]);
    }

    public function resend(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['mobile' => ['required', 'digits:10']]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $mobile = $request->input('mobile');
        $row = temp_signupModel::where('mobile', $mobile)->first();
        if (! $row) {
            return $this->fail('Start the sign-up again to get an OTP.', 422);
        }

        // Anonymous endpoint that spends SMS credit: at most three sends per number per hour.
        $key = 'signup_resend:' . $mobile;
        if ((int) Cache::get($key, 0) >= self::MAX_RESENDS_PER_HOUR) {
            return $this->fail('Too many OTP requests. Try again later.', 429);
        }
        Cache::put($key, (int) Cache::get($key, 0) + 1, now()->addHour());

        // The Blade flow's resend texted a new code but never saved it, so the new code could not verify. Save it first.
        $otp = $this->newOtp();
        $row->update(['otp' => $otp]);
        $this->rememberOtp($mobile);

        if (! $this->sendOtp($mobile, $otp)) {
            return $this->fail('We could not send the OTP. Try again in a moment.', 502);
        }

        return $this->ok('We have sent a new OTP.');
    }

    public function complete(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'mobile' => ['required', 'digits:10'],
            'mode' => ['required', 'in:preload,institute'],
            'institute_type' => ['required', 'in:school,college'],
            'boards' => ['required_if:mode,institute', 'array', 'max:' . count(self::BOARDS)],
            'boards.*' => ['string', 'in:' . implode(',', self::BOARDS)],
            'sections' => ['required_if:mode,institute', 'array', 'max:' . count(self::SECTIONS)],
            'sections.*' => ['string', 'in:' . implode(',', array_keys(self::SECTIONS))],
            'logo' => ['nullable', 'string'],
        ]);
        if ($validator->fails()) {
            return $this->invalid($validator);
        }

        $mobile = $request->input('mobile');
        if (! Cache::has($this->verifiedKey($mobile))) {
            return $this->fail('Verify your mobile number first.', 403);
        }

        $row = temp_signupModel::where('mobile', $mobile)->first();
        if (! $row) {
            return $this->fail('Start the sign-up again.', 422);
        }

        try {
            if ($request->input('mode') === 'preload') {
                $emailSent = $this->provisionPreloadUser($row);
            } else {
                $emailSent = $this->provisionInstitute($row, $request);
            }
        } catch (\Throwable $e) {
            // Full detail stays in the log; the caller only gets a safe message.
            Log::error('Self-service sign-up failed', ['module' => 'signup', 'mobile_tail' => substr($mobile, -4), 'error' => $e->getMessage()]);

            return $this->fail('We could not finish setting up your account. Try again or contact support.', 500);
        }

        // Replay guard: a finished sign-up must not be completable twice from the same OTP.
        $row->delete();
        Cache::forget($this->verifiedKey($mobile));

        return $this->ok(
            $emailSent
                ? 'Your account is ready. We emailed your sign-in details.'
                : 'Your account is ready, but we could not email your sign-in details. Contact support to get them.',
            ['email' => $row->email, 'email_sent' => $emailSent]
        );
    }

    /** "Use your institute data": a fresh tenant (client, school, profiles, admin user, academic setup, menus, rights). */
    private function provisionInstitute(temp_signupModel $row, Request $request): bool
    {
        $logoFile = $this->storeLogo((string) $request->input('logo', ''));

        $section = [];
        foreach ($request->input('sections', []) as $label) {
            $section[self::SECTIONS[$label]] = $label;
        }
        $board = array_values(array_unique($request->input('boards', [])));
        $instituteType = $request->input('institute_type');

        $legacy = $this->legacy();
        $user = DB::transaction(function () use ($legacy, $row, $logoFile, $instituteType, $section, $board) {
            $clientId = $legacy->INSERT_CLIENT($row);
            $subInstituteId = $legacy->INSERT_SCHOOLSETUP($row, $clientId, $logoFile, $instituteType);
            $legacy->INSERT_USERPROFILEMASTER($subInstituteId);
            $userId = $legacy->INSERT_USER($row, $subInstituteId, $logoFile);
            $legacy->INSERT_ACADEMIC_YEAR($subInstituteId);
            // Argument order matches NewLMS_ApiController::add_institute(); INSERT_ACADEMIC_SECTION names its two parameters the other way round.
            $legacy->INSERT_ACADEMIC_SECTION($subInstituteId, $section, $board);
            $legacy->INSERT_STANDARD($subInstituteId, $section, $board);
            $legacy->INSERT_DIVISION($subInstituteId, $board);
            $legacy->INSERT_SUBJECT($subInstituteId, $board);
            $legacy->INSERT_STUDENTQUOTA($subInstituteId, $board);
            $legacy->INSERT_MENUMASTER($subInstituteId, $board);
            $legacy->INSERT_RIGHTS($row, $subInstituteId, $board);

            return DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $subInstituteId)->where('status', 1)->first();
        });

        return $this->sendWelcomeMail(
            ucfirst($user->first_name . ' ' . $user->last_name),
            $user->email
        );
    }

    /**
     * "Use preload data": the user joins the shared demo institute instead of getting their own. Ids come from config so a
     * deployment can point at its own demo tenant; the defaults are the values the Blade flow hard-coded.
     */
    private function provisionPreloadUser(temp_signupModel $row): bool
    {
        $userName = $row->first_name . '_' . $row->last_name;
        $password = 'admin';

        DB::table('tbluser')->insert([
            'user_name' => $userName,
            'password' => $password,
            'name_suffix' => '',
            'first_name' => $row->first_name,
            'last_name' => $row->last_name,
            'email' => $row->email,
            'mobile' => $row->mobile,
            'gender' => $row->gender,
            'birthdate' => $row->birthdate,
            'user_profile_id' => 1,
            'join_year' => date('Y'),
            'sub_institute_id' => config('signup.preload_sub_institute_id'),
            'client_id' => config('signup.preload_client_id'),
            'status' => 1,
            'created_on' => date('d-m-y'),
        ]);

        return $this->sendWelcomeMail($userName, $row->email);
    }

    private function sendWelcomeMail(string $userName, string $email): bool
    {
        try {
            Mail::send('email.signupmail', ['user_name' => $userName, 'email' => $email, 'password' => 'admin'], function ($message) use ($email) {
                $message->to($email);
                $message->subject('Welcome To Triz Family!');
            });

            return true;
        } catch (\Throwable $e) {
            Log::warning('Sign-up welcome email failed', ['module' => 'signup', 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Saves the optional cropped logo (a base64 data URI from the browser) the way add_institute() did: into public/admin_dep/images
     * and the public disk. The old code fetched whatever URL it was given; here only image bytes of a known type and size are accepted.
     */
    private function storeLogo(string $dataUri): string
    {
        if ($dataUri === '') {
            return ' ';
        }
        if (! preg_match('#^data:image/[a-z+.-]+;base64,([A-Za-z0-9+/=\r\n]+)$#i', $dataUri, $m)) {
            throw new \InvalidArgumentException('Logo is not a base64 image.');
        }
        $bytes = base64_decode($m[1], true);
        if ($bytes === false || strlen($bytes) > self::MAX_LOGO_BYTES) {
            throw new \InvalidArgumentException('Logo is invalid or too large.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! isset(self::LOGO_TYPES[$mime])) {
            throw new \InvalidArgumentException('Logo must be a PNG, JPEG or WebP image.');
        }

        $fileName = time() . '_' . bin2hex(random_bytes(4)) . '.' . self::LOGO_TYPES[$mime];
        $dir = public_path('admin_dep/images');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($dir . DIRECTORY_SEPARATOR . $fileName, $bytes);
        Storage::disk('public')->put('user/' . $fileName, $bytes);

        return $fileName;
    }

    private function legacy(): NewLMS_ApiController
    {
        return app(NewLMS_ApiController::class);
    }

    private function newOtp(): string
    {
        return (string) random_int(100000, 999999);
    }

    private function sendOtp(string $mobile, string $otp): bool
    {
        // sub_institute 1 owns the SMS gateway credentials, as in the Blade flow.
        $result = sendSMS($mobile, 'Dear Parent, Your OTP is ' . $otp . '.', 1);
        if (($result['error'] ?? 0) == 1) {
            Log::warning('Sign-up OTP SMS failed', ['module' => 'signup', 'error' => $result['message'] ?? '']);

            // No gateway row for the owner institute: nothing can be texted, but the OTP is already in temp_signup.otp, so the
            // sign-up carries on and staff pass the code on (as with the old flow, which ignored this error). Any other failure,
            // such as the gateway being unreachable, still stops the sign-up.
            return ($result['message'] ?? '') === 'Please add api details first.';
        }

        return true;
    }

    private function rememberOtp(string $mobile): void
    {
        Cache::put($this->issuedKey($mobile), true, now()->addMinutes(self::OTP_TTL_MINUTES));
        Cache::forget($this->attemptsKey($mobile));
        Cache::forget($this->verifiedKey($mobile));
    }

    private function issuedKey(string $mobile): string
    {
        return 'signup_otp_issued:' . $mobile;
    }

    private function attemptsKey(string $mobile): string
    {
        return 'signup_otp_attempts:' . $mobile;
    }

    private function verifiedKey(string $mobile): string
    {
        return 'signup_verified:' . $mobile;
    }

    private function ok(string $message, array $data = []): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => (object) $data]);
    }

    private function fail(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    private function invalid(\Illuminate\Contracts\Validation\Validator $validator): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422);
    }
}

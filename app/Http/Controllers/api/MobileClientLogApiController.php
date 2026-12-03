<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The mobile app reports, in one line, that a screen fell back from the newer API call to the legacy one.
 *
 * It exists so that someone can see, on the server, which screens still depend on legacy calls: on a user's phone
 * that fall-back was only a debug print. Who is asking comes from the verified token (`api.session`), never from the
 * body. Nothing is stored in a table; the line goes to storage/logs/mobile-client-<date>.log.
 */
class MobileClientLogApiController extends Controller
{
    private const EVENTS = ['legacy_fallback'];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'string', 'in:'.implode(',', self::EVENTS)],
            'screen' => ['required', 'string', 'max:120'],
            'reason' => ['nullable', 'string', 'max:400'],
            'app_version' => ['nullable', 'string', 'max:30'],
            'platform' => ['nullable', 'string', 'max:20'],
        ]);

        $session = $request->session();

        Log::channel('mobile_client')->info($data['event'], [
            'screen' => $this->clean($data['screen']),
            'reason' => $this->clean($data['reason'] ?? ''),
            'app_version' => $this->clean($data['app_version'] ?? ''),
            'platform' => $this->clean($data['platform'] ?? ''),
            'user_id' => (int) $session->get('user_id'),
            'profile_id' => (int) $session->get('user_profile_id'),
            'sub_institute_id' => (int) $session->get('sub_institute_id'),
            'is_student' => (bool) $session->get('is_student'),
        ]);

        return response()->json(['success' => true]);
    }

    /** One line, no control characters (so a crafted value cannot forge a second log line), no secrets in a URL. */
    private function clean(string $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $value = preg_replace('/(token|ticket|pin|otp|password)=[^&\s]+/i', '$1=***', $value) ?? '';

        return trim($value);
    }
}

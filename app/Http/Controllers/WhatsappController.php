<?php

namespace App\Http\Controllers;

use App\Models\IncomingMessage;
use App\Models\PayrollType;
use App\Models\student\tblstudentModel;
use App\Models\user\tbluserModel;
use App\Models\WhatappUserDetail;
use App\Models\WhatsappSentMessage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use function App\Helpers\FeeMonthId;
use function App\Helpers\is_mobile;
use function App\Helpers\SearchStudent;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Facades\Storage;

class WhatsappController extends Controller
{
    public function whatsapp_user_details(Request $request)
    {
        $type = $request->type ?? '';
        $data['data'] = WhatappUserDetail::all();
        $data['is_hidden'] = false;
        if (WhatappUserDetail::where('sub_institute_id', session()->get('sub_institute_id'))->count()) {
            $data['is_hidden'] = true;
        }
        return is_mobile($type, 'whatsapp.whatsapp_user_details.index', $data, "view");
    }

    public function whatsappSentGenerateReport(Request $request)
    {
        $type = $request->type ?? '';
        $res = session()->get('data');
        return is_mobile($type, 'whatsapp.whatsapp_send_messages.generate_report', [], "view");
    }

    public function whatsappSentGenerateReportDetails(Request $request)
    {
        $type = $request->type ?? '';
        $sub_institute_id = session()->get('sub_institute_id');
        $syear = session()->get('syear');
        $data = WhatsappSentMessage::with('student')->with('standard')->with('division')->with('messages')->where(['sub_institute_id' => $sub_institute_id, 'syear' => $syear]);

        if ($request->standard) {
            $data->where('standard_id', $request->standard);
        }

        if ($request->division) {
            $data->where('division_id', $request->division);
        }

        if ($request->from_date && $request->to_date) {
            $from_date = \Carbon\Carbon::parse($request->from_date)->format('Y-m-d');
            $to_date = \Carbon\Carbon::parse($request->to_date)->format('Y-m-d');
            $data->whereBetween('sent_date', [$from_date, $to_date]);
        }
        $data = $data->orderBy('id', 'DESC')->get();
        $result['stu_data'] = $data;
        $result['grade_id'] = $request->grade;
        $result['standard_id'] = $request->standard;
        $result['division_id'] = $request->division;
        $result['from_date'] = $request->from_date;
        $result['to_date'] = $request->to_date;
        return is_mobile($type, 'whatsapp.whatsapp_send_messages.generate_report', $result, "view");
    }

    public function whatsapp_send_messages(Request $request)
    {
        $type = $request->type ?? '';
        $sub_institute_id = session()->get('sub_institute_id');
        $syear = session()->get('syear');
        if ($type == "API") {
            $sub_institute_id = $request->get('sub_institute_id');
            $syear = $request->get('syear');
        }

        $data['data'] = WhatsappSentMessage::with('student')->with('standard')->with('division')->where(['sub_institute_id' => $sub_institute_id, 'syear' => $syear])->orderBy('id', 'DESC')->limit(2500)->get()->toArray();
        return is_mobile($type, 'whatsapp.whatsapp_send_messages.index', $data, "view");
    }

    public function whatsappUserDetailsCreate(Request $request, $id = 0)
    {
        $type = $request->type ?? '';

        if ($id) {
            $WhatsappUserDetail = WhatappUserDetail::find($id);
            return is_mobile($type, 'whatsapp.whatsapp_user_details.create', $WhatsappUserDetail, "view");
        }
        $WhatsappUserDetail['user_whatsapp_no'] = '';
        $WhatsappUserDetail['cloud_api_access_token'] = '';
        $WhatsappUserDetail['cloud_api_phone_number_id'] = '';
        $WhatsappUserDetail['created_by'] = '';
        $WhatsappUserDetail['id'] = 0;
        return is_mobile($type, 'whatsapp.whatsapp_user_details.create', $WhatsappUserDetail, "view");
    }

    public function whatsappSendMessageCreate(Request $request, $id = 0)
    {
        $type = $request->type ?? '';
        if ($id) {
            $WhatsappUserDetail = WhatsappSentMessage::find($id);
            return is_mobile($type, 'whatsapp.whatsapp_user_details.create', $WhatsappUserDetail, "view");
        }
        return is_mobile($type, 'whatsapp.whatsapp_send_messages.create', [], "view");
    }

    public function whatsappUserDetailsStore(Request $request)
    {
        $type = $request->type ?? '';
        $request->validate([
            'user_whatsapp_no' => 'required',
            'cloud_api_access_token' => 'required',
            'cloud_api_phone_number_id' => 'required',
        ]);

        if ($request->id > 0) {
            $payrollType = WhatappUserDetail::find($request->id);
        } else {
            $payrollType = new WhatappUserDetail();
        }
        $payrollType->user_whatsapp_no = $request->user_whatsapp_no;
        $payrollType->cloud_api_access_token = $request->cloud_api_access_token;
        $payrollType->cloud_api_phone_number_id = $request->cloud_api_phone_number_id;
        $payrollType->api_type = 'cloud_api';
        $payrollType->sub_institute_id = session()->get('sub_institute_id');
        $payrollType->created_by = session()->get('user_profile_id');
        $payrollType->created_by_name = session()->get('name');
        $payrollType->save();

        return is_mobile($type, 'whatsapp-user-details', [], "redirect");
    }

    public function mediaFound($message)
    {
        preg_match('/<img[^>]+src="([^"]+)"/i', $message, $matches);
        if (isset($matches[1])) {
            $imageUrl = $matches[1];
            $message = preg_replace('/<img[^>]*>/i', '<a href="' . $imageUrl . '">' . $imageUrl . '</a>', $message);
        }
        $textPattern = '/(^|<\/a>)(.*?)(<a href="|$)/us';
        $textMatches = [];
        preg_match_all($textPattern, $message, $textMatches);

        $textSections = [];
        $currentSection = '';

        foreach ($textMatches[2] as $match) {
            if (!empty(trim($match))) {
                $currentSection .= $match;
            } else {
                if (!empty($currentSection)) {
                    $textSections[] = $currentSection;
                    $currentSection = '';
                }
            }
        }
        if (!empty($currentSection)) {
            $textSections[] = $currentSection;
        }
        $hrefPattern = '/<a href="(.*?)">/';
        $hrefMatches = $hrefLinks = [];
        preg_match_all($hrefPattern, $message, $hrefMatches);
        foreach ($hrefMatches[1] as $href) {
            $parsedUrl = parse_url($href);
            if (isset($parsedUrl['path'])) {
                $path = ltrim($parsedUrl['path'], '/');
                if (isset($parsedUrl['query'])) {
                    $path .= '?' . $parsedUrl['query'];
                }
                if (isset($parsedUrl['fragment'])) {
                    $path .= '#' . $parsedUrl['fragment'];
                }
                $hrefLinks[] = $path;
            } else {
                $hrefLinks[] = $href;
            }
        }

        return [$textSections, $hrefLinks];
    }

    public function index(Request $request)
    {
        if (session()->has('data')) {
            $data_arr = session('data');
            if (isset($data_arr['message'])) {
                $data['message'] = $data_arr['message'];
            }
        }
        $data['data'] = array();
        $type = $request->input('type');
        return is_mobile($type, "whatsapp/whatsapp_send_messages/create", $data, "view");
    }

    public function create(Request $request)
    {
        $type = $request->input('type');
        $student_data = SearchStudent($request->get('grade'), $request->get('standard'), $request->get('division'));
        $responce_arr['grade'] = $request->get('grade');
        $responce_arr['standard'] = $request->get('standard');
        $responce_arr['division'] = $request->get('division');

        foreach ($student_data as $id => $arr) {
            $responce_arr['stu_data'][$id]['sr.no'] = $id + 1;
            $responce_arr['stu_data'][$id]['enrollment_no'] = $arr['enrollment_no'];
            $responce_arr['stu_data'][$id]['name'] = $arr['first_name'] . ' ' . $arr['middle_name'] . ' ' . $arr['last_name'];
            $responce_arr['stu_data'][$id]['student_id'] = $arr['student_id'];
            $responce_arr['stu_data'][$id]['mobile'] = $arr['mobile'];
        }
        return is_mobile($type, "whatsapp/whatsapp_send_messages/add", $responce_arr, "view");
    }

    public function whatsappSendMessageStore(Request $request)
    {
        $type = $request->type ?? '';
        $request->validate([
            'message' => 'required',
            'sendNotification' => 'required|array'
        ]);

        $token = WhatappUserDetail::where('sub_institute_id', session()->get('sub_institute_id'))->first();
        if (empty($token) || empty($token->cloud_api_access_token) || empty($token->cloud_api_phone_number_id)) {
            $res['status_code'] = 0;
            $res['message'] = "WhatsApp configuration missing";
            return is_mobile($type, 'whatsapp_send_messages.index', $res, "redirect");
        }

        list($textArray, $hrefArray) = $this->mediaFound($request->message);

        $i = 0;
        if (isset($textArray[0]) && !empty($request->sendNotification)) {
            foreach ($request->sendNotification as $studentId => $on) {
                $student = tblstudentModel::where([['id', $studentId], ['sub_institute_id', session()->get('sub_institute_id')]])->first();
                if (!empty($student) && $student['mobile'] != null && strlen($student['mobile']) == 10 && !in_array(substr($student['mobile'], 0, 1), [0, 1, 2, 3, 4, 5])) {
                    if ($i > 0) {
                        usleep(300000);
                    }
                    $i++;
                    $cloudResponse = $this->sendWhatsappCloudApi(
                        '91' . $student['mobile'],
                        $request->message,
                        $token->cloud_api_access_token,
                        $token->cloud_api_phone_number_id,
                        !empty($hrefArray) ? $hrefArray[0] : null
                    );
                    if (isset($cloudResponse['error']) || (isset($cloudResponse['messages'][0]['error']) && !empty($cloudResponse['messages'][0]['error']))) {
                        $errorStatus = json_encode($cloudResponse['error'] ?? $cloudResponse['messages'][0]['error']);
                        $messageStatus = 'failed';
                        $messagesid = null;
                    } else {
                        $messageStatus = isset($cloudResponse['messages'][0]['status']) ? $cloudResponse['messages'][0]['status'] : 'unknown';
                        $errorStatus = null;
                        $messagesid = isset($cloudResponse['messages'][0]['id']) ? $cloudResponse['messages'][0]['id'] : null;
                    }
                    $saveMesasge = new WhatsappSentMessage();
                    $saveMesasge->sub_institute_id = session()->get('sub_institute_id');
                    $saveMesasge->syear = session()->get('syear');
                    $saveMesasge->standard_id = $request->standard;
                    $saveMesasge->division_id = $request->division;
                    $saveMesasge->student_id = $student['id'];
                    $saveMesasge->message = $request->message;
                    $saveMesasge->whatsapp_number = "+91" . $student['mobile'];
                    $saveMesasge->attachment = !empty($hrefArray) ? $hrefArray[0] : null;
                    $saveMesasge->sent_date = Carbon::today();
                    $saveMesasge->message_status = $messageStatus;
                    $saveMesasge->message_error = $errorStatus;
                    $saveMesasge->uri = $messagesid;
                    $saveMesasge->api_type = 'cloud_api';
                    $saveMesasge->created_by = session()->get('user_profile_id');
                    $saveMesasge->created_by_name = session()->get('name');
                    $saveMesasge->save();
                }
            }
        }

        if ($i != 0) {
            $res['status_code'] = 1;
            $res['message'] = "Message Sent to All Users";
        } else {
            $res['status_code'] = 0;
            $res['message'] = "Oops ! something went wrong";
        }
        return is_mobile($type, 'whatsapp_send_messages.index', $res, "redirect");
    }

    public function whatsappSendReplyMessageStore(Request $request)
    {
        $type = $request->type ?? '';
        $request->validate([
            'message' => 'required',
            'wid' => 'required'
        ]);

        $token = WhatappUserDetail::where('sub_institute_id', session()->get('sub_institute_id'))->first();
        if (empty($token) || empty($token->cloud_api_access_token) || empty($token->cloud_api_phone_number_id)) {
            $res['status_code'] = 0;
            $res['message'] = "WhatsApp configuration missing";
            return is_mobile($type, ['route' => 'whatsapp_show_reply', 'id' => $request->wid], [], "redirect", [], 1);
        }

        list($textArray, $hrefArray) = $this->mediaFound($request->message);

        $i = 0;
        if (isset($textArray[0])) {
            $i++;
            $cloudResponse = $this->sendWhatsappCloudApi(
                $request->wid,
                $request->message,
                $token->cloud_api_access_token,
                $token->cloud_api_phone_number_id,
                !empty($hrefArray) ? $hrefArray[0] : null
            );
            $messageStatus = isset($cloudResponse['messages'][0]['status']) ? $cloudResponse['messages'][0]['status'] : 'unknown';
            $errorStatus = isset($cloudResponse['messages'][0]['error']) ? json_encode($cloudResponse['messages'][0]['error']) : null;
            $messagesid = isset($cloudResponse['messages'][0]['id']) ? $cloudResponse['messages'][0]['id'] : null;

            $incommigMessage = new IncomingMessage();
            $incommigMessage->message_sid = $messagesid;
            $incommigMessage->whatsapp_number = "+" . $request->wid;
            $incommigMessage->account_sid = $messagesid;
            $incommigMessage->type = "outgoing";
            $incommigMessage->message = $request->message;
            $incommigMessage->message_date = Carbon::now();
            $incommigMessage->save();
        }

        if ($i != 0) {
            $res['status_code'] = 1;
            $res['message'] = "Message Sent";
        } else {
            $res['status_code'] = 0;
            $res['message'] = "Oops ! something went wrong";
        }

        IncomingMessage::where('whatsapp_number', "+" . $request->wid)->update([
            'is_seen' => 1
        ]);

        return is_mobile($type, ['route' => 'whatsapp_show_reply', 'id' => $request->wid], [], "redirect", [], 1);
    }

    public function whatsappUserDetailsDestroy(Request $request, $id)
    {
        if ($id > 0) {
            WhatappUserDetail::where('id', $id)->delete();
        }
        return redirect('whatsapp-user-details');
    }

    public function updateMessageStatus($sub_institute_id, $syear)
    {
    }

    public function updateDeliveryStatus(Request $request)
    {
        return true;
    }

    private function normalizeWhatsappTemplateText($message)
    {
        $message = preg_replace('/<br\s*\/?\s*>/i', "\n", $message);
        $message = strip_tags($message);
        $message = html_entity_decode($message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $message = str_replace('&nbsp;', ' ', $message);
        $message = str_replace(["\r\n", "\r", "\\r\\n", "\\r"], "\n", $message);
        $message = str_replace('\\n', "\n", $message);
        $message = str_replace(["\t", "\\t"], ' ', $message);
        return $message;
    }

    private function cleanWhatsappTemplateText($message)
    {
        $message = $this->normalizeWhatsappTemplateText($message);
        $message = preg_replace('/\s{2,}/', ' ', $message);
        return trim($message);
    }

    private function getWhatsappTemplateVariableCount($message)
    {
        $message = $this->normalizeWhatsappTemplateText($message);
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $message, $matches);
        if (!empty($matches[1])) {
            $variables = array_map('intval', $matches[1]);
            return count(array_unique($variables));
        }

        $lines = preg_split('/\n+/', $message, -1, PREG_SPLIT_NO_EMPTY);
        $lines = array_values(array_filter(array_map('trim', $lines), function ($line) {
            return $line !== '';
        }));

        return min(count($lines), 3);
    }

    private function getWhatsappTemplateName($message)
    {
        $variableCount = $this->getWhatsappTemplateVariableCount($message);
        if ($variableCount === 2) {
            return 'p2';
        }
        if ($variableCount >= 3) {
            return 'p3';
        }
        return 'parents_';
    }

    private function getWhatsappTemplateParameters($message)
    {
        $message = $this->normalizeWhatsappTemplateText($message);
        if ($this->cleanWhatsappTemplateText($message) === '') {
            return [];
        }

        preg_match_all('/\{\{\s*\d+\s*\}\}/', $message, $matches);
        if (!empty($matches[0])) {
            $parts = preg_split('/\{\{\s*\d+\s*\}\}/', $message, -1, PREG_SPLIT_NO_EMPTY);
            $parts = array_values(array_filter(array_map([$this, 'cleanWhatsappTemplateText'], $parts), function ($part) {
                return $part !== '';
            }));
        } else {
            $parts = preg_split('/\n+/', $message, -1, PREG_SPLIT_NO_EMPTY);
            $parts = array_values(array_filter(array_map([$this, 'cleanWhatsappTemplateText'], $parts), function ($part) {
                return $part !== '';
            }));

            if (count($parts) <= 1) {
                return [['type' => 'text', 'text' => $this->cleanWhatsappTemplateText($message)]];
            }
        }

        $variableCount = min($this->getWhatsappTemplateVariableCount($message), 3);
        if ($variableCount > 0 && count($parts) > $variableCount) {
            $parts[$variableCount - 1] = trim($parts[$variableCount - 1] . ' ' . implode(' ', array_slice($parts, $variableCount)));
            $parts = array_slice($parts, 0, $variableCount);
        }

        $parameters = array_map(function ($part) {
            return ['type' => 'text', 'text' => $part];
        }, $parts);

        while (count($parameters) < $variableCount) {
            $parameters[] = ['type' => 'text', 'text' => ''];
        }

        return $parameters;
    }

    private function getWhatsappTemplateLanguageCodes()
    {
        return ['en_US', 'en', 'en_GB'];
    }

    private function getWhatsappPayload($to, $message, $cleanMessage, $imageUrl, $languageCode)
    {
        $payload = [
            "messaging_product" => "whatsapp",
            "to" => $to
        ];

        if (!empty($imageUrl)) {
            $payload["type"] = "image";
            $payload["image"] = [
                "link" => $imageUrl,
                "caption" => $cleanMessage
            ];
        } else {
            $payload["type"] = "template";
            $payload["template"] = [
                "name" => $this->getWhatsappTemplateName($message),
                "language" => ["code" => $languageCode],
                "components" => [
                    [
                        "type" => "body",
                        "parameters" => $this->getWhatsappTemplateParameters($message)
                    ]
                ]
            ];
        }

        return $payload;
    }

    private function postWhatsappCloudApiRequest($client, $url, $accessToken, $payload)
    {
        try {
            $response = $client->post($url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $accessToken,
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
                // Guzzle waits forever by default; an unanswered request must fail (and be retried by the caller)
                // instead of freezing whoever is sending, such as the background automation worker.
                'connect_timeout' => 8,
                'timeout' => 20,
            ]);

            return [json_decode($response->getBody(), true), null];
        } catch (ClientException $exception) {
            $errorResponse = $exception->getResponse();
            $errorBody = $errorResponse ? json_decode($errorResponse->getBody()->getContents(), true) : null;

            return [
                null,
                $errorBody ?: [
                    'error' => [
                        'message' => $exception->getMessage(),
                    ]
                ]
            ];
        }
    }

    public function sendWhatsappCloudApi($to, $message, $accessToken, $phoneNumberId, $imageUrl = null)
    {
        $url = "https://graph.facebook.com/v25.0/{$phoneNumberId}/messages";
        $client = new HttpClient();

        $cleanMessage = $this->cleanWhatsappTemplateText($message);
        $lastErrorBody = null;

        foreach ($this->getWhatsappTemplateLanguageCodes() as $languageCode) {
            $payload = $this->getWhatsappPayload($to, $message, $cleanMessage, $imageUrl, $languageCode);

            Log::info('WhatsApp Payload', $payload);

            list($responseBody, $errorBody) = $this->postWhatsappCloudApiRequest($client, $url, $accessToken, $payload);
            if (empty($errorBody)) {
                return $responseBody;
            }

            $lastErrorBody = $errorBody;

            if (!isset($errorBody['error']['code']) || $errorBody['error']['code'] !== 132001) {
                break;
            }
        }

        Log::error('WhatsApp Cloud API error', [
            'payload' => $payload ?? null,
            'response' => $lastErrorBody,
        ]);

        return $lastErrorBody ?: [
            'error' => [
                'message' => 'WhatsApp Cloud API request failed',
            ]
        ];
    }
    

    public function incomingMessage(Request $request)
    {
        $incommigMessage = new IncomingMessage();
        $incommigMessage->message_sid = $request->SmsMessageSid ?? $request->id ?? null;
        $incommigMessage->whatsapp_number = isset($request->WaId) ? "+" . $request->WaId : ($request->from ?? null);
        $incommigMessage->account_sid = $request->AccountSid ?? null;
        $incommigMessage->type = "incoming";
        $incommigMessage->message = $request->Body ?? $request->text ?? null;
        $incommigMessage->message_date = Carbon::now();
        $incommigMessage->save();
        return true;
    }

    public function whatsappShowReply(Request $request, $wid)
    {
        $type = $request->input('type');
        $whatsappChats['chats'] = IncomingMessage::where('whatsapp_number', $wid)->get();
        $whatsappChats['wid'] = $wid;
        IncomingMessage::where('whatsapp_number', $wid)->update([
            'is_seen' => 1
        ]);
        return is_mobile($type, "whatsapp/whatsapp_reply/index", $whatsappChats, "view");
    }

    /**
     * The CRM endpoints are called server-to-server without a user session, so
     * they are guarded by a shared secret instead. Fails closed when unset.
     */
    private function crmRequestAuthorized(Request $request): bool
    {
        $secret = (string) env('CRM_WHATSAPP_SECRET', '');
        $given = (string) ($request->header('X-CRM-Key') ?: '');

        return $secret !== '' && hash_equals($secret, $given);
    }

    public function whatsappCRM(Request $request)
    {
        if (!$this->crmRequestAuthorized($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $numbers = $request->get('number');
        $message = $request->get('message');
        $file_url = $request->get('file_url');

        $token = WhatappUserDetail::where('sub_institute_id', 1)->first();
        if (empty($token) || empty($token->cloud_api_access_token) || empty($token->cloud_api_phone_number_id)) {
            return response()->json([]);
        }

        // The URL is only handed to WhatsApp, which fetches it itself. The server
        // must not fetch it (SSRF) or write it under public/ (executable upload).
        $imageUrl = null;
        if (!empty($file_url)) {
            $scheme = strtolower((string) parse_url((string) $file_url, PHP_URL_SCHEME));
            if (!in_array($scheme, ['http', 'https'], true)) {
                return response()->json(['message' => 'Invalid file_url'], 422);
            }
            $imageUrl = $file_url;
        }

        $response = [];
        $numArr = !empty($numbers) ? explode(',', $numbers) : [];
        if (!empty($numArr)) {
            foreach ($numArr as $value) {
                $cloudResponse = $this->sendWhatsappCloudApi(
                    '91' . trim($value),
                    $message,
                    $token->cloud_api_access_token,
                    $token->cloud_api_phone_number_id,
                    $imageUrl
                );
                $response[$value] = [
                    "status" => isset($cloudResponse['messages'][0]['status']) ? $cloudResponse['messages'][0]['status'] : 'unknown',
                    "message_uri" => null,
                    "message_error" => isset($cloudResponse['messages'][0]['error']) ? json_encode($cloudResponse['messages'][0]['error']) : null,
                    "message_id" => isset($cloudResponse['messages'][0]['id']) ? $cloudResponse['messages'][0]['id'] : null,
                ];
            }
        }
        return response()->json($response);
    }

    public function updateCRMWhatsappStatus(Request $request)
    {
        if (!$this->crmRequestAuthorized($request)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $response = [];
        $token = WhatappUserDetail::where('sub_institute_id', 1)->orderBy('id', 'DESC')->first();
        if (empty($token) || empty($token->cloud_api_access_token) || empty($token->cloud_api_phone_number_id)) {
            return response()->json($response);
        }
        $client = new HttpClient();
        foreach ($request->messageIds as $id => $messageId) {
            $url = "https://graph.facebook.com/v25.0/{$messageId}?fields=status";
            $apiResponse = $client->get($url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $token->cloud_api_access_token,
                ]
            ]);
            $body = json_decode($apiResponse->getBody(), true);
            $response[$id]['status'] = $body['status'] ?? 'unknown';
            $response[$id]['error'] = '';
        }
        return response()->json($response);
    }
}

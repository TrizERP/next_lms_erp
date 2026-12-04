<?php

namespace App\Domain\AI\Lifecycle\Flows;

use App\Domain\AI\Lifecycle\StageContext;
use App\Services\Mcp\ModuleBriefings;
use App\Services\Mcp\ServiceBriefings;
use Illuminate\Support\Facades\DB;

/**
 * The questions a module page suggests ("What is the current hostel occupancy?", "Is any teacher booked into two
 * classes in the same period?", "Generate the class-wise result report for the current term.") asked on that module.
 *
 * WHY THIS EXISTS
 *
 * The page offers these as chips, but the module's generic path matched them to whatever list tool came first and answered
 * "2 hostels" to an occupancy question, "the general Time Table overview" to a clash question, and "I could not answer
 * that" to a result report. The tools that hold the answer (`hostel.occupancy`, `timetable.conflicts`, a class-wise
 * `exams.performance`) already exist; this only works out WHEN a sentence is one of those questions and WHICH tool it
 * wants. `ModuleBriefings` then says what the figures show.
 *
 * WHEN IT APPLIES
 *
 * Only on the module the question belongs to, only for a sentence that is one of that module's questions, and only when
 * the module is bound to the tool. Anything else on the module goes where it always went.
 */
class ModuleBriefingFlow
{
    public const INTENT = 'module_briefing';

    public const ROUTE = 'module_briefing_flow';

    /** The plan step that reads the module's tool; the answer reads its result under this id. */
    public const STEP = 'read_module';

    /**
     * Topic => sentence shapes that ask for it. Each alternative is a list of patterns that must ALL match; the first
     * topic of the module that fits wins, so the narrower question is listed first.
     */
    private const PATTERNS = [
        'exam_weak' => [
            ['/\bsubjects?\b/u', '/\b(weak\w*|worst|lowest|poor\w*|struggl\w*|behind|low\b|underperform\w*)/u'],
            ['/\bweak\w*\b.*\bsubjects?\b/u'],
        ],
        'exam_results' => [
            ['/\bclass[- ]?wise\b/u', '/\b(results?|reports?|performance|marks)\b/u'],
            ['/\b(results?|performance)\b.*\b(by|per|each|every) (class|standard|grade)\b/u'],
            ['/\b(result|results) report\b/u'],
        ],
        'hostel_space' => [
            ['/\b(rooms?|beds?)\b/u', '/\b(space|available|vacan\w*|free|empty|unoccupied|spare)\b/u'],
            ['/\bvacan\w+\b/u'],
        ],
        'hostel_occupancy' => [
            ['/\b(occupancy|occupied|how full|how many (?:students|residents|boarders))\b/u'],
            ['/\bhostel\b.*\b(status|summary|overview|capacity)\b/u'],
        ],
        'timetable_clashes' => [
            ['/\b(booked into|double[- ]?book\w*|clash\w*|conflict\w*|two classes|same period|at the same time)\b/u'],
        ],
        'timetable_teacher' => [
            ['/\bteacher\b/u', '/\b(periods?|scheduled|schedule|timetable|teach\w*|free)\b/u'],
        ],
        'timetable_class' => [
            ['/\b(timetable|schedule)\b/u', '/\b(class|standard|grade|week|std)\b/u'],
        ],

        // Inventory
        'inv_low' => [
            ['/\b(low|short|shortage|reorder|re-order|minimum|out of stock)\b/u', '/\b(stock|items?|level|minimum)\b/u'],
            ['/\bat or below\b.*\b(reorder|minimum|level)\b/u'],
        ],
        'inv_po_pending' => [['/\bpurchase orders?\b/u', '/\b(pending|waiting|awaiting|unapproved|not approved|to approve|approval)\b/u']],
        'inv_req_waiting' => [['/\brequisitions?\b/u', '/\b(waiting|pending|approval|approve|awaiting|unapproved)\b/u']],
        'inv_movement' => [['/\bstock\b.*\bmovement\b/u'], ['/\bmovement\b/u']],
        'inv_po_year' => [['/\bpurchase orders?\b/u']],

        // Library
        'lib_overdue' => [['/\b(overdue|late|past due|not returned)\b/u', '/\b(books?|loans?)\b/u']],
        'lib_on_loan' => [['/\b(on loan|issued|borrowed|currently out)\b/u', '/\b(how many|number of|count)\b/u']],
        'lib_month' => [['/\b(activity|summar\w*)\b/u', '/\b(this month|month)\b/u']],
        'lib_copies' => [['/\bcop(?:y|ies)\b/u']],
        'lib_top' => [['/\b(most borrowed|most issued|most popular|borrowed most|popular)\b/u'], ['/\btitles?\b.*\b(borrowed|issued|popular)\b/u']],

        // Transportation
        'tr_usage' => [['/\b(summar\w*|usage|utili[sz]ation)\b/u', '/\b(routes?|transport)\b/u']],
        'tr_over_vehicles' => [
            ['/\b(buses|bus|vehicles?|vans?)\b/u', '/\b(more students than seats|over ?capacity|overcrowded|over ?full|exceed\w*|more than (?:the )?seats)\b/u'],
            ['/\bmore students\b.*\bseats\b/u'],
        ],
        'tr_over_routes' => [['/\broutes?\b/u', '/\b(over ?capacity|overcrowded|over ?full|exceed\w*)\b/u']],
        'tr_stops' => [['/\bstops?\b/u']],
        'tr_students' => [['/\bhow many\b/u', '/\b(students?|children|kids)\b/u', '/\b(assigned|transport|using)\b/u']],

        // Complaint
        'cmp_open' => [['/\bcomplaints?\b/u', '/\b(open|pending|unresolved|not closed|still)\b/u']],
        'cmp_group' => [['/\bgroups?\b/u', '/\bcomplaints?\b/u']],
        'cmp_total' => [['/\bhow many\b/u', '/\bcomplaints?\b/u']],

        // Circular
        'circ_last' => [['/\b(most recent|latest|last)\b/u', '/\bcirculars?\b/u', '/\b(classes|class|sent to|standards?)\b/u']],
        'circ_types' => [['/\b(types?|category|categories)\b/u', '/\bcirculars?\b/u']],
        'circ_year' => [['/\bcirculars?\b/u']],

        // Front desk
        'fd_noexit' => [['/\b(no exit|without (?:an )?exit|exit time|out time|not (?:left|exited))\b/u']],
        'fd_meet' => [['/\b(to meet|came to meet)\b/u', '/\b(staff|members?)\b/u']],
        'fd_enquiries' => [['/\benquir\w+\b/u']],
        'fd_week' => [['/\bweek\b/u']],
        'fd_today' => [['/\b(summar\w*|today)\b/u']],

        // Visitor management
        'vis_noexit' => [['/\b(no exit|without (?:an )?exit|exit time|out time|not (?:left|exited))\b/u']],
        'vis_meet' => [['/\b(to meet|came to meet)\b/u', '/\b(staff|members?)\b/u']],
        'vis_types' => [['/\bvisitor types?\b/u'], ['/\btypes?\b.*\bvisit\w*\b/u']],
        'vis_today' => [['/\b(who|which)\b.*\bvisit\w*\b/u', '/\btoday\b/u']],

        // Petty cash
        'pc_nobill' => [['/\b(no bill|without (?:a )?bill|bill attached|missing bill|no receipt)\b/u']],
        'pc_heads' => [['/\bheads?\b/u', '/\b(most|largest|biggest|highest|account for)\b/u']],
        'pc_month' => [['/\b(this month|month)\b/u', '/\b(spent|spend|spending|expenses?)\b/u']],

        // PTM
        'ptm_unmarked' => [['/\b(attendance|attended)\b/u', '/\b(no|not|still|without)\b/u', '/\bbookings?\b/u']],
        'ptm_last' => [['/\b(how many|number of)\b/u', '/\b(booked|attended|families)\b/u']],
        'ptm_meetings' => [['/\b(meetings?|ptm)\b/u']],

        // Consent
        'con_waiting' => [['/\bconsents?\b/u', '/\b(no decision|awaiting|waiting|pending|not decided|undecided|without a decision)\b/u']],
        'con_accountable' => [['/\baccountable\b/u']],
        'con_total' => [['/\bhow many\b/u', '/\bconsents?\b/u']],

        // Inward / outward register
        'io_nolocation' => [['/\b(file location|physical file|location)\b/u']],
        'io_noscan' => [['/\b(scan|scanned|attachment|attached)\b/u']],
        'io_dispatch' => [['/\b(dispatch\w*|sent out)\b/u']],
        'io_month' => [['/\b(this month|month)\b/u', '/\b(received|inward)\b/u']],
        'io_week' => [['/\b(summar\w*|this week|week)\b/u']],

        // Student medical
        'med_open' => [['/\b(open|unresolved|not closed|still open)\b/u', '/\b(cases?|infirmary|visits?)\b/u']],
        'med_vacc' => [['/\bvaccin\w*\b/u']],
        'med_month' => [['/\b(seen|visits?|visited)\b/u', '/\b(month|infirmary)\b/u']],

        // Task management
        'task_overdue' => [['/\b(overdue|late|past (?:their )?due)\b/u', '/\btasks?\b/u']],
        'task_person' => [['/\btasks?\b/u', '/\b(assigned to|allocated to|belong\w* to|for (?:this|that) person)\b/u']],
        'task_status' => [['/\btasks?\b/u', '/\b(finished|complete\w*|done|closed)\b/u'], ['/\bhow many tasks\b/u']],

        // Parent communication
        'pcm_oldest' => [['/\boldest\b/u', '/\bmessages?\b/u']],
        'pcm_unanswered' => [['/\b(not been (?:answered|replied)|unanswered|not (?:been )?replied|waiting for a reply|no reply)\b/u']],
        'pcm_month' => [['/\bmessages?\b/u', '/\b(this month|month)\b/u']],

        // Certificate
        'cert_tc' => [['/\b(transfer|leaving)\b/u', '/\bcertificates?\b/u']],
        'cert_types' => [['/\b(types?|kinds?)\b/u', '/\bcertificates?\b/u']],
        'cert_issued' => [['/\bcertificates?\b/u', '/\b(issued|issue)\b/u']],

        // Student request
        'sr_decided' => [['/\b(approved|rejected|decided|declined)\b/u']],
        'sr_types' => [['/\b(kinds?|types?)\b/u', '/\brequests?\b/u']],
        'sr_pending' => [['/\b(pending|waiting|open|awaiting)\b/u', '/\brequests?\b/u']],

        // Student ID card
        'sic_photo' => [['/\bphoto\w*\b/u']],
        'sic_ready' => [['/\b(ready|print)\b/u', '/\bcards?\b/u']],
        'sic_bus' => [['/\b(bus|stop|transport)\b/u']],

        // Staff ID card
        'uic_photo' => [['/\bphoto\w*\b/u']],
        'uic_ready' => [['/\b(ready|print)\b/u', '/\bcards?\b/u']],
        'uic_empno' => [['/\bemployee (?:number|no|id|code)\b/u']],

        // Interactions
        'int_followups' => [['/\bfollow[- ]?ups?\b/u']],
        'int_month' => [['/\b(summar\w*|by type|breakdown)\b/u', '/\binteractions?\b/u']],
        'int_recent' => [['/\b(recent|this week|latest|last)\b/u', '/\binteractions?\b/u']],

        // Engagement
        'eng_class' => [['/\b(class|standard|grade|std)\b/u', '/\b(summar\w*|engagement)\b/u']],
        'eng_followup' => [['/\bfollow[- ]?ups?\b/u']],
        'eng_low' => [['/\b(low|weak|poor|lowest|disengaged)\b/u', '/\bengagement\b/u'], ['/\bneed(?:s)?\b.*\battention\b/u']],

        // SQAA
        'sq_nofile' => [['/\bavailable\b/u', '/\b(no file|without (?:a )?file|not attached|file attached|no document)\b/u']],
        'sq_missing' => [['/\bmissing\b/u', '/\b(evidence|documents?)\b/u']],
        'sq_unmet' => [['/\b(unmet|not met|still unmet|standards?)\b/u']],
        'sq_criteria' => [['/\bcriteri\w*\b/u']],
        'sq_position' => [['/\b(compliance|position|summar\w*|overall)\b/u']],
        'sq_slots' => [['/\b(slots?|how many)\b/u']],

        // Mobile apps
        'ma_off' => [['/\b(switched off|turned off|disabled|hidden|off)\b/u', '/\btiles?\b/u']],
        'ma_diff' => [['/\bsections?\b/u', '/\b(teacher app|parent app|that the)\b/u']],
        'ma_profile' => [['/\b(user profile|each profile|per profile|configured)\b/u']],

        // Class teacher
        'ct_none' => [['/\b(no|without|not|missing|unassigned)\b/u', '/\bclass teachers?\b/u']],
        'ct_summary' => [['/\b(summar\w*|allocation|overview)\b/u']],

        // Teacher daily report
        'tdr_absent' => [['/\b(absent|absence|on leave|did not come)\b/u']],
        'tdr_uncovered' => [['/\b(uncovered|not covered|without a teacher|no teacher)\b/u']],
        'tdr_today' => [['/\b(summar\w*|today|activity)\b/u']],

        // Document templates
        'dt_drafts' => [['/\bdrafts?\b/u']],
        'dt_fields' => [['/\b(merge fields?|fields?|data)\b/u', '/\btemplates?\b/u']],
        'dt_list' => [['/\btemplates?\b/u']],
    ];

    /** The topics whose figures are for one class when the sentence names one ("for class 6"); the tool filters by `standard_id`. */
    private const CLASS_TOPICS = ['sic_photo', 'sic_ready', 'sic_bus', 'eng_class', 'eng_low', 'eng_followup'];

    /** Words that follow "teacher" or "class" without naming anyone. */
    private const NOT_A_NAME = [
        'this', 'that', 'the', 'a', 'an', 'each', 'every', 'any', 'my', 'which', 'one', 'same', 'who', 'what', 'is', 'are',
        'scheduled', 'schedule', 'assigned', 'teaching', 'teaches', 'teach', 'takes', 'take', 'has', 'have', 'free', 'busy',
        'for', 'on', 'in', 'at', 'to', 'with', 'timetable', 'periods', 'period', 'name', 'names',
    ];

    /** The first topic of this module that the sentence asks for, or null when it is not one of its questions. */
    public static function topicFor(string $question, string $module): ?string
    {
        $q = mb_strtolower(trim($question));

        if ($q === '') {
            return null;
        }

        foreach (ModuleBriefings::topicsOf($module) as $topic) {
            foreach (self::PATTERNS[$topic] ?? [] as $all) {
                $every = true;

                foreach ($all as $regex) {
                    if (preg_match($regex, $q) !== 1) {
                        $every = false;
                        break;
                    }
                }

                if ($every) {
                    return $topic;
                }
            }
        }

        return null;
    }

    /**
     * The tool and arguments this turn should run, or null when it is not one of the page's questions.
     *
     * @return array{topic: string, tool: string, arguments: array<string, mixed>, hints: array<string, string>, extra: array<string, array{tool: string, arguments: array<string, mixed>}>}|null
     */
    public static function target(StageContext $context): ?array
    {
        $topic = self::topicFor($context->question, $context->module->key);

        if ($topic === null) {
            return null;
        }

        $tool = ModuleBriefings::TOPICS[$topic][1];

        if (! in_array($tool, $context->module->mcpTools, true)) {
            return null;
        }

        // Extra tools the answer also needs ("route usage" reads the routes and how many students are assigned), only those
        // this module is bound to; one that is not simply leaves its figure out of the answer.
        $extra = [];

        foreach (ModuleBriefings::TOPICS[$topic][3] ?? [] as $name => [$extraTool, $extraArguments]) {
            if (in_array($extraTool, $context->module->mcpTools, true)) {
                $extra[$name] = ['tool' => $extraTool, 'arguments' => $extraArguments];
            }
        }

        $arguments = self::arguments($topic, $context->question);
        $hints = [];

        // A class named in the question narrows the tool's own filter; one that cannot be found is not guessed at.
        if (in_array($topic, self::CLASS_TOPICS, true) && self::classIn($context->question) !== null) {
            $standard = self::standardFor((string) self::classIn($context->question), (int) $context->scope->selectedInstituteId);

            if ($standard === null) {
                return null;
            }

            $arguments['standard_id'] = $standard['id'];
            $hints['class'] = $standard['name'];
        }

        if ($topic === 'task_person' && ($person = ServiceBriefings::personIn($context->question)) !== null) {
            $hints['person'] = $person;
        }

        if ($topic === 'dt_fields' && preg_match('/["\x{201C}\']([^"\x{201D}\']{2,60})["\x{201D}\']/u', $context->question, $m) === 1) {
            $hints['template'] = trim($m[1]);
        }

        return ['topic' => $topic, 'tool' => $tool, 'arguments' => $arguments, 'hints' => $hints, 'extra' => $extra];
    }

    /**
     * The standard a class number in the question means, by its name ("6" -> "Class 6"), or null when none is found.
     * A number that fits several standards (a CBSE and a state board "6") takes the first in the school's own order.
     *
     * @return array{id: int, name: string}|null
     */
    public static function standardFor(string $number, int $tenant): ?array
    {
        try {
            $rows = DB::table('standard')->where('sub_institute_id', $tenant)->orderBy('sort_order')->orderBy('id')->get(['id', 'name']);
        } catch (\Throwable) {
            return null;
        }

        foreach ($rows as $r) {
            if (preg_match('/(?<!\d)'.preg_quote($number, '/').'(?!\d)/', (string) $r->name) === 1) {
                return ['id' => (int) $r->id, 'name' => (string) $r->name];
            }
        }

        return null;
    }

    /**
     * What the sentence names that the tool can filter by: a class ("class 6") or a teacher ("teacher Shah").
     *
     * @return array<string, mixed>
     */
    public static function arguments(string $topic, string $question): array
    {
        return match ($topic) {
            'exam_results' => ['group_by' => 'class'],
            'exam_weak' => ['group_by' => 'subject'],
            'timetable_class' => array_filter(['standard' => self::classIn($question), 'limit' => 200], static fn ($v) => $v !== null),
            'timetable_teacher' => array_filter(['teacher' => self::teacherIn($question), 'limit' => 200], static fn ($v) => $v !== null),
            default => ModuleBriefings::defaultArguments($topic, $question, date('Y-m-d')),
        };
    }

    /** "class 6", "std 7", "grade 10" => "6", "7", "10". */
    public static function classIn(string $question): ?string
    {
        return preg_match('/\b(?:class|std|standard|grade)\s*[-:]?\s*(\d{1,2})(?:st|nd|rd|th)?\b/iu', $question, $m) === 1 ? $m[1] : null;
    }

    /** "teacher Shah", "teacher named Hetal Shah", "is Mr Shah scheduled" => the name, or null for "this teacher". */
    public static function teacherIn(string $question): ?string
    {
        $patterns = [
            '/\bteacher\s+(?:named\s+|called\s+)?((?:mr|mrs|ms|miss|dr)\.?\s+)?([\p{L}][\p{L}.\'-]*(?:\s+[\p{L}][\p{L}.\'-]*)?)/iu',
            '/\b(?:is|does|has)\s+((?:mr|mrs|ms|miss|dr|sir)\.?\s+[\p{L}]+(?:\s+[\p{L}]+)?)\s+(?:scheduled|teach|take|have)/iu',
        ];

        foreach ($patterns as $i => $regex) {
            if (preg_match($regex, $question, $m) !== 1) {
                continue;
            }

            $name = $i === 0 ? trim(($m[1] ?? '').$m[2]) : trim($m[1]);
            $first = mb_strtolower(preg_split('/\s+/u', $name)[0] ?? '');

            if ($name === '' || in_array($first, self::NOT_A_NAME, true)) {
                continue;
            }

            // Drop a trailing verb the name pattern ran into ("Shah scheduled" -> "Shah").
            $name = trim(preg_replace('/\s+(?:scheduled|teaches|teach|takes|take|has|have|is|for|on|in|this|week)\b.*$/iu', '', $name) ?? $name);

            // The tool matches every word, so a title ("Mr") would only make it find nobody.
            $name = trim(preg_replace('/^(?:mr|mrs|ms|miss|dr|sir)\.?\s+/iu', '', $name) ?? $name);

            if ($name !== '') {
                return $name;
            }
        }

        return null;
    }
}

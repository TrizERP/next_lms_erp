<?php

namespace App\Domain\AI\Lifecycle\Flows;

use App\Domain\AI\Lifecycle\StageContext;
use App\Services\Mcp\DashboardBriefingService;
use App\Services\Mcp\McpRequestContext;

/**
 * The questions every role's dashboard suggests ("What are the three most important things I should do today?",
 * "Which overdue books should I chase first?", "Which homework is due first?") asked on that dashboard.
 *
 * WHY THIS EXISTS
 *
 * The dashboard offers these as suggestions, but no tool answered them: the chat guessed one of the module's tools
 * (fees collected, a staff list) and replied with an unrelated figure, or a planner decided it could not give
 * "subjective advice" and the turn ended in "I could not answer that". `dashboard.briefing` reads the dashboard's own
 * figures, and this only works out WHEN to ask it and WHICH of its topics the sentence is.
 *
 * WHEN IT APPLIES
 *
 * Only on the dashboard module, only for a topic that person's dashboard has (a question that is a clerk's topic
 * asked by a teacher is not taken), and only for a sentence that is one of those questions. Anything else on the
 * dashboard goes where it always went.
 */
class DashboardBriefingFlow
{
    public const TOOL = 'dashboard.briefing';

    public const INTENT = 'dashboard_briefing';

    public const ROUTE = 'dashboard_briefing_flow';

    /**
     * Each topic and the sentence shapes that ask for it. A sentence may fit several (a teacher's "What do I need to do
     * today?" also reads as a leader's priorities); `topicFor` takes the first the person's dashboard has.
     *
     * Each alternative is a list of patterns that must ALL match.
     */
    private const PATTERNS = [
        'attention' => [['/\b(class(?:es)?|departments?|sections?|grades?|standards?|teams?)\b/u', '/\b(need(?:s)?|require[sd]?|deserve|attention|focus|worry|worrying|behind|struggling|lagging|problem|concern|weak|worst)\b/u']],
        'changes' => [['/\b(what(?:\'s| is| has| have)?|anything|any)\b.*\b(chang\w*|new|different|happen\w*)\b/u', '/\b(yesterday|since|today|overnight|last night)\b/u']],
        'decisions' => [['/\b(decisions?|approvals?|approve)\b/u', '/\b(need|needs|waiting|pending|require[sd]?|awaiting|my|for me)\b/u']],
        'health' => [
            ['/\b(school|institution|we|things)\b.*\b(healthy|health|on track|doing well|performing)\b/u'],
            ['/\b(healthy|on track)\b/u'],
            ['/\bwhere (?:should|do|must) i (?:intervene|step in|act)\b/u'],
        ],
        'fees' => [['/\bfees?\b/u', '/\b(collection|collected|collecting|recovery|dues)\b/u', '/\b(why|reason|cause|behind|low|down|fell|dropp?ed|where it is|explain)\b/u']],
        'risks' => [['/\brisks?\b/u']],
        'substitutes' => [['/\b(substitutes?|proxy|proxies|no cover|uncovered)\b/u']],
        'absence' => [['/\b(absent|absentees?|on leave)\b/u', '/\b(who|which|today|affects?)\b/u']],
        'followups' => [['/\bfollow[- ]?ups?\b/u']],
        'missing' => [['/\b(missing (?:school|class(?:es)?|lessons?)|keeps? missing|chronic\w*|frequently absent|regularly absent)\b/u']],
        'guidance' => [['/\bguidance\b/u'], ['/\bstudents?\b/u', '/\bcounsel\w*\b/u']],
        'parent_overdue' => [['/\bparents?\W?s?\b.*\b(messages?|communications?|queries)\b/u', '/\b(overdue|unanswered|waiting|pending|oldest|late)\b/u']],
        'fee_followup' => [['/\bfees?\b/u', '/\b(follow|chase|call|who owes)\b/u']],
        'enquiries' => [['/\benquir\w+\b/u', '/\b(call|follow\w*|contact|ring|today)\b/u']],
        'waiting' => [['/\b(waiting (?:on|for) me|at the desk|on my desk)\b/u']],
        'overdue_books' => [['/\b(overdue|late)\b.*\bbooks?\b/u'], ['/\bbooks?\b.*\b(overdue|late|chase)\b/u']],
        'ordering' => [['/\b(ordering|to order|reorder|approving)\b/u'], ['/\bneeds? (?:to be )?(?:ordered|approved)\b/u']],
        'requisitions' => [['/\brequisitions?\b/u']],
        'exams_next' => [['/\bexams?\b.*\b(prepar\w*|next|upcoming|coming)\b/u'], ['/\bprepar\w*\b.*\bexams?\b/u']],
        'marks_pending' => [['/\bmarks?\b.*\b(enter\w*|pending|still|missing|left|to be)\b/u'], ['/\bclasses\b.*\bmarks?\b/u']],
        'support_students' => [['/\bmy students?\b.*\b(need|needs|help|support|struggl\w*)\b/u'], ['/\bstudents?\b.*\bneeds?\b.*\b(help|support)\b/u']],
        'teach_differently' => [['/\bteach\w*\b.*\b(differently|better|change)\b/u'], ['/\bconcepts?\b.*\b(hard|difficult|struggl\w*|weak)\b/u']],
        'learn_today' => [['/\bwhat should i (?:learn|study|revise)\b.*\btoday\b/u'], ['/\b(learn|study) today\b/u']],
        'weak' => [['/\bconcepts?\b/u', '/\b(am i weak|i am weak|my weak|weak at|how can i improve)\b/u']],
        'homework_due' => [['/\bhomework\b.*\b(due|first|next|soon)\b/u'], ['/\bdue (?:first|next|soon)\b/u'], ['/\bassignments?\b.*\b(due|first|next)\b/u']],
        'today' => [
            ['/\bwhat (?:do|must|need|should|have|are) (?:i|my)\b.*\b(today|tasks?|work)\b/u'],
            ['/\bmy tasks?\b/u'],
            ['/\bwhat (?:do )?i (?:need|have) to do\b/u'],
        ],
        'priorities' => [['/(most important|top (?:three|3|\d+|priorit)|priorit(?:y|ies)|what should i (?:do|focus|start|handle|tackle)|what (?:do|must|need) i (?:need to |have to )?do|what needs my attention|where should i (?:start|focus)|what\'s urgent|what is urgent|anything urgent)/u']],
    ];

    /**
     * Every topic this sentence could be asking for, in the order they are tried.
     *
     * @return array<int, string>
     */
    public static function candidates(string $question): array
    {
        $q = mb_strtolower(trim($question));

        if ($q === '') {
            return [];
        }

        $found = [];

        foreach (self::PATTERNS as $topic => $alternatives) {
            foreach ($alternatives as $all) {
                $every = true;

                foreach ($all as $regex) {
                    if (preg_match($regex, $q) !== 1) {
                        $every = false;
                        break;
                    }
                }

                if ($every) {
                    $found[] = $topic;
                    break;
                }
            }
        }

        return $found;
    }

    /** The first topic this sentence could be asking for, or null when it is not a briefing question at all. */
    public static function topic(string $question): ?string
    {
        return self::candidates($question)[0] ?? null;
    }

    /** The topic this person's dashboard has that the sentence asks for, or null. */
    public static function topicFor(string $question, McpRequestContext $scope): ?string
    {
        $service = app(DashboardBriefingService::class);

        foreach (self::candidates($question) as $topic) {
            if ($service->supports($scope, $topic)) {
                return $topic;
            }
        }

        return null;
    }

    /** The tool arguments for this turn, or null when it is not a briefing question for this person. */
    public static function target(StageContext $context): ?array
    {
        if ($context->module->key !== 'dashboard' || ! in_array(self::TOOL, $context->module->mcpTools, true)) {
            return null;
        }

        $topic = self::topicFor($context->question, $context->scope);

        return $topic === null ? null : ['topic' => $topic];
    }
}

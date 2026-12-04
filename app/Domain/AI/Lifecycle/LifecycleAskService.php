<?php

namespace App\Domain\AI\Lifecycle;

use App\Domain\AI\Conversation\AnswerComposer;
use App\Domain\AI\Conversation\ConversationalNarrator;
use App\Domain\AI\Conversation\ConversationStore;
use App\Domain\AI\Conversation\FollowUpComposer;
use App\Domain\AI\Conversation\GeneralAnswerService;
use App\Domain\AI\Conversation\Intent;
use App\Domain\AI\Lifecycle\Flows\DashboardBriefingFlow;
use App\Domain\AI\Lifecycle\Modules\ModuleResolver;
use App\Domain\AI\Lifecycle\Plan\Plan;
use App\Domain\AI\Workspace\ModuleSuggestions;
use App\Services\Mcp\McpRequestContext;

/**
 * One question in, one answer and one twelve-stage lifecycle out.
 *
 * This is what the old AskService became once every stage owned itself. It does four
 * things and delegates the rest:
 *
 *   1. Works out which module the question belongs to, because that decides which tools
 *      may be selected and how deep the ladder can go.
 *   2. Builds the context the stages share.
 *   3. Runs the pipeline.
 *   4. Composes the answer the stages contributed, and records the turn.
 *
 * There is no routing table here, no intent handler, and no `foreach` over stage names.
 * Adding a module means adding config and, if it has depth, an agent — not editing this
 * file. Adding a stage means adding a class. That property is the point of the rewrite:
 * the previous version grew to 2,879 lines because every new capability had to be
 * threaded through it by hand, and five separate copies of the same downstream-marking
 * loop had already drifted apart from each other.
 */
class LifecycleAskService
{
    public function __construct(
        private readonly ModuleResolver $modules,
        private readonly LifecyclePipeline $pipeline,
        private readonly ConversationStore $conversations,
        private readonly AnswerComposer $compose,
        private readonly GeneralAnswerService $general,
        private readonly ModuleSuggestions $suggestions,
        private readonly FollowUpComposer $followUps,
        // Optional so a service built by hand keeps the deterministic headline it always had.
        private readonly ?ConversationalNarrator $narrator = null,
        // The fallback behind the fixed routes: reads the data with read-only tools and answers from what they return.
        // Optional so a service built by hand keeps exactly the behaviour it had.
        private readonly ?\App\Domain\AI\Conversation\DataAnswerAgent $agent = null,
    ) {
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{
     *   conversation:array, question:string, intent:array, answer:array,
     *   trace:array, ladder:array, stage_counts:array, lifecycle_trace:array,
     *   lifecycle_stage_counts:array, module:array, links:array, duration_ms:int
     * }
     */
    public function ask(
        string $question,
        McpRequestContext $scope,
        ?int $conversationId = null,
        array $options = [],
        ?callable $onStage = null,
        ?callable $onToken = null
    ): array {
        $startedAt = microtime(true);

        $threadHint = $this->conversations->threadHint($conversationId, $scope, $question);

        if ($threadHint['module'] !== null && ! isset($options['conversation_module'])) {
            $options['conversation_module'] = $threadHint['module'];
        }

        // A question that points at the rows the thread just printed belongs to the
        // module that printed them, whatever domain nouns it happens to contain.
        $options['points_at_previous_answer'] = $threadHint['points_at_previous_answer'];

        // One of the dashboard's own questions, for someone whose dashboard can answer it. Said to the resolver
        // so it keeps the turn on the dashboard whatever nouns the sentence uses ("fee collection", "departments").
        unset($options['dashboard_briefing']);
        $briefingTopic = DashboardBriefingFlow::topicFor($question, $scope);

        if ($briefingTopic !== null) {
            $options['dashboard_briefing'] = $briefingTopic;
        }

        $resolution = $this->modules->resolve($question, $options, $scope->selectedInstituteId);

        // A question about another module, asked on a page that answers only its own, is pointed
        // at that module's page rather than answered from its data. The turn stays on the page's
        // module, so the follow-ups it offers are this page's.
        $outside = $this->modules->outsideThisPage($resolution, $scope->selectedInstituteId);

        if ($outside !== null) {
            $resolution['module'] = $outside['page'];
            $resolution['source'] = 'question_belongs_to_another_page';
            $resolution['stood_down'] = null;
        }

        $context = new StageContext(
            question: $question,
            scope: $scope,
            module: $resolution['module'],
            options: $options,
            conversationId: $conversationId,
        );

        $context->federatedModules = $resolution['federated'] ?? [];

        $context->set('module_source', $resolution['source']);
        $context->set('modules_considered', $resolution['considered']);
        // Named on the context so the trace can say the turn ran somewhere other than
        // the screen it was asked on. Silent re-routing would be worse than none.
        $context->set('module_stood_down', $resolution['stood_down'] ?? null);
        $context->set('out_of_page', $outside === null ? null : [
            'page' => ['key' => $outside['page']->key, 'label' => $outside['page']->label],
            'asked' => ['key' => $outside['asked']->key, 'label' => $outside['asked']->label],
        ]);

        $nav = $context->options['navigation'] ?? $this->resolveNavigation($question);

        if ($nav !== null && is_array($nav)) {
            $route = $nav['route'] ?? '/';
            $title = $nav['headline'] ?? $nav['title'] ?? 'Page';
            $label = $nav['actionLabel'] ?? $nav['label'] ?? 'Open';
            $context->link([
                'nav_route' => $route,
                'nav_label' => $label,
                'nav_title' => $title,
            ]);
            $confirmation = $nav['confirmation'] ?? sprintf('Navigating to **%s** (`%s`).', $title, $route);
            $context->setHeadline($confirmation);
            $context->set('answer_source', 'navigation');
            $trace = new LifecycleTrace($context);
            $answer = $this->compose->make(
                $confirmation,
                [],
                $context->actions(),
                ['What would you like to check on this page?']
            );
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $links = $context->links();
            $turnId = $this->conversations->recordTurn(
                $context->thread['id'] ?? null,
                $scope,
                $question,
                new Intent('app_navigation', 'Navigate to page', 1.0),
                $answer,
                $trace,
                $links,
                $durationMs,
                null
            );

            return [
                'conversation' => [
                    'id' => $context->thread['id'] ?? null,
                    'reference' => $context->thread['reference'] ?? null,
                    'turn_id' => $turnId,
                    'turn' => ($context->thread['turn_count'] ?? 0) + 1,
                ],
                'question' => $question,
                'intent' => ['key' => 'app_navigation', 'label' => 'Navigate to page', 'confidence' => 1.0],
                'answer' => $answer,
                'trace' => $trace->toArray(),
                'ladder' => $trace->toLadder(),
                'stage_counts' => $trace->summaryCounts(),
                'lifecycle_trace' => $trace->toArray(),
                'lifecycle_stage_counts' => $trace->summaryCounts(),
                'module' => $resolution['module']->toArray() + ['resolved_by' => 'navigation'],
                'depth_reached' => 1,
                'links' => $links,
                'duration_ms' => $durationMs,
            ];
        }

        $trace = $this->pipeline->run($context, $onStage);

        $answer = $this->composeAnswer($context, $trace, $onToken);
        $intent = $context->intent ?? Intent::unknown();
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        $links = $context->links();

        if ($context->agentRun !== null) {
            $links['agent_run_id'] = $context->agentRun['run_id'] ?? null;
        }

        // Where this turn actually ran, carried forward so the next elliptical follow-up
        // inherits the conversation rather than whichever screen the panel is sitting on.
        // 'general' is deliberately not recorded: a turn that belonged to no module has
        // nothing to teach the next one, and writing it would erase a real module.
        if ($resolution['module']->key !== 'general') {
            $links['module'] = $resolution['module']->key;
        }

        $turnId = $this->conversations->recordTurn(
            $context->thread['id'] ?? null,
            $scope,
            $question,
            $intent,
            $answer,
            $trace,
            $links,
            $durationMs,
            $this->errorFrom($trace)
        );

        $this->carryPendingTask($context, $scope);

        $stages = $trace->toArray();
        $counts = $trace->summaryCounts();

        return [
            'conversation' => [
                'id' => $context->thread['id'] ?? null,
                'reference' => $context->thread['reference'] ?? null,
                'turn_id' => $turnId,
                'turn' => ($context->thread['turn_count'] ?? 0) + 1,
            ],
            'question' => $question,
            'intent' => $intent->toArray(),
            'answer' => $answer,
            // `trace` and `lifecycle_trace` are the same twelve stages. Both keys are
            // returned because the console and stored turns from the previous pipeline
            // read different ones, and a consumer should not have to know which
            // pipeline answered it.
            'trace' => $stages,
            'ladder' => $trace->toLadder(),
            'stage_counts' => $counts,
            'lifecycle_trace' => $stages,
            'lifecycle_stage_counts' => $counts,
            'module' => $resolution['module']->toArray() + ['resolved_by' => $resolution['source']],
            'depth_reached' => $trace->depthReached(),
            // stages | general | fallback — see composeAnswer(). The audit reads this to
            // tell an answer from a refusal, which stage counts alone cannot.
            'answer_source' => $context->get('answer_source', 'stages'),
            'links' => $links,
            'duration_ms' => $durationMs,
        ];
    }

    // ---------------------------------------------------------------- internals

    /**
     * Save or clear the task the thread is part-way through.
     *
     * Runs after `recordTurn()`, which merges referents into memory and would otherwise
     * overwrite this. Clearing is explicit because `rememberOn()` deliberately ignores
     * nulls — a finished or abandoned admission has to be actively forgotten, or it
     * would follow the user for the rest of the conversation and quietly capture every
     * later sentence as an answer to a question they had stopped being asked.
     */
    private function carryPendingTask(StageContext $context, McpRequestContext $scope): void
    {
        $conversationId = $context->thread['id'] ?? null;

        if ($conversationId === null || ! $context->has('pending_action_next')) {
            return;
        }

        $next = $context->get('pending_action_next');

        if (is_array($next) && $next !== []) {
            $this->conversations->rememberOn(
                (int) $conversationId,
                $scope,
                ['pending_action' => $next]
            );

            return;
        }

        $this->conversations->forgetOn((int) $conversationId, $scope, ['pending_action']);
    }

    /**
     * Assemble what the stages contributed.
     *
     * A turn where no stage set a headline is a turn where nothing had anything to say,
     * and that has to produce an honest reply rather than an empty card — so the fallback
     * reads the trace for the first stage that refused and quotes its reason.
     *
     * @return array<string, mixed>
     */
    private function composeAnswer(StageContext $context, LifecycleTrace $trace, ?callable $onToken = null): array
    {
        $headline = $context->headline();
        $sections = $context->sections();

        // What to ask next, derived from what this turn actually produced, ahead of
        // whatever the stages asked for.
        //
        // The order is the point. A stage suggests a follow-up from where it sits in the
        // ladder — reasonable, and blind to the rows the answer ended up carrying. The
        // composer reads those rows, the record the turn opened and the task it is
        // part-way through, so its suggestions are the ones tied to what is on screen.
        // Stage suggestions follow rather than being replaced: "what evidence supports
        // this?" is still the right second question after an explanation.
        $followUps = $this->mergeFollowUps(
            $this->followUps->forTurn($context),
            $context->followUps()
        );

        // Where the answer came from, recorded rather than inferred. The audit trail has
        // to tell a refusal from a general answer, and both leave planning blocked —
        // guessing from stage counts marks "what is the capital of Australia" as refused
        // when it was answered perfectly well.
        $context->set('answer_source', $context->get('out_of_page') !== null ? 'out_of_page' : 'stages');

        if ($headline === null) {
            // Nothing was taught to route this sentence. The agent decides what it is: a question about this school is
            // answered from the data its tools return (or "the data does not hold that"); small talk and general knowledge it
            // answers directly and labels as such. It comes BEFORE the plain general answer, because a school question that
            // the fixed routes missed ("how many subjects on standard 6?") must not be answered from a model's memory.
            $viaAgent = $this->dataAgent($context, $trace);

            if ($viaAgent !== null) {
                $context->set('answer_source', 'agent');

                return $this->compose->make(
                    $viaAgent['headline'],
                    array_merge($sections, $viaAgent['sections']),
                    $context->actions(),
                    $followUps
                );
            }

            // Before falling back to "nothing to report", see whether this was simply
            // not an ERP question. general() returns null for anything that was refused
            // or that the estate should have answered, so a real refusal keeps its own
            // message rather than being smoothed over by a model.
            $general = $this->general($context, $trace, $onToken);

            if ($general !== null) {
                $context->set('answer_source', 'general');

                return $this->compose->make(
                    $general['answer'],
                    array_merge($sections, array_filter([$this->generalProvenance()])),
                    $context->actions(),
                    $followUps === [] ? $general['follow_ups'] : $followUps
                );
            }

            $context->set('answer_source', 'fallback');

            [$headline, $fallbackSection] = $this->fallback($context, $trace);

            if ($fallbackSection !== null) {
                array_unshift($sections, $fallbackSection);
            }
        }

        // A turn the tools answered gets its top line said in words, when a model can do so
        // from the tool data alone. The cards below stay as the evidence, and any reply
        // that cites a figure the tools did not return is dropped in favour of the headline.
        // `answer_source` is left as it was: the audit reads it to tell an answer from a
        // refusal, and a narrated answer is still an answer from the stages.
        if ($this->narrator !== null && $context->get('answer_source') === 'stages' && $context->intent?->slot('query_type') !== 'count') {
            $narrated = $this->narrator->narrate($context, $headline);

            if ($narrated !== null) {
                $headline = $narrated;
                $context->set('narrated', true);
            }
        }

        // The plain module read is a guess: no intent matched and no model could plan the
        // question, so the module's first tools were called with default arguments. What comes
        // back is a real overview of the screen's data and not an answer to what was asked
        // ("is any teacher double booked?" returned "28 periods."). Say so, rather than let a
        // list stand as the answer. A model-narrated answer is left alone: it has read the rows.
        if ($context->plan?->source === Plan::SOURCE_MODULE_READ
            && ! ($context->plan->context['dated'] ?? false)
            && ! ($context->plan->context['targeted'] ?? false)
            && $context->get('answer_source') === 'stages'
            && ! $context->get('narrated')) {
            $headline = sprintf(
                'I could not match that to a specific lookup, so this is the general %s overview, not an '
                .'answer to your exact question. %s',
                $context->module->label,
                $headline
            );
        }

        if ($followUps === []) {
            // What to ask next comes from the module the turn was answered in, read from
            // `ai_suggestions`. This used to be two sentences about academic risk offered
            // after every turn in the estate, which on a fees screen invited someone
            // looking at unpaid invoices to go and read about struggling students.
            //
            // No suggestion is better than a wrong one: a module nobody has curated
            // returns nothing, and the answer simply carries no chips.
            $followUps = $this->suggestions->forModule(
                $context->module->key,
                $context->scope,
                array_map(static fn (array $action) => (string) ($action['utterance'] ?? ''), $context->actions())
            );
        }

        return $this->compose->make($headline, $sections, $context->actions(), $followUps);
    }

    /**
     * Merge two sources of follow-up, keeping the first occurrence of each.
     *
     * Capped, because a menu is not a suggestion: past half a dozen chips a reader stops
     * reading them and the answer above starts to look like the smaller half of the reply.
     *
     * @param  array<int, string>  $derived
     * @param  array<int, string>  $suggested
     * @return array<int, string>
     */
    private function mergeFollowUps(array $derived, array $suggested): array
    {
        $seen = [];
        $merged = [];

        foreach ([...$derived, ...$suggested] as $followUp) {
            $followUp = trim((string) $followUp);

            if ($followUp === '') {
                continue;
            }

            $key = mb_strtolower(preg_replace('/\s+/u', ' ', $followUp) ?? $followUp);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $merged[] = $followUp;

            if (count($merged) >= 6) {
                break;
            }
        }

        return $merged;
    }

    /**
     * The answer read from the school's data by the agent, as a headline and the sections to show with it. Null when the
     * agent is off, has no model, or could not answer, so the caller falls back to the plain refusal it always had.
     *
     * @return array{headline:string, sections:array<int,array<string,mixed>>}|null
     */
    private function dataAgent(StageContext $context, LifecycleTrace $trace): ?array
    {
        if ($this->agent === null || ! $this->agent->isAvailable()) {
            return null;
        }

        // A refusal keeps its own message: only a turn that was merely unrouted (planning could not place it) is read by the
        // agent. A block anywhere else (no permission, tool refused, provider down) has a reason the person is owed, and a
        // model must not smooth it over. Likewise when a tool already returned data or a case was built: the estate has
        // answered.
        // A sentence that names no module can still reach reasoning, which then reports "no student or case identified":
        // for such a sentence that means "there was no subject", not a refusal worth keeping (same rule as general()).
        $domainFree = $context->get('modules_considered', []) === [];

        foreach (StageKey::inExecutionOrder() as $key) {
            if ($key === StageKey::Planning || ($domainFree && $key === StageKey::Reasoning)) {
                continue;
            }

            if ($trace->outcomeOf($key)->status === StageStatus::Blocked) {
                return null;
            }
        }

        foreach ($context->toolCalls() as $call) {
            if (($call['status'] ?? null) === 'completed' || ($call['count'] ?? 0) > 0) {
                return null;
            }
        }

        if ($context->cases !== [] || $context->sections() !== []) {
            return null;
        }

        $answer = $this->agent->answer($context->question, $this->historyFor($context), $context->scope, $context->module->key);

        if ($answer === null) {
            return null;
        }

        $sections = [];

        if (($answer['details'] ?? null) !== null) {
            $sections[] = $this->compose->text('Details', (string) $answer['details']);
        }

        $table = $answer['table'] ?? null;

        if (is_array($table) && ! empty($table['rows'])) {
            $items = [];

            foreach ($table['rows'] as $row) {
                $items[] = [
                    'title' => (string) $row['label'],
                    'lines' => [],
                    'meta' => array_map('strval', array_filter((array) ($row['values'] ?? []), 'is_scalar')),
                ];
            }

            $sections[] = $this->compose->records($table['title'] !== '' ? (string) $table['title'] : 'Data', $items);
        }

        if (! $answer['general']) {
            $note = "Read live from this school's records (".implode(', ', $answer['tools'] ?: ['no data tool was needed']).'). Figures are taken from what those reads returned.';

            if (! $answer['verified']) {
                $note .= ' Some figures in this answer could not be matched to the data, so check them before relying on them.';
            }

            $sections[] = $this->compose->text('Source', $note);
        } else {
            $sections[] = $this->generalProvenance();
        }

        return ['headline' => $answer['headline'], 'sections' => array_values(array_filter($sections))];
    }

    /**
     * A general answer, when and only when this was not an ERP question.
     *
     * The dangerous version of this feature answers "how many students are in 8B?" from a
     * language model. Four conditions keep that from happening, and all four must hold:
     *
     *   1. **The module binds no tools.** A question that reached `general` had no lookup
     *      available to it in the first place, so there is no ERP answer being displaced.
     *      A fees question routes to the fees module, which binds tools, and never gets
     *      here however badly it went — see `ModuleReadPlanner` for the fix to the actual
     *      bug this invariant used to hide: a tool-bound module blindly reading its own
     *      data for a domain-free question ("what can I do in this system?") and then
     *      refusing for want of a student or case, rather than either declining to read at
     *      all or naming its own refusal honestly.
     *   2. **Only planning blocked.** Planning refusing with "not scoped to a module and
     *      matched no registered intent" *is* the signature of a non-ERP question. A
     *      block anywhere else — no permission, tool not bound, provider down — has a
     *      reason the user is owed, and hiding it behind a plausible sentence would turn
     *      a permissions failure into a wrong answer.
     *   3. **No tool returned data.** A completed call means the estate answered; if that
     *      answer was "no rows", saying so is correct and a model must not improve on it.
     *   4. **No case, no records, no sections.** Anything the lifecycle actually built is
     *      a real answer, whether or not a stage set a headline.
     *
     * What survives all four is a turn that had nothing to look up and refused nothing —
     * which is what small talk, arithmetic and general knowledge look like from in here.
     * The service's own prompt is the second line of defence: asked a school question
     * that simply failed to classify, it says it cannot see the records rather than
     * inventing a number.
     *
     * @return array{answer:string, follow_ups:array<int, string>}|null
     */
    private function general(StageContext $context, LifecycleTrace $trace, ?callable $onToken = null): ?array
    {
        if (! $this->general->isAvailable()) {
            return null;
        }

        // A module with tools of its own is a page about that module's data, and a general answer
        // on it used to be refused outright — so "what is the capital of India?" asked on the
        // Attendance or Hostel page was answered "I could not answer that". The sentence itself
        // settles it: when no module's vocabulary matched ANY word of it, planning has already said
        // it is not about this page's data, and that is what general knowledge and small talk look
        // like. A question that names a module — this one or another — still never reaches a model
        // from here, and every condition below still holds.
        if ($context->module->mcpTools !== [] && $context->get('modules_considered', []) !== []) {
            return null;
        }

        // A sentence that names no module can still reach reasoning when the model plans it without a
        // tool; reasoning then reports "no student or case identified", which for such a sentence means
        // "there was no subject", not a refusal worth keeping. Any other blocked stage still is.
        $domainFree = $context->get('modules_considered', []) === [];

        foreach (StageKey::inExecutionOrder() as $key) {
            if ($key === StageKey::Planning || ($domainFree && $key === StageKey::Reasoning)) {
                continue;
            }

            if ($trace->outcomeOf($key)->status === StageStatus::Blocked) {
                return null;
            }
        }

        foreach ($context->toolCalls() as $call) {
            if (($call['status'] ?? null) === 'completed' || ($call['count'] ?? 0) > 0) {
                return null;
            }
        }

        if ($context->cases !== [] || $context->sections() !== []) {
            return null;
        }

        return $this->general->answer(
            $context->question,
            $this->historyFor($context),
            $onToken,
            // So a school with its own conversational configuration uses it.
            $context->scope,
            // And so a PRODUCT module that chose its own conversational model on its own
            // AI Stack uses that. A module that chose nothing resolves as before.
            $context->module->key,
            // The student a console button pinned to this turn, so PalGraphContext can
            // ground a PAL-shaped question that reached here for want of a bound tool.
            // Null on every turn without one, which is most of them — same as today.
            $context->payload('student_id'),
        );
    }

    /**
     * The last few question / answer pairs of this thread, oldest first. Empty for a new or unstored thread.
     *
     * @return array<int, array{question:string, answer:string}>
     */
    private function recentTurnsOf(StageContext $context): array
    {
        $id = $context->thread['id'] ?? null;

        if ($id === null || ! \Illuminate\Support\Facades\Schema::hasTable('ai_conversation_turns')) {
            return [];
        }

        $rows = \Illuminate\Support\Facades\DB::table('ai_conversation_turns')
            ->where('conversation_id', (int) $id)
            ->where('user_id', $context->scope->userId)
            ->orderByDesc('sequence')
            ->limit(4)
            ->get(['question', 'answer']);

        $turns = [];

        foreach ($rows->reverse() as $row) {
            $answer = json_decode((string) $row->answer, true);
            $headline = is_array($answer) ? trim((string) ($answer['headline'] ?? '')) : trim((string) $row->answer);

            $turns[] = ['question' => (string) $row->question, 'answer' => $headline];
        }

        return $turns;
    }

    /**
     * Prior turns of this thread, so a general follow-up keeps its subject.
     *
     * @return array<int, array{role:string, content:string}>
     */
    private function historyFor(StageContext $context): array
    {
        $turns = $context->thread['recent_turns'] ?? null;

        // The thread record carries no transcript (only structured memory), so `recent_turns` was never filled and a
        // follow-up reached the model with no earlier conversation: "and for class 7?" had nothing to follow. Read the last
        // few turns of this thread, newest last, with each answer reduced to its headline.
        if (! is_array($turns)) {
            $turns = $this->recentTurnsOf($context);
        }

        $history = [];

        foreach ($turns as $turn) {
            if (is_array($turn) && isset($turn['question'])) {
                $history[] = ['role' => 'user', 'content' => (string) $turn['question']];
            }

            if (is_array($turn) && isset($turn['answer'])) {
                $history[] = ['role' => 'assistant', 'content' => (string) $turn['answer']];
            }
        }

        return $history;
    }

    /**
     * Say where a general answer came from.
     *
     * Without this the reply is indistinguishable from one built out of the institute's
     * records, and the whole point of the trace beside it is that a reader can tell those
     * apart. The frontend derives citations from the trace, which for this turn correctly
     * shows no data stage produced anything — this section is what explains why.
     *
     * @return array<string, mixed>|null
     */
    private function generalProvenance(): ?array
    {
        return $this->compose->text(
            'Source',
            'Answered from general knowledge, not from this institute\'s records. No student, '
            . 'staff, fee or attendance data was read for this question.'
        );
    }

    /**
     * @return array{0:string, 1:array<string, mixed>|null}
     */
    private function fallback(StageContext $context, LifecycleTrace $trace): array
    {
        // Every tool the turn tried was refused, and each refusal says why ("available to administrators
        // only"). That reason is the answer: "Laravel MCP refused 2 tool calls" read as a fault of the app,
        // when the account simply is not allowed to see this data.
        $refusals = [];
        $anyCompleted = false;

        foreach ($context->toolCalls() as $call) {
            if (($call['status'] ?? null) === 'completed') {
                $anyCompleted = true;
            }

            $reason = trim((string) ($call['error'] ?? ''));

            if (($call['status'] ?? null) === 'blocked' && $reason !== '') {
                $reason = preg_replace('/^This tool is /i', 'That is ', $reason) ?? $reason;
                $refusals[$reason] = rtrim($reason, '.') . '.';
            }
        }

        if (! $anyCompleted && $refusals !== []) {
            return [
                'I cannot show that for this account.',
                $this->compose->text('Why', implode(' ', array_values($refusals)) . ' Sign in with an account that has access, or ask an administrator.'),
            ];
        }

        foreach (StageKey::inExecutionOrder() as $key) {
            $outcome = $trace->outcomeOf($key);

            if ($outcome->status === StageStatus::Blocked) {
                return [
                    'I could not answer that.',
                    $this->compose->text(
                        'Where it stopped',
                        sprintf('%s — %s', $key->layer(), $outcome->summary)
                    ),
                ];
            }
        }

        if ($context->cases !== []) {
            return [
                sprintf(
                    '%d student%s currently showing risk signals.',
                    count($context->cases),
                    count($context->cases) === 1 ? ' is' : 's are'
                ),
                null,
            ];
        }

        return [
            'Nothing to report for that question.',
            $this->compose->text(
                'Why',
                'Every stage of the lifecycle was reached and none of them found anything to act on. '
                . 'The trace beside this answer shows which stage stopped and why.'
            ),
        ];
    }

    /**
     * The first refusal, recorded against the turn so a failed question is queryable
     * rather than only visible in a trace nobody thought to open.
     */
    private function errorFrom(LifecycleTrace $trace): ?string
    {
        foreach (StageKey::inExecutionOrder() as $key) {
            $outcome = $trace->outcomeOf($key);

            if ($outcome->status === StageStatus::Blocked) {
                return sprintf('[%s] %s', $key->value, $outcome->summary);
            }
        }

        return null;
    }
    /**
     * Resolve navigation destinations for curriculum and LMS + PAL modules.
     *
     * @return array{route: string, title: string, label: string}|null
     */
    private function resolveNavigation(string $question): ?array
    {
        $q = mb_strtolower(trim($question), 'UTF-8');
        $hasNavVerb = (bool) preg_match('/\b(take me to|navigate to|go to|open|switch to|redirect to|show me)\b|(લઈ જાઓ|ખોલો|ચલો|લે ચલો|ले चलो|खोलो|दिखाओ|જાઓ)/u', $q);

        if (! $hasNavVerb) {
            return null;
        }

        if ((preg_match('/\b(standard\s*6|std\s*6|class\s*6)\b|(ધોરણ\s*[૬6]|कक्षा\s*[६6])/u', $q)) && (preg_match('/\b(page|screen|module)\b|(પેજ|સ્ક્રીન|पेज|पृष्ठ)/u', $q))) {
            return ['route' => '/course-master', 'title' => 'Standard 6 Courses', 'label' => 'Open Standard 6'];
        }

        if (preg_match('/\b(course details)\b|(કોર્સ વિગત|पाठ्यक्रम विवरण)/u', $q)) {
            return ['route' => '/course-master', 'title' => 'Course Details', 'label' => 'Open Course Details'];
        }

        if ((preg_match('/\b(standard|class|courses?|course master)\b|(ધોરણ|વર્ગ|કોર્સ|कक्षा|पाठ्यक्रम)/u', $q)) && (preg_match('/\b(page|screen|master)\b|(પેજ|સ્ક્રીન|पेज|पृष्ठ)/u', $q))) {
            return ['route' => '/course-master', 'title' => 'Course Master', 'label' => 'Open Course Master'];
        }

        if (preg_match('/\b(science)\b|(વિજ્ઞાન|विज्ञान)/u', $q) && preg_match('/\b(subject|page|screen)\b|(વિષય|विषय|પેજ|पेज)/u', $q)) {
            return ['route' => '/course-master/3975-103/chapters', 'title' => 'Science Subject', 'label' => 'Open Science Subject'];
        }

        if (preg_match('/\b(chapters for this course|chapters page|chapter page)\b|(આ કોર્સના પ્રકરણો|પાઠ પેજ|पाठ पेज)/u', $q)) {
            return ['route' => '/chapters', 'title' => 'Course Chapters', 'label' => 'Open Chapters'];
        }

        if (preg_match('/\b(topic|topics)\b|(મુદ્દા|ટોપિક|टॉपिक|मुद्दे)/u', $q) && preg_match('/\b(details|page|screen)\b|(વિગત|પેજ|पेज)/u', $q)) {
            return ['route' => '/course-master/3975-103/chapters', 'title' => 'Topic Details', 'label' => 'Open Topics'];
        }

        if (preg_match('/\b(exam\s*(?:&|and)\s*assessment|online exam|homework)\b|(પરીક્ષા|परीक्षा|હોમવર્ક|गृहकार्य)/u', $q)) {
            return ['route' => '/exam-assessment', 'title' => 'Exam & Assessment', 'label' => 'Open Exam & Assessment'];
        }

        if (preg_match('/\b(pal)\b/u', $q) && preg_match('/\b(dashboard|module|home)\b|(ડેશબોર્ડ|डैशबोर्ड)/u', $q)) {
            return ['route' => '/pal', 'title' => 'PAL Dashboard', 'label' => 'Open PAL Dashboard'];
        }

        return null;
    }
}
<?php

namespace App\Domain\AI\Lifecycle\Stages;

use App\Domain\AI\Lifecycle\Flows\AdmissionsFlow;
use App\Domain\AI\Lifecycle\Flows\FeesRemindersFlow;
use App\Domain\AI\Lifecycle\Flows\FeesStudentDetailFlow;
use App\Domain\AI\Lifecycle\Flows\ParentMessageFlow;
use App\Domain\AI\Lifecycle\LifecycleStage;
use App\Domain\AI\Lifecycle\Plan\Plan;
use App\Domain\AI\Lifecycle\StageContext;
use App\Domain\AI\Lifecycle\StageKey;
use App\Domain\AI\Lifecycle\StageOutcome;
use App\Domain\AI\Lifecycle\Support\McpToolCaller;

/**
 * Stage 6 — the transport, and the stage that has to be able to say "I was refused".
 *
 * Tools carry their own role gates. When one refuses, the turn falls back to a scoped
 * domain service so the answer survives — a lookup gate must not become an answer gate —
 * but this stage still reports that Laravel MCP was reached and turned the call down.
 * Reporting a governance decision as "no call was needed" would hide the most
 * interesting thing that happened.
 *
 * Two routes arrive here and they source their arguments differently. A deterministic
 * plan resolves arguments from the intent's own slots, because the classifier already
 * extracted the student or the case. A model plan carries arguments the model filled in,
 * which the tool's own validator then accepts or rejects — the planner is never trusted
 * to have got them right, only to have proposed them.
 */
class LaravelMcpStage implements LifecycleStage
{
    public function __construct(
        private readonly McpToolCaller $caller,
        private readonly AdmissionsFlow $admissions,
        private readonly FeesRemindersFlow $feesReminders,
        private readonly FeesStudentDetailFlow $feesStudent,
        private readonly ParentMessageFlow $parentMessages,
    ) {
    }

    public function key(): StageKey
    {
        return StageKey::LaravelMcp;
    }

    public function run(StageContext $context): StageOutcome
    {
        $plan = $context->plan;

        if ($context->selectedTools === [] || $plan === null) {
            return StageOutcome::skipped(
                'No Laravel MCP call was needed for this turn.',
                [
                    'strategy' => $plan?->toolSelectionStrategy ?? 'domain_services_only',
                    'module_bound_tools' => $context->module->mcpTools,
                ]
            )->withNote(
                'This turn stayed on the conversation and agent path, so the MCP transport was '
                . 'available but not invoked.'
            );
        }

        // Dispatch on the route rather than on which planner wrote the plan. The two
        // used to be conflated — "was this the model?" stood in for "does this plan name
        // calls to make?" — which meant a deterministic plan that did name tool calls
        // silently took the student-resolution path and never made them.
        match ($plan->route) {
            'admissions_flow' => $this->runAdmissionsFlow($context),
            'fees_reminders_flow' => $this->runFeesRemindersFlow($context),
            'parent_message_flow' => $this->runParentMessageFlow($context),
            'fees_student_flow' => $context->set('fees_student_flow', $this->feesStudent->run($context)),
            // The selection route names its own call and its own argument — the id came
            // from a row the previous answer printed, so there is no subject left to
            // resolve and running the student resolver here would search for a name
            // nobody typed.
            'mcp_tools', 'selected_record', 'exam_question_help_flow', 'dashboard_briefing_flow', 'module_briefing_flow' => $this->runPlannedSteps($context),
            default => $plan->source === Plan::SOURCE_LLM
                ? $this->runPlannedSteps($context)
                : $this->resolveSubject($context),
        };

        return $this->report($context);
    }

    /**
     * The admission confirmation flow, which may span several turns.
     *
     * The stage does not know the shape of that conversation — it hands the turn to the
     * flow and reports the calls the flow made. Everything the answer needs is left on
     * the context for the reasoning stage to say out loud.
     */
    private function runAdmissionsFlow(StageContext $context): void
    {
        $pending = $this->admissions->pending($context->thread['memory'] ?? []);

        if ($pending !== null && $this->admissions->looksLikeCancel($context->question)) {
            $context->set('admissions_flow', [
                'state' => 'cancelled',
                'enquiry_id' => $pending['enquiry_id'] ?? null,
                'message' => 'Stopped. Nothing was confirmed and nothing was changed.',
                'missing' => [],
                'supplied' => [],
                'pending' => null,
            ]);

            return;
        }

        $result = $pending !== null
            ? $this->admissions->advance($context, $pending)
            : $this->admissions->start($context, (int) ($context->intent?->slot('enquiry_id') ?? 0));

        $context->set('admissions_flow', $result);
    }

    /**
     * The fee reminder flow: ask for what is missing, show the list, send only on approval.
     * As with the admission flow, the stage hands the turn over and leaves the result on the
     * context for the reasoning stage to say out loud.
     */
    private function runFeesRemindersFlow(StageContext $context): void
    {
        $pending = $this->feesReminders->pending($context->thread['memory'] ?? []);

        // "Check whether WhatsApp is configured" asks the providers; it neither sends nor disturbs a reminder waiting for approval.
        if ($context->intent?->key === 'channel_health') {
            $health = $this->feesReminders->health($context);

            if ($pending !== null) {
                $health['pending'] = $pending;
            }

            $context->set('fees_reminders_flow', $health);

            return;
        }

        // "Show reminder status" asks about reminders already sent. Said while a new one waits for approval it is
        // answered from the saved records and the waiting reminder is kept exactly as it was, so the person can read the
        // status and still say "yes" to the list on screen. It used to be swallowed by the pending reminder and
        // answered with the preview again.
        if ($context->intent?->key === 'fees_reminder_status') {
            $status = $this->feesReminders->status($context);

            if ($pending !== null) {
                $status['pending'] = $pending;
            }

            $context->set('fees_reminders_flow', $status);

            return;
        }

        if ($pending !== null && $this->feesReminders->looksLikeCancel($context->question)) {
            $context->set('fees_reminders_flow', [
                'state' => 'cancelled',
                'message' => 'Stopped. Nothing was sent.',
                'data' => [],
                'pending' => null,
            ]);

            return;
        }

        $context->set(
            'fees_reminders_flow',
            $pending !== null ? $this->feesReminders->advance($context, $pending) : $this->feesReminders->start($context)
        );
    }

    /**
     * The parent message flow (SMS or WhatsApp): ask for what is missing, show the list, send only on
     * approval. Same shape as the fee reminders: the stage hands the turn over and leaves the result on
     * the context for the reasoning stage to say out loud.
     */
    private function runParentMessageFlow(StageContext $context): void
    {
        $pending = $this->parentMessages->pending($context->thread['memory'] ?? []);

        if ($pending === null && $context->intent?->key === 'channel_health') {
            $context->set('parent_message_flow', $this->parentMessages->health($context));

            return;
        }

        // "Show the message status" asks about messages already sent, not for a new one.
        if ($pending === null && $context->intent?->key === 'parent_message_status') {
            $context->set('parent_message_flow', $this->parentMessages->status($context));

            return;
        }

        if ($pending !== null && $this->parentMessages->looksLikeCancel($context->question)) {
            $context->set('parent_message_flow', [
                'state' => 'cancelled',
                'message' => 'Stopped. Nothing was sent.',
                'data' => [],
                'pending' => null,
            ]);

            return;
        }

        $context->set(
            'parent_message_flow',
            $pending !== null ? $this->parentMessages->advance($context, $pending) : $this->parentMessages->start($context)
        );
    }

    // ---------------------------------------------------------------- routes

    /**
     * A model plan names its own calls and arguments; run them in declared order.
     *
     * Results are kept on the context under the step id so a later step's `depends_on`
     * has something to refer to and the answer stage can cite which step produced which
     * figure.
     */
    private function runPlannedSteps(StageContext $context): void
    {
        $results = [];

        foreach ($context->plan->steps as $step) {
            if (! $step->isToolCall() || ! in_array($step->tool, $context->selectedTools, true)) {
                continue;
            }

            $results[$step->id] = $this->caller->call(
                $context,
                $step->tool,
                $step->arguments,
                $step->purpose
            );
        }

        $context->set('mcp_step_results', $results);
    }

    /**
     * The deterministic route needs one thing from MCP: who the question is about.
     *
     * A decision is recorded against a named student, not against an id, and the name a
     * teacher reads in the answer comes from this call.
     */
    private function resolveSubject(StageContext $context): void
    {
        $intent = $context->intent;

        if ($intent === null || ! in_array('students.search', $context->selectedTools, true)) {
            return;
        }

        $studentId = $intent->slot('student_id');

        if ($studentId !== null) {
            $student = $this->caller->firstStudent(
                $context,
                ['student_id' => (int) $studentId, 'limit' => 1, 'active_only' => false],
                'Hydrate the student this turn is about.'
            );

            if ($student !== null) {
                $context->set('resolved_student', $student);
            }

            return;
        }

        $name = $intent->slot('student_name');

        if ($name === null) {
            return;
        }

        $matches = $this->caller->searchStudents(
            $context,
            ['query' => $name, 'limit' => 5, 'active_only' => false],
            'Resolve the student named in the sentence.'
        );

        if (count($matches) === 1) {
            $context->set('resolved_student', $matches[0]);

            return;
        }

        if (count($matches) > 1) {
            $narrowed = $this->narrowToPreviousList($context, $matches);

            if (count($narrowed) === 1) {
                $context->set('resolved_student', $narrowed[0]);

                return;
            }

            // Ambiguity is a real finding, not an error. The reasoning stage turns this
            // into a question back to the user rather than picking one at random.
            $context->set('ambiguous_students', $matches);
        }
    }

    /**
     * Prefer the student this conversation has already named.
     *
     * A directory can hold several people with one name — two students called "Abhi" is
     * not a data problem, it is a school. But when the previous answer listed one of
     * them and the user replies "why is Abhi D. Raval at risk?", they are not asking an
     * ambiguous question: they are pointing at a row that is on their screen. Treating
     * that as a collision asks them to disambiguate a name the assistant itself chose
     * to print, which reads as the assistant forgetting its own last sentence.
     *
     * Only the ids from that list are used, so this narrows the answer without widening
     * the search: a student who was never listed cannot be selected by it. If narrowing
     * leaves nothing, or still leaves more than one, the collision is real and the
     * question goes back to the user unchanged.
     *
     * @param  array<int, array<string, mixed>>  $matches
     * @return array<int, array<string, mixed>>
     */
    private function narrowToPreviousList(StageContext $context, array $matches): array
    {
        $listed = $context->thread['memory']['last_case_list'] ?? null;

        if (! is_array($listed) || $listed === []) {
            return $matches;
        }

        $ids = array_values(array_filter(array_map(
            static fn ($row) => is_array($row) ? (int) ($row['student_id'] ?? 0) : 0,
            $listed
        )));

        if ($ids === []) {
            return $matches;
        }

        $narrowed = array_values(array_filter($matches, static function (array $match) use ($ids) {
            $id = (int) ($match['student_id'] ?? $match['id'] ?? 0);

            return $id > 0 && in_array($id, $ids, true);
        }));

        return $narrowed === [] ? $matches : $narrowed;
    }

    // ---------------------------------------------------------------- report

    private function report(StageContext $context): StageOutcome
    {
        $calls = $context->toolCalls();

        if ($calls === []) {
            return StageOutcome::skipped(
                'The selected tool was not needed once the turn resolved.',
                ['selected_tools' => $context->selectedTools]
            )->withNote(
                'A selection is not an obligation. This route found what it needed without calling.'
            );
        }

        $blocked = array_values(array_filter(
            $calls,
            static fn (array $call) => in_array($call['status'] ?? null, ['blocked', 'unavailable'], true)
        ));
        $completed = count($calls) - count($blocked);

        $data = [
            'calls' => $calls,
            'tools' => $context->executedTools(),
            'completed' => $completed,
            'blocked' => count($blocked),
        ];

        if ($completed === 0) {
            return StageOutcome::blocked(
                sprintf(
                    'Laravel MCP refused %d tool call%s.',
                    count($blocked),
                    count($blocked) === 1 ? '' : 's'
                ),
                $data
            )->withNote(
                trim((string) ($blocked[0]['error'] ?? '')) ?: "The caller is outside the tool's allowed roles."
            );
        }

        return StageOutcome::ran(
            sprintf(
                'Laravel MCP executed %d tool call%s.',
                $completed,
                $completed === 1 ? '' : 's'
            ),
            $data,
            [],
            ['api' => 'POST /api/mcp/tools/call']
        )->withNote($blocked === [] ? null : sprintf(
            "%d further call%s refused by the tool's role gate; the turn fell back to the scoped resolver.",
            count($blocked),
            count($blocked) === 1 ? ' was' : 's were'
        ));
    }
}

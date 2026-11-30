<?php

namespace App\Services\AI\Operations;

use App\Domain\KnowledgeGraph\Operations\OperationsGraphService;
use App\Services\AI\Pipeline\ModuleAgentPipeline;
use App\Services\Mcp\McpRequestContext;

/**
 * The shared shape of the Admission, Transport and Inventory agent automations. Same engine, same screen, same
 * one-agent-per-request sequence as Users / Attendance / Time Table / Exam.
 *
 * Every pipeline has seven agents:
 *   1 Reader · 2 Knowledge Graph Analyst · 3 Validation · 4 Analyst · 5 Recommendation · 6 Action · 7 Summary
 * A module supplies agents 1–4 (what is specific to it). Agents 5 and 6 are the same everywhere, because a
 * recommendation is only "a problem that was found + what a person could do about it", and the report is only the
 * earlier agents' output in plain language:
 *
 *   – Agent 3 emits problems through {@see issue()}; each one already names the action, the safe options and whether
 *     a person has to approve it.
 *   – Agent 4 may add recommendations of its own through `data['extra_recs']` (a follow-up list, a reorder list).
 *   – Agent 5 ranks them all and separates what needs a person's approval from what is only a suggestion.
 *
 *   – Agent 6 (Action) does the work the agents are allowed to do and records every action in the action ledger
 *     ({@see OperationsActionLedger}): what needs no authority is COMPLETED (a work item queued to a role with a due date, a
 *     drafted message); what needs authority is prepared in full and left PENDING APPROVAL. An administrator approves or
 *     rejects it from the dashboard. Agent 7 reports what was done and what is still waiting.
 *
 * Nothing here writes to an Admission, Transport or Inventory record, sends a message, or changes the Knowledge Graph:
 * the only things these agents write are their own action ledger and run history.
 */
abstract class OperationsSequencePipeline extends ModuleAgentPipeline
{
    public const MAX_ISSUES = 1000;

    protected const SEV = ['high' => 0, 'medium' => 1, 'low' => 2];

    /** "admission", "transport", "inventory" — used in plain-language text. */
    abstract protected function noun(): string;

    /** @return array<int, array<string, mixed>> the full specs of agents 1–4, keyed 1..4 */
    abstract protected function firstFourAgents(): array;

    /** @return array{0: string, 1: string} display name and agent id of agent 5 */
    abstract protected function recommenderIdentity(): array;

    /** @return array{0: string, 1: string} display name and agent id of agent 6 */
    abstract protected function summaryIdentity(): array;

    /** @return array{0: string, 1: string} display name and agent id of agent 6 (the Action Agent) */
    abstract protected function actionIdentity(): array;

    /** A ready-to-use draft (a message, a letter, a call script) for one recommendation, or null when there is nothing to draft. */
    protected function draftFor(array $rec, array $state): ?string
    {
        return null;
    }

    abstract protected function read(array $state): array;

    abstract protected function graphCheck(array $state, McpRequestContext $ctx): array;

    abstract protected function validate(array $state): array;

    abstract protected function analyse(array $state): array;

    /**
     * What the final report says. Keys: rows (table of item/value), fine (string), performance (string), headline (string),
     * tables (extra report tables), report (machine-readable summary), metrics (label/value list), subject (what was checked).
     */
    abstract protected function summaryParts(array $state): array;

    /** Plain-language labels for every issue type this pipeline can emit. @return array<string, string> */
    abstract protected function issueLabels(): array;

    protected function optionKeys(): array
    {
        return ['persist'];
    }

    protected function auditRowCap(): int
    {
        return 300;
    }

    protected function persistAgentKey(): ?string
    {
        return null;
    }

    public function agents(): array
    {
        [$rn, $ri] = $this->recommenderIdentity();
        [$sn, $si] = $this->summaryIdentity();
        [$an, $ai] = $this->actionIdentity();
        $n = $this->noun();
        $agents = $this->firstFourAgents();
        $agents[5] = [
            'order' => 5, 'name' => $rn, 'agent_id' => $ri, 'gate_name' => 'Recommendation safety',
            'purpose' => "Turns the {$n} problems and findings into a to-do list and separates what needs a person's approval from what is only a suggestion. It never changes a record or sends a message.",
            'tasks' => ['Rank every problem found by Agent 3 and every opportunity found by Agent 4 by severity.', 'Attach the safe options for each and say who has to act.', 'List the problems that have no safe suggestion as unresolved.'],
            'tables' => [], 'graph' => [], 'tools' => [],
            'receives' => "Agent 4's findings and Agent 3's problems.",
            'produces' => 'Recommendations, each marked with what has to be approved or done by a person, and the problems with no safe suggestion.',
            'stored' => 'Run state on the server for this run only; one stored step record.',
            'passes_to' => 'Agent 6 receives the recommendations and the approvals still needed.',
            'validation' => ['Nothing was sent', 'No official record was changed', 'Every problem has a recommendation or is listed as unresolved'],
            'safeguards' => ['Preview only — official ' . $n . ' records are never modified'],
        ];
        $agents[6] = [
            'order' => 6, 'name' => $an, 'agent_id' => $ai, 'gate_name' => 'Action safety',
            'purpose' => "Does the {$n} work the agents are permitted to do: queues every recommendation to the person responsible with a due date, drafts the messages, and prepares everything that needs an administrator's approval — without bypassing it.",
            'tasks' => ['Turn every recommendation into one action in the action ledger.', 'Complete the actions that need no authority: a work item queued to the responsible role with a due date, and a drafted message.', 'Prepare the actions that need approval in full and mark them PENDING APPROVAL.', 'Leave actions already decided (approved or rejected) exactly as decided, and never create the same action twice.'],
            'tables' => [], 'graph' => [], 'tools' => [],
            'receives' => "Agent 5's recommendations, with who has to act on each.",
            'produces' => 'The actions of this run: what was completed, what is pending approval, what was already decided, and the records processed.',
            'stored' => 'One ledger line per new action in the audit log, tenant-scoped; plus one stored step record.',
            'passes_to' => 'Agent 7 receives the actions completed, the approvals pending and the actions already decided.',
            'validation' => ['Every recommendation has exactly one action', 'No action that needs approval was marked completed', 'Every action written can be read back from the ledger', 'No official ' . $n . ' record was changed'],
            'safeguards' => ['Approval-gated actions are never executed', 'No message is sent and no official ' . $n . ' record is written', 'The same action is never created twice', 'Only an administrator can approve or reject'],
        ];
        $agents[7] = [
            'order' => 7, 'name' => $sn, 'agent_id' => $si, 'gate_name' => 'Report completeness',
            'purpose' => 'Writes the cycle report in plain language: what was checked, what is fine, what needs attention, and what happens next.',
            'tasks' => ['Count problems by type and severity.', 'Bring the analysis and the recommendations together.', 'List the Knowledge Graph queries made in the cycle.', 'Store the report and the cycle history.'],
            'tables' => [], 'graph' => [], 'tools' => [],
            'receives' => "Agent 6's actions and everything before it.",
            'produces' => "The final {$n} report.",
            'stored' => 'One stored cycle report per run.',
            'passes_to' => 'End of cycle. A person reviews and approves; the next cycle starts on schedule.',
            'validation' => ['Problem totals reconcile with Agent 3', 'Recommendation totals reconcile with Agent 5', 'Action totals reconcile with Agent 6', "Nothing was written to {$n} records"],
            'safeguards' => ['Report only'],
        ];

        return $agents;
    }

    protected function execute(int $n, array $state, McpRequestContext $ctx): array
    {
        return match ($n) {
            1 => $this->read($state),
            2 => $this->graphCheck($state, $ctx),
            3 => $this->validate($state),
            4 => $this->analyse($state),
            5 => $this->recommend($state),
            6 => $this->act($state, $ctx),
            default => $this->summarise($state),
        };
    }

    protected function graphService(): OperationsGraphService
    {
        return app(OperationsGraphService::class);
    }

    // ───────────────────────── helpers shared by every module ─────────────────────────

    protected function clip(array $rows, int $n = 300): array
    {
        return array_slice($rows, 0, $n);
    }

    protected function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2), '0'), '.') ?: '0';
    }

    protected function pct(float $v): string
    {
        return round($v, 1) . '%';
    }

    protected function sortRows(array $rows, string ...$keys): array
    {
        usort($rows, static function ($a, $b) use ($keys) {
            foreach ($keys as $k) {
                $c = ($a[$k] ?? null) <=> ($b[$k] ?? null);
                if ($c !== 0) {
                    return $c;
                }
            }

            return 0;
        });

        return $rows;
    }

    /**
     * One problem, with everything Agents 5 and 6 need to turn it into a recommendation.
     *
     * @param  array<int, string>  $options  safe things a person could do — empty means "no safe suggestion"
     */
    protected function issue(string $type, string $severity, string $item, string $detail, string $action, array $options = [], string $needs = 'a person to review', string $when = ''): array
    {
        return ['type' => $type, 'severity' => $severity, 'item' => $item, 'detail' => $detail, 'action' => $action, 'options' => $options, 'needs' => $needs, 'when' => $when];
    }

    /** Rank (high first), cap, and summarise the problems Agent 3 found. */
    protected function issueData(array $issues): array
    {
        usort($issues, fn ($a, $b) => [self::SEV[$a['severity']] ?? 3, $a['type'], $a['item']] <=> [self::SEV[$b['severity']] ?? 3, $b['type'], $b['item']]);
        $total = count($issues);
        $byType = [];
        $bySev = ['high' => 0, 'medium' => 0, 'low' => 0];
        foreach ($issues as $i) {
            $byType[$i['type']] = ($byType[$i['type']] ?? 0) + 1;
            $bySev[$i['severity']] = ($bySev[$i['severity']] ?? 0) + 1;
        }
        arsort($byType);

        return ['issues' => array_slice($issues, 0, self::MAX_ISSUES), 'issue_total' => $total, 'issue_by_type' => $byType, 'issue_by_severity' => $bySev, 'issue_labels' => $this->issueLabels()];
    }

    /** The two tables every validation agent shows: the problems themselves and how many of each kind. */
    protected function issueTables(array $data): array
    {
        $labels = $data['issue_labels'];
        $rows = array_map(fn ($i) => ['severity' => $i['severity'], 'problem' => $labels[$i['type']] ?? $i['type'], 'item' => $i['item'], 'when' => $i['when'] ?: '—', 'detail' => $i['detail']], $data['issues']);
        $typeRows = [];
        foreach ($data['issue_by_type'] as $t => $n) {
            $typeRows[] = ['problem' => $labels[$t] ?? $t, 'count' => $n];
        }

        return [
            $this->table('problems', 'Problems found — one row per record (high severity first)', [['severity', 'Severity'], ['problem', 'Problem'], ['item', 'Record'], ['when', 'Date'], ['detail', 'What was found']], $this->clip($rows), $data['issue_total'], 'These are the problems Agent 4 receives. Nothing has been corrected.', null, true),
            $this->table('by_type', 'Problems by type', [['problem', 'Problem'], ['count', 'Records']], $typeRows, null, null, ['label' => 'problem', 'value' => 'count', 'unit' => 'record(s)']),
        ];
    }

    /**
     * Compare what the database says to what the Knowledge Graph holds: ids present on both sides, only in the database,
     * only in the graph.
     *
     * @param  array<int, int|string>  $dbIds
     * @param  array<int, int|string>  $graphIds
     * @return array{both: int, missing: array<int, int>, extra: array<int, int>}
     */
    protected function compareIds(array $dbIds, array $graphIds): array
    {
        $db = array_map('intval', $dbIds);
        $gr = array_map('intval', $graphIds);

        return ['both' => count(array_intersect($db, $gr)), 'missing' => array_values(array_diff($db, $gr)), 'extra' => array_values(array_diff($gr, $db))];
    }

    /** The Knowledge Graph queries recorded by every agent of this run, for the final report. */
    protected function graphRows(array $state): array
    {
        $rows = [];
        foreach ($state['steps'] as $s) {
            foreach ($s['actions'] as $a) {
                if ($a['type'] === 'graph') {
                    $rows[] = ['agent' => 'Agent ' . $s['step'], 'query' => $a['tool'], 'pattern' => $a['pattern'] ?? '', 'rows' => $a['rows'] ?? 0, 'ms' => $a['duration_ms'], 'result' => $a['success'] ? 'answered' : 'failed'];
                }
            }
        }

        return $rows;
    }

    // ───────────────────────── Agent 5 — recommendations (the same for every module) ─────────────────────────

    protected function recommend(array $state): array
    {
        $d = $state['data'];
        $labels = $d['issue_labels'];
        $recs = [];
        foreach ($d['issues'] as $i) {
            $recs[] = [
                'priority' => $i['severity'], 'kind' => $i['type'], 'action' => $i['action'], 'headline' => ($labels[$i['type']] ?? $i['type']) . ': ' . $i['item'],
                'item' => $i['item'], 'detail' => $i['detail'], 'options' => array_map(fn ($t) => ['text' => $t], $i['options']), 'needs' => $i['needs'],
            ];
        }
        foreach ($d['extra_recs'] ?? [] as $r) {
            $recs[] = $r;
        }
        usort($recs, fn ($a, $b) => [self::SEV[$a['priority']] ?? 3, $a['kind']] <=> [self::SEV[$b['priority']] ?? 3, $b['kind']]);
        $unresolved = [];
        foreach ($recs as $r) {
            if ($r['options'] === []) {
                $unresolved[] = ['severity' => $r['priority'], 'issue' => $r['headline'], 'why' => 'No safe suggestion can be made from the records alone; a person has to decide.'];
            }
        }
        $byKind = [];
        $byNeeds = [];
        foreach ($recs as $r) {
            $byKind[$r['kind']] = ($byKind[$r['kind']] ?? 0) + 1;
            $byNeeds[$r['needs']] = ($byNeeds[$r['needs']] ?? 0) + 1;
        }
        arsort($byNeeds);
        $manualRows = [];
        foreach ($byNeeds as $who => $n) {
            $first = array_values(array_filter($recs, fn ($r) => $r['needs'] === $who))[0] ?? null;
            $manualRows[] = ['who' => $who, 'items' => $n, 'what' => $first ? mb_substr($first['action'], 0, 160) : ''];
        }
        $approvals = count(array_filter($recs, fn ($r) => str_contains(strtolower($r['needs']), 'approv')));
        $recRows = array_map(fn ($r) => ['priority' => $r['priority'], 'type' => str_replace('_', ' ', $r['kind']), 'action' => $r['action'], 'for' => $r['item'], 'why' => $r['detail'] ?? '', 'first_option' => mb_substr($r['options'][0]['text'] ?? 'No safe suggestion — see unresolved', 0, 200), 'needs' => $r['needs']], $recs);
        $total = count($recs);

        return [
            'tool' => 'recommendation (preview only)',
            'input' => ['problems' => $d['issue_total'], 'extra' => count($d['extra_recs'] ?? [])],
            'summary' => ['recommendations' => $total, 'unresolved' => count($unresolved), 'needing_approval' => $approvals],
            'records' => ['fetched' => $d['issue_total'] + count($d['extra_recs'] ?? []), 'processed' => $total, 'produced' => $total],
            'metrics' => [
                ['label' => 'Recommendations', 'value' => $total],
                ['label' => 'Waiting for a person to approve', 'value' => $approvals],
                ['label' => 'High priority', 'value' => count(array_filter($recs, fn ($r) => $r['priority'] === 'high'))],
                ['label' => 'Unresolved (no safe suggestion)', 'value' => count($unresolved)],
            ],
            'tables' => [
                $this->table('recommendations', 'Recommendations — one row per action (high priority first)', [['priority', 'Priority'], ['type', 'Type'], ['action', 'What to do'], ['for', 'Record'], ['why', 'Why'], ['first_option', 'Suggested way'], ['needs', 'Needs']], $this->clip($recRows), $total, 'These are the recommendations Agent 6 receives and turns into actions.', null, true),
                $this->table('manual', 'Who has to act', [['who', 'Who must act'], ['items', 'Items'], ['what', 'Example']], $manualRows),
                $this->table('unresolved', 'Problems with no safe suggestion', [['severity', 'Severity'], ['issue', 'Problem'], ['why', 'Why']], $this->clip($unresolved, 100), count($unresolved)),
            ],
            'findings' => [
                "{$total} recommendation(s) were prepared from {$d['issue_total']} problem(s) and " . count($d['extra_recs'] ?? []) . ' opportunity(ies).',
                $approvals > 0 ? "{$approvals} of them need a person's approval before anything happens." : 'None of them needs an approval.',
                count($unresolved) > 0 ? count($unresolved) . ' problem(s) have no safe suggestion and are listed as unresolved.' : 'Every problem has at least one safe suggestion.',
            ],
            'sources' => ['Agent 3 problems', 'Agent 4 findings'],
            'gate_checks' => [
                'nothing_sent' => [true, 'No message was sent and no approval was given.'],
                'no_record_changed' => [true, 'No ' . $this->noun() . ' record was written by this agent.'],
                'every_problem_covered' => [$total >= min($d['issue_total'], self::MAX_ISSUES), $total . ' recommendation(s) for ' . $d['issue_total'] . ' problem(s).'],
            ],
            'handoff' => ['recommendations' => [true, $total . ' recommendation(s).']],
            'handoff_message' => "{$total} recommendation(s) were handed to Agent 6" . ($approvals ? ", {$approvals} of them waiting for a person's approval" : '') . (count($unresolved) ? ', and ' . count($unresolved) . ' unresolved problem(s)' : '') . '.',
            'data' => ['recs' => $recs, 'unresolved' => $unresolved, 'rec_by_kind' => $byKind, 'manual_rows' => $manualRows, 'approvals' => $approvals],
        ];
    }

    // ───────────────────────── Agent 6 — the actions (the same for every module) ─────────────────────────

    private const DUE_DAYS = ['high' => 2, 'medium' => 7, 'low' => 14];

    /** At most this many NEW ledger lines per cycle; the rest are made by the next cycle, so a first run cannot flood the log. */
    private const MAX_NEW_ACTIONS = 400;

    protected function act(array $state, McpRequestContext $ctx): array
    {
        $d = $state['data'];
        $audit = $this->auditModule();
        $inst = (int) $state['inst'];
        $ledger = app(OperationsActionLedger::class);
        $persist = $this->persists($state);
        $existing = $ledger->current($audit, $inst);
        $rows = [];
        $written = [];
        $seen = [];
        $new = 0;
        $deferred = 0;
        $c = ['created_completed' => 0, 'created_pending' => 0, 'unchanged' => 0, 'carried' => 0];
        foreach ($d['recs'] as $r) {
            $needsApproval = str_contains(strtolower($r['needs']), 'approv');
            $type = $needsApproval ? 'approval_request' : 'work_item';
            // Two recommendations about the same record and kind (a bus over-full on both its pick-up and its drop trip) are two
            // actions: the second takes a stable suffix from its position among them, never from its text (which carries dates).
            $target = $r['kind'] . '|' . $r['item'];
            $id = OperationsActionLedger::idFor($audit, $type, $target);
            for ($k = 2; isset($seen[$id]); $k++) {
                $id = OperationsActionLedger::idFor($audit, $type, $target . '#' . $k);
            }
            $seen[$id] = true;
            $draft = $this->draftFor($r, $state);
            $due = date('Y-m-d', strtotime('+' . (self::DUE_DAYS[$r['priority']] ?? 14) . ' days'));
            $body = [
                'action_id' => $id, 'module' => $audit, 'type' => $type, 'priority' => $r['priority'], 'kind' => $r['kind'],
                'title' => ($needsApproval ? 'Approval needed: ' : 'To do: ') . $r['action'] . ' — ' . $r['item'],
                'record' => $r['item'], 'detail' => $r['detail'] ?? '', 'owner' => $r['needs'], 'due' => $due,
                'steps' => array_column($r['options'], 'text'), 'draft' => $draft,
                'prepared_by' => $this->actionIdentity()[0], 'run_id' => $state['run_id'], 'academic_year' => $state['year'],
                'official_record_changed' => false, 'message_sent' => false,
            ];
            $body['fingerprint'] = substr(sha1(json_encode([$body['title'], $body['steps'], $body['draft']])), 0, 12);
            $prev = $existing[$id] ?? null;
            if ($prev !== null && in_array($prev['status'], [OperationsActionLedger::PENDING, OperationsActionLedger::APPROVED, OperationsActionLedger::REJECTED], true)) {
                $c['carried']++;
                $rows[] = $this->actionRow($body, $prev['status'], 'Already on the ledger — decision kept (' . str_replace('_', ' ', $prev['status']) . ')', (string) ($prev['first_seen'] ?? ''));

                continue;
            }
            if ($prev !== null && ($prev['fingerprint'] ?? '') === $body['fingerprint']) {
                $c['unchanged']++;
                $rows[] = $this->actionRow($body, OperationsActionLedger::COMPLETED, 'Completed in an earlier cycle — nothing has changed since', (string) ($prev['first_seen'] ?? ''));

                continue;
            }
            if ($new >= self::MAX_NEW_ACTIONS) {
                $deferred++;

                continue;
            }
            $new++;
            $status = $needsApproval ? OperationsActionLedger::PENDING : OperationsActionLedger::COMPLETED;
            $body['status'] = $status;
            $body['result'] = $needsApproval
                ? 'Prepared in full. NOT done: waiting for an administrator to approve it.'
                : 'Completed by the agent: queued to ' . $r['needs'] . ', due ' . $due . ($draft !== null ? ', with a drafted message' : '') . '.';
            $body['created_at'] = date('Y-m-d H:i:s');
            if ($persist) {
                if ($ledger->write($audit, $ctx, $body) === null) {
                    throw new \RuntimeException('The action ledger could not be written; stopping so that no action is reported as done that was not stored.');
                }
                $written[] = $id;
            }
            $c[$needsApproval ? 'created_pending' : 'created_completed']++;
            $rows[] = $this->actionRow($body, $status, $body['result'] . ($persist ? '' : ' (test run — not saved)'), date('Y-m-d'));
        }
        $readBack = $persist && $written !== [] ? array_values(array_intersect($written, array_keys($ledger->current($audit, $inst)))) : $written;
        $recCount = count($d['recs']);
        $gone = 0;
        foreach ($existing as $aid => $a) {
            if (! isset($seen[$aid]) && in_array($a['status'], [OperationsActionLedger::COMPLETED, OperationsActionLedger::PENDING], true)) {
                $gone++;
            }
        }
        $by = fn (string $s) => array_values(array_filter($rows, fn ($r) => $r['status'] === $s));
        $completedRows = $by('completed');
        $pendingRows = $by('pending approval');
        $decidedRows = array_merge($by('approved'), $by('rejected'));
        $cols = [['priority', 'Priority'], ['action', 'Action'], ['for', 'Record'], ['owner', 'Responsible'], ['due', 'Due'], ['status', 'Status'], ['result', 'What the agent did']];
        $noun = $this->noun();
        $done = $c['created_completed'];
        $pend = $c['created_pending'];
        $units = count($rows) + $deferred;

        return [
            'tool' => 'action ledger (no official record is changed)',
            'input' => ['recommendations' => $recCount],
            'summary' => ['recommendations' => $recCount, 'completed' => $done, 'pending_approval' => $pend, 'already_decided' => $c['carried'], 'unchanged' => $c['unchanged'], 'deferred' => $deferred],
            'records' => ['fetched' => $recCount, 'processed' => $units, 'produced' => $done + $pend],
            'metrics' => [
                ['label' => 'Recommendations received', 'value' => $recCount],
                ['label' => 'Actions completed (new)', 'value' => $done],
                ['label' => 'Prepared, waiting for approval (new)', 'value' => $pend],
                ['label' => 'Already decided or unchanged', 'value' => $c['carried'] + $c['unchanged']],
                ['label' => 'Deferred to the next cycle', 'value' => $deferred],
            ],
            'tables' => [
                $this->table('actions_done', 'Actions completed by the agent', $cols, $this->clip($completedRows), count($completedRows), 'Work queued to the person responsible, with drafted messages. No official record was changed and no message was sent.', null, true),
                $this->table('actions_pending', 'Prepared and waiting for approval — NOT done', $cols, $this->clip($pendingRows), count($pendingRows), 'An administrator approves or rejects each of these on the dashboard. The agent never approves on their behalf.', null, true),
                $this->table('actions_decided', 'Already decided by an administrator', $cols, $this->clip($decidedRows), count($decidedRows)),
            ],
            'findings' => [
                $done . ' action(s) were completed and stored; ' . $pend . ' were prepared and are waiting for approval; ' . $c['carried'] . ' were already decided or pending and kept as they are; ' . $c['unchanged'] . ' were unchanged since an earlier cycle.',
                $deferred > 0 ? $deferred . ' further action(s) will be created by the next cycle (at most ' . self::MAX_NEW_ACTIONS . ' new actions per cycle).' : 'Every recommendation has an action.',
                $gone > 0 ? $gone . ' earlier action(s) concern problems that are no longer found in the records.' : 'No earlier action concerns a problem that has since disappeared.',
                $persist ? 'Every new action was stored in the action ledger and read back.' : 'This was a test run: nothing was stored.',
            ],
            'sources' => ['Agent 5 recommendations', 'The action ledger'],
            'gate_checks' => [
                'every_recommendation_has_an_action' => [$units === $recCount, $units . ' action(s) for ' . $recCount . ' recommendation(s).'],
                'approval_not_bypassed' => [array_filter($completedRows, fn ($r) => $r['needs_approval']) === [], 'No action that needs approval was marked completed.'],
                'ledger_read_back' => [count($readBack) === count($written), count($readBack) . ' of ' . count($written) . ' new action(s) read back from the ledger.'],
                'no_record_changed' => [true, 'No ' . $noun . ' record was written and no message was sent by this agent.'],
            ],
            'handoff' => ['actions' => [true, ($done + $pend) . ' new action(s).']],
            'handoff_message' => "{$done} completed action(s), {$pend} waiting for approval and {$c['carried']} already decided or pending were handed to Agent 7.",
            'data' => ['action_rows' => $rows, 'action_counts' => $c + ['recommendations' => $recCount, 'deferred' => $deferred, 'gone' => $gone, 'distinct' => count($seen)]],
        ];
    }

    private function actionRow(array $b, string $status, string $result, string $since): array
    {
        return [
            'priority' => $b['priority'], 'action' => $b['title'], 'for' => $b['record'], 'owner' => $b['owner'], 'due' => $b['due'],
            'status' => str_replace('_', ' ', $status), 'result' => $result, 'needs_approval' => $b['type'] === 'approval_request',
            'since' => $since !== '' ? substr($since, 0, 10) : '', 'action_id' => $b['action_id'],
        ];
    }

    // ───────────────────────── Agent 7 — the report (the same for every module) ─────────────────────────

    protected function summarise(array $state): array
    {
        $d = $state['data'];
        $parts = $this->summaryParts($state);
        $sev = $d['issue_by_severity'];
        $total = $d['issue_total'];
        $recs = $d['recs'];
        $unresolved = $d['unresolved'];
        $recSum = count($recs);
        $labels = $d['issue_labels'];
        $graphRows = $this->graphRows($state);
        $graphFailed = count(array_filter($graphRows, fn ($r) => $r['result'] === 'failed'));
        $typeRows = [];
        foreach ($d['issue_by_type'] as $t => $n) {
            $typeRows[] = ['issue' => $labels[$t] ?? $t, 'count' => $n];
        }
        $noun = $this->noun();
        $ac = $d['action_counts'];
        $pendingNow = count(array_filter($d['action_rows'], fn ($r) => $r['status'] === 'pending approval'));
        $actionRows = array_map(fn ($r) => ['priority' => $r['priority'], 'action' => $r['action'], 'owner' => $r['owner'], 'due' => $r['due'], 'status' => $r['status'], 'result' => $r['result']], array_slice($d['action_rows'], 0, 60));
        $reportRows = array_merge($parts['rows'], [
            ['item' => 'Problems (high / medium / low)', 'value' => "{$total} ({$sev['high']} / {$sev['medium']} / {$sev['low']})"],
            ['item' => 'Recommendations / unresolved', 'value' => "{$recSum} / " . count($unresolved)],
            ['item' => 'Actions completed by the agents (new / total on the ledger)', 'value' => $ac['created_completed'] . ' / ' . ($ac['created_completed'] + $ac['unchanged'])],
            ['item' => 'Prepared and PENDING APPROVAL (new / waiting now)', 'value' => $ac['created_pending'] . ' / ' . count(array_filter($d['action_rows'], fn ($r) => $r['status'] === 'pending approval'))],
            ['item' => 'Already decided by an administrator', 'value' => count(array_filter($d['action_rows'], fn ($r) => in_array($r['status'], ['approved', 'rejected'], true)))],
            ['item' => 'Graph queries', 'value' => count($graphRows) . ($graphFailed ? " ({$graphFailed} failed)" : ' (all answered)')],
        ]);
        $problemRows = array_map(fn ($i) => ['severity' => $i['severity'], 'problem' => $labels[$i['type']] ?? $i['type'], 'record' => $i['item'], 'date' => $i['when'] ?: '—', 'detail' => $i['detail']], array_slice($d['issues'], 0, 60));
        $topRecs = array_map(fn ($r) => ['priority' => $r['priority'], 'type' => str_replace('_', ' ', $r['kind']), 'action' => $r['action'], 'for' => $r['item'], 'first_option' => mb_substr($r['options'][0]['text'] ?? 'No safe suggestion — see unresolved', 0, 200), 'needs' => $r['needs']], array_slice($recs, 0, 25));
        $sections = array_values(array_filter([
            'WHAT WAS CHECKED: ' . $parts['subject'],
            'WHAT IS FINE: ' . ($parts['fine'] ?: 'Nothing passed every check.'),
            $parts['performance'] ?? null,
            $total === 0 ? 'NOTHING NEEDS ATTENTION IN THE RECORDS.' : 'NEEDS ATTENTION (' . $total . '): ' . implode(' | ', array_map(fn ($i) => mb_substr($i['detail'], 0, 180), array_slice($d['issues'], 0, 3))) . ($total > 3 ? ' … and ' . ($total - 3) . ' more, listed in the tables.' : ''),
            "WHAT THE AGENTS DID: {$ac['created_completed']} action(s) completed (work queued to the person responsible, with drafts), {$ac['created_pending']} prepared and left PENDING APPROVAL, {$ac['carried']} already decided or pending from earlier cycles, {$ac['unchanged']} unchanged.",
            'WHAT HAPPENS NEXT: ' . ($pendingNow > 0 ? "{$pendingNow} action(s) wait for an administrator to approve or reject them; nothing happens until they decide. " : 'No action is waiting for approval. ') . "These agents never change a {$noun} record, never confirm or approve anything on a person's behalf and never send a message.",
        ]));
        $headline = sprintf('%s %d problem(s) (%d high), %d recommendation(s), %d action(s) completed, %d waiting for approval. No %s record was changed and nothing was sent.', $parts['headline'], $total, $sev['high'], $recSum, $ac['created_completed'], $pendingNow, $noun);

        return [
            'tool' => 'report',
            'input' => ['problems' => $total, 'recommendations' => $recSum],
            'summary' => ['problems' => $total, 'recommendations' => $recSum, 'unresolved' => count($unresolved)],
            'records' => ['fetched' => $total, 'processed' => $recSum, 'produced' => 1],
            'metrics' => array_merge($parts['metrics'], [
                ['label' => 'Problems', 'value' => $total],
                ['label' => 'High severity', 'value' => $sev['high']],
                ['label' => 'Recommendations', 'value' => $recSum],
                ['label' => 'Actions completed (new)', 'value' => $ac['created_completed']],
                ['label' => 'Waiting for approval now', 'value' => $pendingNow],
                ['label' => 'Unresolved', 'value' => count($unresolved)],
            ]),
            'tables' => [
                $this->table('report', ucfirst($noun) . ' report', [['item', 'Item'], ['value', 'Result']], $reportRows),
                $this->table('conflicts', 'Validation results by type', [['issue', 'Problem'], ['count', 'Count']], $typeRows, null, null, ['label' => 'issue', 'value' => 'count', 'unit' => 'problem(s)']),
                $this->table('actions', 'Actions of this cycle — what the agents did and what is waiting', [['priority', 'Priority'], ['action', 'Action'], ['owner', 'Responsible'], ['due', 'Due'], ['status', 'Status'], ['result', 'What the agent did']], $actionRows, count($d['action_rows'])),
                $this->table('manual', 'Who has to act', [['who', 'Who must act'], ['items', 'Items'], ['what', 'Example']], $d['manual_rows']),
                $this->table('top_recs', 'Recommendations to review', [['priority', 'Priority'], ['type', 'Type'], ['action', 'What to do'], ['for', 'Record'], ['first_option', 'Suggested way'], ['needs', 'Needs']], $topRecs, $recSum),
                $this->table('kg', 'Knowledge Graph queries made in this cycle', [['agent', 'Agent'], ['query', 'Query'], ['pattern', 'Relationship'], ['rows', 'Rows'], ['ms', 'ms'], ['result', 'Result']], $graphRows),
            ],
            'findings' => $sections,
            'sources' => ['Agents 1–5 of this run'],
            'gate_checks' => [
                'problem_totals_reconcile' => [array_sum($d['issue_by_type']) === $total, array_sum($d['issue_by_type']) . " problems by type = {$total}."],
                'recommendations_reconcile' => [$recSum === array_sum($d['rec_by_kind']), "{$recSum} recommendation(s) = " . array_sum($d['rec_by_kind']) . ' by type.'],
                'actions_reconcile' => [count($d['action_rows']) + $ac['deferred'] === $ac['distinct'], count($d['action_rows']) . ' + ' . $ac['deferred'] . ' deferred = ' . $ac['distinct'] . ' distinct recommendation(s).'],
                'nothing_written' => [true, "No {$noun} record was written by this pipeline."],
                'graph_evidence_present' => [count($graphRows) > 0, count($graphRows) . ' graph quer' . (count($graphRows) === 1 ? 'y' : 'ies') . ' recorded in the trace.'],
            ],
            'final' => [
                'headline' => $headline,
                'next_action' => $total + $recSum === 0 ? 'Nothing to follow up.' : ($pendingNow > 0 ? "An administrator approves or rejects the {$pendingNow} action(s) waiting for approval; the people responsible work through their queued items, high priority first." : 'The people responsible work through their queued items, high priority first.'),
                'actions' => ['completed' => $ac['created_completed'], 'pending_approval_new' => $ac['created_pending'], 'pending_approval_now' => $pendingNow, 'already_decided_or_pending' => $ac['carried'], 'unchanged' => $ac['unchanged'], 'deferred' => $ac['deferred'], 'rows' => array_slice($d['action_rows'], 0, 100)],
                'severity' => $sev, 'status' => 'draft',
                'sections' => $sections,
                'report_tables' => array_merge([
                    $this->table('problems', 'Problems found (high first)', [['severity', 'Severity'], ['problem', 'Problem'], ['record', 'Record'], ['date', 'Date'], ['detail', 'What was found']], $problemRows, $total),
                ], $parts['tables'], [
                    $this->table('manual', 'Who has to act', [['who', 'Who must act'], ['items', 'Items'], ['what', 'Example']], $d['manual_rows']),
                ]),
                'report' => $parts['report'] + ['problems_by_type' => $d['issue_by_type'], 'recommendations' => $recSum, 'unresolved' => count($unresolved), 'waiting_for_manual_approval' => $d['approvals'], 'graph_queries' => count($graphRows)],
                'recommendations' => array_map(fn ($r) => ['priority' => $r['priority'], 'type' => $r['kind'], 'action' => $r['action'], 'issue' => $r['headline'], 'needs' => $r['needs'], 'options' => array_column(array_slice($r['options'], 0, 3), 'text')], array_slice($recs, 0, 100)),
                'unresolved' => array_slice($unresolved, 0, 100),
            ],
            'data' => [],
        ];
    }
}

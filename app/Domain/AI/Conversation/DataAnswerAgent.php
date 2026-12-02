<?php

namespace App\Domain\AI\Conversation;

use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Domain\AI\Support\ModelClient;
use App\Mcp\ConfirmableMcpToolInterface;
use App\Mcp\ToolRegistry;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Answers a question the fixed routes could not, by reading the school's own data with the same tools the rest of the
 * assistant uses, and saying only what those reads returned.
 *
 * WHY IT EXISTS. The assistant answers well what it was taught to route ("which classes owe the most?") and refused
 * everything else with "no route for that intent". A person does not know which sentences are taught. This is the
 * fallback behind the fixed routes: a model picks read tools, looks at what they return, may read again, and writes the
 * answer.
 *
 * WHAT KEEPS IT HONEST
 *
 *   - Read-only. Only tools declared read-only and not needing a confirmation can be chosen; nothing here can write.
 *   - Same gate as every other caller. Calls go through ToolRegistry::execute(), which enforces the tool's role gate
 *     and the school scope from the request context. A tool the person may not use is refused and the model is told so.
 *   - Grounded. The model is told to use only returned values, and the figures in its answer are checked against the
 *     tool output. A large number that is not in the data (and is not a sum or a count of it) gets one correction round;
 *     if it is still unsupported the answer carries a plain note saying so, and a table row whose figures are not in the
 *     data is dropped.
 *   - Bounded. A few tool calls, a time budget, truncated tool output.
 *   - Never throws. null means "no answer", and the caller keeps the answer it had.
 */
class DataAnswerAgent
{
    /** The AI module this path is configured under (same provider setup as general answers). */
    private const MODULE = 'conversational_ai';

    private const MAX_CALLS = 4;
    private const MAX_TOOLS_SHOWN = 26;
    private const MAX_RESULT_CHARS = 7000;
    private const BUDGET_SECONDS = 45;

    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly ModelClient $client,
        private readonly ?AiModelClientFactory $clients = null,
        private readonly ?AdministratorCheck $admins = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return (bool) config('ai.data_agent.enabled', true) && $this->client->isConfigured();
    }

    /**
     * @param  array<int, array{role:string, content:string}>  $history  Earlier turns, oldest first.
     * @return array{headline:string, details:?string, table:?array<string,mixed>, tools:array<int,string>, verified:bool, general:bool}|null
     */
    public function answer(string $question, array $history, McpRequestContext $scope, ?string $moduleKey = null): ?array
    {
        if (trim($question) === '') {
            return null;
        }

        try {
            return $this->run($question, $history, $scope, $moduleKey);
        } catch (Throwable $e) {
            Log::warning('Data answer agent failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    // ------------------------------------------------------------------ the loop

    /** @return array<string,mixed>|null */
    private function run(string $question, array $history, McpRequestContext $scope, ?string $moduleKey): ?array
    {
        $client = $this->clients?->for(self::MODULE, $scope->selectedInstituteId, $moduleKey) ?? $this->client;

        if (! $client->isConfigured()) {
            return null;
        }

        $available = $this->shortlist($question, $scope);
        $started = microtime(true);
        $observations = []; // [{tool, arguments, result (string)}]
        $used = [];
        $corrected = false;

        for ($step = 0; $step <= self::MAX_CALLS + 1; $step++) {
            if (microtime(true) - $started > self::BUDGET_SECONDS) {
                break;
            }

            $mustFinish = count($observations) >= self::MAX_CALLS;
            $response = $client->json(
                [
                    ['role' => 'system', 'content' => $this->systemPrompt($available, $mustFinish)],
                    ['role' => 'user', 'content' => $this->userPrompt($question, $history, $observations)],
                ],
                null,
                maxTokens: 1800,
            );

            if (! is_array($response)) {
                return null;
            }

            $action = strtolower((string) ($response['action'] ?? (isset($response['headline']) ? 'final' : '')));

            if ($action === 'call' && ! $mustFinish) {
                $tool = (string) ($response['tool'] ?? '');
                $arguments = is_array($response['arguments'] ?? null) ? $response['arguments'] : [];

                if (! isset($available[$tool])) {
                    $observations[] = ['tool' => $tool, 'arguments' => $arguments, 'result' => 'ERROR: that tool is not in the list you were given. Use one from the list.'];

                    continue;
                }

                $observations[] = ['tool' => $tool, 'arguments' => $arguments, 'result' => $this->execute($tool, $arguments, $scope)];
                $used[$tool] = true;

                continue;
            }

            // Told to answer and calling again anyway: ask again (the step budget bounds this) rather than give up.
            if ($action === 'call') {
                continue;
            }

            if ($action !== 'final') {
                return null;
            }

            $final = $this->readFinal($response);

            if ($final === null) {
                return null;
            }

            $pool = $this->numberPool($observations);
            $loose = $this->ungroundedNumbers($final, $pool, $question);

            // A number the data does not contain: one correction round, then say so rather than hide it.
            if ($loose !== [] && ! $corrected && count($observations) > 0 && ! $final['general']) {
                $corrected = true;
                $observations[] = [
                    'tool' => '(check)',
                    'arguments' => [],
                    'result' => 'Your answer used figures that are not in the data you read: '.implode(', ', $loose)
                        .'. Rewrite the answer using only values that appear in the results, or a count/sum/percentage you show the arithmetic for in "details". If the data does not contain what was asked, say that.',
                ];

                continue;
            }

            $final['tools'] = array_keys($used);
            $final['verified'] = $loose === [] || $final['general'];
            $final['table'] = $this->groundedTable($final['table'], $pool);

            return $final;
        }

        return null;
    }

    // -------------------------------------------------------------------- tools

    /**
     * The read tools this person may use that look relevant to the question, with their schemas.
     *
     * Relevance is a plain word match between the question and each tool's name and description; with ~300 tools,
     * showing the model all of them would cost more than the answer is worth and make it choose worse. The match is
     * deliberately generous (a few synonyms), and the structure tools are always offered because a class named in words
     * ("standard 6") has to become an id before most tools can use it.
     *
     * @return array<string, array{description:string, schema:array<string,mixed>}>
     */
    private function shortlist(string $question, McpRequestContext $scope): array
    {
        $words = $this->keywords($question);
        $scored = [];

        foreach ($this->tools->tools() as $tool) {
            $definition = $tool->definition();
            $annotations = (array) ($definition['annotations'] ?? []);

            if (($annotations['read_only'] ?? false) !== true || $tool instanceof ConfirmableMcpToolInterface) {
                continue;
            }

            if (! $this->mayUse($annotations, $scope)) {
                continue;
            }

            $name = (string) $definition['name'];
            $score = 0;
            $nameWords = strtolower(str_replace(['.', '_'], ' ', $name));
            $descriptionWords = strtolower((string) $definition['description']);

            foreach ($words as $w) {
                if (str_contains($nameWords, $w)) {
                    $score += 3;
                }

                if (str_contains($descriptionWords, $w)) {
                    $score += 1;
                }
            }

            if (in_array($name, ['academics.structure', 'academics.subjects'], true)) {
                $score += 2;
            }

            if ($score > 0) {
                $scored[$name] = [$score, $definition];
            }
        }

        uasort($scored, static fn (array $a, array $b) => $b[0] <=> $a[0]);

        $out = [];

        foreach (array_slice($scored, 0, self::MAX_TOOLS_SHOWN, true) as $name => [, $definition]) {
            $out[$name] = [
                'description' => (string) $definition['description'],
                'schema' => (array) ($definition['input_schema'] ?? []),
            ];
        }

        return $out;
    }

    /** @param array<string,mixed> $annotations */
    private function mayUse(array $annotations, McpRequestContext $scope): bool
    {
        $roles = (array) ($annotations['allowed_roles'] ?? ['admin', 'staff']);

        if (in_array('staff', $roles, true)) {
            return true;
        }

        $admins = $this->admins ?? app(AdministratorCheck::class);

        return $admins->isAdministrator($scope);
    }

    /**
     * @param  array<string,mixed>  $arguments
     */
    private function execute(string $tool, array $arguments, McpRequestContext $scope): string
    {
        try {
            $out = $this->tools->execute($tool, $arguments, $scope);
            $result = $out['result'] ?? $out;

            return $this->truncate($result);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return 'ERROR: the arguments were not accepted: '.json_encode($e->errors(), JSON_UNESCAPED_UNICODE);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            return 'ERROR: this account is not allowed to use that tool ('.$e->getMessage().'). Say that this person cannot see that data.';
        } catch (Throwable $e) {
            return 'ERROR: the tool failed: '.mb_substr($e->getMessage(), 0, 200);
        }
    }

    /** A tool result as compact JSON, long lists cut with a note of how many there were. */
    private function truncate(mixed $result): string
    {
        $trim = function (mixed $v) use (&$trim) {
            if (! is_array($v)) {
                return $v;
            }

            if (array_is_list($v) && count($v) > 60) {
                $head = array_map($trim, array_slice($v, 0, 60));
                $head[] = '(… '.(count($v) - 60).' more rows not shown; total '.count($v).')';

                return $head;
            }

            return array_map($trim, $v);
        };

        $json = json_encode($trim($result), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '{}';

        return mb_strlen($json) > self::MAX_RESULT_CHARS ? mb_substr($json, 0, self::MAX_RESULT_CHARS).'… (cut)' : $json;
    }

    // ------------------------------------------------------------------ prompts

    /** @param array<string, array{description:string, schema:array<string,mixed>}> $available */
    private function systemPrompt(array $available, bool $mustFinish): string
    {
        $lines = [];

        foreach ($available as $name => $tool) {
            $props = [];

            foreach ((array) (is_object($tool['schema']['properties'] ?? null) ? get_object_vars($tool['schema']['properties']) : ($tool['schema']['properties'] ?? [])) as $arg => $spec) {
                $spec = (array) $spec;
                $props[] = $arg.':'.($spec['type'] ?? 'any').(isset($spec['description']) ? ' ('.mb_substr((string) $spec['description'], 0, 70).')' : '');
            }

            $lines[] = '- '.$name.' — '.mb_substr((string) $tool['description'], 0, 260).($props ? ' | args: '.implode('; ', array_slice($props, 0, 8)) : ' | args: none');
        }

        $tools = $lines === [] ? '(no data tool looks relevant to this question)' : implode("\n", $lines);
        $today = now();
        $date = $today->toDateString().' ('.$today->format('l').')';
        // Spelled out because a model's own idea of "this week" drifts by a week: a week here runs Monday to Sunday.
        $ranges = sprintf(
            'this week = %s to %s; last week = %s to %s; this month = %s to %s; last month = %s to %s; yesterday = %s',
            $today->copy()->startOfWeek()->toDateString(), $today->copy()->endOfWeek()->toDateString(),
            $today->copy()->subWeek()->startOfWeek()->toDateString(), $today->copy()->subWeek()->endOfWeek()->toDateString(),
            $today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString(),
            $today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            $today->copy()->subDay()->toDateString(),
        );
        $finish = $mustFinish ? "\nYou have used all your tool calls: you MUST answer now with action \"final\"." : '';

        return <<<PROMPT
You are the assistant inside a school ERP. A staff member asks a question. You may read the school's own data with the tools below, then you answer.

Reply with ONE JSON object and nothing else. Two shapes:

  {"action":"call","tool":"<name from the list>","arguments":{...},"why":"<one short sentence>"}
  {"action":"final","headline":"<the direct answer in one or two sentences>","details":"<optional: extra lines, how a figure was computed>","table":{"title":"<short>","rows":[{"label":"<name>","values":{"<measure>":"<value>"}}]},"general":false}

Rules:
- Use ONLY values the tools returned. Never invent or estimate a figure, name or date. Every number in your answer must appear in a tool result, or be a count / sum / percentage you computed from them (then show the arithmetic in "details").
- If the data needed is not available through these tools, or a tool returned an error or no rows, say exactly that in "headline" and what would be needed. Do not guess. Do not answer a school question from general knowledge.
- A class named in words ("standard 6", "class 6", "Std 6") must be turned into an id: call academics.structure first (class names are like "6" or "Class 6"), then use the id.
- Never answer with a different measure than the one asked. Fee accounts are not students, enrolled students are not students present today, a list of 10 rows is not a total. If no tool returns the measure asked for, say so in "headline"; do not substitute a nearby figure.
- If a result gives a remainder so that the rows add up to a total (for example students in an unlisted class), include it as its own row in "table" so the table adds up to the figure you state.
- Prefer one call that returns the whole picture over many small calls. At most 4 calls.
- "table" is optional: use it for a list of 3+ items with a number each (so the app can draw a chart). Put each number in "values" exactly as the tool returned it. Omit "table" for a single fact.
- If the question is not about this school at all (general knowledge, small talk, arithmetic), answer directly with action "final" and "general": true, without calling tools.
- Today is {$date}. Date ranges: {$ranges}. Be brief and plain; the reader is busy.{$finish}

Tools you may call:
{$tools}
PROMPT;
    }

    /**
     * @param  array<int, array{role:string, content:string}>  $history
     * @param  array<int, array{tool:string, arguments:array<string,mixed>, result:string}>  $observations
     */
    private function userPrompt(string $question, array $history, array $observations): string
    {
        $earlier = '';

        foreach (array_slice($history, -6) as $turn) {
            $earlier .= strtoupper($turn['role'] === 'user' ? 'Q' : 'A').': '.mb_substr((string) $turn['content'], 0, 500)."\n";
        }

        $prompt = ($earlier !== '' ? "Earlier in this conversation:\n{$earlier}\n" : '')."Question: {$question}\n";

        if ($observations !== []) {
            $prompt .= "\nWhat you have read so far:\n";

            foreach ($observations as $i => $o) {
                $prompt .= sprintf("%d. %s %s\n   => %s\n", $i + 1, $o['tool'], $o['arguments'] === [] ? '' : json_encode($o['arguments'], JSON_UNESCAPED_UNICODE), $o['result']);
            }

            $prompt .= "\nNow either call another tool or give the final answer.";
        }

        return $prompt;
    }

    // ----------------------------------------------------------------- grounding

    /**
     * @param  array<string,mixed>  $response
     * @return array{headline:string, details:?string, table:?array<string,mixed>, tools:array<int,string>, verified:bool, general:bool}|null
     */
    private function readFinal(array $response): ?array
    {
        $headline = trim((string) ($response['headline'] ?? $response['answer'] ?? ''));

        if ($headline === '') {
            return null;
        }

        $details = isset($response['details']) ? trim((string) (is_array($response['details']) ? implode("\n", array_map('strval', $response['details'])) : $response['details'])) : null;
        $table = is_array($response['table'] ?? null) && is_array($response['table']['rows'] ?? null) ? $response['table'] : null;

        return [
            'headline' => $headline,
            'details' => $details === '' ? null : $details,
            'table' => $table,
            'tools' => [],
            'verified' => true,
            'general' => (bool) ($response['general'] ?? false),
        ];
    }

    /**
     * Every figure a source could legitimately support: the numbers in the tool output, how many rows each list has, and
     * the total of each numeric field over a list (so "₹1,20,000 across the classes" is not flagged for being a sum).
     *
     * @param  array<int, array{tool:string, arguments:array<string,mixed>, result:string}>  $observations
     * @return array<string, true>  keyed by the number as a normalised string
     */
    private function numberPool(array $observations): array
    {
        $pool = [];
        $add = function (float|int $n) use (&$pool): void {
            $pool[$this->norm($n)] = true;
        };

        foreach ($observations as $o) {
            // The correction note names the figures that failed the check; counting them as data would excuse them.
            if ($o['tool'] === '(check)') {
                continue;
            }

            $data = json_decode($o['result'], true);

            if (! is_array($data)) {
                preg_match_all('/\d[\d,]*(?:\.\d+)?/', $o['result'], $m);

                foreach ($m[0] as $s) {
                    $add((float) str_replace(',', '', $s));
                }

                continue;
            }

            $walk = function (mixed $v) use (&$walk, $add): void {
                if (is_array($v)) {
                    if (array_is_list($v)) {
                        $add(count($v));
                        $sums = [];

                        foreach ($v as $row) {
                            if (is_array($row)) {
                                foreach ($row as $k => $x) {
                                    if (is_numeric($x)) {
                                        $sums[$k] = ($sums[$k] ?? 0) + (float) $x;
                                    }
                                }
                            }
                        }

                        foreach ($sums as $s) {
                            $add($s);
                        }
                    }

                    foreach ($v as $x) {
                        $walk($x);
                    }

                    return;
                }

                if (is_numeric($v)) {
                    $add((float) $v);
                } elseif (is_string($v)) {
                    preg_match_all('/\d[\d,]*(?:\.\d+)?/', $v, $m);

                    foreach ($m[0] as $s) {
                        $add((float) str_replace(',', '', $s));
                    }
                }
            };

            $walk($data);
        }

        return $pool;
    }

    private function norm(float|int $n): string
    {
        return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
    }

    /**
     * Large figures in the answer that the data does not support. Small numbers (counts, percentages, ordinals) and years
     * are not checked: the model counts rows itself, and a wrong "3" is both likelier to be innocent and cheaper than
     * rejecting every answer that says "the 5 classes".
     *
     * @param  array<string,mixed>  $final
     * @param  array<string,true>  $pool
     * @return array<int,string>
     */
    private function ungroundedNumbers(array $final, array $pool, string $question): array
    {
        $text = $final['headline'].' '.($final['details'] ?? '');

        foreach ((array) ($final['table']['rows'] ?? []) as $row) {
            foreach ((array) ($row['values'] ?? []) as $v) {
                $text .= ' '.(is_scalar($v) ? $v : '');
            }
        }

        preg_match_all('/\d[\d,]*(?:\.\d+)?/', $text, $m);
        $asked = [];
        preg_match_all('/\d[\d,]*(?:\.\d+)?/', $question, $q);

        foreach ($q[0] as $s) {
            $asked[$this->norm((float) str_replace(',', '', $s))] = true;
        }

        $loose = [];

        foreach ($m[0] as $s) {
            $n = (float) str_replace(',', '', $s);

            if ($n < 100 || ($n >= 1900 && $n <= 2100)) {
                continue;
            }

            $key = $this->norm($n);

            if (! isset($pool[$key]) && ! isset($asked[$key])) {
                $loose[$s] = true;
            }
        }

        return array_keys($loose);
    }

    /**
     * Keeps the rows whose figures are in the data. A table is for drawing a chart, and a chart of made-up numbers is
     * worse than none: a table where several rows fail the check is dropped whole.
     *
     * @param  array<string,mixed>|null  $table
     * @param  array<string,true>  $pool
     * @return array<string,mixed>|null
     */
    private function groundedTable(?array $table, array $pool): ?array
    {
        if ($table === null) {
            return null;
        }

        $rows = array_values(array_filter((array) $table['rows'], 'is_array'));
        $kept = [];

        foreach ($rows as $row) {
            $ok = true;

            foreach ((array) ($row['values'] ?? []) as $v) {
                if (is_scalar($v) && preg_match('/\d/', (string) $v)) {
                    $n = (float) str_replace([',', '₹', '%', ' '], '', (string) $v);

                    if ($n >= 100 && ! isset($pool[$this->norm($n)])) {
                        $ok = false;
                    }
                }
            }

            if ($ok && trim((string) ($row['label'] ?? '')) !== '') {
                $kept[] = $row;
            }
        }

        if (count($rows) === 0 || count($kept) < max(3, (int) ceil(count($rows) * 0.7))) {
            return null;
        }

        return ['title' => (string) ($table['title'] ?? ''), 'rows' => $kept];
    }

    /** @return array<int,string> */
    private function keywords(string $question): array
    {
        $stop = ['the', 'and', 'for', 'are', 'was', 'were', 'how', 'many', 'much', 'what', 'which', 'who', 'whom', 'show', 'tell', 'give', 'list', 'with', 'from', 'that', 'this', 'have', 'has', 'any', 'all', 'about', 'there', 'their', 'them', 'than', 'then', 'into', 'out', 'can', 'you', 'please', 'standard', 'class', 'grade', 'std', 'above', 'data', 'total', 'each', 'per', 'wise'];
        $synonyms = [
            'subject' => ['subject', 'course'], 'fee' => ['fee', 'arrears', 'outstanding', 'receipt'], 'pending' => ['pending', 'outstanding', 'arrears', 'due'],
            'student' => ['student'], 'teacher' => ['teacher', 'staff'], 'staff' => ['staff', 'teacher'], 'absent' => ['attendance', 'absent'], 'present' => ['attendance', 'present'],
            'leave' => ['leave'], 'exam' => ['exam', 'result', 'marks'], 'result' => ['result', 'marks', 'exam'], 'homework' => ['homework', 'assignment'], 'timetable' => ['timetable', 'period'],
            'admission' => ['admission', 'enquiry'], 'enquiry' => ['enquiry', 'admission'], 'visitor' => ['visitor', 'front'], 'bus' => ['transport', 'route', 'van'], 'library' => ['library', 'book'],
            'hostel' => ['hostel', 'room'], 'birthday' => ['birth', 'birthday'], 'circular' => ['circular'], 'complaint' => ['complaint'], 'fees' => ['fee', 'arrears', 'outstanding'],
        ];
        $out = [];

        foreach (preg_split('/[^a-z0-9]+/i', strtolower($question)) ?: [] as $w) {
            if (strlen($w) < 3 || in_array($w, $stop, true)) {
                continue;
            }

            $stem = preg_replace('/(ies)$/', 'y', $w);
            $stem = preg_replace('/(?<!s)s$/', '', (string) $stem);
            $out[] = $stem;

            foreach ($synonyms[$stem] ?? [] as $s) {
                $out[] = $s;
            }
        }

        return array_values(array_unique($out));
    }
}

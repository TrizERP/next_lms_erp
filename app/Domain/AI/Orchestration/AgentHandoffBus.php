<?php

namespace App\Domain\AI\Orchestration;

use Illuminate\Support\Str;

/**
 * Multi-Agent Communication & Handoff Bus.
 *
 * Builds structured, traceable handoff envelopes between upstream and downstream
 * agents in a DAG orchestration run, and resolves `input_mapping` dot-paths into
 * the downstream agent's concrete input array.
 */
final class AgentHandoffBus
{
    /**
     * Resolve downstream task inputs and emit structured handoff records for every
     * satisfied dependency edge.
     *
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $state
     * @return array{resolved_input: array<string, mixed>, handoffs: array<int, array<string, mixed>>}
     */
    public function prepareInput(array $task, array $state): array
    {
        $resolvedInput = is_array($task['input'] ?? null) ? $task['input'] : [];
        $handoffs = [];
        $upstreamContext = [];

        foreach ((array) ($task['depends_on'] ?? []) as $depTaskId) {
            $upstream = $state['tasks'][$depTaskId] ?? null;
            if (! is_array($upstream)) {
                continue;
            }

            $envelope = [
                'handoff_id' => 'ho_' . Str::lower(Str::random(10)),
                'from_task_id' => $depTaskId,
                'from_agent' => $upstream['agent_key'] ?? '',
                'to_task_id' => $task['task_id'],
                'to_agent' => $task['agent_key'],
                'upstream_status' => $upstream['status'] ?? 'unknown',
                'summary' => $upstream['summary'] ?? '',
                'payload_keys' => array_keys((array) ($upstream['result'] ?? [])),
                'at' => now()->toIso8601String(),
            ];

            $handoffs[] = $envelope;
            $upstreamContext[$depTaskId] = [
                'agent_key' => $upstream['agent_key'] ?? '',
                'status' => $upstream['status'] ?? '',
                'summary' => $upstream['summary'] ?? '',
                'result' => $upstream['result'] ?? [],
            ];
        }

        if ($upstreamContext !== []) {
            $resolvedInput['_handoff_context'] = $upstreamContext;
        }

        foreach ((array) ($task['input_mapping'] ?? []) as $targetKey => $dotPath) {
            if (! is_string($targetKey) || ! is_string($dotPath) || $targetKey === '' || $dotPath === '') {
                continue;
            }

            $val = $this->resolveDotPath($dotPath, $state);
            if ($val !== null) {
                $resolvedInput[$targetKey] = $val;
            }
        }

        return [
            'resolved_input' => $resolvedInput,
            'handoffs' => $handoffs,
        ];
    }

    private function resolveDotPath(string $path, array $state): mixed
    {
        $cursor = $state;
        foreach (explode('.', $path) as $segment) {
            if (is_array($cursor) && array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];
            } else {
                return null;
            }
        }

        return $cursor;
    }
}

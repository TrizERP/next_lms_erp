<?php

namespace App\Console\Commands;

use App\Services\Queue\AiQueueStatusReport;
use Illuminate\Console\Command;
use Throwable;

/**
 * An operational overview of the AI generation system: the ai-docs / ai-decks (and legacy course-presentation) queues, the generation
 * runs, what the reserved jobs say about their workers, the AI providers' circuit and concurrency state, and the infrastructure those
 * depend on (cache, governor, tracking table, scheduler, timeouts).
 *
 *   php artisan ai:queue-status               readable, with OK / WARNING / ERROR / UNKNOWN markers
 *   php artisan ai:queue-status --json        the same report as JSON (stable keys; nothing else on stdout)
 *   php artisan ai:queue-status --failures=10 how many recent failed runs to list (default 5)
 *
 * READ-ONLY: it only reads. It dispatches nothing, releases/retries/deletes/moves no job, calls no provider, takes no lock and changes
 * no circuit or slot (see App\Services\Queue\AiQueueStatusReport). Exit code: 0 normally; 1 only when the overall status is ERROR.
 */
class AiQueueStatusCommand extends Command
{
    protected $signature = 'ai:queue-status {--json : print the report as JSON} {--failures=5 : how many recent failed or abandoned runs to list}';

    protected $description = 'Read-only status of the AI generation queues, runs, workers and provider health';

    public function handle(AiQueueStatusReport $report): int
    {
        try {
            $data = $report->build((int) $this->option('failures'));
        } catch (Throwable $e) {
            // The report guards every section itself; this is the last resort, and it still answers.
            $data = ['generated_at' => date('c'), 'overall' => AiQueueStatusReport::UNKNOWN, 'read_only' => true, 'error' => 'The report could not be built.'];
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));

            return $data['overall'] === AiQueueStatusReport::ERROR ? self::FAILURE : self::SUCCESS;
        }

        $this->render($data);

        return $data['overall'] === AiQueueStatusReport::ERROR ? self::FAILURE : self::SUCCESS;
    }

    /** @param array<string,mixed> $d */
    private function render(array $d): void
    {
        $this->line('AI generation status   ' . $d['generated_at'] . '   (read-only)');
        $this->line('Overall: ' . $this->mark($d['overall']));

        if (isset($d['error'])) {
            $this->error($d['error']);

            return;
        }

        $this->section('Queues', $d['queues']);

        foreach ($d['queues']['items'] as $q) {
            $this->newLine();
            $this->line(sprintf('  %s %s%s   connection %s, queue "%s"', $this->mark($q['status']), $q['pool'], $q['legacy'] ? ' (legacy)' : '', $q['connection'], $q['queue']));
            $this->line(sprintf('      pending %d   waiting for retry %d   reserved/running %d   failed %s', $q['pending'], $q['delayed_for_retry'], $q['reserved'], $q['failed'] ?? 'n/a'));
            $this->line(sprintf('      oldest pending %s   oldest reserved %s', $this->age($q['oldest_pending_age_seconds']), $this->age($q['oldest_reserved_age_seconds'])));
            $w = $q['workers'];
            $this->line(sprintf('      workers (from heartbeats): active %d, slow-but-alive %d, lost %d, owner unknown %d, no heartbeat %d', $w['active'], $w['stale_owner_alive'], $w['stale_owner_gone'], $w['stale_owner_unknown'], $w['no_heartbeat']));
            foreach ($q['notes'] as $n) {
                $this->line('      - ' . $n);
            }
        }

        $this->newLine();
        $this->section('Generation runs', $d['runs']);
        $r = $d['runs'];

        if (! $r['available']) {
            $this->line('  Tracking is unavailable: ' . ($r['error'] ?? 'unknown reason'));
        } else {
            $this->table(
                ['type', 'queued', 'running', 'retrying', 'completed', 'failed', 'abandoned'],
                array_map(fn (string $t) => array_merge([$t], array_values($r['by_type_status'][$t])), array_keys($r['by_type_status']))
            );
            $this->line(sprintf('  waiting for retry %d (overdue %d)   updated in the last 24h %d   running with stale heartbeat %s, without any %s',
                $r['waiting_for_retry'], $r['retry_overdue'], $r['updated_last_24h'], $r['running_stale_heartbeat'] ?? 'n/a', $r['running_without_heartbeat'] ?? 'n/a'));

            foreach ($r['recent_failures'] as $f) {
                $this->line(sprintf('  - %s %s ch %s %s [%s/%s] %s: %s', $f['at'], $f['generation_type'], $f['chapter_id'] ?? '-', $f['entity_kind'] ?? '', $f['status'], $f['error_kind'] ?? '-', $f['run_id'], $f['error'] ?? ''));
            }
        }

        $this->newLine();
        $this->section('AI providers (governor state; no provider is called)', $d['providers']);
        $p = $d['providers'];

        if (! $p['available']) {
            $this->line('  ' . ($p['error'] ?? 'unavailable'));
        } else {
            $this->line('  governor: ' . $p['governor']);
            $this->table(
                ['provider', 'circuit', 'state', 'in flight', 'limit', 'cooldown', 'failures', 'last failure', 'last success'],
                array_map(fn (array $i) => [
                    $i['provider'], $i['circuit'] ?? '-', $i['state'], $i['in_flight'] ?? 'n/a', $i['concurrency_limit'],
                    $i['cooldown_remaining_seconds'] > 0 ? $i['cooldown_remaining_seconds'] . 's' : '-', $i['recent_failures'],
                    $i['last_failure_at'] ? sprintf('%s [%s%s] %s', $i['last_failure_at'], $i['last_failure_kind'], $i['last_failure_http'] ? ' ' . $i['last_failure_http'] : '', $i['last_failure_reason']) : '-',
                    $i['last_success_at'] ?? '-',
                ], $p['items'])
            );
        }

        $this->newLine();
        $this->section('Infrastructure', $d['infrastructure']);

        foreach ($d['infrastructure']['checks'] as $c) {
            $this->line(sprintf('  %s %-30s %s', $this->mark($c['status']), $c['key'], $c['value']));
            $this->line('      ' . $c['detail']);
        }
    }

    /** @param array<string,mixed> $s */
    private function section(string $title, array $s): void
    {
        $this->line($this->mark($s['status']) . ' ' . $title);

        // A section that could not be read says why, right under its title (the runs section words its own).
        if (! ($s['available'] ?? true) && ! empty($s['error']) && $title !== 'Generation runs') {
            $this->line('  ' . $s['error']);
        }
    }

    private function mark(string $status): string
    {
        return '[' . $status . ']';
    }

    private function age(?int $seconds): string
    {
        if ($seconds === null) {
            return '-';
        }

        return match (true) {
            $seconds < 120 => $seconds . 's',
            $seconds < 7200 => intdiv($seconds, 60) . 'm',
            default => round($seconds / 3600, 1) . 'h',
        };
    }
}

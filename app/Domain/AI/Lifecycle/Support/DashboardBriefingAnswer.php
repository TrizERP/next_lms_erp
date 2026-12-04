<?php

namespace App\Domain\AI\Lifecycle\Support;

use App\Domain\AI\Conversation\AnswerComposer;
use App\Domain\AI\Lifecycle\StageContext;
use App\Domain\AI\Lifecycle\StageOutcome;
use App\Services\Mcp\RoleBriefings;

/**
 * Says what `dashboard.briefing` found, in the leader's own terms.
 *
 * No model writes any of it. The headline, the ranked items and the "do" lines are rules over the dashboard's figures
 * (see `DashboardBriefingService`), so the same morning gives the same answer on every run, and an item is only ever there
 * because a figure on the page puts it there.
 */
class DashboardBriefingAnswer
{
    public function __construct(private readonly AnswerComposer $compose)
    {
    }

    public function compose(StageContext $context): StageOutcome
    {
        $results = $context->get('mcp_step_results', []);
        $result = is_array($results) ? ($results['read_briefing'] ?? null) : null;

        if (! is_array($result) || ($result['status'] ?? '') !== 'ok') {
            $context->setHeadline(is_array($result) && ! empty($result['message'])
                ? (string) $result['message']
                : 'I could not read the dashboard figures just now, so I will not guess at them. Please try again.');

            return StageOutcome::blocked('The dashboard briefing could not be read.', ['status' => (string) ($result['status'] ?? 'unreadable')]);
        }

        $topic = (string) $result['topic'];

        if (isset($result['spec']) && is_array($result['spec'])) {
            $this->spec($context, $result['spec']);
        } else {
            match ($topic) {
                'attention' => $this->attention($context, $result),
                'changes' => $this->changes($context, $result),
                'decisions' => $this->decisions($context, $result),
                'health' => $this->health($context, $result),
                'fees' => $this->fees($context, $result),
                default => $this->priorities($context, $result),
            };
        }

        // The person's other suggested questions, so the conversation can carry on from their own dashboard.
        $context->suggestFollowUp(...array_slice(array_values(array_filter(array_map(
            static fn (string $t) => $t === $topic ? null : (RoleBriefings::QUESTIONS[$t] ?? null),
            (array) ($result['topics'] ?? [])
        ))), 0, 3));

        return StageOutcome::ran(
            sprintf('Ranked the dashboard\'s own figures for "%s".', $topic),
            ['topic' => $topic, 'role' => $result['role'] ?? null, 'date' => $result['date'] ?? null, 'answer_source' => 'dashboard widgets (rules, no model)']
        );
    }

    /**
     * A role's answer built by `RoleBriefings`: a headline and sections, drawn with the same pieces as the rest.
     *
     * @param array<string, mixed> $spec
     */
    public function spec(StageContext $context, array $spec): void
    {
        $context->setHeadline((string) ($spec['headline'] ?? ''));

        foreach ((array) ($spec['sections'] ?? []) as $section) {
            if (! is_array($section)) {
                continue;
            }

            $context->addSection(match ($section['kind'] ?? '') {
                'records' => $this->compose->records((string) $section['title'], array_map(static fn (array $i) => array_filter([
                    'title' => (string) $i['title'],
                    'badge' => $i['badge'] ?? null,
                    'badge_tone' => $i['tone'] ?? null,
                    'lines' => $i['lines'] ?? [],
                    'meta' => $i['meta'] ?? null,
                ], static fn ($v) => $v !== null && $v !== []), (array) $section['items'])),
                'key_values' => $this->compose->keyValues((string) $section['title'], (array) $section['pairs']),
                default => $this->compose->text((string) $section['title'], (string) ($section['body'] ?? '')),
            });
        }
    }

    /** @param array<string, mixed> $result */
    private function priorities(StageContext $context, array $result): void
    {
        $items = (array) ($result['priorities'] ?? []);

        if ($items === []) {
            $context->setHeadline('Nothing on the dashboard needs you urgently today.');
            $context->addSection($this->compose->text('What I checked', 'Open signals, substitute cover, attendance, approvals waiting, parent messages, students absent for long, admission follow-ups, overdue tasks and complaints. None of them has anything outstanding right now.'));

            return;
        }

        $context->setHeadline(count($items) === 1
            ? 'One thing needs you today.'
            : sprintf('These %d things need you most today.', count($items)));

        $context->addSection($this->compose->records('In order of importance', array_map(fn (array $item, int $i) => [
            'title' => ($i + 1).'. '.$item['title'],
            'badge' => $item['score'] >= 85 ? 'Urgent' : ($item['score'] >= 60 ? 'Important' : 'Keep an eye on'),
            'badge_tone' => $item['score'] >= 85 ? 'danger' : ($item['score'] >= 60 ? 'warning' : 'neutral'),
            'lines' => array_values(array_filter([$item['detail'], 'What to do: '.$item['do']])),
            'meta' => ['Where' => $item['where']],
        ], $items, array_keys($items))));

        $context->addSection($this->compose->text('How this was worked out', 'From the same figures your dashboard shows, as of '.$this->asOf($result).'. Ask "Which classes or departments need my attention, and why?" for the classes behind them.'));
    }

    /** @param array<string, mixed> $result */
    private function attention(StageContext $context, array $result): void
    {
        $attention = (array) ($result['attention'] ?? []);
        $classes = (array) ($attention['classes'] ?? []);
        $departments = (array) ($attention['departments'] ?? []);

        if ($classes === [] && $departments === []) {
            $context->setHeadline('No class or department stands out as needing attention right now.');
            $context->addSection($this->compose->text('What I checked', 'Class attendance on the latest marked day, homework completion over the last 30 days, and the work waiting in each office. All are within the usual range.'));

            return;
        }

        $context->setHeadline(sprintf(
            '%s and %s need a look.',
            $this->plural(count($classes), 'class', 'classes'),
            $this->plural(count($departments), 'department')
        ));

        $context->addSection($this->compose->records('Classes', array_map(static fn (array $c) => [
            'title' => (string) $c['name'],
            'badge' => count($c['issues']) > 1 ? 'Several concerns' : 'Needs a look',
            'badge_tone' => count($c['issues']) > 1 ? 'danger' : 'warning',
            'lines' => $c['issues'],
        ], $classes)));

        $context->addSection($this->compose->records('Departments', array_map(static fn (array $d) => [
            'title' => (string) $d['name'],
            'badge' => 'Waiting',
            'badge_tone' => 'warning',
            'lines' => array_values(array_filter([$d['issue'], 'What to do: '.$d['do']])),
        ], $departments)));

        $context->addSection($this->compose->text('How this was worked out', 'Classes are flagged when attendance on the latest marked day is under 90%, or when under 60% of the last 30 days\' homework was completed. Departments are flagged by the work waiting in them. As of '.$this->asOf($result).'.'));
    }

    /** @param array<string, mixed> $result */
    private function changes(StageContext $context, array $result): void
    {
        $rows = (array) ($result['changes'] ?? []);

        if ($rows === []) {
            $context->setHeadline('I cannot compare today with yesterday yet.');
            $context->addSection($this->compose->text('Why', 'The dashboard has no attendance, fees or enquiry figures for both days to compare.'));

            return;
        }

        $context->setHeadline('Here is how today compares with yesterday.');

        $pairs = [];
        foreach ($rows as $row) {
            $arrow = ['up' => ' (up)', 'down' => ' (down)', 'same' => ' (no change)'][$row['direction']] ?? '';
            $pairs[(string) $row['label']] = $row['direction'] === 'new'
                ? (string) $row['today']
                : $row['today'].$arrow.', yesterday '.$row['yesterday'];
        }

        $context->addSection($this->compose->keyValues('Today against yesterday', $pairs));
        $context->addSection($this->compose->text('How this was worked out', 'From the same figures your dashboard shows, as of '.$this->asOf($result).'. Fees and enquiries are counted by date of receipt or entry.'));
    }

    /** @param array<string, mixed> $result */
    private function decisions(StageContext $context, array $result): void
    {
        $d = (array) ($result['decisions'] ?? []);

        if (! ($d['known'] ?? false)) {
            $context->setHeadline('I could not read the decisions waiting for you just now, so I will not guess at them.');

            return;
        }

        if ((int) $d['total'] === 0) {
            $context->setHeadline('No decision is waiting for you.');
            $context->addSection($this->compose->text('What I checked', 'The recommendations the system has made for the school that are still waiting for a decision. There are none.'));

            return;
        }

        $context->setHeadline(sprintf(
            '%s %s waiting for your decision%s.',
            $this->plural((int) $d['total'], 'recommendation'),
            (int) $d['total'] === 1 ? 'is' : 'are',
            (int) $d['urgent'] > 0 ? ', '.(int) $d['urgent'].' of them urgent' : ''
        ));

        $context->addSection($this->compose->records('Waiting for you, most urgent first', array_map(static fn (array $i) => [
            'title' => (string) $i['title'],
            'badge' => $i['urgent'] ? 'Urgent' : 'Waiting',
            'badge_tone' => $i['urgent'] ? 'danger' : 'warning',
            'lines' => array_values(array_filter([
                $i['why'] !== null ? 'Why: '.$i['why'] : null,
                $i['impact'] !== null ? 'Impact: '.$i['impact'] : null,
            ])),
            'meta' => array_filter(['Confidence' => $i['confidence'] !== null ? $i['confidence'].'%' : null]),
        ], (array) $d['items'])));

        if ((int) $d['total'] > count((array) $d['items'])) {
            $context->addSection($this->compose->text('Not all shown', sprintf('Showing the %d most urgent of %d.', count((array) $d['items']), (int) $d['total'])));
        }

        $context->addSection($this->compose->text('Where to decide', 'Approve or decline each one from the decisions card on your dashboard. Nothing is approved from this chat.'));
    }

    /** @param array<string, mixed> $result */
    private function health(StageContext $context, array $result): void
    {
        $h = (array) ($result['health'] ?? []);
        $measures = (array) ($h['measures'] ?? []);
        $counts = (array) ($h['counts'] ?? []);

        if ($measures === []) {
            $context->setHeadline('I could not read the school\'s measures just now, so I will not guess at them.');

            return;
        }

        $judged = (int) ($counts['good'] ?? 0) + (int) ($counts['watch'] ?? 0) + (int) ($counts['act'] ?? 0);

        if ($judged === 0) {
            $context->setHeadline('No targets are set yet, so I cannot say whether the school is on track.');
        } elseif ((int) ($counts['act'] ?? 0) === 0 && (int) ($counts['watch'] ?? 0) === 0) {
            $context->setHeadline(sprintf('All %d measures with a target are on target.', $judged));
        } else {
            $parts = array_filter([
                (int) $counts['act'] > 0 ? (int) $counts['act'].' below target' : null,
                (int) $counts['watch'] > 0 ? (int) $counts['watch'].' close to missing' : null,
                (int) $counts['good'] > 0 ? (int) $counts['good'].' on target' : null,
            ]);
            $context->setHeadline(sprintf('Of %d measures with a target: %s.', $judged, implode(', ', $parts)));
        }

        $tone = ['good' => ['On target', 'success'], 'watch' => ['Watch', 'warning'], 'act' => ['Below target', 'danger'], 'no_target' => ['No target set', 'neutral'], 'no_data' => ['No data', 'neutral']];
        $context->addSection($this->compose->records('How the school is doing', array_map(static fn (array $m) => [
            'title' => (string) $m['label'],
            'badge' => $tone[$m['status']][0] ?? 'No data',
            'badge_tone' => $tone[$m['status']][1] ?? 'neutral',
            'lines' => array_values(array_filter([
                $m['value'] !== null ? ($m['target'] !== null ? $m['value'].' against a target of '.$m['target'] : $m['value']) : null,
                $m['detail'] !== '' ? $m['detail'] : null,
            ])),
        ], $measures)));

        $intervene = (array) ($h['intervene'] ?? []);
        $context->addSection($intervene === []
            ? $this->compose->text('Where to intervene', 'Nothing stands out: no measure is off target, management instructions are on time, and there is no open critical signal.')
            : $this->compose->records('Where to intervene', array_map(static fn (array $i) => [
                'title' => (string) $i['title'],
                'badge' => 'Look at',
                'badge_tone' => 'warning',
                'lines' => array_values(array_filter([(string) $i['detail']])),
            ], $intervene)));

        $context->addSection($this->compose->text('How this was worked out', 'Each measure is judged only against a target your school has set; a measure with no target is shown but not judged. As of '.$this->asOf($result).'.'));
    }

    /** @param array<string, mixed> $result */
    private function fees(StageContext $context, array $result): void
    {
        $f = (array) ($result['fees'] ?? []);
        $rate = $f['rate'] ?? null;

        if ($rate === null && ($f['month'] ?? null) === null) {
            $context->setHeadline('I could not read the fee figures just now, so I will not guess at them.');

            return;
        }

        $money = static fn (float $v) => '₹'.number_format($v);

        if (is_array($rate) && $rate['value'] !== null) {
            $context->setHeadline(sprintf(
                'Fee collection stands at %s%% of the demand%s.',
                rtrim(rtrim(number_format((float) $rate['value'], 1), '0'), '.'),
                $rate['target'] !== null ? ', against a target of '.rtrim(rtrim(number_format((float) $rate['target'], 1), '0'), '.').'%' : ''
            ));
        } else {
            $context->setHeadline('The school has no fee demand on record, so there is no collection rate to explain.');
        }

        $pairs = [];
        if (is_array($rate) && $rate['detail'] !== '') {
            $pairs['Collected this year'] = $rate['detail'];
        }
        if (is_array($f['month'] ?? null)) {
            $m = $f['month'];
            $pairs[$m['label'].' so far'] = $money($m['this']).' (same days of '.$m['last_label'].': '.$money($m['last']).')';
        }
        if (is_array($f['year'] ?? null) && ($f['year']['previous'] > 0 || $f['year']['current'] > 0)) {
            $pairs['Whole year'] = $money($f['year']['current']).' this year, '.$money($f['year']['previous']).' in '.($f['year']['previous_syear'] ?? 'the year before');
        }
        $context->addSection($this->compose->keyValues('What the figures show', $pairs));

        $signals = (array) ($f['signals'] ?? []);
        if ($signals !== []) {
            $context->addSection($this->compose->records('What the system has noticed about fees', array_map(static fn (array $s) => [
                'title' => (string) $s['title'],
                'badge' => $s['handled'] ? 'Being handled' : 'Open',
                'badge_tone' => $s['handled'] ? 'neutral' : 'warning',
                'lines' => array_values(array_filter([
                    $s['why'] !== null ? 'Why: '.$s['why'] : null,
                    $s['recommendation'] !== null ? 'Recommended: '.$s['recommendation'] : null,
                ])),
            ], $signals)));
        } else {
            $context->addSection($this->compose->text('Why', 'The system has recorded no signal about fees, so the figures above are all I can tell you. I will not guess at a cause.'));
        }

        if (! empty($f['year_caution'])) {
            $context->addSection($this->compose->text('A caution', (string) $f['year_caution']));
        }
    }

    /** @param array<string, mixed> $result */
    private function asOf(array $result): string
    {
        return now()->format('g:i a').' on '.\Carbon\Carbon::parse((string) ($result['date'] ?? now()))->format('j F Y');
    }

    private function plural(int $n, string $singular, ?string $plural = null): string
    {
        return $n.' '.($n === 1 ? $singular : ($plural ?? $singular.'s'));
    }
}

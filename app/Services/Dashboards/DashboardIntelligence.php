<?php

namespace App\Services\Dashboards;

/**
 * Everything a dashboard says about change over time, in one place: the Brain's nightly findings (`IntelligenceFeed`) and how the
 * dashboard's own figures have moved since the day before (`DashboardSnapshots`).
 *
 * Either may be absent: a module the Brain has no rules for has no findings, a figure that is not a plain number is not tracked.
 * When both are absent the dashboard gets null and draws nothing.
 */
class DashboardIntelligence
{
    /**
     * @param array{view?: string, people?: bool, allowed?: bool} $lens
     * @param array<int|string, mixed> $kpis The payload's own `kpis`, whichever shape it has.
     * @return array{findings: array<string, mixed>|null, changes: array<string, mixed>|null}|null
     */
    public static function for(string $slug, int $tenant, ?int $year, array $lens, array $kpis = []): ?array
    {
        $findings = IntelligenceFeed::for($slug, $tenant, $year, $lens);
        $changes = $kpis === [] || ($lens['allowed'] ?? true) === false ? null : DashboardSnapshots::changesFor($slug, $tenant, $year, $kpis, $lens);

        return $findings === null && $changes === null ? null : ['findings' => $findings, 'changes' => $changes];
    }
}

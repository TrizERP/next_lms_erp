<?php

namespace App\Domain\Intelligence\Metering;

use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;

/**
 * What the gateway was used for and what it cost, per tenant and product (and optionally endpoint), over a period.
 *
 * Two kinds of `ai_usage_events` row feed it, and they never double-count one thing (see GatewayUsageRecorder):
 *
 *   gateway rows   `source = intelligence_gateway`, one per authenticated call, no tokens or cost: the CALL counts
 *   model rows     written by UsageTrackingModelClient while a gateway call is running (they carry its `trace_id`): tokens and cost
 *
 * A model row names its own tenant when it has one; a row without one is attributed to the tenant of the gateway call with the
 * same trace id. Model rows with no trace id are the K-12 application's own AI use, not the gateway's, and are not counted here.
 *
 * Cost is the provider cost the platform already estimates for a priced model (`estimated_cost_usd`). A model call whose model
 * is not priced has no cost: it is counted in `unpriced_model_calls` so the total is never silently read as complete.
 *
 * `billable_calls` is the calls that succeeded. A call the gateway refused (rate limit, quota) or that failed is shown, not billed.
 */
final class UsageReport
{
    private const REFUSALS = ['rate_limited', 'quota_exceeded'];

    public function __construct(private readonly ConnectionInterface $db)
    {
    }

    /**
     * @param  DateTimeInterface  $from  inclusive
     * @param  DateTimeInterface  $to  exclusive
     * @return list<array{tenant_id: int, product: string, endpoint: ?string, calls: int, billable_calls: int, refused_calls: int, failed_calls: int, avg_latency_ms: ?int, model_calls: int, unpriced_model_calls: int, input_tokens: int, output_tokens: int, provider_cost_usd: float}>
     */
    public function summarise(DateTimeInterface $from, DateTimeInterface $to, ?int $tenant = null, ?string $product = null, bool $byEndpoint = false): array
    {
        $rows = [];

        foreach ($this->callRows($from, $to, $tenant, $product, $byEndpoint) as $row) {
            $key = $this->key((int) $row->tenant_id, (string) $row->product, $byEndpoint ? (string) $row->endpoint : null);
            $calls = (int) $row->calls;
            $ok = (int) $row->ok_calls;
            $refused = (int) $row->refused_calls;

            $rows[$key] = $this->blank((int) $row->tenant_id, (string) $row->product, $byEndpoint ? (string) $row->endpoint : null);
            $rows[$key]['calls'] = $calls;
            $rows[$key]['billable_calls'] = $ok;
            $rows[$key]['refused_calls'] = $refused;
            $rows[$key]['failed_calls'] = max(0, $calls - $ok - $refused);
            $rows[$key]['avg_latency_ms'] = $row->avg_latency === null ? null : (int) round((float) $row->avg_latency);
        }

        foreach ($this->modelRows($from, $to, $tenant, $product, $byEndpoint) as $row) {
            if ($row->tenant_id === null) {
                continue; // no way to say whose it is: never guessed
            }
            $key = $this->key((int) $row->tenant_id, (string) $row->product, $byEndpoint ? (string) $row->endpoint : null);
            $rows[$key] ??= $this->blank((int) $row->tenant_id, (string) $row->product, $byEndpoint ? (string) $row->endpoint : null);
            $rows[$key]['model_calls'] = (int) $row->model_calls;
            $rows[$key]['unpriced_model_calls'] = (int) $row->unpriced_calls;
            $rows[$key]['input_tokens'] = (int) $row->input_tokens;
            $rows[$key]['output_tokens'] = (int) $row->output_tokens;
            $rows[$key]['provider_cost_usd'] = round((float) $row->cost, 6);
        }

        ksort($rows, SORT_STRING);

        return array_values($rows);
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function callRows(DateTimeInterface $from, DateTimeInterface $to, ?int $tenant, ?string $product, bool $byEndpoint)
    {
        $query = $this->db->table('ai_usage_events')
            ->where('source', GatewayUsageRecorder::SOURCE)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->whereNotNull('sub_institute_id');

        if ($tenant !== null) {
            $query->where('sub_institute_id', $tenant);
        }
        if ($product !== null) {
            $query->where('product', $product);
        }

        $refusals = "'" . implode("','", self::REFUSALS) . "'";
        $group = $byEndpoint ? ['sub_institute_id', 'product', 'endpoint'] : ['sub_institute_id', 'product'];

        return $query
            ->selectRaw('sub_institute_id as tenant_id, product' . ($byEndpoint ? ', endpoint' : '') . ', COUNT(*) as calls'
                . ", SUM(CASE WHEN outcome = 'ok' THEN 1 ELSE 0 END) as ok_calls"
                . ", SUM(CASE WHEN outcome <> 'ok' AND error IN ({$refusals}) THEN 1 ELSE 0 END) as refused_calls"
                . ', AVG(latency_ms) as avg_latency')
            ->groupBy($group)
            ->get();
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function modelRows(DateTimeInterface $from, DateTimeInterface $to, ?int $tenant, ?string $product, bool $byEndpoint)
    {
        // One tenant per trace id (the lowest), so a trace id that a caller reuses cannot multiply a model row.
        $owners = $this->db->table('ai_usage_events')
            ->where('source', GatewayUsageRecorder::SOURCE)
            ->whereNotNull('trace_id')
            ->groupBy('trace_id')
            ->selectRaw('trace_id, MIN(sub_institute_id) as owner_tenant');

        $query = $this->db->table('ai_usage_events as m')
            ->leftJoinSub($owners, 'g', 'g.trace_id', '=', 'm.trace_id')
            ->whereNotNull('m.trace_id')
            ->where(fn ($q) => $q->whereNull('m.source')->orWhere('m.source', '<>', GatewayUsageRecorder::SOURCE))
            ->where('m.created_at', '>=', $from)
            ->where('m.created_at', '<', $to);

        $tenantSql = 'COALESCE(m.sub_institute_id, g.owner_tenant)';
        if ($tenant !== null) {
            $query->whereRaw("{$tenantSql} = ?", [$tenant]);
        }
        if ($product !== null) {
            $query->where('m.product', $product);
        }

        $group = $byEndpoint ? [$this->db->raw($tenantSql), 'm.product', 'm.endpoint'] : [$this->db->raw($tenantSql), 'm.product'];

        return $query
            ->selectRaw("{$tenantSql} as tenant_id, m.product" . ($byEndpoint ? ', m.endpoint' : '') . ', COUNT(*) as model_calls'
                . ', SUM(CASE WHEN m.estimated_cost_usd IS NULL THEN 1 ELSE 0 END) as unpriced_calls'
                . ', COALESCE(SUM(m.input_tokens), 0) as input_tokens, COALESCE(SUM(m.output_tokens), 0) as output_tokens'
                . ', COALESCE(SUM(m.estimated_cost_usd), 0) as cost')
            ->groupBy($group)
            ->get();
    }

    private function key(int $tenant, string $product, ?string $endpoint): string
    {
        return sprintf('%010d|%s|%s', $tenant, $product, $endpoint ?? '');
    }

    /** @return array{tenant_id: int, product: string, endpoint: ?string, calls: int, billable_calls: int, refused_calls: int, failed_calls: int, avg_latency_ms: ?int, model_calls: int, unpriced_model_calls: int, input_tokens: int, output_tokens: int, provider_cost_usd: float} */
    private function blank(int $tenant, string $product, ?string $endpoint): array
    {
        return [
            'tenant_id' => $tenant, 'product' => $product, 'endpoint' => $endpoint,
            'calls' => 0, 'billable_calls' => 0, 'refused_calls' => 0, 'failed_calls' => 0, 'avg_latency_ms' => null,
            'model_calls' => 0, 'unpriced_model_calls' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'provider_cost_usd' => 0.0,
        ];
    }
}

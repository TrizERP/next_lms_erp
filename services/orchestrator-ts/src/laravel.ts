import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StreamableHTTPClientTransport } from '@modelcontextprotocol/sdk/client/streamableHttp.js';
import { UpstreamError, type ApprovedPlan, type ChatMessage, type ModelGateway, type PlanRecorder, type ToolClient } from './ports.js';

export type LaravelConfig = { baseUrl: string; aiModule: string; timeoutMs: number };

/** Never put the caller's token, or anything Laravel echoed back that could hold it, into a message. */
const safe = (s: unknown) => String(s ?? '').replace(/Bearer\s+[A-Za-z0-9._~+/=-]+/gi, 'Bearer ***').slice(0, 300);

/**
 * Model calls through the AI Control Plane (`POST /api/ai/complete`), as the caller. The service has no provider key of its
 * own: which model answers, the quota, and the fallback are Laravel's decisions.
 */
export class LaravelModelGateway implements ModelGateway {
  constructor(private readonly cfg: LaravelConfig, private readonly bearer: string) {}

  async complete(messages: ChatMessage[], opts: { json?: boolean; maxTokens?: number; temperature?: number } = {}): Promise<string> {
    let lastError: UpstreamError | undefined;

    for (let attempt = 0; attempt < 2; attempt++) {
      try {
        const res = await fetch(`${this.cfg.baseUrl}/api/ai/complete`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json', Authorization: `Bearer ${this.bearer}` },
          body: JSON.stringify({
            module: this.cfg.aiModule,
            messages,
            json: opts.json ?? false,
            ...(opts.maxTokens ? { max_tokens: opts.maxTokens } : {}),
            ...(opts.temperature !== undefined ? { temperature: opts.temperature } : {}),
          }),
          signal: AbortSignal.timeout(this.cfg.timeoutMs),
        });
        const body: any = await res.json().catch(() => ({}));
        if (res.ok && typeof body?.data?.text === 'string') return body.data.text;

        lastError = new UpstreamError(safe(body?.message) || `The AI Control Plane answered ${res.status}.`, res.status);
        // Quota and auth do not improve by asking again; a 5xx or a dropped connection may.
        if (res.status < 500) throw lastError;
      } catch (e) {
        if (e instanceof UpstreamError && e.status < 500) throw e;
        lastError = e instanceof UpstreamError ? e : new UpstreamError(`The AI Control Plane could not be reached (${safe((e as Error).message)}).`, 502);
      }
    }
    throw lastError ?? new UpstreamError('The AI Control Plane did not answer.', 502);
  }
}

/** One MCP session to Laravel's `api/mcp` carrying the caller's own token, so Laravel enforces tenant, role and confirmation. */
export class LaravelMcpClient implements ToolClient {
  private client?: Client;

  constructor(private readonly cfg: LaravelConfig, private readonly bearer: string) {}

  private async connected(): Promise<Client> {
    if (this.client) return this.client;
    const transport = new StreamableHTTPClientTransport(new URL(`${this.cfg.baseUrl}/api/mcp`), {
      requestInit: { headers: { Authorization: `Bearer ${this.bearer}` } },
    });
    const client = new Client({ name: 'triz-orchestrator-ts', version: '0.1.0' });
    try {
      await client.connect(transport);
    } catch (e) {
      throw new UpstreamError(`Laravel's MCP endpoint refused the connection (${safe((e as Error).message)}).`, /invalid or expired|40[13]/i.test(String((e as Error).message)) ? 401 : 502);
    }
    this.client = client;
    return client;
  }

  async call(name: string, args: Record<string, unknown>): Promise<unknown> {
    const client = await this.connected();
    const res: any = await client.callTool({ name, arguments: args });

    const text = Array.isArray(res.content) ? res.content.find((c: any) => c.type === 'text')?.text : undefined;
    if (res.isError) throw new UpstreamError(safe(text) || `The tool ${name} failed.`, 403);

    const payload = res.structuredContent ?? (text ? JSON.parse(text) : {});
    // Laravel wraps a tool's answer as { tool, result: { mode, result } }.
    return payload?.result?.result ?? payload?.result ?? payload;
  }

  async close(): Promise<void> {
    await this.client?.close().catch(() => undefined);
    this.client = undefined;
  }
}

/**
 * Keeps an approved plan in Laravel's audit ledger through the confirmable MCP tool: a preview call, then a confirmed call
 * with the token Laravel handed back. The person's approval already happened in the graph; Laravel still enforces who may
 * record, for which institute, and records each task id once.
 */
export class LaravelPlanRecorder implements PlanRecorder {
  constructor(private readonly cfg: LaravelConfig, private readonly bearer: string) {}

  async record(plan: ApprovedPlan): Promise<void> {
    const tools = new LaravelMcpClient(this.cfg, this.bearer);
    try {
      const preview: any = await tools.call('orchestration.record_requirement', plan as unknown as Record<string, unknown>);
      const token = preview?.confirmation?.token;
      if (typeof token !== 'string') throw new UpstreamError('Laravel did not ask for confirmation of the plan.', 502);
      const done: any = await tools.call('orchestration.record_requirement', { ...plan, confirmation_token: token });
      if (done?.recorded !== true) throw new UpstreamError('Laravel did not confirm that the plan was recorded.', 502);
    } finally {
      await tools.close();
    }
  }
}

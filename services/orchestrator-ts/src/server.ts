import { SqliteSaver } from '@langchain/langgraph-checkpoint-sqlite';
import express, { type NextFunction, type Request, type Response } from 'express';
import { mkdirSync } from 'node:fs';
import { dirname } from 'node:path';
import { ZodError } from 'zod';
import { TaskRequest } from './contract.js';
import { Conflict, Engine, NotFound } from './engine.js';
import { LaravelMcpClient, LaravelModelGateway, LaravelPlanRecorder, type LaravelConfig } from './laravel.js';
import { UpstreamError } from './ports.js';
import { AGENTS } from './registry.js';

const cfg: LaravelConfig = {
  baseUrl: (process.env.LARAVEL_BASE_URL ?? 'http://127.0.0.1:8000').replace(/\/+$/, ''),
  aiModule: process.env.AI_MODULE ?? 'agent_reasoning',
  timeoutMs: Number(process.env.MODEL_TIMEOUT_MS ?? 90_000),
};
const dbPath = process.env.CHECKPOINT_DB ?? 'data/checkpoints.sqlite';
mkdirSync(dirname(dbPath), { recursive: true });

const engine = new Engine(SqliteSaver.fromConnString(dbPath));
const app = express();
app.disable('x-powered-by');
app.use(express.json({ limit: '64kb' }));

// The browser console calls this service directly with the user's own bearer token, so only the console's origins may read
// the answers. A token in the Authorization header is what authorises a call; CORS only decides which pages may make it.
const allowedOrigins = (process.env.ALLOWED_ORIGINS ?? 'http://localhost:3000,http://127.0.0.1:3000').split(',').map((o) => o.trim()).filter(Boolean);
app.use((req, res, next) => {
  const origin = req.header('origin');
  if (origin && allowedOrigins.includes(origin)) {
    res.setHeader('Access-Control-Allow-Origin', origin);
    res.setHeader('Vary', 'Origin');
    res.setHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type');
    res.setHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
  }
  if (req.method === 'OPTIONS') return void res.sendStatus(204);
  next();
});

type Authed = Request & { bearer: string; tenant: string };

/**
 * Who is calling is Laravel's answer, not ours. The caller's token is used to ask Laravel for the agent registry (an
 * administrator-only tool): a bad token, or a caller who is not an administrator, is refused there, and the institute it
 * returns is the tenant every thread is filed under.
 */
async function authenticate(req: Request, _res: Response, next: NextFunction) {
  const bearer = (req.header('authorization') ?? '').replace(/^Bearer\s+/i, '').trim();
  if (!bearer) return next(new UpstreamError('A bearer token is required.', 401));

  const tools = new LaravelMcpClient(cfg, bearer);
  try {
    const who: any = await tools.call('orchestration.agents', { limit: 1 });
    const tenant = who?.institute_id;
    if (tenant === undefined || tenant === null) throw new UpstreamError('Laravel did not say which institute this token belongs to.', 502);
    Object.assign(req, { bearer, tenant: String(tenant) });
    next();
  } catch (e) {
    next(e);
  } finally {
    await tools.close();
  }
}

const gatewayFor = (req: Request) => new LaravelModelGateway(cfg, (req as Authed).bearer);
const recorderFor = (req: Request) => new LaravelPlanRecorder(cfg, (req as Authed).bearer);
const tenantOf = (req: Request) => (req as Authed).tenant;
const route = (fn: (req: Request, res: Response) => Promise<void>) => (req: Request, res: Response, next: NextFunction) => fn(req, res).catch(next);
const idOf = (req: Request) => String(req.params.id).replace(/[^A-Za-z0-9_-]/g, '').slice(0, 64);

app.get('/health', (_req, res) => void res.json({ ok: true, service: 'triz-orchestrator-ts' }));

app.use('/v1', authenticate);

app.get('/v1/agents', (_req, res) => void res.json({ agents: AGENTS }));

app.post(
  '/v1/tasks',
  route(async (req, res) => {
    const task = TaskRequest.parse(req.body);
    if (task.tenant_id !== tenantOf(req)) {
      throw new UpstreamError('tenant_id does not match the institute of the token.', 403);
    }
    res.status(202).json(await engine.start(task, gatewayFor(req)));
  }),
);

app.get('/v1/tasks/:id', route(async (req, res) => void res.json(await engine.view(tenantOf(req), idOf(req), gatewayFor(req)))));

app.post(
  '/v1/tasks/:id/clarification',
  route(async (req, res) => void res.json(await engine.clarify(tenantOf(req), idOf(req), req.body, gatewayFor(req)))),
);

app.post(
  '/v1/tasks/:id/decision',
  route(async (req, res) => void res.json(await engine.decide(tenantOf(req), idOf(req), req.body, gatewayFor(req), recorderFor(req)))),
);

// Retry keeping an approved plan in Laravel when the first attempt failed. Laravel records a task id only once.
app.post(
  '/v1/tasks/:id/record',
  route(async (req, res) => void res.json(await engine.record(tenantOf(req), idOf(req), gatewayFor(req), recorderFor(req)))),
);

app.use((err: unknown, _req: Request, res: Response, _next: NextFunction) => {
  if (err instanceof ZodError) return void res.status(422).json({ error: 'Invalid input.', issues: err.issues.slice(0, 5).map((i) => ({ path: i.path.join('.'), message: i.message })) });
  if (err instanceof NotFound) return void res.status(404).json({ error: err.message });
  if (err instanceof Conflict) return void res.status(409).json({ error: err.message });
  if (err instanceof UpstreamError) return void res.status(err.status >= 400 && err.status < 600 ? err.status : 502).json({ error: err.message });
  console.error('Unhandled error', err instanceof Error ? err.message : err);
  res.status(500).json({ error: 'The orchestrator failed unexpectedly.' });
});

const port = Number(process.env.PORT ?? 8787);
const host = process.env.HOST ?? '127.0.0.1';
app.listen(port, host, () => console.log(`triz-orchestrator-ts on http://${host}:${port} -> Laravel ${cfg.baseUrl}`));

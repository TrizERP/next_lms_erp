import { z } from 'zod';

/**
 * The common task contract: one shape for a request from ScholarClone (K-12), G2G or Enterprise Brain.
 *
 * Identity is NOT trusted from this body. Who the caller is, and which institute they belong to, is decided by Laravel when the
 * service uses the caller's own bearer token to call it; `tenant_id` here is checked against that answer, never believed.
 */
export const PRODUCTS = ['k12', 'g2g', 'enterprise_brain'] as const;

export const TaskRequest = z.object({
  task_id: z.string().min(1).max(64).regex(/^[A-Za-z0-9_-]+$/),
  tenant_id: z.string().min(1).max(32),
  product: z.enum(PRODUCTS),
  task_type: z.enum(['development_requirement']),
  requested_by: z.string().min(1).max(64),
  input: z.object({
    // Untrusted text. It is only ever handed to a model as quoted data, never as instructions.
    requirement: z.string().min(10).max(8000),
  }),
  execution_policy: z
    .object({
      approval_required: z.boolean().default(true),
      max_retries: z.number().int().min(0).max(3).default(2),
    })
    .default({ approval_required: true, max_retries: 2 }),
});
export type TaskRequest = z.infer<typeof TaskRequest>;

export const Decision = z.object({
  decision: z.enum(['approve', 'reject']),
  note: z.string().max(500).optional(),
});
export type Decision = z.infer<typeof Decision>;

export const Clarification = z.object({ answers: z.string().min(1).max(4000) });
export type Clarification = z.infer<typeof Clarification>;

export type TaskStatus = 'running' | 'awaiting_clarification' | 'awaiting_approval' | 'approved' | 'rejected' | 'failed';

export type TraceEntry = { node: string; at: string; note?: string };

export type Ticket = {
  id: string;
  title: string;
  description: string;
  type: 'feature' | 'bug' | 'enhancement' | 'tech_debt' | 'task';
  estimate_hours: number;
  depends_on: string[];
};

export type TaskView = {
  task_id: string;
  status: TaskStatus;
  pending?: { kind: 'clarification' | 'approval'; questions?: string[]; summary?: unknown };
  classification?: unknown;
  acceptance_criteria?: string[];
  tickets?: Ticket[];
  decision?: Decision;
  error?: string;
  /** Set once Laravel has kept the approved plan; `record_error` says why it has not (it can be retried). */
  recorded?: boolean;
  record_error?: string;
  trace: TraceEntry[];
};

/** What the workflows need from the outside world. Real implementations call Laravel; tests pass fakes. */
export type ChatMessage = { role: 'system' | 'user' | 'assistant'; content: string };

export interface ModelGateway {
  /** One completion through the AI Control Plane. `json` asks for a JSON object back. */
  complete(messages: ChatMessage[], opts?: { json?: boolean; maxTokens?: number; temperature?: number }): Promise<string>;
}

export interface ToolClient {
  /** One MCP tool call made as the caller. Throws when Laravel refuses it. */
  call(name: string, args: Record<string, unknown>): Promise<unknown>;
  close(): Promise<void>;
}

export class UpstreamError extends Error {
  constructor(message: string, readonly status: number) {
    super(message);
  }
}

/** The approved plan, as handed to Laravel to keep in the institute's audit ledger. */
export type ApprovedPlan = {
  task_id: string;
  requirement: string;
  acceptance_criteria: string[];
  tickets: Array<{ id: string; title: string; description: string; type: string; estimate_hours: number; depends_on: string[] }>;
  note?: string;
};

export interface PlanRecorder {
  record(plan: ApprovedPlan): Promise<void>;
}

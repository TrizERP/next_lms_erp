import { Command, type BaseCheckpointSaver } from '@langchain/langgraph';
import { Clarification, Decision, type TaskRequest, type TaskView } from './contract.js';
import type { ModelGateway, PlanRecorder } from './ports.js';
import { buildDevRequirementGraph } from './workflows/devRequirement.js';

export class NotFound extends Error {}
export class Conflict extends Error {}

/**
 * Runs workflows and reads them back. The checkpointer is the only state: a run that is paused for a person, or whose process
 * died, is found again by its thread id.
 *
 * The thread id is `<institute>:<task id>`, built from the institute Laravel verified for the caller, never from the request
 * body, so one institute cannot start, read or decide another's task by guessing its id.
 */
export class Engine {
  constructor(private readonly checkpointer: BaseCheckpointSaver) {}

  private threadOf(tenant: string, taskId: string) {
    return { configurable: { thread_id: `${tenant}:${taskId}` } };
  }

  private graph(gateway: ModelGateway) {
    return buildDevRequirementGraph(gateway).compile({ checkpointer: this.checkpointer });
  }

  async start(task: TaskRequest, gateway: ModelGateway): Promise<TaskView> {
    const g = this.graph(gateway);
    const cfg = this.threadOf(task.tenant_id, task.task_id);

    const existing = await g.getState(cfg);
    if (existing.values && Object.keys(existing.values).length > 0) {
      throw new Conflict(`Task ${task.task_id} already exists.`);
    }

    await g.invoke({ task, requirement: task.input.requirement, status: 'running' }, cfg);
    return this.view(task.tenant_id, task.task_id, gateway);
  }

  async clarify(tenant: string, taskId: string, body: unknown, gateway: ModelGateway): Promise<TaskView> {
    const answers = Clarification.parse(body);
    await this.resume(tenant, taskId, 'clarification', answers, gateway);
    return this.view(tenant, taskId, gateway);
  }

  async decide(tenant: string, taskId: string, body: unknown, gateway: ModelGateway, recorder?: PlanRecorder): Promise<TaskView> {
    const decision = Decision.parse(body);
    await this.resume(tenant, taskId, 'approval', decision, gateway);
    return recorder && decision.decision === 'approve' ? this.record(tenant, taskId, gateway, recorder) : this.view(tenant, taskId, gateway);
  }

  /**
   * Hand an APPROVED plan to Laravel to keep. A failure here never undoes the approval: it is shown on the task
   * (`record_error`) and this can be called again, because Laravel records a task id only once.
   */
  async record(tenant: string, taskId: string, gateway: ModelGateway, recorder: PlanRecorder): Promise<TaskView> {
    const current = await this.view(tenant, taskId, gateway);
    if (current.status !== 'approved') throw new Conflict(`Task ${taskId} is not approved (status: ${current.status}).`);
    if (current.recorded) return current;

    const cfg = this.threadOf(tenant, taskId);
    const g = this.graph(gateway);
    const state = (await g.getState(cfg)).values as Record<string, any>;
    try {
      await recorder.record({
        task_id: taskId,
        requirement: state.requirement,
        acceptance_criteria: state.analysis?.acceptance_criteria ?? [],
        tickets: state.tickets ?? [],
        ...(state.decision?.note ? { note: state.decision.note } : {}),
      });
      await g.updateState(cfg, { recorded: true, record_error: undefined });
    } catch (e) {
      await g.updateState(cfg, { record_error: e instanceof Error ? e.message.slice(0, 300) : 'The plan could not be recorded.' });
    }
    return this.view(tenant, taskId, gateway);
  }

  private async resume(tenant: string, taskId: string, kind: 'clarification' | 'approval', value: unknown, gateway: ModelGateway) {
    const current = await this.view(tenant, taskId, gateway);
    if (current.pending?.kind !== kind) {
      throw new Conflict(`Task ${taskId} is not waiting for ${kind === 'approval' ? 'an approval' : 'clarification'} (status: ${current.status}).`);
    }
    await this.graph(gateway).invoke(new Command({ resume: value }), this.threadOf(tenant, taskId));
  }

  async view(tenant: string, taskId: string, gateway: ModelGateway): Promise<TaskView> {
    const snapshot = await this.graph(gateway).getState(this.threadOf(tenant, taskId));
    const v = snapshot.values as Record<string, any>;
    if (!v || Object.keys(v).length === 0) throw new NotFound(`No task ${taskId}.`);

    const interrupt = snapshot.tasks.flatMap((t) => t.interrupts ?? [])[0]?.value as
      | { kind: 'clarification' | 'approval'; questions?: string[]; summary?: unknown }
      | undefined;

    const status = interrupt ? (interrupt.kind === 'approval' ? 'awaiting_approval' : 'awaiting_clarification') : v.status;

    return {
      task_id: taskId,
      status,
      ...(interrupt ? { pending: interrupt } : {}),
      classification: v.classification,
      acceptance_criteria: v.analysis?.acceptance_criteria,
      tickets: v.tickets,
      decision: v.decision,
      error: v.error,
      ...(v.recorded ? { recorded: true } : {}),
      ...(v.record_error ? { record_error: v.record_error } : {}),
      trace: v.trace ?? [],
    };
  }
}

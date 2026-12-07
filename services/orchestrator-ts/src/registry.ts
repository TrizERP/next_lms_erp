/**
 * Agent registry for this service: identity, purpose, tools, model requirement, permissions, approval and version, as the
 * architecture's agent contract describes. Registering an agent grants it nothing: `tools` is the allowlist the engine passes
 * to the agent, and an empty list means the agent reasons over the text it is given and touches no system.
 */
export type AgentDefinition = {
  id: string;
  name: string;
  product: 'k12' | 'g2g' | 'enterprise_brain' | 'shared';
  purpose: string;
  input: string[];
  output: string;
  tools: string[];
  model_requirement: string;
  permissions: string;
  approval: string;
  version: string;
};

export const AGENTS: readonly AgentDefinition[] = [
  {
    id: 'DEV-MANAGER-001',
    name: 'Development Manager',
    product: 'shared',
    purpose: 'Classifies a development requirement (feature, bug, enhancement, tech debt), rates complexity and risk, and asks for what is missing.',
    input: ['requirement text'],
    output: 'classification, clarifying questions',
    tools: [],
    model_requirement: 'reasoning-capable, JSON output',
    permissions: 'none (no tools)',
    approval: 'not required',
    version: '1.0',
  },
  {
    id: 'DEV-ANALYST-001',
    name: 'Requirement Analyst',
    product: 'shared',
    purpose: 'Turns a classified requirement into testable acceptance criteria, affected areas and risks.',
    input: ['requirement text', 'classification'],
    output: 'acceptance criteria, affected areas, risks',
    tools: [],
    model_requirement: 'reasoning-capable, JSON output',
    permissions: 'none (no tools)',
    approval: 'not required',
    version: '1.0',
  },
  {
    id: 'DEV-PLANNER-001',
    name: 'Task Planner',
    product: 'shared',
    purpose: 'Breaks the analysed requirement into ordered development tickets with dependencies and estimates.',
    input: ['acceptance criteria', 'affected areas'],
    output: 'development tickets (a dependency graph)',
    tools: [],
    model_requirement: 'reasoning-capable, JSON output',
    permissions: 'none (no tools)',
    approval: 'required before the tickets are used',
    version: '1.0',
  },
];

export const agentById = (id: string): AgentDefinition => {
  const a = AGENTS.find((x) => x.id === id);
  if (!a) throw new Error(`Unknown agent ${id}`);
  return a;
};

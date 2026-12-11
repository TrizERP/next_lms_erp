import type { ZodType, ZodTypeDef } from 'zod';
import type { ChatMessage, ModelGateway } from '../ports.js';

export class ModelOutputError extends Error {}

/** Strip a ```json fence if the model added one, then parse. */
export function parseJsonLoose(text: string): unknown {
  const fenced = text.trim().match(/^```(?:json)?\s*([\s\S]*?)\s*```$/i);
  return JSON.parse(fenced ? fenced[1] : text.trim());
}

/**
 * Ask a model for JSON that matches `schema`, and never trust it: a reply that is not JSON, or does not fit the schema, is
 * sent back once per allowed retry with what was wrong, then refused. The model proposes; this function decides what is accepted.
 */
export async function askJson<T>(
  gateway: ModelGateway,
  schema: ZodType<T, ZodTypeDef, unknown>,
  messages: ChatMessage[],
  retries: number,
  check?: (value: T) => string | null,
): Promise<T> {
  const convo = [...messages];
  let last = 'no attempt made';

  for (let attempt = 0; attempt <= retries; attempt++) {
    const text = await gateway.complete(convo, { json: true, maxTokens: 2000, temperature: 0.2 });
    try {
      const parsed = schema.safeParse(parseJsonLoose(text));
      if (!parsed.success) {
        last = parsed.error.issues.slice(0, 3).map((i) => `${i.path.join('.') || 'value'}: ${i.message}`).join('; ');
      } else {
        const problem = check?.(parsed.data) ?? null;
        if (problem === null) return parsed.data;
        last = problem;
      }
    } catch {
      last = 'the reply was not valid JSON';
    }
    convo.push({ role: 'assistant', content: text.slice(0, 2000) });
    convo.push({ role: 'user', content: `That reply was rejected: ${last}. Reply again with only the corrected JSON object.` });
  }

  throw new ModelOutputError(`The model did not return a usable answer (${last}).`);
}

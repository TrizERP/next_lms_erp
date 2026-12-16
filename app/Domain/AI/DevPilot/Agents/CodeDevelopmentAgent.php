<?php

namespace App\Domain\AI\DevPilot\Agents;

use App\Domain\AI\Agents\AgentContext;
use App\Domain\AI\DevPilot\Approval\ArtifactHash;
use App\Domain\AI\DevPilot\Sandbox\SandboxViolation;
use App\Domain\AI\DevPilot\Sandbox\SandboxWorkspace;
use App\Domain\AI\DevPilot\Work\FrontendTypeCheck;
use RuntimeException;


/**
 * 3. Writes the code the plan calls for. It can only name files the plan names, and it writes nothing at all until every
 * proposed file is valid; a change to a sensitive file waits for a person's approval of exactly that content.
 */
final class CodeDevelopmentAgent extends AbstractDevAgent
{
    public static function key(): string
    {
        return 'dev_code_development';
    }

    protected function execute(AgentContext $context, SandboxWorkspace $workspace): array
    {
        $requirement = $this->requirement($context);
        $steps = (array) ($this->array($context, 'plan')['steps'] ?? []);
        if ($steps === []) {
            throw new SandboxViolation('The code step needs the implementation plan.');
        }

        $files = $this->remember($workspace, 'code:' . hash('sha256', $requirement . json_encode($steps)), function () use ($context, $workspace, $steps, $requirement): array {
            $proposed = [];
            foreach ($steps as $step) {
                $paths = array_map('strval', (array) ($step['files'] ?? []));
                $current = '';
                foreach ($paths as $p) {
                    // Show the WHOLE current file (a step already proposed for it wins): a cut-off copy made the model rewrite a cut-off file.
                    $text = $proposed[$p] ?? ($workspace->exists($p) ? $workspace->read($p) : null);
                    if ($text !== null) {
                        $current .= "\n=== current {$p} ===\n" . mb_substr($text, 0, 60000) . "\n";
                    }
                }
                $problem = '';
                for ($try = 1; $try <= 3; $try++) {
                    $answer = $this->ask(
                        $context,
                        'You write code for one step of a plan. Reply with JSON only: {"files":[{"path":string,"edits":[{"find":string,"replace":string}]}]}. '
                        . 'For a file that already exists give EDITS, never the whole file: each "find" is an exact, unique piece of the current file copied character for character '
                        . '(one to three whole lines is enough, keep the indentation) and "replace" is what it becomes. To add code, "find" the line to insert after and repeat it at the start of "replace". '
                        . 'Only for a file that does not exist yet give {"path":string,"content":string} with its complete content. '
                        . 'Only these paths may appear: ' . implode(', ', $paths) . '. Never include credentials, tokens or keys.',
                        "Requirement:\n{$requirement}\n\nStep: " . ($step['title'] ?? '') . "\n{$current}"
                            . ($problem !== '' ? "\n\nYour previous answer was refused: {$problem}\nAnswer again with a different, exact, unique \"find\"." : ''),
                        8000
                    );
                    try {
                        $proposed = array_replace($proposed, $this->applyEdits($workspace, $proposed, $answer, $paths));
                        $problem = '';
                        break;
                    } catch (RuntimeException $e) {
                        $problem = $e->getMessage();
                        if ($try === 3) {
                            throw $e;
                        }
                    }
                }
            }

            return $proposed;
        });

        $written = $this->applyProposed($workspace, $files);
        [$types, $fixes] = $this->settleTypes($context, $workspace, $requirement, $written);

        return [
            'summary' => sprintf('%d file(s) written: %s.', count($written), implode(', ', array_column($written, 'path')))
                . ($fixes > 0 ? sprintf(' %d TypeScript fix attempt(s) were needed.', $fixes) : ''),
            'files_written' => array_column($written, 'path'),
            'sensitive_files' => array_column(array_filter($written, static fn ($w) => $w['sensitive']), 'path'),
            'type_check' => ['status' => $types['status'], 'reason' => $types['reason'], 'fix_attempts' => $fixes],
        ];
    }

    /**
     * The sandbox tests only parse PHP, so a Next.js change with a TypeScript mistake (a prop that does not exist, JSX where a string
     * is required) would pass them and then fail `next build`. Check the written frontend files; when they do not compile, give the
     * compiler's own messages back to the model, a limited number of times, and apply what it corrects.
     *
     * @param  array<int, array{path: string, sensitive: bool}>  $written
     * @return array{0: array{status: string, reason: string|null, problems: array<int, array{file: string, line: int, message: string}>}, 1: int}
     */
    private function settleTypes(AgentContext $context, SandboxWorkspace $workspace, string $requirement, array $written): array
    {
        $types = FrontendTypeCheck::check($workspace->repoPath(), $this->policy->frontendRoot());
        $fixes = 0;
        while ($types['status'] === 'failed' && $fixes < 2) {
            $fixes++;
            $broken = array_values(array_unique(array_map(static fn (array $p) => 'frontend/' . $p['file'], $types['problems'])));
            $errors = FrontendTypeCheck::describe($types['problems']);
            $current = $this->numberedErrorContext($workspace, $broken, $errors);
            try {
                $fixed = $this->remember($workspace, 'tsfix:' . hash('sha256', $requirement . $errors . $current) . ":{$fixes}", function () use ($context, $workspace, $broken, $requirement, $errors, $current): array {
                $answer = $this->ask(
                    $context,
                    'The code you wrote does not compile (TypeScript). Reply with JSON only: {"files":[{"path":string,"edits":[{"find":string,"replace":string}]}]}. '
                    . 'Each "find" is an exact, unique piece of the CURRENT file copied character for character and "replace" is what it becomes. '
                    . 'Fix exactly what the compiler says and keep the requested behaviour. The message names the props a component accepts: use only those '
                    . '(for example when "title" must be a string, keep it a string and put the extra text or element somewhere the component does accept it, or into plain JSX around it). '
                    . 'Only these paths may appear: ' . implode(', ', $broken) . '. Never include credentials, tokens or keys.',
                    "Requirement:\n{$requirement}\n\nCompiler errors:\n{$errors}\n{$current}",
                    8000
                );

                return $this->applyEdits($workspace, [], $answer, $broken);
            });
            } catch (RuntimeException | SandboxViolation) {
                break; // the model's correction was refused; the tests report the compile errors as they stand
            }
            $this->applyProposed($workspace, $fixed);
            $workspace->audit()->record('dev_pilot.code.type_fix', ['attempt' => $fixes, 'files' => $broken]);
            $types = FrontendTypeCheck::check($workspace->repoPath(), $this->policy->frontendRoot());
        }

        return [$types, $fixes];
    }
}

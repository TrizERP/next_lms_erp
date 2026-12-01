<?php

namespace App\Domain\AI\Lifecycle\Support;

use App\Domain\AI\Lifecycle\Flows\ModuleBriefingFlow;
use App\Domain\AI\Lifecycle\StageContext;
use App\Domain\AI\Lifecycle\StageOutcome;
use App\Services\Mcp\ModuleBriefings;

/**
 * Says what a module's own tool found, for one of the questions that module's page suggests.
 *
 * No model writes any of it: `ModuleBriefings` turns the tool's figures into a headline and sections, so the same figures
 * give the same answer, and nothing is said that they do not show. The sections are drawn with the same pieces as the
 * dashboard briefing's.
 */
class ModuleBriefingAnswer
{
    public function __construct(private readonly DashboardBriefingAnswer $drawing)
    {
    }

    public function compose(StageContext $context): StageOutcome
    {
        $slots = $context->intent?->slots ?? [];
        $topic = (string) ($slots['topic'] ?? '');
        $arguments = is_array($slots['arguments'] ?? null) ? $slots['arguments'] : [];

        $results = $context->get('mcp_step_results', []);
        $payload = is_array($results) ? ($results[ModuleBriefingFlow::STEP] ?? null) : null;

        if (! is_array($payload) || ! isset(ModuleBriefings::TOPICS[$topic])) {
            $context->setHeadline(sprintf(
                'I could not read the %s figures just now, so I will not guess at them. If you do not have access to this module, ask your administrator.',
                $context->module->label
            ));

            return StageOutcome::blocked('The module figures could not be read.', ['topic' => $topic, 'module' => $context->module->key]);
        }

        $extra = [];

        foreach (array_keys(ModuleBriefings::TOPICS[$topic][3] ?? []) as $name) {
            $extra[$name] = is_array($results) && is_array($results['read_'.$name] ?? null) ? $results['read_'.$name] : null;
        }

        $this->drawing->spec($context, ModuleBriefings::build($topic, $payload, $arguments, $extra));

        // The page's other suggested questions, so the conversation can carry on from where the page points.
        $context->suggestFollowUp(...array_slice(array_values(array_filter(array_map(
            static fn (string $t) => $t === $topic ? null : (ModuleBriefings::TOPICS[$t][2] ?? null),
            ModuleBriefings::topicsOf($context->module->key)
        ))), 0, 3));

        return StageOutcome::ran(
            sprintf('Answered "%s" from the %s module\'s own figures.', $topic, $context->module->label),
            ['topic' => $topic, 'module' => $context->module->key, 'answer_source' => 'module tool figures (rules, no model)']
        );
    }
}

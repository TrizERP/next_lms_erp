<?php

namespace Tests\Unit\Exam;

use App\Domain\Exam\QuestionPaperTemplateBlueprint;
use App\Domain\Exam\QuestionPaperTemplatePresets;
use PHPUnit\Framework\TestCase;

class QuestionPaperTemplatePresetsTest extends TestCase
{
    public function test_default_presets_do_not_impose_hardcoded_optional_limits(): void
    {
        foreach (QuestionPaperTemplatePresets::all() as $preset) {
            $normalized = QuestionPaperTemplateBlueprint::normalize($preset['blueprint']);

            foreach ($normalized['sections'] as $section) {
                $this->assertFalse(
                    $section['optional']['enabled'],
                    sprintf('Preset "%s" section "%s" must not enable a hardcoded optional limit.', $preset['key'], $section['id'])
                );
                $this->assertSame(0, $section['optional']['attempt']);
                $this->assertSame(0, $section['optional']['outOf']);
            }
        }
    }

    public function test_explicitly_configured_optional_rules_are_preserved(): void
    {
        $blueprint = QuestionPaperTemplateBlueprint::defaults();
        $blueprint['sections'][0]['optional'] = [
            'enabled' => true,
            'attempt' => 2,
            'outOf' => 3,
            'label' => 'Any {{attempt}} out of {{outOf}}',
        ];

        $normalized = QuestionPaperTemplateBlueprint::normalize($blueprint);
        $this->assertTrue($normalized['sections'][0]['optional']['enabled']);
        $this->assertSame(2, $normalized['sections'][0]['optional']['attempt']);
        $this->assertSame(3, $normalized['sections'][0]['optional']['outOf']);
    }
}

<?php

namespace App\Console\Commands;

use App\Models\lms\VideoProject;
use App\Services\CoursePresentation\SourceLoader;
use App\Services\VideoGeneration\PlanCompleter;
use App\Services\VideoGeneration\PlanGenerator;
use Illuminate\Console\Command;
use Throwable;

/**
 * Checks a stored plan again against today's rules (validator, visual engine, maths checks) and writes again ONLY the scenes that fail; every scene that
 * passes is kept word for word. Works for any chapter, subject, standard and style. Only a plan that is still waiting for review (or one whose
 * generation stopped after its scenes were stored) is touched; an approved or rendering project never is.
 *
 *   php artisan video:revise 25
 */
class VideoReviseCommand extends Command
{
    protected $signature = 'video:revise {project : lms_video_projects.id}';

    protected $description = 'Re-validate a stored video plan and rewrite only the scenes that fail.';

    public function handle(SourceLoader $loader): int
    {
        $project = VideoProject::find((int) $this->argument('project'));
        if (!$project || !is_array($project->plan) || ($project->plan['scenes'] ?? []) === []) {
            $this->error('Project or stored plan not found.');

            return self::FAILURE;
        }
        if ($project->status !== 'plan_ready') {
            $this->error('Only a plan waiting for review can be revised (this project is "' . $project->status . '").');

            return self::FAILURE;
        }
        $chapter = $loader->chapter((int) $project->chapter_id, (int) $project->sub_institute_id);
        if ($chapter === null) {
            $this->error('Chapter not found for this school.');

            return self::FAILURE;
        }
        $generator = new PlanGenerator(PlanCompleter::make((int) $project->sub_institute_id), $loader);
        try {
            $plan = $generator->revise($chapter, (array) $project->config, (array) $project->plan, fn (int $p, string $s) => $this->line(sprintf('  %3d%%  %s', $p, $s)));
        } catch (Throwable $e) {
            // The stored plan is left exactly as it was: a failed revision never loses a plan.
            $this->error('Revision failed: ' . $e->getMessage());

            return self::FAILURE;
        }
        // Voice direction, narration revision marks and the like belong to the stored plan; only what the check rebuilt is replaced.
        $project->forceFill(['plan' => array_merge((array) $project->plan, $plan), 'title' => mb_substr((string) $plan['title'], 0, 255), 'scene_count' => count($plan['scenes'])])->save();
        $v = (array) ($plan['validation'] ?? []);
        $this->info(sprintf('%d scenes, can_approve=%s, blocking=%d', count($plan['scenes']), json_encode($v['can_approve'] ?? null), count((array) ($v['blocking'] ?? []))));
        foreach ((array) ($v['blocking'] ?? []) as $b) {
            $this->line('  ' . ($b['code'] ?? '') . '@' . ($b['scene'] ?? '') . ' ' . mb_substr((string) ($b['message'] ?? ''), 0, 200));
        }

        return self::SUCCESS;
    }
}

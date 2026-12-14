<?php

namespace App\Services\CoursePresentation;

use App\Domain\AI\Configuration\AiModelClientFactory;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Can the study-deck pipeline reach a model at all? Answers yes or no and nothing else: the key itself is never
 * read into a response, a log or an error. It asks the same resolver the pipeline's own command uses, so the answer
 * cannot differ from what a run would find.
 */
class ModelAvailability
{
    /** Whether the model a given format needs is reachable through centralised AI config or Gemini. */
    public function availableFor(string $format, ?int $tenant = null): bool
    {
        return $this->available($tenant) || $this->geminiAvailable($tenant);
    }

    /** Which executor writes slides: the configured centralised executor when reachable, otherwise Gemini. */
    public function slidesExecutor(?int $tenant = null): string
    {
        if ($this->available($tenant)) {
            return (string) config('claude.executor', 'api');
        }

        return $this->geminiAvailable($tenant) ? 'gemini' : (string) config('claude.executor', 'api');
    }

    /** Whether a Gemini credential resolves (key pool or GEMINI_API_KEY when env credentials are enabled). */
    public function geminiAvailable(?int $tenant = null): bool
    {
        return \App\Services\StudyDeck\Story\GeminiStoryCompleter::available($tenant);
    }

    public function available(?int $tenant = null): bool
    {
        if ((string) config('claude.executor', 'api') === 'cli') {
            // The command-line executor (a development setup): present only if the binary is on the path.
            return (new ExecutableFinder())->find('claude') !== null;
        }

        try {
            return app(AiModelClientFactory::class)->for('content_generation', $tenant)->isConfigured();
        } catch (\Throwable) {
            return false;
        }
    }
}

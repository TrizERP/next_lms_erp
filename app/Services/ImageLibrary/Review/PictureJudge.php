<?php

namespace App\Services\ImageLibrary\Review;

use App\Domain\AI\Configuration\AiModelClientFactory;
use App\Services\ImageLibrary\ImageProcessor;
use InvalidArgumentException;
use Throwable;

/**
 * Looks at a candidate picture beside the topic it was found for and grades how well it would teach that topic (0-3).
 *
 * WHAT IT IS FOR
 * A pre-filter in front of the teachers. The evaluation (docs/image-library/eval/DECISION.md) measured that the word-matching rule
 * alone puts a usable picture in front of a teacher about one time in four; a vision check roughly halves what teachers have to
 * open while keeping almost every usable picture. It is NOT accurate enough to list a picture unseen, so nothing here ever
 * approves anything: a pass means "worth a teacher's time", and labelled diagrams, charts, maps and circuits are read by a person
 * whatever they score.
 *
 * WHICH MODEL
 * Whatever the administrator configured for the AI module `image_library_review` (central AI settings; with none of its own it
 * uses the platform's shared key pool). No provider, model or key is named here or read from the environment. The configured
 * model name is stored with every verdict, because a name like "gemini-flash-latest" is an alias that moves.
 *
 * FAILURE
 * A provider that cannot answer raises PictureJudgeException (outage: true). The caller stops; it must not carry on and list
 * unchecked pictures as if they had passed.
 */
final class PictureJudge implements JudgesPictures
{
    public const MODULE = 'image_library_review';

    /** Bump when the instruction changes: the evaluation's numbers describe one wording only. */
    public const PROMPT_VERSION = 'pj-1';

    /** Longest edge sent to the model. Printed labels stay legible at this size; a 4000 px original adds cost and time, not accuracy. */
    public const MAX_EDGE = 1600;

    /** Seconds one request may take. */
    private const TIMEOUT = 60;

    public function __construct(private readonly AiModelClientFactory $factory)
    {
    }

    /** True when a provider with a usable key is configured for this module. */
    public function isAvailable(): bool
    {
        return $this->factory->for(self::MODULE, $this->tenant())->isConfigured();
    }

    /** The provider and model the next call would use, for a run's own log. */
    public function describe(): string
    {
        $chain = $this->factory->chainFor(self::MODULE, $this->tenant());

        return $chain === [] ? 'none configured' : $chain[0]->provider . ' / ' . ($chain[0]->model ?: 'default model');
    }

    /**
     * @param array{standard?:string,board?:string,subject?:string,topic?:string,concepts?:string|array<int,string>} $context
     *
     * @throws PictureJudgeException
     */
    public function judge(string $bytes, array $context): PictureVerdict
    {
        $client = $this->factory->for(self::MODULE, $this->tenant());
        if (!$client->isConfigured()) {
            throw new PictureJudgeException('No AI provider is configured for the Image Library Picture Check.', true);
        }

        $image = self::prepare($bytes);
        if ($image === null) {
            throw new PictureJudgeException('The picture could not be decoded.', false);
        }

        try {
            $reply = $client->analyzeImage(PictureJudgePrompt::build($context), $image['bytes'], $image['mime'], null, self::TIMEOUT);
        } catch (Throwable $e) {
            throw new PictureJudgeException(mb_substr($e->getMessage(), 0, 200), true, $e);
        }

        if ($reply === null || trim($reply) === '') {
            throw new PictureJudgeException('The model returned nothing.', true);
        }

        try {
            return PictureVerdict::fromReply($reply, $client->defaultModel(), self::PROMPT_VERSION);
        } catch (InvalidArgumentException $e) {
            throw new PictureJudgeException($e->getMessage(), false, $e);
        }
    }

    /**
     * The bytes to send: the original when it is small enough, else a smaller WebP of it.
     *
     * @return array{bytes:string,mime:string}|null null when the picture cannot be decoded
     */
    public static function prepare(string $bytes): ?array
    {
        $info = ImageProcessor::inspect($bytes);
        if ($info === null) {
            return null;
        }

        $smaller = ImageProcessor::rendition($bytes, self::MAX_EDGE, 85);
        if ($smaller !== null) {
            return ['bytes' => $smaller['bytes'], 'mime' => $smaller['mime']];
        }

        return ['bytes' => $bytes, 'mime' => (string) ($info['mime'] ?? 'image/jpeg')];
    }

    /** The picture check always runs as the platform: the shared library is the platform's. */
    private function tenant(): int
    {
        return (int) config('image_library.platform_tenant', 1);
    }
}

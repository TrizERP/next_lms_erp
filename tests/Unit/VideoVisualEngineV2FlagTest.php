<?php

namespace Tests\Unit;

use App\Services\VideoGeneration\VideoRenderer;
use Tests\Support\VideoEngineTestCase;

/**
 * Universal video engine, Phase 2: the visual engine v2 flag only adds token and cue times to the manifest sentences.
 * No database, no network, nothing rendered.
 */
class VideoVisualEngineV2FlagTest extends VideoEngineTestCase
{
    private const TIMING = [
        'text' => 'Three quarters.', 'start' => 0.5, 'end' => 2.0,
        'tokens' => [['i' => 0, 'text' => 'Three', 'start' => 0.5, 'end' => 0.9]],
        'cues' => [['id' => 'a', 'tokenIndex' => 0, 'time' => 0.5]],
    ];

    public function test_flag_defaults_to_off_and_legacy_manifests_get_nothing(): void
    {
        $this->assertFalse((bool) config('video_generation.features.visual_engine_v2'));
        $this->assertSame([], VideoRenderer::visualEngineV2Extras(self::TIMING));
    }

    public function test_flag_on_passes_tokens_and_cues_only(): void
    {
        config(['video_generation.features.visual_engine_v2' => true]);
        $out = VideoRenderer::visualEngineV2Extras(self::TIMING + ['words' => [['word' => 'x']]]);
        $this->assertSame(['tokens', 'cues'], array_keys($out));
        $this->assertSame('a', $out['cues'][0]['id']);
    }

    public function test_flag_on_without_a_token_map_adds_nothing(): void
    {
        config(['video_generation.features.visual_engine_v2' => true]);
        $this->assertSame([], VideoRenderer::visualEngineV2Extras(['text' => 'Hello.', 'start' => 0.0, 'end' => 1.0]));
    }
}

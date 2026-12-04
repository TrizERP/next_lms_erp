<?php

/**
 * Chapter video generation (Teacher Workspace > Video Generation).
 *
 * The video_generation AI module resolves its model and credentials through AI Providers. Voice generation is local and keyless.
 */
return [
    // Off switch for the whole feature: false answers every route with "not enabled" and queues nothing.
    'enabled' => (bool) env('VIDEO_GENERATION_ENABLED', true),

    // Audio, subtitles and posters are project work files; the rendered MP4 is temporary and stored in content_master.
    'work_disk' => env('VIDEO_GENERATION_WORK_DISK', 'local'),
    'work_dir' => 'video-generation',
    // Subtitles are still published as files; video bytes are stored in the database.
    'publish_disk' => env('VIDEO_GENERATION_PUBLISH_DISK', 'digitalocean'),

    // The Remotion package lives in lms_k12/video-engine; point this at its deployed path on the queue worker.
    // ffmpeg and ffprobe are the ones Remotion installs with it, so nothing else has to be installed for them.
    'engine' => [
        'dir' => env('VIDEO_ENGINE_DIR', dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'video-engine'),
        'node' => env('VIDEO_ENGINE_NODE', 'node'),
        // Empty = the Chrome Headless Shell Remotion downloads ("npx remotion browser ensure"); or a Chrome/Chromium executable.
        'browser' => env('VIDEO_ENGINE_BROWSER', ''),
        'concurrency' => (int) env('VIDEO_ENGINE_CONCURRENCY', 2),
        'timeout_seconds' => (int) env('VIDEO_ENGINE_TIMEOUT', 7200),
    ],

    'frame' => ['width' => 1920, 'height' => 1080, 'fps' => 30],

    'plan_timeout_seconds' => (int) env('VIDEO_GENERATION_PLAN_TIMEOUT', 300),

    // The local Indic Tiny TTS package lives in lms_k12/voice-engine and runs on this server's CPU. No paid voice API or key.
    'voice' => [
        'dir' => env('VOICE_ENGINE_DIR', dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'voice-engine'),
        // Python 3.10+ with numpy, onnxruntime and praat-parselmouth (VOICE_ENGINE_DIR/requirements.txt). Empty = its .venv, then PATH.
        'python' => env('VOICE_ENGINE_PYTHON', ''),
        // Empty = VOICE_ENGINE_DIR/models/indic-tiny-tts-english (CC-BY-4.0 weights, not committed: see its README.md).
        'model_dir' => env('VOICE_MODEL_DIR', ''),
        'threads' => (int) env('VOICE_ENGINE_THREADS', 4),
        'timeout_seconds' => (int) env('VOICE_ENGINE_TIMEOUT', 1800),
        // Silence before the first word and after the last word of a scene.
        'lead_ms' => 200,
        'tail_ms' => 700,
        // base_speed gives about 125 words a minute with pauses for each voice; the analysis then slows hard concepts and quickens easy ones.
        'voices' => [
            'en-IN-female' => ['engine' => 'female', 'base_speed' => 0.95, 'label' => 'Indian female teacher'],
            'en-IN-male' => ['engine' => 'male', 'base_speed' => 0.88, 'label' => 'Indian male teacher'],
        ],
    ],
    // Plan size per duration choice: [min scenes, max scenes, seconds per scene on average]. 'auto' is chosen from the concept count.
    'durations' => [
        'concise' => ['minutes' => [6, 10]],
        'standard' => ['minutes' => [10, 16]],
        'detailed' => ['minutes' => [16, 24]],
    ],
    'max_scenes' => 40,

    // Gemini models by role, all on the free tier. Writing (chapter understanding, outline, scenes, narration, repair) starts on the model each
    // key row in AI Providers names (3.8 Flash on the primary key, 3.6 Flash on the secondary) and, when that model's DAILY quota is spent, tries
    // these in order. Checking (the fact check) uses the small models: 3.5 Flash-Lite has a measured 500 requests a day; 3.1 Flash-Lite answered
    // valid JSON when tested. Ids Google does not serve are skipped (config/ai.php unsupported_gemini_models).
    'models' => [
        'write_fallback_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('VIDEO_WRITE_FALLBACK_MODELS', 'gemini-3.8-flash,gemini-3.6-flash,gemini-3.7-flash,gemini-3.5-flash'))))),
        'check_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('VIDEO_CHECK_MODELS', 'gemini-3.5-flash-lite,gemini-3.1-flash-lite'))))),
    ],

    // Own queue name on the existing ai_docs connection: a video worker (queue:work ai_docs --queue=ai-video) never picks up the study-document jobs that wait on ai-docs.
    'queue_connection' => 'ai_docs',
    'queue' => env('VIDEO_GENERATION_QUEUE', 'ai-video'),
    'content_category' => 'Video',
];

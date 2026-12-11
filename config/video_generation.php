<?php

/**
 * Chapter video generation (Teacher Workspace > Video Generation).
 *
 * The video_generation AI module resolves its model and credentials through AI Providers. Voice generation is local and keyless.
 */
return [
    // Off switch for the whole feature: false answers every route with "not enabled" and queues nothing.
    'enabled' => (bool) env('VIDEO_GENERATION_ENABLED', true),

    // Universal video engine, Phase 1. Every flag defaults to off; with all of them off the pipeline behaves exactly as before.
    'features' => [
        // Narration language other than Indian English (the project's `language` option is read only while this is on), with its own voice model.
        'multilingual_voice' => (bool) env('VIDEO_VOICE_MULTILINGUAL_ENABLED', false),
        // Maths in the narration is spoken as words (edu-core) while the subtitles keep the symbols.
        'math_speech' => (bool) env('VIDEO_MATH_SPEECH_ENABLED', false),
        // The plan validator checks maths claims in narration and on-screen text with exact arithmetic (edu-core/bin/math-verify.mjs, run with Node).
        'math_verify' => (bool) env('VIDEO_MATH_VERIFY_ENABLED', false),
        // Universal visual engine v2 (Phase 2): the manifest carries the spoken-token and cue times so scenes can follow the narration word by word.
        // Scenes only use v2 visuals when the plan asks for the scene_v2 template; this flag does not change any legacy scene.
        'visual_engine_v2' => (bool) env('VIDEO_VISUAL_ENGINE_V2_ENABLED', false),
    ],

    // Universal visual engine v2, planner side. A project uses the v2 engine only while features.visual_engine_v2 is on AND its visual style is listed
    // here: style => the drawing modes its scenes may use. Any other style plans and renders as before.
    'visual_engine_v2' => [
        'styles' => [
            'diagram_whiteboard' => ['whiteboard', '2d'],
            'hybrid_2d_3d' => ['whiteboard', '2d', '3d'],
        ],
        // Panels in one scene: more than this and each panel gets too small to read at 1080p.
        'max_panels' => (int) env('VIDEO_V2_MAX_PANELS', 4),
        // Seconds one planner-side engine call (catalogue, check, word binding) may take.
        'timeout_seconds' => (int) env('VIDEO_V2_TIMEOUT', 60),
        // Longest thinking pause a practice question may ask for after its question (milliseconds); other scenes keep the usual 1500.
        'max_think_pause_ms' => (int) env('VIDEO_V2_THINK_PAUSE_MS', 9000),
        // Stage every v2 scene is drawn on (paper, board, dark, plain). "dark" is the cinematic night stage; empty lets the planner choose per scene.
        'background' => (string) env('VIDEO_V2_BACKGROUND', 'dark'),
    ],

    // Seconds the maths checker (one Node process, batched) may take for one validation pass before the plan is validated without it.
    'math_verify_timeout_seconds' => (int) env('VIDEO_MATH_VERIFY_TIMEOUT', 20),

    // The shared maths and language package (lms_k12/edu-core), a sibling of the voice engine by default. Used only while a feature above is on.
    'edu_core_dir' => env('EDU_CORE_DIR', dirname((string) env('VOICE_ENGINE_DIR', dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'voice-engine')) . DIRECTORY_SEPARATOR . 'edu-core'),

    // LOCAL DEVELOPMENT ONLY. A separate Gemini key kept in this machine's .env that replaces the AI Providers key for video planning calls, so a
    // developer never needs the production key or the production APP_KEY. Honoured only when APP_ENV is exactly "local", the switch is on and a
    // key is set; in any other environment it is ignored. Never put a production key here.
    'local_gemini' => [
        'enabled' => (bool) env('VIDEO_LOCAL_GEMINI_ENABLED', false),
        'key' => env('VIDEO_LOCAL_GEMINI_API_KEY'),
    ],

    // Audio, subtitles and posters are project work files; the rendered MP4 is temporary and stored in content_master.
    'work_disk' => env('VIDEO_GENERATION_WORK_DISK', 'local'),
    'work_dir' => 'video-generation',
    // Subtitles are still published as files; video bytes are stored in the database.
    'publish_disk' => env('VIDEO_GENERATION_PUBLISH_DISK', 'digitalocean'),
    // Public base address of the publish disk, written into content_master.url for every stored video (the same CDN host as the rest of the
    // library). Empty = the disk's own URL.
    'publish_url' => env('VIDEO_GENERATION_PUBLISH_URL', 'https://s3-triz.fra1.cdn.digitaloceanspaces.com'),

    // The Remotion package lives in lms_k12/video-engine; point this at its deployed path on the queue worker.
    // ffmpeg and ffprobe are the ones Remotion installs with it, so nothing else has to be installed for them.
    'engine' => [
        'dir' => env('VIDEO_ENGINE_DIR', dirname(base_path()) . DIRECTORY_SEPARATOR . 'lms_k12' . DIRECTORY_SEPARATOR . 'video-engine'),
        'node' => env('VIDEO_ENGINE_NODE', 'node'),
        // Empty = the Chrome Headless Shell Remotion downloads ("npx remotion browser ensure"); or a Chrome/Chromium executable.
        'browser' => env('VIDEO_ENGINE_BROWSER', ''),
        'concurrency' => (int) env('VIDEO_ENGINE_CONCURRENCY', 2),
        'timeout_seconds' => (int) env('VIDEO_ENGINE_TIMEOUT', 7200),
        // The engine's local file server takes a port from this range (reserved with a lock file per render, checked free on IPv4 and IPv6),
        // never Remotion's 3000 default: a Next.js dev server on 3000 once answered a render's audio requests and failed it at 80%.
        'port' => (int) env('VIDEO_ENGINE_PORT', 3410),
        'port_span' => (int) env('VIDEO_ENGINE_PORT_SPAN', 40),
        // Temporary errors (browser crash, dropped local connection, hijacked port) are retried per chunk this many times before the render fails.
        'attempts' => (int) env('VIDEO_ENGINE_ATTEMPTS', 3),
    ],

    // Resumable rendering: every rendered frame is kept as a JPEG under the project's work folder (…/{institute}/{project}/frames/{key}/) so a retry
    // renders only the missing frames. Frames are deleted once the MP4 is stored; abandoned folders after retention_days (php artisan video:sweep-frames).
    'frames' => [
        'retention_days' => (int) env('VIDEO_FRAMES_RETENTION_DAYS', 7),
        'chunk' => (int) env('VIDEO_FRAMES_CHUNK', 600),
        // Conservative size of one 1080p JPEG frame, for the free-space check before a render (measured 200-350 KB).
        'estimated_bytes_per_frame' => (int) env('VIDEO_FRAME_BYTES_ESTIMATE', 400000),
        'min_free_gb' => (float) env('VIDEO_FRAMES_MIN_FREE_GB', 10),
        // Cap on all kept frame folders together; the sweep removes the oldest abandoned ones first when it is exceeded.
        'max_total_gb' => (float) env('VIDEO_FRAMES_MAX_TOTAL_GB', 60),
        // Renders running at once on this host (each uses all the CPU it is given); the others wait for a slot.
        'max_concurrent_renders' => (int) env('VIDEO_MAX_CONCURRENT_RENDERS', 1),
        'slot_wait_seconds' => (int) env('VIDEO_RENDER_SLOT_WAIT', 1800),
    ],

    // Experimental "Cinematic 3D" visual style. Off by default: while false the API rejects the style and the UI hides it; nothing else changes.
    'cinematic_3d' => [
        'enabled' => (bool) env('VIDEO_CINEMATIC_3D_ENABLED', false),
        // Optional Blender 4.5 LTS (EEVEE, lean 1280x720, 12 pictures/s) for the backgrounds of the few scenes of real objects where it looks
        // better. Empty = off: Three.js draws every scene (always the fallback). Started once per video; max_seconds caps its scene time.
        'blender_path' => env('VIDEO_BLENDER_PATH', ''),
        'blender_max_seconds' => (int) env('VIDEO_BLENDER_MAX_SECONDS', 90),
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
        // Model folder per narration language, used only while features.multilingual_voice is on. en-IN falls back to model_dir above (the legacy
        // setting) when empty. Another language needs its own folder: a language without one cannot be spoken and fails with a short message.
        'models' => [
            'en-IN' => env('VOICE_MODEL_DIR', ''),
            'hi-IN' => env('VOICE_MODEL_DIR_HI', ''),
            'gu-IN' => env('VOICE_MODEL_DIR_GU', ''),
        ],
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
        // Voices of other languages, added to the list above only while features.multilingual_voice is on (LocalVoice::voices()). Kept apart so the
        // legacy list stays exactly as it was. Base speeds are a starting point to tune by ear with a native-speaking teacher.
        'language_voices' => [
            'hi-IN-female' => ['engine' => 'female', 'base_speed' => 0.95, 'label' => 'Hindi female teacher'],
            'gu-IN-female' => ['engine' => 'female', 'base_speed' => 0.95, 'label' => 'Gujarati female teacher'],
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

    // Own queue name on its own ai_video connection (see config/queue.php): a video worker (queue:work ai_video --queue=ai-video) never picks up the study-document jobs that wait on ai-docs.
    'queue_connection' => env('VIDEO_GENERATION_QUEUE_CONNECTION', 'ai_video'),
    'queue' => env('VIDEO_GENERATION_QUEUE', 'ai-video'),
    'content_category' => 'Video',
];

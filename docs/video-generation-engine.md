# Chapter video generation: engine and server requirements

Teacher Workspace > Video Generation. Workflow (unchanged): Configure > Plan > Review > Approve > Render > Preview > Publish.

The visual-style selector keeps Animated Visual Explanation, Diagram & Whiteboard, and 2D + 3D Hybrid Explanation, and adds Cinematic Video Explanation. The cinematic option uses an immersive camera-and-light treatment and asks for scene transitions and visual storytelling grounded only in the selected chapter's Curriculum, Textbook, Concept Intelligence, and Learning Objectives.

## How a render works

1. `GenerateVideoPlanJob` writes the plan (`PlanGenerator`), checks it (`PlanValidator`) and fact-checks the claims against the textbook (`FactVerifier`). The project stops at `plan_ready`.
2. A teacher reviews, edits and approves. Approval is refused if a scene uses a visual the engine cannot draw (`PlanValidator::visuals`).
3. `RenderVideoJob` -> `VideoRenderer`: gate, voice (`LocalVoice`, cached per scene), manifest, engine (`EngineBridge` runs `scripts/render.mjs` from `VIDEO_ENGINE_DIR`), subtitles from the real sentence timings, poster. A failure records its stage (`plan`, `voice` or `render`); Retry restarts at that stage and reuses every cached scene.
4. The MP4 is written to a temporary OS file, streamed into `content_master.video_data` (LONGBLOB), then removed. The row stays hidden (`show_hide = 0`) until Publish; subtitles remain on the configured publish disk. Preview and published playback stream database bytes and support HTTP byte ranges.

Normal `content_master` model reads and the broad LMS resource listings exclude `video_data`; only the media endpoint reads it, in 1 MiB chunks.

The Remotion package is maintained in `lms_k12/video-engine/`, separately from the Laravel application. It contains no chapter-specific code: each scene is a catalogue template (`src/templates/registry.ts`) fed by the approved plan. `config/video_visuals.php` lists the same templates; a unit test keeps the two identical. Set `VIDEO_ENGINE_DIR` on the Laravel queue worker to the deployed package path.

## Visual catalogue (17)

concept_intro, process_flow, cycle, comparison, labeled_diagram, whiteboard_sort, model_simplification, cause_effect, experiment_demo, real_life_example, timeline, equation_walkthrough, graph_trend, misconception_fix, knowledge_check, recap, animated_illustration.

An unsupported visual is never replaced by a plain slide. The plan validator reports it (`unsupported_visual`), approval and rendering are refused, and the engine itself exits with code 3 when a manifest names a template it does not have.

## Server requirements (the host that runs the `ai-video` queue worker)

| Need | Detail |
|---|---|
| Node.js | 18 or newer (tested on 24). `VIDEO_ENGINE_NODE` if not on PATH. |
| Engine install | In `VIDEO_ENGINE_DIR`, run `npm ci` then `npx remotion browser ensure` (downloads Chrome Headless Shell, about 130 MB). |
| Linux libraries | The headless browser needs the usual Chromium libraries (libnss3, libatk1.0-0, libatk-bridge2.0-0, libcups2, libdrm2, libxkbcommon0, libxcomposite1, libxdamage1, libxrandr2, libgbm1, libasound2, libpangocairo-1.0-0). |
| ffmpeg / ffprobe | Installed by Remotion (compositor package). Nothing else to install. |
| CPU / RAM | Measured on a 4-core i3 with 12 GB: about 2.2 x real time with 3 workers (2.3 min of video took 5 min). Plan about 3 GB RAM per concurrent worker (`VIDEO_ENGINE_CONCURRENCY`). A 10 minute chapter takes roughly 25 to 45 minutes. |
| Disk | Per project: audio (about 2 MB a minute), subtitles/poster and the shared speech cache (`storage/app/video-generation/cache/audio`). The MP4 is temporary and is not retained under `storage/app`. |
| Queue | `php artisan queue:work ai_video --queue=ai-video --sleep=3 --tries=1 --timeout=7200` (connection `ai_video`, queue `ai-video`; `ai_docs` is the separate study-document queue and never carries video jobs). Restart after deploys. |
| AI provider | Add an active Gemini credential for `ai_module=video_generation` in AI & Intelligence → AI Providers. Video plan calls use the selected module model/key and are logged with `ai_module=video_generation`; before generation, the selected model is checked against that key for text, structured JSON and the plan's output-token requirement. No video-specific API key is read from `.env`. The voice needs no key. |
| Python | 3.10+ with `VOICE_ENGINE_DIR/requirements.txt` (numpy, onnxruntime, praat-parselmouth) and the model weights (about 90 MB). Voice speed on a 4-core CPU: about 8 minutes of audio per minute of compute. |
| Licence | Remotion needs a paid Company License for for-profit organisations with more than 3 employees: https://www.remotion.dev/docs/license (confirm the current terms and price before production). |
| Database | Run both migrations deliberately on the shared database: `php artisan migrate --path=database/migrations/2026_12_02_100000_create_lms_video_projects_table.php` and `php artisan migrate --path=database/migrations/2026_12_02_120000_add_video_data_to_content_master_table.php`. MySQL `max_allowed_packet` must be at least the MP4 size plus 1 MiB; the current 97,753,541-byte file needs at least 98,802,117 bytes. |

After both migrations, move an already-rendered local project video with `php artisan video:store-existing <project-id>`; for the supplied project this is `php artisan video:store-existing 1`. The command deletes the local MP4 only after the database write succeeds.

Check a host with `node "$VIDEO_ENGINE_DIR/scripts/check.mjs"` (prints JSON, exit 0 when ready).

## Voice (free, local, no key)

The local Indic Tiny TTS package is maintained in `lms_k12/voice-engine/` and runs on the Laravel worker (Indian English female and male, ONNX on CPU) with Praat prosody edits. Nothing is sent anywhere and no paid API is used. Set `VOICE_ENGINE_DIR` to the deployed package path. The teacher chooses the voice in the video settings (female is the default); it is saved in the project's `config.voice`.

- `analyze.mjs` decides each sentence's speed, pitch, range, loudness, stressed words and pauses from its text, the concept's difficulty (harder = slower) and the scene's voice direction from the plan. Limits are conservative (`profiles.json`).
- Long compound questions are split into short ones when the plan is written (`NarrationSplitter`), so the teacher approves the split text.
- `render.py` speaks the scenes that are not cached. Cache key = the analysed sentences + voice + base speed + a hash of the engine's own code, so editing one scene re-voices only that scene and a changed engine never reuses old audio.
- Sentence and word times come from the engine's own durations; subtitles (VTT/SRT) and animation beats use them.
- If narration is edited after approval (`reopen-plan`, then Save), the changed scenes are flagged (`plan.revision`), the teacher approves the revised narration, and only those scenes get new voice, subtitles and timings.

Setup: create a Python 3.10+ virtual environment and install `VOICE_ENGINE_DIR/requirements.txt`; put the weights in `VOICE_ENGINE_DIR/models/indic-tiny-tts-english` (CC-BY-4.0; credit IISc LIMMITS/SYSPIN). `VOICE_ENGINE_PYTHON` / `VOICE_MODEL_DIR` override the defaults. `php artisan video:voice <project>` runs only the voice stage.

## Universal video engine, Phase 1 (feature flags, all off by default)

With every flag below off, video generation behaves exactly as before. Turn them on one at a time, in `.env` on the queue worker (and the web server for the plan validator).

| Env | Config (`config/video_generation.php`) | What it does |
|---|---|---|
| `VIDEO_VOICE_MULTILINGUAL_ENABLED` | `features.multilingual_voice` | The project's narration `language` (`en-IN`, `hi-IN`, `gu-IN`) is read and the video is spoken with that language's voice model. While off, the option is ignored and only `en-IN` is accepted. |
| `VIDEO_MATH_SPEECH_ENABLED` | `features.math_speech` | Maths in the narration is spoken as words (edu-core); the subtitles keep the symbols. |
| `VIDEO_MATH_VERIFY_ENABLED` | `features.math_verify` | `PlanValidator` checks every maths claim in the narration, scene title, on-screen text and visual texts with exact arithmetic. |

**Per-language voice models.** `VOICE_MODEL_DIR` stays the English model folder. Add `VOICE_MODEL_DIR_HI` and `VOICE_MODEL_DIR_GU` (`voice.models`). A language with no folder cannot be spoken: the voice step fails with a short message naming the language (for example "The voice model for Hindi (hi-IN) is not installed on this server."). Voices `hi-IN-female` and `gu-IN-female` are listed only while the multilingual flag is on; a project that chose an English voice keeps the same gender in the new language. Hindi and Gujarati wording needs review by a native-speaking teacher before the languages are offered to schools.

**What changes in the voice step.** The "new path" is: multilingual flag on and a language other than `en-IN`, or maths speech on. Only then does `analyze.mjs` get `language` and `features` in its input, the scene cache key include the language, the features and a hash of edu-core, and the stored timings carry the manifest's extra sentence fields (`spoken`, `lang`, `mapping`, `tokens`, `cues`). The legacy input and cache key are not touched. `engineVersion()` also hashes `models.json` and the engine's `lang/` folder when they exist, so deploying the new `render.py` re-voices existing English scenes once.

**edu-core deployment.** `lms_k12/edu-core/` (pure JavaScript, no install step, Node 20+) must be deployed beside the voice engine, or at `EDU_CORE_DIR`, on every host that runs a flagged feature: the queue worker (voice) and the web/queue host that validates plans (maths check). With a feature on and edu-core missing, the voice step fails with a short message, the readiness check lists the problem, and the plan validator skips the maths check (an info note, never a failure). With the flags off edu-core is not needed.

**Maths verification (`MathVerifier`).** Runs `node edu-core/bin/math-verify.mjs` (Node from `VIDEO_ENGINE_NODE`/PATH, the same lookup as the render) with one JSON request batch on stdin and strict JSON back; a timeout (`VIDEO_MATH_VERIFY_TIMEOUT`, 20 s) or a bad answer is a short error and the plan is validated without the maths check. Only a claim that exact arithmetic proves false (`refuted`) becomes a `wrong_maths` error, in plain words, naming the claim and what the exact value is; the generator's repair round then fixes it. `unknown` (for example irrational results) and "not a claim" are never reported. No new plan fields.

### Local development Gemini key

A developer machine cannot read the keys saved in AI Providers: they are encrypted with the APP_KEY of the server that saved them, and that production key must never be copied to a laptop. Use a separate, development-only Gemini key instead:

1. In your own `.env` set `APP_ENV=local`, `VIDEO_LOCAL_GEMINI_ENABLED=true` and `VIDEO_LOCAL_GEMINI_API_KEY=<your development key>`. `.env` and `.env.*` are gitignored (only `.env.example` is tracked).
2. Run `php artisan video:gemini-check`. It refuses to run outside `APP_ENV=local`, shows the key only as a masked preview, lists the models, makes one one-token request on the planning model, and prints the HTTP status class, whether the model is available and a category for a failure (400 invalid key, 403 permission or API disabled, 404 model not found, 429 quota or rate limit). It never prints the key or a response body.
3. Plan a video. The local key replaces the database key lookup for video planning only (`PlanCompleter`); no other AI feature reads it, and it never rotates to database keys.

The local key is ignored unless the environment is exactly `local`, the switch is on and the key is not empty. Production and staging ignore it completely.

If a stored key still starts with `enc:` after lookup, its decryption failed. Video planning no longer sends that ciphertext to Google; it stops with "The stored Gemini key could not be decrypted with this environment's APP_KEY. Use a local development key (VIDEO_LOCAL_GEMINI_ENABLED) or run the planning on the server where the key was saved."

## Sample

`php artisan video:sample <project> --scenes=s3,s7,s9 --dry-run` checks the engine, the visuals and the number of speech calls. Without `--dry-run` it renders only those scenes (burned-in subtitles unless `--no-captions`) into `storage/app/video-generation/<school>/<project>/sample-*/`. It never changes the project, the plan or `content_master`.

## Limits

- Fact checking is a language-model check of a language-model script. A "supported" verdict is kept only when its quote is found in the textbook; everything else needs a teacher.
- Curriculum alignment is by learning-outcome codes. If the curriculum document has no passage matching the chapter, its wording is not checked.
- Illustrations are built from a fixed glyph set by keyword; a label with no matching glyph gets a neutral shape with its initial, not a wrong picture.

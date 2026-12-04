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
| Queue | `php artisan queue:work ai_docs --queue=ai-video --sleep=3 --tries=1 --timeout=7200`. Restart after deploys. |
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

## Sample

`php artisan video:sample <project> --scenes=s3,s7,s9 --dry-run` checks the engine, the visuals and the number of speech calls. Without `--dry-run` it renders only those scenes (burned-in subtitles unless `--no-captions`) into `storage/app/video-generation/<school>/<project>/sample-*/`. It never changes the project, the plan or `content_master`.

## Limits

- Fact checking is a language-model check of a language-model script. A "supported" verdict is kept only when its quote is found in the textbook; everything else needs a teacher.
- Curriculum alignment is by learning-outcome codes. If the curriculum document has no passage matching the chapter, its wording is not checked.
- Illustrations are built from a fixed glyph set by keyword; a label with no matching glyph gets a neutral shape with its initial, not a wrong picture.

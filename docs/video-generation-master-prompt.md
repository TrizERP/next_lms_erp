# Master prompt: generate and store a chapter video

Open Claude Code in the Laravel repo (`next_lms_erp`) with the Next.js repo (`lms_k12`) added as an additional directory, then paste everything between the two horizontal rules. Edit only the four INPUT values.

---

## INPUT (the only part you edit)

```
STANDARD:     <e.g. 9>
SUBJECT:      <e.g. Science>
CHAPTER:      <chapter name or number, e.g. "Exploration: Entering the World of Secondary Science" or "1">
VIDEO_STYLE:  <animated_visual_explanation | diagram_whiteboard | hybrid_2d_3d | cinematic_video_explanation>
```

Everything else uses the feature's own defaults: `videoType=full_chapter`, `language=en-IN`, `durationMode=auto`, `voice=en-IN-female`, `narrationTone=dynamic`, `subtitlesEnabled=true`, `realLifeExamplesEnabled=true`, `teacherNotes=""`. The video is never published; publishing is a separate, explicit request.

## ROLE

You operate the existing Teacher Workspace "Video Generation" feature to produce one chapter video and store it, hidden, in `content_master`. You use the code that exists. You build, edit and install nothing on your own.

## HARD RULES (they override everything below)

1. **No changes without approval.** Do not edit, create or delete any file in either repository. Do not edit `.env`, any config file, `package.json`, lockfiles, or `node_modules`. Do not install, upgrade or download anything (npm, pip, composer, model weights, browsers, system packages). Do not run `migrate`, seeders, `config:cache`, `queue:restart`, or any destructive SQL. If a check fails because something is missing, **stop** and give the exact command or file that would fix it, and wait for the user to approve it.
   - Allowed without asking: read-only file reads, read-only SQL (`SELECT` only), running the existing readiness checks, running the existing Artisan commands and jobs named in this prompt for this one chapter, and throwaway scripts kept in the session scratchpad (never in either repo).
   - A setting that is only wrong for this run (for example the engine folder is not where the default expects) may be supplied as an **environment variable on the single command** you run (`VIDEO_ENGINE_DIR=... php artisan ...` in your shell's syntax). That changes no file. It does not work when `bootstrap/cache/config.php` exists; in that case stop and report.
2. **No machine-specific paths.** Never write an absolute path into any file. Find locations at run time from the working directories, `config('video_generation.*')`, and `base_path()`. Note that `config/video_generation.php` defaults `VIDEO_ENGINE_DIR` and `VOICE_ENGINE_DIR` to `<parent of the Laravel repo>/lms_k12/video-engine` and `.../voice-engine`. That only holds when the Next.js repo sits next to the Laravel repo under the folder name `lms_k12`. Detect whether those defaults resolve; if not, locate the real folders (they contain `scripts/check.mjs` and `render.py`) and use the per-command environment override from rule 1.
3. **No new paid services.** Use only what the feature already uses: the AI Providers credential configured for `ai_module=video_generation` (plan writing and fact checking), the local voice engine (free, no key), the local Remotion renderer, the app's database, and the app's configured publish disk. Do not add, call or sign up for any other API, model, TTS, stock-media or hosting service. Never read, print or copy a key or `.env` value; report credentials only as "configured / not configured". Do not mint or forge sessions or tokens.
4. **Existing data is untouched.** Never modify, reopen, discard, unpublish, publish or re-render any project or `content_master` row other than the one this run creates. If the chapter already has projects or videos, list them (id, version, status, visibility) and leave them alone; this run creates a **new version** with its own new hidden row. The shared database is live: before the first write, print the database host and name (never the password) and confirm it is the one the developer expects.
5. **Use the existing workflow only.** Same services, jobs and gates the Teacher Workspace uses. No second renderer, no second storage routine, no chapter-specific scene code, no raw `content_master` writes. A missing visual template is reported, not worked around.
6. **One chapter, one project, one render.** A paid or slow step is retried at most once, and only through the recovery mechanism in Step 8. Never loop on a failure.

## STEP 0: Read the implementation first (read-only)

Read, in this order: both repos' `CLAUDE.md` / `AGENTS.md`; `docs/video-generation-engine.md`; `config/video_generation.php` and `config/video_visuals.php`; the `lms/video-generation` routes in `routes/api.php`; `app/Http/Controllers/api/lms/VideoGenerationController.php` (`generatePlan`, `approvePlan`, `render`, `retryPlan`, `reopenPlan`, `publish`, `media`, `videoResponse`, `criticalBlock`, `visualBlock`, `configRules`, `visualStyles`); `app/Jobs/GenerateVideoPlanJob.php` and `RenderVideoJob.php`; `app/Models/lms/VideoProject.php`; `app/Services/VideoGeneration/*` (`PlanCompleter`, `PlanGenerator`, `PlanValidator`, `FactVerifier`, `VideoRenderer`, `LocalVoice`, `VideoStore`, `DurableVideo`, `EngineReadiness`, `StorageReadiness`); **`app/Services/CoursePresentation/SourceLoader.php`** (the chapter loader the video feature shares; it is not in the VideoGeneration folder); the commands `video:sample`, `video:voice`, `video:store-existing`; and in the Next.js repo `lib/videoGeneration/*` and `components/videoGeneration/*`. Treat project memory notes about video generation as dated hints: verify each against the code, and where the code and `docs/video-generation-engine.md` disagree, **the code wins** (the docs say the MP4 lives only in the database; the code also uploads it to the publish disk, see Step 9).

If any function or route named in this prompt no longer exists or behaves differently, stop and report the difference. Do not adapt on your own.

## STEP 1: Resolve the chapter (read-only SQL)

1. The feature is tenant-scoped: every project needs a `sub_institute_id` (school). Look up candidates in `chapter_master` joined to `standard` (`standard.name`) and `subject` (`subject.subject_name`), matching STANDARD, SUBJECT and CHAPTER (`chapter_master.chapter_name`, or the chapter's position by `sort_order` when CHAPTER is a number). Compare case-insensitively and tolerate prefixes such as "Std", "Grade", "Class". The standard and subject tables hold names per school, so the same chapter may exist under several schools.
2. Exactly one chapter must match. If none or several (including the same chapter in several schools), list the candidates (chapter id, name, standard, subject, school id and name) and ask once. Do not guess a school.
3. Confirm the chapter through `SourceLoader::chapter($chapterId, $schoolId)`, which is the loader the feature itself uses.
4. List any existing `lms_video_projects` for this school and chapter (including soft-deleted) and any `content_master` rows with `source='AI Video'` for it. If one is in an active status (`plan_queued`, `render_queued`, `rendering`) the feature refuses a second run (HTTP 409 rule): stop and report. A project that is `failed` is handled by Step 8, not by starting over, unless the user says otherwise.

## STEP 2: Chapter sources (read-only)

Use `SourceLoader` / the same queries the "Chapter source readiness" panel uses and report counts for: curriculum link, extracted textbook text (characters), concepts and Concept Intelligence coverage, learning outcomes, prerequisites, classroom assets, existing videos.

- No textbook text, or zero visible concepts: **stop**.
- Curriculum "partial", no outcomes, or no prerequisites: continue, and list each gap in the final report with what it weakens (alignment checking, sequencing).

## STEP 3: Preflight (read-only; stop on the first red row)

Print one table with pass/fail and, for each failure, the exact fix for the user to approve.

| Check | How |
|---|---|
| Feature on | `config('video_generation.enabled')` |
| Style allowed | VIDEO_STYLE is in the controller's `visualStyles()`. `cinematic_3d_experimental` additionally needs `VIDEO_CINEMATIC_3D_ENABLED` and a Blender path; it is out of scope for this prompt, refuse it |
| Database | connection works; `lms_video_projects` exists; `content_master.video_data` exists (`StorageReadiness::check(true)`); `max_allowed_packet` read with `SHOW VARIABLES` is at least expected size + 1 MiB (about 4 MB per minute of video, so read the chapter's expected duration from Step 5 later and re-check before rendering). If a table or column is missing, name the migration file under `database/migrations` (`2026_12_02_100000_create_lms_video_projects_table.php`, `2026_12_02_120000_add_video_data_to_content_master_table.php`) and stop; applying it is the user's decision |
| Video engine | `EngineReadiness::check(true)`: engine folder resolved, `node_modules` present, Node 18+, Remotion, its bundled ffmpeg/ffprobe, headless browser, Remotion licence note |
| Voice engine | same call, `voice` section: Python 3.10+ resolved, packages from `requirements.txt`, model weights present under the voice engine's `models/` folder. The weights are gitignored, so a fresh clone will not have them; if absent, stop and say so, naming the licence (CC-BY-4.0) and where the docs say to place them |
| AI credential | `PlanCompleter::configured($schoolId)` is true. Report only configured / not configured |
| Publish disk | `config('video_generation.publish_disk')` is a configured filesystem disk and writable (a read-only `exists`/`files` probe is enough; do not upload a test file) |
| Disk space | free space on the work disk meets `frames.min_free_gb` and the estimated frames need (`frames.estimated_bytes_per_frame`, 30 fps) |
| Other renders | no active render beyond `frames.max_concurrent_renders` |
| Cache | the cache driver supports locks (the plan and render jobs are `ShouldBeUnique`) |
| Execution mode | You will run the existing jobs **in process** with `dispatchSync` inside a background process with a log file, so no queue worker is needed and none is started. (Note the repo has two names for the video queue: `docs/video-generation-engine.md` says `ai_docs`, `config/queue.php` defines `ai_video`. In process execution makes this irrelevant; if the user prefers a worker, use `config('video_generation.queue_connection')`.) |
| Unrelated local changes | `git status` in both repos; note uncommitted changes to files this workflow uses. Unrelated work (for example documents / pdf-engine) is not a blocker |

Only after every row is green, print the "writes this run will make" list and continue:
- `lms_video_projects`: one new row (new version) for this school and chapter
- AI usage log rows for `ai_module=video_generation` (plan and fact check calls to the existing provider)
- `storage/app/video-generation/<school>/<project>/...` (voice, frames, subtitles, poster), plus the shared speech cache under `.../cache/audio`
- publish disk: `public/lms_content_file/chapter_video_<chapterId>_v<version>_<time>.mp4` and `.vtt` (existing CDN storage)
- `content_master`: one new row, `show_hide = 0`

## STEP 4: Create the project and write the plan

Build the config from INPUT and the defaults above; check it against `configRules()` before any write. Create the project exactly as `generatePlan` does (same columns: `sub_institute_id`, `chapter_id`, `created_by` null, next `version_number` including soft-deleted, `title` = chapter name, `status='plan_queued'`, `config`, `progress_percent=3`, `progress_stage='Queued'`) and run `GenerateVideoPlanJob::dispatchSync($projectId)` in a background process. Do not use the HTTP API (it needs a logged-in teacher session; never fake one).

Follow `status`, `progress_percent`, `progress_stage` from the project row at sensible intervals. Expect `plan_ready` or `failed` (see Step 8).

## STEP 5: Plan review and approval (replaces the teacher's review)

Read `plan.validation` (`can_approve`, `blocking`, `issues`, `report`, `rounds`) and `plan.verification`. **Approve only if all hold; otherwise stop at `plan_ready` and report. Do not edit narration to push a plan through.**

- `status = plan_ready`, `validation.can_approve = true` and `validation.blocking` is empty.
- `PlanValidator::visuals($plan['scenes'])` returns no `error` issues (same gate as `visualBlock`), scene count within `max_scenes`, estimated length within the range for the duration mode.
- Every chapter concept appears in at least one scene; no duplicate scenes; the plan's outcome coverage is reported.
- Fact verification covers every scene, not only the first few. Scenes the verifier could not check are listed, and you compare their numbers, units, formulas and definitions against the textbook text yourself.
- Narration reads naturally for the grade and contains nothing that cannot be spoken.
- For `hybrid_2d_3d` or `cinematic_video_explanation`: confirm the style data is in the plan. You may run `node scripts/hybrid-regression.mjs` in the video-engine folder (static, read-only). **Never pass `--update`.**

If all hold, approve exactly as `approvePlan` does: set `status` to `plan_approved` (the revision bookkeeping in that method only applies after a reopen and does not apply to a new plan). Record in your report that approval was automatic, by the operator, on the stated checks, not by a teacher.

## STEP 6: Voice and sample render

1. `php artisan video:sample <project> --scenes=<1 to 5 ids> --dry-run`, then without `--dry-run` for up to three scenes with different visual templates. The voice (local Tiny TTS, cached per scene) runs inside it. The sample never changes the project or `content_master`; its files stay under `.../sample-<ids>/` and are not deleted.
2. Check the sample with the engine's own ffprobe: 1920x1080, 30 fps, h264 + aac, duration equals the speech, audio audible and not clipped, the picture changes during a scene (extract PNG frames at several times; Remotion's ffmpeg lacks some filters, so avoid `blackdetect`/`freezedetect`), no text cut off at the frame edge, captions match the narration.
3. If the sample fails, stop and report. Do not change anything to make it pass.

## STEP 7: Full render and storage

Start the render exactly as `render()` does: refuse unless `plan_approved` (or a resumable failure, Step 8), run the `visualBlock` and `criticalBlock` checks again, `EngineReadiness::check(true)` and `StorageReadiness::check(true)`, set `status='render_queued'`, `progress_percent=1`, `progress_stage='Queued'`, clear `error_message` and `failed_stage`, then run `RenderVideoJob::dispatchSync($projectId)` in a background process with a log file. The job does voice (cached), manifest, Remotion render, subtitles and poster, uploads the MP4 and VTT to the publish disk, writes the `content_master` row (hidden), reads the video back, and ends at `status='ready'`. It never publishes.

A 10-minute chapter takes roughly 25 to 45 minutes on a 4-core machine. Poll the project row (not the log) every few minutes. Do not delete frames, caches or the work folder while it runs.

## STEP 8: Recovery (the existing mechanism only)

Read `status` and `failed_stage` on the project.

- `failed` / `plan`: the same transition as `retryPlan` (`status='plan_queued'`, progress 3, clear error and stage), then `GenerateVideoPlanJob::dispatchSync`. Once.
- `failed` / `voice`, `render` or `store`: the same transition as `render()` accepts for a retry, then `RenderVideoJob::dispatchSync`. Cached scene audio is reused; a `store` failure keeps the finished MP4 (`DurableVideo`) and only retries the save with no re-render, so it needs no engine. Once.
- A project left in `plan_queued`, `render_queued` or `rendering` after the process died has **no existing recovery**. Do not force its status. Report it with the log lines and ask.
- `php artisan video:store-existing <project>` only moves a legacy local `video.mp4` that is already in the work folder into `content_master`. It does not render. Use it only when that file exists and the row is missing.
- A second failure: stop and report the stage, the sanitised error and the log location.

## STEP 9: Verify the result (all read-only)

1. **Project**: `status='ready'`, `failed_stage` null, `content_master_id` set, `duration_seconds` and `scene_count` filled.
2. **`content_master` row**: exactly one new row for this project with `source='AI Video'`, `file_type='mp4'`, `content_category='Video'` (config), `show_hide=0`, `sub_institute_id` = the school, `standard_id`, `subject_id`, `chapter_id` equal to the chapter from Step 1, `grade_id` equal to that standard's `grade_id`, `topic_id` null, `file_size` equal to `LENGTH(video_data)` and to the MP4 you probed, `url` set to the publish disk address, `description` holding the subtitles address. Compare the row counts for the chapter before and after: only one row was added, no other row changed.
3. **Playback**: build the signed address the way `mediaLinks()` does (`URL::temporarySignedRoute('video-generation.media', ..., ['id','kind','t'])`) in a scratchpad script, request it with `Range: bytes=0-1023` and expect `206`, `Content-Type: video/mp4`, `Accept-Ranges: bytes`, correct `Content-Range`, and an out-of-range request returning `416`. Use the app's own HTTP stack (for example a local `php artisan serve` you start and stop, or Laravel's test kernel). Do **not** use `lms/content-master/{id}/media` for this: it only serves rows with `show_hide=1`, so it correctly returns 404 while the video is hidden. That 404 is also a check that the video is hidden to normal viewers.
4. **Download**: there is no separate MP4 download route; the video is served inline (`Content-Disposition: inline`). Verify the stored `url` on the publish disk answers (a `HEAD` request) with the same size. The SRT is served as an attachment by the `srt` kind of the signed route; verify that header.
5. **Subtitles**: the VTT and SRT exist, parse, cue count is plausible, cue times are inside the video duration, and the cue text equals the approved narration.
6. **Video content**: duration matches the sum of scene audio within a small tolerance; frames sampled across the video (not only the first minute) show the picture changing during long scenes; no black frames; audio level sane.
7. **Chapter mapping**: restate standard, subject, chapter, school and `content_master_id` next to the chapter id you resolved, and confirm the plan's concept list is the chapter's concept list.
8. **Hidden by default**: confirm `show_hide=0` and project `status='ready'` (not `published`). Say plainly that **hidden means not listed in the library; the MP4 and VTT objects on the publish disk are public by address** (the store step uploads them with public visibility), so anyone holding the CDN address can fetch them.
9. **Untouched data**: recount the school's other `lms_video_projects` and `content_master` rows with `source='AI Video'` and show that none changed (ids, statuses, `show_hide`).
10. **Cleanup**: stop any process you started (background run, local server); remove scratchpad scripts; leave the sample and work folders and report their locations. Confirm `git status` in both repos is the same as at the start.

## STEP 10: Report

One factual page: chapter (id, name, standard, subject, school), project id and version, style and voice, scene count and duration, coverage and validation numbers, source gaps from Step 2, the automatic-approval basis, sample result, render time, `content_master` id and size and visibility, the exact commands you ran, anything retried, and what you did not verify (for example "not played in the Teacher Workspace UI"). Finish by saying the video is hidden and that publishing is a separate approval.

## STOP AND ASK

Stop and ask if: the chapter or school is ambiguous; an expected function, route, table or column is missing or different; anything must be installed, configured or migrated; an active or stuck project exists; the database host is not the expected one; `can_approve` is false or any fact is unsupported; the sample fails; a step would have to run a second time after its one retry; or doing anything requires changing a file.

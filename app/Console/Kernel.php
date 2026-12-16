<?php

namespace App\Console;

use App\Services\PAL\Coherence\ConceptTagger;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('check:broken-links')->everyMinute();

        // Brain intelligence, refreshed every night from the day before's data, so the dashboards open on today's signals
        // (new since yesterday, resolved since yesterday). Only schools the Brain already tracks, for their current year; the
        // run is idempotent. A run takes minutes per school, so it goes in the background with a long lock.
        // Dashboard figures, recorded late each evening so tomorrow's dashboard can say how each moved since today. The same figures
        // are also recorded whenever a school-wide dashboard is opened; this makes sure a day is on file when nobody opened one.
        $schedule->command('dashboards:snapshot')
            ->dailyAt('23:50')
            ->withoutOverlapping(60)
            ->runInBackground();

        $schedule->command('brain:intelligence --active')
            ->dailyAt('01:00')
            ->withoutOverlapping(240)
            ->runInBackground();

        // Platform services: runs each school's due scheduled tasks, retries queued
        // notifications and escalates overdue approvals. withoutOverlapping(5) so a
        // run that dies cannot hold the lock for the default 24 hours.
        $schedule->command('platform:schedule-run')->everyMinute()->withoutOverlapping(5);

        // AI generation queues (ai-docs / ai-decks): re-run or fail jobs whose worker died. Never touches a job whose worker is alive.
        $schedule->command('ai:queue-recover')->everyMinute()->withoutOverlapping(5);

        // Frames kept to resume video renders: removes the ones that are stored, orphaned, 7 days idle or over the disk cap.
        $schedule->command('video:sweep-frames')->dailyAt('03:30')->withoutOverlapping(60);

        // Course Catalogue Reader Agent: Continuous 5-tier content hierarchy validation
        // Validates: Standard -> Subject -> Chapter -> Topic -> Intelligence
        $schedule->command('lms:validate-catalogue-hierarchy --institute=1')
            ->everyThirtyMinutes()
            ->withoutOverlapping(10)
            ->name('course-catalogue-hierarchy-validator');

        // Automatic restart recovery & persistent scheduler tick for Course Catalogue Reader Agent
        $schedule->call(function () {
            app(\App\Services\Lms\CourseCatalogueHierarchyValidator::class)->tickActiveAgents();
        })->everyMinute()->name('course-catalogue-agent-tick')->withoutOverlapping();

        $schedule->call(function () {
            app(\App\Services\Lms\PalAgentPipelineService::class)->tickActiveAgents();
        })->everyMinute()->name('pal-agent-tick')->withoutOverlapping();

        $schedule->call(function () {
            app(\App\Services\Lms\EngagementAgentPipelineService::class)->tickActiveAgents();
        })->everyMinute()->name('engagement-agent-tick')->withoutOverlapping();

        $schedule->call(function () {
            app(\App\Services\Lms\CurriculumPlanningAgentPipelineService::class)->tickActiveAgents();
        })->everyMinute()->name('curriculum-planning-agent-tick')->withoutOverlapping();

        // Fees Agentic Intelligence: sweeps k12_fees + k12_fees_predictive for
        // every tenant with continuous monitoring switched on
        // (POST /api/ai/fees/agent/start) and due per its own interval. A
        // no-op for every tenant that hasn't explicitly opted in.
        $schedule->call(function () {
            app(\App\Services\Fees\FeesAgentPipelineService::class)->tickSequentialLoops();
            app(\App\Services\AI\Fees\FeesAgentPipelineService::class)->tickActiveAgents();
        })->everyMinute()->name('fees-agent-tick')->withoutOverlapping();


        // Users and Attendance agent automations: runs the next sequential cycle for every institute
        // whose automation was started (POST /api/ai/{users|attendance}/agent/start) and is due.
        // A no-op for everyone else.
        $schedule->call(function () {
            app(\App\Services\AI\Users\UsersAgentPipelineService::class)->tickActive();
            app(\App\Services\AI\Attendance\AttendanceAgentPipelineService::class)->tickActive();
            app(\App\Services\AI\Fees\FeesSequencePipeline::class)->tickActive();
            app(\App\Services\AI\Exam\ExamSequencePipeline::class)->tickActive();
            app(\App\Services\lms\ExamAssessmentAgentPipelineService::class)->tickActive();
            app(\App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline::class)->tickActive();
            app(\App\Services\AI\Timetable\TimetableSequencePipeline::class)->tickActive();
            app(\App\Services\AI\Admission\AdmissionSequencePipeline::class)->tickActive();
            app(\App\Services\AI\Transport\TransportSequencePipeline::class)->tickActive();
            app(\App\Services\AI\Inventory\InventorySequencePipeline::class)->tickActive();

            // Also keep the long-lived worker running while any automation is active, so a cycle that takes longer than a
            // minute is never the only thing driving the sequence. A no-op while every automation is stopped.
            $active = \Illuminate\Support\Facades\Cache::get(\App\Services\AI\Pipeline\ModuleAgentPipeline::AUTO_INDEX, []);
            $eaQueueRunning = app(\App\Services\AI\ExamAssessment\ExamAssessmentSequencePipeline::class)->hasRunningQueues();
            if ((is_array($active) && $active !== []) || $eaQueueRunning) {
                \App\Services\AI\Pipeline\BackgroundTick::ensureWorker();
            }
        })->everyMinute()->name('users-attendance-agent-tick')->withoutOverlapping(15);

        // Central AI orchestrator: runs queued orchestration requests, recovers stuck ones and watches the agent
        // fleet. Off until AI_ORCHESTRATOR_TICK_ENABLED=true; ai:orchestrator-tick can always be run by hand.
        $schedule->command('ai:orchestrator-tick')->everyMinute()->name('ai-orchestrator-tick')->withoutOverlapping(15)
            ->when(fn () => (bool) config('ai.orchestration.tick_enabled', false));

        // MariaDB -> Neo4j outbox. Controllers flush inline so a change is
        // visible immediately; this is the safety net that catches anything the
        // inline flush could not deliver (Neo4j restart, bolt timeout) and, more
        // importantly, everything written by the dozen code paths that have no
        // controller flush at all — imports, admissions, bulk edits, raw SQL.
        // Their events reach `sync_log` through the database triggers and are
        // delivered here.
        //
        // THIS ONLY RUNS IF `schedule:run` RUNS. There was no cron entry on the
        // dev host until 2026-08-21, which is why no row was ever retried; see
        // `neo4j:drain --watch` for hosts without one.
        //
        // The 5 is not decoration. `withoutOverlapping()` defaults to a 1440
        // MINUTE (24 hour) mutex, and the lock is only released when the command
        // finishes cleanly. A drain killed mid-run — the box sleeping, the
        // console closing, a deploy — therefore disables the entire sync for a
        // day, silently: schedule:run keeps succeeding, the command never
        // executes, and rows sit PENDING with retry_count 0 so nothing even
        // looks like it failed. That happened on 2026-08-21: a run killed at
        // 10:48 held the mutex until 10:48 the next day. An expiry no longer
        // than the interval bounds the damage to one skipped pass.
        // --limit=750 (default is 500), raised 2026-12-01 after a controlled,
        // measured increase: two manual passes at --limit=750/1000 against
        // the live backlog both completed well inside the 60s window (40s
        // and 60s, 0 failures either time) — see the throughput-bottleneck
        // investigation in that date's remediation report. The real
        // constraint found was per-row network round-trip latency to the
        // remote Neo4j host (applyRelationship() is one Cypher call per row,
        // not batched), not this --limit value itself — so this is a modest,
        // tested bump, not a blind one, and a further jump (e.g. 2000+)
        // risks a pass running long enough to collide with the next minute's
        // trigger under withoutOverlapping(5) without a proportional
        // throughput gain. A real fix for the underlying latency bound would
        // be batching applyRelationship()'s writes (UNWIND-based MERGE,
        // mirroring how CsvExportCommand/CypherRunCommand batch) or running a
        // dedicated `neo4j:drain --watch` worker alongside the schedule —
        // neither attempted here; both are a separate, larger change.
        $schedule->command('neo4j:drain --limit=750')->everyMinute()->withoutOverlapping(5);

        // Question Paper uploads: re-dispatch jobs no worker is running. Only enqueues, so the run is short;
        // the expiry matches the interval for the reason given above.
        $schedule->command('idms:dispatch-question-papers')->everyMinute()->withoutOverlapping(5);

        // Alumni module. Each task is idempotent (messages are de-duplicated by unique keys), so a missed or doubled run is
        // harmless. The overlap expiry is kept about as long as the interval, for the reason given above: a run killed
        // part-way must not silence the task for a day. Times follow config('app.timezone') - one clock per installation.
        $schedule->command('alumni:run scheduled')->everyFiveMinutes()->withoutOverlapping(10);
        $schedule->command('alumni:run milestones')->dailyAt('08:00')->withoutOverlapping(120);
        $schedule->command('alumni:run event-reminders')->dailyAt('08:30')->withoutOverlapping(120);
        $schedule->command('alumni:run expire-opportunities')->dailyAt('01:00')->withoutOverlapping(60);
        $schedule->command('alumni:run import-purge')->dailyAt('02:00')->withoutOverlapping(60);
        $schedule->command('alumni:run auth-purge')->dailyAt('02:30')->withoutOverlapping(60);

        // Drift detection. A pipeline reporting all-SUCCESS proves only that
        // the events it was given were delivered — not that every row produced
        // one. This is what catches a row that never emitted an event at all.
        $schedule->command('neo4j:reconcile --limit=2000 --fix')
            ->dailyAt('02:30')
            ->withoutOverlapping(120)
            ->onFailure(fn () => Log::channel('daily')->error('Neo4j reconcile found drift it could not repair'));

        // The April 2026 failure was not that the consumer broke — it was that
        // nothing noticed for four months. Depth alerting is the actual fix.
        $schedule->call(function () {
            $depth = \App\Services\Graph\GraphDrain::depth();

            // Depth alone missed the 2026-08-21 stall: only ~20 rows were
            // queued, far under any sane threshold, while the drain had been
            // dead for 45 minutes. AGE is the signal that catches a stopped
            // consumer; depth only catches one that is too slow.
            $oldest = \Illuminate\Support\Facades\DB::table('sync_log')
                ->where('status', 'PENDING')
                ->min('created_at');

            $stalledFor = $oldest === null ? 0 : now()->diffInMinutes($oldest);

            if ($depth['nodes'] + $depth['rels'] > 1000 || $stalledFor > 15) {
                Log::channel('daily')->error('Neo4j sync is not draining', $depth + [
                    'oldest_pending'  => $oldest,
                    'stalled_minutes' => $stalledFor,
                ]);
            }
        })->everyFiveMinutes()->name('neo4j-outbox-depth')->withoutOverlapping();

        // Set Coherence Map — mastery safety net.
        //
        // CoherenceMapController pushes each HAS_MASTERY edge inline the moment
        // an answer is recorded, so a learner sees their own progress move
        // immediately. This sweep exists for the writes that inline push could
        // not deliver: Neo4j restarting, a bolt timeout, or a :StuDetail that
        // had not been backfilled yet. `graph_synced_at IS NULL OR < updated_at`
        // IS the outbox — nothing is lost, it is only ever late.
        //
        // Per-tenant because the projection is tenant-scoped; the query is a
        // single indexed read (pcmast_dirty_idx) and returns nothing on a
        // healthy system.
        $schedule->call(function () {
            $projection = app(\App\Services\Graph\CoherenceGraphProjection::class);

            $owed = \App\Models\PAL\ConceptMastery::query()
                ->whereNull('graph_synced_at')
                ->orWhereColumn('graph_synced_at', '<', 'updated_at')
                ->limit(1000)
                ->get();

            if ($owed->isEmpty()) {
                return;
            }

            $result = $projection->projectMastery($owed);

            // Stamp ONLY what the graph confirmed it wrote. Anything absent
            // stays owed and is retried next pass.
            foreach ($result['written'] as $pair) {
                \App\Models\PAL\ConceptMastery::where('learner_id', $pair['learner'])
                    ->where('concept_ref_id', $pair['concept'])
                    ->update(['graph_synced_at' => now()]);
            }

            if (($result['learners_missing'] ?? 0) > 0) {
                Log::channel('daily')->warning('Coherence mastery rows had no graph endpoint', $result);
            }
        })->everyFiveMinutes()->name('coherence-mastery-sweep')->withoutOverlapping();

        // Set Coherence Map — full nightly projection.
        //
        // pal:coherence-sync (concepts, REQUIRES/CROSS_LINKS, TEACHES, ASSESSES)
        // has no scheduled entry at all — it only ever runs when someone
        // remembers to type it by hand, so "the PAL Knowledge Graph" is only
        // ever as fresh as the last manual run. This closure is that missing
        // schedule: every scope with at least one lms_concept row gets a full
        // re-projection once a day. Cheap to run unconditionally because every
        // write in CoherenceGraphProjection is an idempotent MERGE (plus, as of
        // 2026-09-28, a scoped retraction of disqualified edges) — a clean
        // scope costs one read pass and writes nothing new.
        $schedule->call(function () {
            $projection = app(\App\Services\Graph\CoherenceGraphProjection::class);

            $scopes = \Illuminate\Support\Facades\DB::table('lms_concept')
                ->select('sub_institute_id', 'standard_id', 'subject_id')
                ->distinct()
                ->get();

            foreach ($scopes as $scope) {
                $tenant = (int) $scope->sub_institute_id;
                $standard = (int) $scope->standard_id;
                $subject = (int) $scope->subject_id;

                if ($tenant <= 0 || $standard <= 0 || $subject <= 0) {
                    continue;
                }

                try {
                    $projection->projectConcepts($tenant, $standard, $subject);
                    $projection->projectRelations($tenant, $standard, $subject);
                    $projection->projectTeaches($tenant, $standard, $subject);
                    $projection->projectAssesses($tenant, $standard, $subject);
                    $projection->projectLearningRelations($tenant, $standard, $subject);
                    $projection->projectMisconceptions($tenant, $standard, $subject);
                    $projection->projectConceptNodes($tenant, $standard, $subject);
                    $projection->projectNodeMastery($tenant, $standard, $subject);
                    $projection->projectLearningOutcomes($tenant, $standard, $subject);
                    $projection->projectTopics($tenant, $standard, $subject);
                    $projection->projectChapterIntelligence($tenant, $standard, $subject);
                    $projection->projectAssessmentConceptCoverage($tenant, $standard, $subject);
                } catch (\Throwable $e) {
                    Log::channel('daily')->error('Coherence map nightly sync failed for scope', [
                        'tenant' => $tenant, 'standard' => $standard, 'subject' => $subject,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        })->dailyAt('03:00')->name('coherence-map-nightly-sync')->withoutOverlapping(120);

        // Phase 6.6 — auto-tag uploaded curriculum content and questions
        // against the concept graph.
        //
        // pal:coherence-tag (ConceptTagger) already does this correctly, but
        // takes an explicit --tenant/--standard/--subject triple and had no
        // scheduled entry — like coherence-map-nightly-sync above, it only
        // ever ran when someone typed it by hand. This enumerates the same
        // scopes coherence-map-nightly-sync does (any tenant/standard/subject
        // with at least one lms_concept row) and proposes links for both
        // estates. Heuristic only, by design (Phase 6.6 decision) — no AI
        // spend, no non-determinism, running nightly across every tenant.
        // Every write is a draft proposal (C5) and skips any row a human has
        // already reviewed, so a run that finds nothing new to do is a no-op.
        $schedule->call(function () {
            $tagger = app(ConceptTagger::class);

            $scopes = DB::table('lms_concept')
                ->select('sub_institute_id', 'standard_id', 'subject_id')
                ->distinct()
                ->get();

            foreach ($scopes as $scope) {
                $tenant = (int) $scope->sub_institute_id;
                $standard = (int) $scope->standard_id;
                $subject = (int) $scope->subject_id;

                if ($tenant <= 0 || $standard <= 0 || $subject <= 0) {
                    continue;
                }

                try {
                    $tagger->tagContent($tenant, $standard, $subject);
                    $tagger->tagQuestions($tenant, $standard, $subject);
                } catch (\Throwable $e) {
                    Log::channel('daily')->error('Coherence content tagging failed for scope', [
                        'tenant' => $tenant, 'standard' => $standard, 'subject' => $subject,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        })->dailyAt('02:00')->name('coherence-content-tagging')->withoutOverlapping(120);

        // Phase 6.6 — heuristic Bloom/difficulty/pedagogy/cultural tagging
        // over the untagged content and question estate. --engine=ai is
        // deliberately not scheduled (Phase 6.6 decision): heuristic only,
        // no recurring AI spend. Each run only touches rows with no existing
        // proposal yet (TagContentCommand's default), so this is a catch-up
        // sweep for newly uploaded content, not a full re-tag.
        $schedule->command('pal:tag-content --estate=content --engine=heuristic')
            ->dailyAt('01:30')->withoutOverlapping(120)
            ->onFailure(fn () => Log::channel('daily')->error('pal:tag-content --estate=content failed'));

        $schedule->command('pal:tag-content --estate=questions --engine=heuristic')
            ->dailyAt('01:45')->withoutOverlapping(120)
            ->onFailure(fn () => Log::channel('daily')->error('pal:tag-content --estate=questions failed'));
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
        
    }

    public function bootstrap()
    {
        parent::bootstrap();

        if (app()->runningInConsole()) {
            $argv = $_SERVER['argv'] ?? [];

            Log::channel('daily')->warning('Artisan command executed', [
                'command' => implode(' ', $argv),
                'user' => get_current_user(),
                'ip' => gethostbyname(gethostname()),
            ]);
            
            $cmd  = implode(' ', $argv);
            if (preg_match('/\b(db:seed|schema|fresh|refresh)\b/i', $cmd)) {
                fwrite(STDERR, "❌ Database schema commands are blocked in production.\n");
                exit(1);
            }
        }
    }
}

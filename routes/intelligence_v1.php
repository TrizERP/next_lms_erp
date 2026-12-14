<?php

use App\Http\Controllers\Intelligence\GenerateController;
use App\Http\Controllers\Intelligence\GraphQueryController;
use App\Http\Controllers\Intelligence\JobsController;
use App\Http\Controllers\Intelligence\ModelsController;
use App\Http\Controllers\Intelligence\RecommendController;
use App\Http\Controllers\Intelligence\SignalsController;
use App\Http\Controllers\Intelligence\WorkflowsController;
use App\Http\Middleware\Intelligence\IntelligenceAuth;
use App\Http\Middleware\Intelligence\IntelligenceMeter;
use App\Http\Middleware\Intelligence\IntelligenceQuota;
use App\Http\Middleware\McpContextHydrator;
use App\Http\Middleware\McpRateLimit;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Intelligence API v1: the single front door to the central engines
|--------------------------------------------------------------------------
|
| Contract: docs/intelligence-api/openapi.yaml. Mapping to existing code: docs/intelligence-api/mapping.md.
| Loaded by AiServiceProvider (only when config('intelligence.enabled')); nothing is registered in
| RouteServiceProvider and no existing route file is touched.
|
| The stack, outermost first:
|   IntelligenceMeter   trace id, response contract, the usage + audit record
|   IntelligenceAuth    bearer token (service or user), envelope, tenant check, narrows the scope
|   IntelligenceQuota   per-tenant, per-product, per-endpoint quotas
|   McpRateLimit        the existing per-user and per-school limits
|   McpContextHydrator  the existing scoped context every engine reads
|
| The route NAME is the endpoint's identity: `intelligence.<endpoint>` is what is metered and audited.
|
| Live: generate (completion and template mode) and models; recommend; signals, graph/query, workflows and jobs.
| Not live yet: asynchronous /generate (`options.async`) and webhooks; they need a queue worker and a webhook table.
|
*/

Route::prefix(config('intelligence.route_prefix', 'api/intelligence/v1'))
    ->middleware(['api'])
    ->group(function () {
        Route::middleware([
            IntelligenceMeter::class,
            IntelligenceAuth::class,
            IntelligenceQuota::class,
            McpRateLimit::class,
            McpContextHydrator::class,
        ])->group(function () {
            Route::post('/generate', [GenerateController::class, 'generate'])->name('intelligence.generate');
            Route::get('/models', [ModelsController::class, 'index'])->name('intelligence.models');
            Route::post('/recommend', [RecommendController::class, 'recommend'])->name('intelligence.recommend');
            Route::post('/signals', [SignalsController::class, 'signals'])->name('intelligence.signals');
            Route::post('/graph/query', [GraphQueryController::class, 'query'])->name('intelligence.graph_query');
            Route::post('/workflows', [WorkflowsController::class, 'start'])->name('intelligence.workflows');

            // Jobs: a job id is only ever valid for the tenant and product that created it. Cancel and approval carry
            // no envelope; IntelligenceAuth lists them as token-scoped, and that list is the only place that is allowed.
            Route::get('/jobs/{jobId}', [JobsController::class, 'show'])->name('intelligence.jobs_show');
            Route::post('/jobs/{jobId}/cancel', [JobsController::class, 'cancel'])->name('intelligence.jobs_cancel');
            Route::post('/jobs/{jobId}/approval', [JobsController::class, 'approval'])->name('intelligence.jobs_approval');
        });
    });

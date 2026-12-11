<?php

/*
|--------------------------------------------------------------------------
| Intelligence API (v1 gateway)
|--------------------------------------------------------------------------
|
| The single front door K-12, G2G and EB use to reach the central engines. The contract
| is docs/intelligence-api/openapi.yaml; how it maps onto existing code is in
| docs/intelligence-api/mapping.md.
|
*/

return [

    // The whole surface can be switched off without a deploy.
    'enabled' => (bool) env('INTELLIGENCE_API_ENABLED', true),

    'route_prefix' => env('INTELLIGENCE_ROUTE_PREFIX', 'api/intelligence/v1'),

    /*
    | Product service tokens (server-to-server).
    |
    | Signed with a secret that is NOT the user-JWT secret, so a leaked browser-side secret cannot
    | mint a product token. With no secret set, service tokens are refused outright (fail closed);
    | user tokens keep working.
    */
    'service_tokens' => [
        'secret' => env('INTELLIGENCE_SERVICE_JWT_SECRET'),
        // Rotation: secrets being retired, comma separated. Tokens signed with one still verify; new tokens never use it.
        // Remove it once max_ttl_seconds have passed since the switch (every old token has expired by then). See README, "Operations".
        'previous_secrets' => env('INTELLIGENCE_SERVICE_JWT_SECRET_PREVIOUS'),
        'issuer' => env('INTELLIGENCE_SERVICE_JWT_ISSUER', 'scholar-intelligence'),
        // Longest lifetime (exp - iat) a token may claim. A longer token is refused even if signed.
        'max_ttl_seconds' => (int) env('INTELLIGENCE_SERVICE_JWT_MAX_TTL', 7 * 86400),
        'leeway_seconds' => 30,
    ],

    /*
    | Versioning and deprecation (policy: docs/intelligence-api/README.md, "Versioning and deprecation").
    | Every response carries X-Intelligence-Api-Version.
    |
    | To announce that an endpoint, or the whole version ('*'), is going away, add an entry. Nothing else changes and no call is refused:
    |
    |   'deprecations' => [
    |       'signals' => ['deprecated_at' => '2027-06-01', 'sunset' => '2027-12-01', 'link' => 'https://.../notice', 'successor' => 'https://.../v2'],
    |   ],
    |
    | Dates are calendar days (UTC). Deprecation is sent once deprecated_at has passed; Sunset as soon as it is set. A bad entry is ignored.
    */
    'versioning' => [
        'version' => 'v1',
        'deprecations' => [],
    ],

    /*
    | The calling products, and the name each goes by inside the engines.
    |
    | The orchestrator already speaks `k12`, `people_competency` and `enterprise_brain`; the API
    | speaks `k12`, `g2g` and `eb`. `all` and `shared` are engine-internal and are never accepted
    | from a caller.
    */
    'products' => [
        'k12' => 'k12',
        'g2g' => 'people_competency',
        'eb' => 'enterprise_brain',
    ],

    /*
    | task_type => the AI capability that serves it.
    |
    | Used by GET /models (when only task_type is sent) and by POST /generate in completion mode (when
    | the caller names no capability). A capability is what the AI Providers console ranks providers for, so a
    | task is routed by looking up a ranking an administrator controls; nothing here names a provider or a model.
    | Only text tasks belong here: image generation and embeddings are not chat calls. Every value must be a key
    | in AiModuleRegistry (a test enforces it).
    */
    'task_capabilities' => [
        'generate_text' => 'generative_ai',
        'summarize' => 'generative_ai',
        'draft' => 'generative_ai',
        'analyse' => 'analytics_ai',
        'generate_questions' => 'assessment_ai',
        'author_content' => 'content_generation',
        'plan_lesson' => 'lesson_planning',
        'evaluate_homework' => 'homework_evaluation_ai',
        'evaluate_assignment' => 'assignment_evaluation_ai',
        'translate' => 'translation_ai',
        'screen_candidate' => 'recruitment_ai',
        'answer_from_sop' => 'knowledge_sop',
        'plan_agent_task' => 'agent_reasoning',
    ],

    /*
    | Quotas, on top of McpRateLimit (60 a minute per user, school-wide caps), which also runs.
    |
    | `per_minute`  — per tenant, product and endpoint.
    | `per_day`     — per tenant and endpoint, across products.
    | `per_user_hour` — per user, by role, for the endpoints that spend a paid provider key. These
    |   mirror AiCompletionController's own limits so the gateway is not a way round them.
    | An endpoint with no entry uses `default_per_minute` and has no daily or per-user cap.
    */
    'quota' => [
        // When the counter store (the cache) cannot be reached: 'closed' refuses the call with 503 (protects paid provider keys),
        // 'open' admits it and reports the fault (keeps read endpoints up). Anything else is treated as 'closed'.
        'on_store_failure' => env('INTELLIGENCE_QUOTA_ON_STORE_FAILURE', 'closed'),
        'default_per_minute' => (int) env('INTELLIGENCE_DEFAULT_PER_MINUTE', 120),
        'per_minute' => [
            'generate' => (int) env('INTELLIGENCE_GENERATE_PER_MINUTE', 30),
            'models' => 60,
            'recommend' => (int) env('INTELLIGENCE_RECOMMEND_PER_MINUTE', 60),
            'signals' => (int) env('INTELLIGENCE_SIGNALS_PER_MINUTE', 60),
            'graph_query' => (int) env('INTELLIGENCE_GRAPH_PER_MINUTE', 60),
            // A workflow can open real cases and send notices, so starting one is the tightest read-write limit.
            'workflows' => (int) env('INTELLIGENCE_WORKFLOWS_PER_MINUTE', 20),
            'jobs_show' => (int) env('INTELLIGENCE_JOBS_PER_MINUTE', 240),
            'jobs_cancel' => 30,
            'jobs_approval' => 30,
        ],
        'per_day' => [
            'generate' => (int) env('INTELLIGENCE_GENERATE_PER_DAY', 3000),
        ],
        'per_user_hour' => [
            'generate' => ['student' => 10, 'staff' => 100, 'admin' => 100],
        ],
    ],

    /*
    | The billing export (php artisan intelligence:billing-export). It always lists quantities and the provider's estimated cost.
    | A price is applied only where one is set here, per billable call of an endpoint, e.g. 'generate' => '0.004'. Empty means no
    | amount column is filled in: pricing is a commercial decision this file does not make for you.
    */
    'billing' => [
        'currency' => 'USD',
        'unit_prices' => [],
    ],

    /*
    | The PHP client (App\Domain\Intelligence\Client) — for a product BACKEND that calls the gateway, not for the
    | gateway itself. The app that hosts the gateway leaves this unset.
    |
    | There is no default base_url on purpose: a product says where the gateway is, so staging cannot reach production
    | by accident. `token` is a product service token from `php artisan intelligence:issue-token`; the signing secret
    | never leaves the gateway host. With `allowed_origins` set (comma separated), a base_url outside the list is refused
    | before any request, so the token cannot be sent to another host.
    */
    'client' => [
        'base_url' => env('INTELLIGENCE_CLIENT_BASE_URL'),
        'product' => env('INTELLIGENCE_CLIENT_PRODUCT'),
        'tenant_id' => env('INTELLIGENCE_CLIENT_TENANT_ID'),
        'token' => env('INTELLIGENCE_CLIENT_TOKEN'),
        'allowed_origins' => env('INTELLIGENCE_CLIENT_ALLOWED_ORIGINS'),
        'api_path' => env('INTELLIGENCE_CLIENT_API_PATH', '/api/intelligence/v1'),
        'timeout' => (int) env('INTELLIGENCE_CLIENT_TIMEOUT', 30),
    ],
];

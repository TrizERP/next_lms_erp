<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Support\AiAuditLogger;
use App\Services\AI\AiPolicyResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class AiPolicyController extends AiController
{
    /**
     * The scopes a policy assignment may name.
     *
     * One list, read by both `options()` and the validator — they were two copies of
     * the same array and drifting them apart would let the form offer a scope the
     * validator rejects.
     *
     * `module` is the scope that makes a policy a *module's* policy: its `scope_id` is
     * an `ai_modules` row id, so "this policy governs Fees AI" is expressed with the
     * columns `ai_policy_assignments` already has. Nothing was added to store it —
     * `scope_type` has always been a discriminator string and `scope_id` the id of
     * whatever it discriminates.
     */
    private const SCOPE_TYPES = [
        ['value' => 'global', 'label' => 'Global'],
        ['value' => 'module', 'label' => 'Module'],
        ['value' => 'academic_year', 'label' => 'Academic year'],
        ['value' => 'grade', 'label' => 'Grade'],
        ['value' => 'course', 'label' => 'Course'],
        ['value' => 'class', 'label' => 'Class'],
        ['value' => 'assignment', 'label' => 'Assignment'],
        ['value' => 'assessment', 'label' => 'Assessment'],
        ['value' => 'activity', 'label' => 'Activity'],
    ];

    /**
     * Where a scope id of each verifiable type can come from: [table, column], every table carrying `sub_institute_id`.
     * `course`, `assessment` and `activity` are deliberately absent: no table is recorded for them.
     */
    private const OWNERSHIP_SOURCES = [
        'academic_year' => [['academic_year', 'id'], ['academic_year', 'syear']],
        'grade' => [['standard', 'id'], ['academic_section', 'id']],
        'class' => [['standard', 'id'], ['division', 'id']],
        'assignment' => [['lms_assignments', 'id']],
    ];

    public function __construct(
        private readonly AiPolicyResolver $resolver,
        private readonly AiAuditLogger $audit,
    ) {
    }

    public function options(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin) {
                return $this->failure('Only administrators may modify AI policies.', 403);
            }

            return $this->success('AI policy options resolved.', [
                'policy_types' => $this->resolver->policyTypeOptions(),
                'rule_catalogue' => $this->resolver->ruleCatalogue(),
                'scope_types' => self::SCOPE_TYPES,
                // The modules a policy can be scoped to, straight from `ai_modules`.
                // A module-scoped screen needs the id to save an assignment, and must
                // never hardcode one — ids differ per estate.
                'modules' => $this->moduleOptions($scope->selectedInstituteId),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Policies this school can see.
     *
     * `module_key` narrows the list to the policies that govern one module: those with
     * a `module` assignment naming it. A module's own AI Stack screen passes it so it
     * can never show, or edit, another module's policy. Omitted, the behaviour is
     * exactly what it was — every policy, which is what the central console wants.
     */
    public function index(Request $request)
    {
        try {
            $scope = $this->scope($request);
            // Read-only on purpose: opening the list must never write. The example policy
            // is not seeded here; an administrator creates policies through store().
            $institute = $scope->selectedInstituteId;

            $moduleKey = trim((string) $request->input('module_key', ''));
            $moduleIds = $moduleKey === '' ? [] : $this->moduleIds($moduleKey, $institute);

            $query = DB::table('ai_policies as p')
                ->where(function ($query) use ($institute) {
                    $query->where('p.sub_institute_id', $institute)
                        ->orWhereNull('p.sub_institute_id');
                });

            if ($moduleKey !== '') {
                // No `ai_modules` row for that key means no policy can be scoped to it.
                // Returning an empty list is the honest answer; falling through to
                // every policy would quietly show another module's configuration.
                if ($moduleIds === []) {
                    return $this->success('AI policies resolved.', [
                        'sub_institute_id' => $institute,
                        'module_key' => $moduleKey,
                        'module_ids' => [],
                        'policies' => [],
                    ]);
                }

                $query->whereExists(function ($exists) use ($moduleIds, $institute) {
                    $exists->from('ai_policy_assignments as a')
                        ->whereColumn('a.policy_id', 'p.id')
                        ->where('a.scope_type', 'module')
                        ->where(fn ($q) => $q->where('a.sub_institute_id', $institute)->orWhereNull('a.sub_institute_id'))
                        ->whereIn('a.scope_id', $moduleIds);
                });
            }

            $rows = $query->orderByDesc('p.updated_at')
                ->orderByDesc('p.id')
                ->get()
                ->all();

            $policies = array_values(array_filter(array_map(
                fn ($row) => $this->policyDetail((int) $row->id, $institute),
                $rows
            )));

            return $this->success('AI policies resolved.', [
                'sub_institute_id' => $institute,
                'module_key' => $moduleKey === '' ? null : $moduleKey,
                'module_ids' => array_values($moduleIds),
                'policies' => $policies,
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function store(Request $request)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin) {
                return $this->failure('Only administrators may modify AI policies.', 403);
            }
            $institute = $scope->selectedInstituteId;
            $data = $this->validatedPolicy($request);

            $id = DB::table('ai_policies')->insertGetId([
                'sub_institute_id' => $institute,
                'name' => trim($data['name']),
                // Coalesced, not just null-checked: `description` is `nullable` in the rules, so a
                // valid request may omit the key entirely and reading it unguarded is a 500 on a
                // call the validator accepted.
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'policy_type' => $data['policy_type'],
                'status' => $data['status'] ?? 1,
                'require_disclosure' => $data['require_disclosure'] ?? 0,
                'require_acknowledgement' => $data['require_acknowledgement'] ?? 0,
                'ai_detection_required' => $data['ai_detection_required'] ?? 0,
                'plagiarism_check_required' => $data['plagiarism_check_required'] ?? 0,
                'detection_provider' => $data['detection_provider'] ?? null,
                'detection_threshold' => $data['detection_threshold'] ?? null,
                'created_by' => $scope->userId,
                'updated_by' => $scope->userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->saveRules($id, $data['rules'] ?? []);
            $this->saveAssignments($id, $data['assignments'] ?? [], $institute, $scope->userId);

            $this->audit->record('ai.policy.created', $scope, [
                'related_type' => 'ai_policies',
                'related_id' => $id,
                'message' => 'AI policy created.',
            ]);

            return $this->success('AI policy saved.', [
                'policy' => $this->policyDetail($id, $institute),
            ], 201);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function update(Request $request, int $id)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin) {
                return $this->failure('Only administrators may modify AI policies.', 403);
            }
            $institute = $scope->selectedInstituteId;

            $row = $this->findPolicyRow($id);

            if ($row === null || ! $this->readableBy($row, $institute)) {
                // A policy belonging to another school answers exactly as one that does not
                // exist. Saying "that is not yours" would confirm the id is real, which is
                // the disclosure this check exists to prevent.
                return $this->failure('That AI policy was not found.', 404);
            }

            $data = $this->validatedPolicy($request, false);

            // A shared platform policy is owned by nobody and read by everybody, so editing
            // it in place would change every school's copy from one school's screen. It is
            // forked instead — the same rule `TemplateCatalog::update()` applies to platform
            // templates, and the screens already say so before the save rather than after.
            if ($row->sub_institute_id === null) {
                return $this->forkPlatformPolicy($row, $data, $scope, $institute);
            }

            DB::table('ai_policies')->where('id', $id)->update([
                'name' => trim($data['name']),
                // Coalesced, not just null-checked: `description` is `nullable` in the rules, so a
                // valid request may omit the key entirely and reading it unguarded is a 500 on a
                // call the validator accepted.
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
                'policy_type' => $data['policy_type'],
                'status' => $data['status'] ?? 1,
                'require_disclosure' => $data['require_disclosure'] ?? 0,
                'require_acknowledgement' => $data['require_acknowledgement'] ?? 0,
                'ai_detection_required' => $data['ai_detection_required'] ?? 0,
                'plagiarism_check_required' => $data['plagiarism_check_required'] ?? 0,
                'detection_provider' => $data['detection_provider'] ?? null,
                'detection_threshold' => $data['detection_threshold'] ?? null,
                'updated_by' => $scope->userId,
                'updated_at' => now(),
            ]);

            $this->saveRules($id, $data['rules'] ?? []);
            $this->saveAssignments($id, $data['assignments'] ?? [], $institute, $scope->userId);

            $this->audit->record('ai.policy.updated', $scope, [
                'related_type' => 'ai_policies',
                'related_id' => $id,
                'message' => 'AI policy updated.',
            ]);

            return $this->success('AI policy updated.', [
                'policy' => $this->policyDetail($id, $institute),
                // Reported on both paths so a caller never has to infer which happened
                // from the absence of the field.
                'action' => 'updated',
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function destroy(Request $request, int $id)
    {
        try {
            $scope = $this->scope($request);
            if (! $scope->isAdmin) {
                return $this->failure('Only administrators may modify AI policies.', 403);
            }
            $institute = $scope->selectedInstituteId;

            $row = $this->findPolicyRow($id);

            if ($row === null || ! $this->readableBy($row, $institute)) {
                // Same answer as update(): another school's policy is not found here.
                return $this->failure('That AI policy was not found.', 404);
            }

            if ($row->sub_institute_id === null) {
                // Retiring a shared policy would retire it for every school. Refused with
                // the reason, rather than silently doing nothing or doing it estate-wide.
                return $this->failure(
                    'This is a shared example policy used by every school, so it cannot be retired from here. '
                        .'Edit it instead — saving writes this institute its own copy, which you can then retire.',
                    422
                );
            }

            DB::table('ai_policies')->where('id', $id)->update([
                'status' => 0,
                'updated_at' => now(),
            ]);

            $this->audit->record('ai.policy.retired', $scope, [
                'related_type' => 'ai_policies',
                'related_id' => $id,
                'message' => 'AI policy retired.',
            ]);

            return $this->success('AI policy retired.', [
                'id' => $id,
                'sub_institute_id' => $institute,
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    private function validatedPolicy(Request $request, bool $isCreate = true): array
    {
        $policyTypes = array_column($this->resolver->policyTypeOptions(), 'value');
        $scopeTypes = array_column(self::SCOPE_TYPES, 'value');

        $rules = [
            'name' => 'required|string|max:191',
            'description' => 'nullable|string|max:2000',
            'policy_type' => 'required|string|in:' . implode(',', $policyTypes),
            'status' => 'nullable|integer|in:0,1',
            'require_disclosure' => 'nullable|integer|in:0,1',
            'require_acknowledgement' => 'nullable|integer|in:0,1',
            'ai_detection_required' => 'nullable|integer|in:0,1',
            'plagiarism_check_required' => 'nullable|integer|in:0,1',
            'detection_provider' => 'nullable|string|max:120',
            'detection_threshold' => 'nullable|numeric|min:0|max:100',
            'rules' => 'nullable|array',
            'rules.*' => 'nullable|boolean',
            'assignments' => 'nullable|array',
            'assignments.*.scope_type' => 'required|string|in:' . implode(',', $scopeTypes),
            'assignments.*.scope_id' => 'nullable|integer|min:1',
            'assignments.*.status' => 'nullable|integer|in:0,1',
        ];

        if ($isCreate) {
            $rules['assignments'] = 'nullable|array';
        }

        $validated = $request->validate($rules);

        $normalisedRules = [];
        foreach ($validated['rules'] ?? [] as $key => $value) {
            $normalisedRules[(string) $key] = (bool) $value;
        }

        $validated['rules'] = $normalisedRules;

        $validated['assignments'] = array_map(function (array $assignment): array {
            return [
                'scope_type' => (string) ($assignment['scope_type'] ?? 'global'),
                'scope_id' => isset($assignment['scope_id']) && $assignment['scope_id'] !== ''
                    ? (int) $assignment['scope_id']
                    : null,
                'status' => isset($assignment['status']) ? (int) $assignment['status'] : 1,
            ];
        }, $validated['assignments'] ?? []);

        $this->assertAssignmentsBelongToSchool($validated['assignments'], $this->scope($request)->selectedInstituteId);

        return $validated;
    }

    /**
     * An assignment names a thing (a module, a grade) by id. The id must be one this school can see; otherwise a school could pin a
     * policy to another school's record. `global` takes no id. Types whose source table this controller cannot resolve (course, class,
     * assignment, assessment, activity, academic_year) are stored under the school's own `sub_institute_id`, which is what the resolver
     * filters on, so they can only ever match this school's requests.
     *
     * @param  array<int, array{scope_type: string, scope_id: int|null, status: int}>  $assignments
     */
    private function assertAssignmentsBelongToSchool(array $assignments, int|string|null $institute): void
    {
        foreach ($assignments as $i => $a) {
            $type = $a['scope_type'];
            $id = $a['scope_id'];

            if ($type === 'global' && $id !== null) {
                throw \Illuminate\Validation\ValidationException::withMessages(["assignments.{$i}.scope_id" => ['A global assignment cannot name a specific item.']]);
            }
            if ($id === null) {
                continue;
            }

            if ($type === 'module') {
                $owned = Schema::hasTable('ai_modules') && DB::table('ai_modules')->where('id', $id)
                    ->where(fn ($q) => $q->where('sub_institute_id', $institute)->orWhereNull('sub_institute_id'))->exists();
            } elseif (isset(self::OWNERSHIP_SOURCES[$type])) {
                // The id must be a row of this school in at least one of the tables that can hold it. Which one a given id means is not recorded
                // anywhere, so any of them counts; what is guaranteed is that it is never another school's row.
                $owned = false;
                foreach (self::OWNERSHIP_SOURCES[$type] as [$table, $column]) {
                    if (Schema::hasTable($table) && DB::table($table)->where($column, $id)->where('sub_institute_id', $institute)->exists()) {
                        $owned = true;
                        break;
                    }
                }
            } else {
                // course, assessment, activity: nothing in the schema says which table these ids point at, so they cannot be verified and are refused.
                throw \Illuminate\Validation\ValidationException::withMessages(["assignments.{$i}.scope_id" => [
                    "A specific {$type} cannot be verified for this school yet, so it cannot be assigned. Assign the policy to the whole school, a module, a grade or a class instead.",
                ]]);
            }

            if (! $owned) {
                throw \Illuminate\Validation\ValidationException::withMessages(["assignments.{$i}.scope_id" => ['That item does not belong to this school.']]);
            }
        }
    }

    /**
     * The modules a policy can be scoped to, newest definition of each key winning.
     *
     * A school's own `ai_modules` row shadows the platform one with the same key, which
     * is the same precedence every other reader of that table uses.
     *
     * @return array<int, array{id:int, key:string, label:string}>
     */
    private function moduleOptions(int|string|null $institute): array
    {
        if (! Schema::hasTable('ai_modules')) {
            return [];
        }

        $rows = DB::table('ai_modules')
            ->where(function ($query) use ($institute) {
                $query->where('sub_institute_id', $institute)
                    ->orWhereNull('sub_institute_id');
            })
            ->where('status', 1)
            // Platform rows first so an institute row overwrites them below.
            ->orderByRaw('sub_institute_id IS NULL DESC')
            ->orderBy('sort_order')
            ->get(['id', 'module_key', 'label']);

        $options = [];

        foreach ($rows as $row) {
            $options[(string) $row->module_key] = [
                'id' => (int) $row->id,
                'key' => (string) $row->module_key,
                'label' => (string) $row->label,
            ];
        }

        return array_values($options);
    }

    /**
     * Every `ai_modules` id this school resolves for one module key.
     *
     * Plural because a key can exist at both platform and institute scope, and a
     * policy assignment may name either. Matching only one would hide policies that
     * were saved against the other.
     *
     * @return array<int, int>
     */
    private function moduleIds(string $moduleKey, int|string|null $institute): array
    {
        if (! Schema::hasTable('ai_modules')) {
            return [];
        }

        return DB::table('ai_modules')
            ->where('module_key', $moduleKey)
            ->where(function ($query) use ($institute) {
                $query->where('sub_institute_id', $institute)
                    ->orWhereNull('sub_institute_id');
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * The module keys a policy's `module` assignments point at.
     *
     * Resolved for the reader's benefit: an assignment stores an id, and a screen that
     * had to translate ids itself would need the module table too.
     *
     * @param array<int, array<string, mixed>> $assignments
     * @return array<int, string>
     */
    private function assignedModuleKeys(array $assignments): array
    {
        $ids = [];

        foreach ($assignments as $assignment) {
            if (($assignment['scope_type'] ?? '') === 'module' && $assignment['scope_id'] !== null) {
                $ids[] = (int) $assignment['scope_id'];
            }
        }

        if ($ids === [] || ! Schema::hasTable('ai_modules')) {
            return [];
        }

        return array_values(array_unique(
            DB::table('ai_modules')
                ->whereIn('id', $ids)
                ->pluck('module_key')
                ->map(fn ($key) => (string) $key)
                ->all()
        ));
    }

    private function policyDetail(int $id, int|string|null $institute): ?array
    {
        $row = DB::table('ai_policies')->where('id', $id)->first();

        if ($row === null) {
            return null;
        }

        $rulesData = DB::table('ai_policy_rules')
            ->where('policy_id', $id)
            ->get()
            ->all();

        $rules = [];
        foreach ($rulesData as $rule) {
            $rules[$rule->rule_key] = (bool) $rule->rule_value;
        }

        // A shared platform policy carries assignment rows written by many schools; a school sees only its own.
        $assignments = DB::table('ai_policy_assignments')
            ->where('policy_id', $id)
            ->where(fn ($q) => $q->where('sub_institute_id', $institute)->orWhereNull('sub_institute_id'))
            ->orderBy('id')
            ->get()
            ->map(fn ($assignment) => [
                'id' => (int) $assignment->id,
                'policy_id' => (int) $assignment->policy_id,
                'scope_type' => $assignment->scope_type,
                'scope_id' => $assignment->scope_id !== null ? (int) $assignment->scope_id : null,
                'sub_institute_id' => $assignment->sub_institute_id !== null ? (int) $assignment->sub_institute_id : null,
                'status' => (int) $assignment->status,
            ])
            ->all();

        return [
            'id' => (int) $row->id,
            'sub_institute_id' => $row->sub_institute_id !== null ? (int) $row->sub_institute_id : null,
            'name' => $row->name,
            'description' => $row->description,
            'policy_type' => $row->policy_type,
            'is_example' => (int) ($row->is_example ?? 0),
            'status' => (int) $row->status,
            'require_disclosure' => (int) $row->require_disclosure,
            'require_acknowledgement' => (int) $row->require_acknowledgement,
            'ai_detection_required' => (int) $row->ai_detection_required,
            'plagiarism_check_required' => (int) $row->plagiarism_check_required,
            'detection_provider' => $row->detection_provider,
            'detection_threshold' => $row->detection_threshold !== null ? (float) $row->detection_threshold : null,
            'created_by' => $row->created_by,
            'updated_by' => $row->updated_by,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
            'rules' => $rules,
            'assignments' => $assignments,
            // Which modules this policy governs, as keys rather than ids. Empty means
            // it is not scoped to any module — it applies wherever its other
            // assignments say, which for a policy with none at all is everywhere.
            'module_keys' => $this->assignedModuleKeys($assignments),
            'institute_scope' => $institute,
        ];
    }

    private function saveRules(int $policyId, array $rules): void
    {
        DB::table('ai_policy_rules')->where('policy_id', $policyId)->delete();

        foreach ($rules as $ruleKey => $enabled) {
            if (! is_string($ruleKey) || $ruleKey === '') {
                continue;
            }

            DB::table('ai_policy_rules')->insert([
                'policy_id' => $policyId,
                'rule_key' => $ruleKey,
                'rule_value' => $enabled ? '1' : '0',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * The policy row a write is about to act on, before any ownership check.
     *
     * A seam, and a protected one, for the same reason `PermissionService::rightsFor()`
     * is: this project's tests run against the live shared database, so they substitute
     * the storage read rather than performing one. `AiPolicyIsolationTest` overrides this
     * to hand the controller a row it chose, which is what makes the tenant guard below
     * testable without touching an estate's policies.
     *
     * Deliberately unscoped. It answers "what row is this", and `readableBy()` answers
     * "may this school act on it" — keeping the two apart is what lets the guard be the
     * only place the decision is made, rather than a filter that a future caller could
     * forget to apply.
     */
    protected function findPolicyRow(int $id): ?object
    {
        return DB::table('ai_policies')->where('id', $id)->first();
    }

    /**
     * Whether this school may see, and therefore act on, one policy row.
     *
     * Two kinds are readable: the school's own, and the shared platform rows every school
     * resolves. Anything else belongs to another institute.
     *
     * This exists because `update()` and `destroy()` previously looked a policy up by id
     * alone and wrote to it. `index()` has always been scoped, so the rows a screen could
     * show were correct — but the id in a PUT is supplied by the caller, not chosen from
     * that list, so one school could edit or retire another school's policy by naming its
     * id. The read being scoped is not the same as the write being scoped, and only the
     * second of those stops it.
     */
    protected function readableBy(object $row, int|string|null $institute): bool
    {
        if ($row->sub_institute_id === null) {
            return true;
        }

        return (string) $row->sub_institute_id === (string) $institute;
    }

    /**
     * Save an edit to a shared platform policy as this school's own copy.
     *
     * The original is left exactly as it is, so every other school keeps the example it
     * had. The new row carries this institute's id, which makes it editable and
     * retirable here like any policy the school wrote itself, and it is no longer an
     * example — a school that has customised a policy is using it, not illustrating it.
     *
     * `action` is reported so the screen can say which of the two things happened; the
     * Prompts and Templates tabs already report the same field for the same reason.
     *
     * @param  array<string, mixed>  $data
     */
    private function forkPlatformPolicy(object $row, array $data, object $scope, int|string|null $institute)
    {
        $id = DB::table('ai_policies')->insertGetId([
            'sub_institute_id' => $institute,
            'name' => trim($data['name']),
            // Coalesced, not just null-checked: `description` is `nullable` in the rules, so a
                // valid request may omit the key entirely and reading it unguarded is a 500 on a
                // call the validator accepted.
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
            'policy_type' => $data['policy_type'],
            'is_example' => 0,
            'status' => $data['status'] ?? 1,
            'require_disclosure' => $data['require_disclosure'] ?? 0,
            'require_acknowledgement' => $data['require_acknowledgement'] ?? 0,
            'ai_detection_required' => $data['ai_detection_required'] ?? 0,
            'plagiarism_check_required' => $data['plagiarism_check_required'] ?? 0,
            'detection_provider' => $data['detection_provider'] ?? null,
            'detection_threshold' => $data['detection_threshold'] ?? null,
            'created_by' => $scope->userId,
            'updated_by' => $scope->userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->saveRules($id, $data['rules'] ?? []);
        $this->saveAssignments($id, $data['assignments'] ?? [], $institute, $scope->userId);

        $this->audit->record('ai.policy.forked', $scope, [
            'related_type' => 'ai_policies',
            'related_id' => $id,
            'message' => 'Shared AI policy customised for this institute.',
            'context' => ['forked_from' => (int) $row->id],
        ]);

        return $this->success('Saved as this institute’s own copy. The shared policy is unchanged.', [
            'policy' => $this->policyDetail($id, $institute),
            'action' => 'forked',
            'forked_from' => (int) $row->id,
        ]);
    }

    private function saveAssignments(int $policyId, array $assignments, int|string|null $institute, int|string|null $userId): void
    {
        DB::table('ai_policy_assignments')->where('policy_id', $policyId)->delete();

        foreach ($assignments as $assignment) {
            $scopeType = trim((string) ($assignment['scope_type'] ?? 'global'));
            $scopeId = isset($assignment['scope_id']) && $assignment['scope_id'] !== ''
                ? (int) $assignment['scope_id']
                : null;

            DB::table('ai_policy_assignments')->insert([
                'policy_id' => $policyId,
                'scope_type' => $scopeType,
                'scope_id' => $scopeId,
                'sub_institute_id' => $institute,
                'status' => isset($assignment['status']) ? (int) $assignment['status'] : 1,
                'created_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}

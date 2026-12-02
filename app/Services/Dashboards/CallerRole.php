<?php

namespace App\Services\Dashboards;

use App\Http\Controllers\api\RoleWorkspaceApiController;
use App\Services\Mcp\AdministratorCheck;
use App\Services\Mcp\McpRequestContext;

/**
 * Who is asking, read from the login (the JWT hydrated into the session) and never from the request.
 *
 * Gives the MCP scope the module tools run under and the dashboard role that decides what the person sees. An administrator is
 * whoever chains up to the top profile (the `is_admin` flag is empty for everyone in this estate); anyone else is their
 * profile's role.
 */
class CallerRole
{
    /** @return array{context: McpRequestContext, role: string}|null Null when no staff member with a school is signed in. */
    public static function fromSession(): ?array
    {
        $userId = (int) session()->get('user_id', 0);
        $tenant = (int) session()->get('sub_institute_id', 0);

        if ($userId <= 0 || $tenant <= 0 || session()->get('is_student')) {
            return null;
        }

        $isAdmin = (int) session()->get('is_admin', 0) >= 1;

        $context = new McpRequestContext(
            userId: $userId,
            role: $isAdmin ? 'admin' : 'staff',
            selectedInstituteId: $tenant,
            allowedInstituteIds: [$tenant],
            userProfileId: session()->get('user_profile_id') !== null ? (int) session()->get('user_profile_id') : null,
            clientId: session()->get('client_id') !== null ? (int) session()->get('client_id') : null,
            academicYear: session()->get('syear') !== null ? (int) session()->get('syear') : null,
            termId: session()->get('term_id') !== null ? (int) session()->get('term_id') : null,
            isAdmin: $isAdmin,
            isStudent: false,
        );

        $role = app(AdministratorCheck::class)->isAdministrator($context)
            ? 'admin'
            : RoleWorkspaceApiController::roleKeyFor((string) session()->get('user_profile_name'));

        return ['context' => $context, 'role' => $role];
    }

    /**
     * Shapes one of the older module dashboards' payloads for the caller's role: the lists that name people are dropped when
     * names are not for them, and the payload says who it is shaped for. A caller who cannot be identified gets the least:
     * no names.
     *
     * @param array<string, mixed> $payload
     * @param array<int, string> $peopleKeys The payload keys that hold lists of named people.
     * @return array<string, mixed>
     */
    public static function shape(array $payload, string $slug, array $peopleKeys): array
    {
        $caller = self::fromSession();
        $lens = ModuleRoleLens::lens($slug, $caller['role'] ?? 'workspace');
        $people = $caller !== null && $lens['people'];

        if (! $people) {
            foreach ($peopleKeys as $key) {
                if (array_key_exists($key, $payload)) {
                    $payload[$key] = [];
                }
            }
        }

        $payload['audience'] = [
            'role' => $caller['role'] ?? 'workspace',
            'view' => $lens['view'],
            'label' => $lens['label'],
            'note' => $lens['note'],
            'people' => $people,
        ];

        // What the Brain's nightly run found for this module (new since yesterday, resolved, worse or better); null when it has no
        // rules for the module or this reader is not meant to see it.
        if ($caller !== null) {
            // Each card for a reader who acts on it points at the screen it is about.
            if (is_array($payload['attention'] ?? null)) {
                $payload['attention'] = AttentionLinks::apply($slug, $payload['attention'], $lens);
            }

            $payload['intelligence'] = DashboardIntelligence::for($slug, $caller['context']->selectedInstituteId, $caller['context']->academicYear, $lens, is_array($payload['kpis'] ?? null) ? $payload['kpis'] : []);
        }

        return $payload;
    }
}

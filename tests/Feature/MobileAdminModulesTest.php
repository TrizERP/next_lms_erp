<?php

namespace Tests\Feature;

use App\Services\Access\MobileAppModules as M;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What an administrator gets in the mobile app, and what leads their home screen.
 *
 * Rows are written inside a transaction that is rolled back, against a throwaway tenant and profile id, so nothing
 * persists on the shared database.
 */
class MobileAdminModulesTest extends TestCase
{
    use DatabaseTransactions;

    private const TENANT = 987654;
    private const PROFILE = 987654;

    public function test_every_admin_default_is_a_staff_screen_in_the_catalogue(): void
    {
        $catalog = M::catalog('staff');

        foreach (M::defaultsFor('Admin') as $key) {
            $this->assertArrayHasKey($key, $catalog, "$key is not a staff catalogue module");
        }
    }

    public function test_an_administrator_has_the_front_office_and_their_own_work_but_no_timetable(): void
    {
        $admin = M::defaultsFor('Admin');

        foreach (['t_feescollect', 't_approve_leave', 't_visitor', 't_punch_inout', 't_my_leave', 't_student_profile'] as $key) {
            $this->assertContains($key, $admin);
        }
        // A timetable shows the signed-in person's own periods; an administrator teaches none.
        $this->assertNotContains('t_timetable', $admin);
    }

    public function test_the_quick_actions_named_for_admin_are_all_in_their_defaults(): void
    {
        $quick = (array) config('mobile_app_modules.quick.admin');

        $this->assertNotEmpty($quick);
        $this->assertSame([], array_diff($quick, M::defaultsFor('Admin')));
    }

    public function test_quick_keys_are_only_what_the_role_has_in_the_configured_order(): void
    {
        foreach (['t_visitor', 't_feescollect', 't_circular'] as $key) {
            DB::table('mobile_role_modules')->insert([
                'sub_institute_id' => self::TENANT, 'profile_id' => self::PROFILE, 'module_key' => $key,
                'updated_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Configured order is fees, ..., circular, ..., visitor; the ones not granted are left out.
        $this->assertSame(['t_feescollect', 't_circular', 't_visitor'], M::quickKeysFor(self::TENANT, self::PROFILE, 'Admin'));
    }

    public function test_a_role_with_no_quick_list_has_none(): void
    {
        $this->assertSame([], M::quickKeysFor(self::TENANT, self::PROFILE, 'Teacher'));
        $this->assertSame([], M::quickKeysFor(self::TENANT, self::PROFILE, 'Student'));
    }

    public function test_the_shared_my_class_heading_is_called_academics_for_an_administrator_only(): void
    {
        foreach (['t_homework', 't_take_attendance'] as $key) {
            DB::table('mobile_role_modules')->insert([
                'sub_institute_id' => self::TENANT, 'profile_id' => self::PROFILE, 'module_key' => $key,
                'updated_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $titles = fn (string $role) => array_column(M::sectionsFor(self::TENANT, self::PROFILE, $role), 'title');

        $this->assertSame(['Academics'], $titles('Admin'));
        $this->assertSame(['My Class'], $titles('Teacher'));
    }
}

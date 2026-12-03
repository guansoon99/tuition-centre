<?php

namespace Tests\Feature\Security;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Material;
use App\Models\Section;
use App\Models\SiteSettings;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The fixes from the December 2026 audit: stored student passwords, values
 * inside confirm() handlers, which course a course-details editor may touch,
 * and materials of a deactivated course.
 */
class AuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function enrol(User $user, Course $course, string $role): void
    {
        Enrollment::create([
            'course_id' => $course->id, 'user_id' => $user->id,
            'role_on_course' => $role, 'is_active' => true, 'enrolled_at' => now(),
        ]);
    }

    /** A staff account holding exactly these permissions. */
    private function staffWith(array $permissions): User
    {
        $role = Role::firstOrCreate(['name' => 'coordinator', 'guard_name' => 'web']);
        $role->syncPermissions($permissions);
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('coordinator');

        return $user;
    }

    // Stored passwords

    public function test_the_issued_password_is_encrypted_in_the_database_and_reads_back(): void
    {
        $student = User::factory()->create(['plain_password' => 'abc123']);

        $raw = DB::table('users')->where('id', $student->id)->value('plain_password');
        $this->assertNotSame('abc123', $raw);
        $this->assertSame('abc123', Crypt::decryptString($raw));
        $this->assertSame('abc123', $student->fresh()->plain_password);
    }

    public function test_the_migration_encrypts_passwords_already_stored_and_can_run_twice(): void
    {
        $id = User::factory()->create()->id;
        DB::table('users')->where('id', $id)->update(['plain_password' => 'old123']);

        $migration = require database_path('migrations/2026_12_03_120000_encrypt_plain_passwords.php');
        $migration->up();
        $once = DB::table('users')->where('id', $id)->value('plain_password');
        $migration->up();

        $this->assertSame($once, DB::table('users')->where('id', $id)->value('plain_password'));
        $this->assertSame('old123', User::find($id)->plain_password);
    }

    public function test_a_password_the_student_picks_is_not_kept(): void
    {
        $student = User::factory()->create(['password' => 'abc123', 'plain_password' => 'abc123']);
        $student->assignRole('student');
        SiteSettings::current()->update(['students_can_change_password' => true]);

        $this->actingAs($student)->post(route('account.password'), [
            'current_password' => 'abc123',
            'password' => 'my-own-secret',
            'password_confirmation' => 'my-own-secret',
        ])->assertSessionHasNoErrors()->assertRedirect(route('account.show'));

        $this->assertNull($student->fresh()->plain_password);
    }

    // confirm() handlers

    public function test_a_course_code_cannot_break_out_of_the_deactivate_prompt(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Course::factory()->create(['code' => "x');alert(1)//"]);

        $html = $this->actingAs($admin)->get(route('courses.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString("confirm(&#039;Deactivate x", $html);
        $this->assertStringContainsString('Deactivate x'.chr(92).'u0027);alert(1)', $html);
    }

    // Which course a course-details editor may change

    public function test_a_details_editor_cannot_edit_a_course_they_do_not_teach(): void
    {
        $editor = $this->staffWith(['courses.manage_details']);
        $theirs = Course::factory()->create(['code' => 'MINE-1']);
        $other = Course::factory()->create(['code' => 'OTHER-1', 'name' => 'Untouched']);
        $this->enrol($editor, $theirs, Enrollment::ROLE_TEACHER);

        $this->actingAs($editor)->patch(route('courses.update', $other), [
            'code' => 'OTHER-1', 'name' => 'Renamed',
        ])->assertForbidden();
        $this->assertSame('Untouched', $other->fresh()->name);

        $this->actingAs($editor)->patch(route('courses.update', $theirs), [
            'code' => 'MINE-1', 'name' => 'Renamed',
        ])->assertRedirect();
        $this->assertSame('Renamed', $theirs->fresh()->name);
    }

    public function test_editing_details_alone_cannot_switch_a_course_off(): void
    {
        $editor = $this->staffWith(['courses.manage_details']);
        $course = Course::factory()->create(['code' => 'MINE-2']);
        $this->enrol($editor, $course, Enrollment::ROLE_TEACHER);

        // No is_active in the form at all, which used to read as "off".
        $this->actingAs($editor)->patch(route('courses.update', $course), [
            'code' => 'MINE-2', 'name' => 'Still on',
        ])->assertRedirect();

        $this->assertTrue($course->fresh()->is_active);
    }

    public function test_activation_is_limited_to_courses_the_holder_teaches(): void
    {
        $holder = $this->staffWith(['courses.activate']);
        $theirs = Course::factory()->inactive()->create();
        $other = Course::factory()->inactive()->create();
        $this->enrol($holder, $theirs, Enrollment::ROLE_TEACHER);

        $this->actingAs($holder)->post(route('courses.activate', $other))->assertForbidden();
        $this->assertFalse($other->fresh()->is_active);

        $this->actingAs($holder)->post(route('courses.activate', $theirs))->assertRedirect();
        $this->assertTrue($theirs->fresh()->is_active);
    }

    public function test_a_course_manager_still_reaches_every_course(): void
    {
        $manager = $this->staffWith(['courses.view', 'courses.manage_details', 'courses.activate']);
        $course = Course::factory()->create(['code' => 'ANY-1']);

        $this->actingAs($manager)->patch(route('courses.update', $course), [
            'code' => 'ANY-1', 'name' => 'Managed', 'is_active' => '0',
        ])->assertRedirect();

        $this->assertSame('Managed', $course->fresh()->name);
        $this->assertFalse($course->fresh()->is_active);
    }

    // Deactivated courses

    public function test_a_deactivated_course_closes_its_materials_to_students(): void
    {
        $course = Course::factory()->create();
        $section = Section::factory()->create(['course_id' => $course->id, 'is_published' => true, 'scheduled_at' => null]);
        $material = Material::factory()->create(['section_id' => $section->id]);
        $student = User::factory()->create();
        $student->assignRole('student');
        $this->enrol($student, $course, Enrollment::ROLE_STUDENT);

        $this->assertTrue($student->can('view', $material));
        $this->assertTrue($student->can('view', $section));

        $course->update(['is_active' => false]);
        $material->refresh();
        $section->refresh();

        $this->assertFalse($student->can('view', $material));
        $this->assertFalse($student->can('download', $material));
        $this->assertFalse($student->can('view', $section));
    }
}

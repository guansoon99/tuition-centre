<?php

namespace Tests\Feature\Admin;

use App\Models\Announcement;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\FeedbackFile;
use App\Models\Material;
use App\Models\Section;
use App\Models\StudentImport;
use App\Models\Submission;
use App\Models\User;
use App\Services\UsernameGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Staff accounts are deleted for good, like students. What they made stays:
 * materials, grades and feedback lose only the uploader/grader name, and
 * announcements record no author. Their teacher memberships, imports and
 * the import files go with them.
 */
class StaffHardDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'teacher', 'student'] as $r) {
            Role::firstOrCreate(['name' => $r, 'guard_name' => 'web']);
        }

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    private function makeTeacher(array $attrs = []): User
    {
        $teacher = User::factory()->create($attrs + ['is_active' => true]);
        $teacher->assignRole('teacher');

        return $teacher;
    }

    public function test_deleting_a_teacher_removes_the_account_but_keeps_their_work(): void
    {
        Storage::fake('local');
        $teacher = $this->makeTeacher();
        $course = Course::factory()->create();
        $section = Section::factory()->create(['course_id' => $course->id]);
        Enrollment::create([
            'course_id' => $course->id, 'user_id' => $teacher->id,
            'role_on_course' => Enrollment::ROLE_TEACHER, 'is_active' => true, 'enrolled_at' => now(),
        ]);

        $material = Material::factory()->create([
            'section_id' => $section->id, 'type' => Material::TYPE_ASSIGNMENT,
            'file_path' => null, 'uploaded_by_user_id' => $teacher->id,
        ]);
        $student = User::factory()->create();
        $student->assignRole('student');
        $submission = Submission::create([
            'material_id' => $material->id, 'user_id' => $student->id, 'submitted_at' => now(),
            'grade' => 'A', 'graded_at' => now(), 'graded_by_user_id' => $teacher->id,
        ]);
        $feedback = FeedbackFile::create([
            'submission_id' => $submission->id, 'file_path' => 'f/marked.pdf', 'original_name' => 'marked.pdf',
            'size_bytes' => 3, 'mime_type' => 'application/pdf', 'uploaded_at' => now(),
            'uploaded_by_user_id' => $teacher->id,
        ]);
        $announcement = Announcement::create([
            'title' => 'Notice', 'body' => 'x', 'type' => Announcement::TYPE_TEXT,
            'is_active' => true, 'sort_order' => 1, 'audience' => 'all',
        ]);

        Storage::disk('local')->put('imports/sheet.xlsx', 'xlsx');
        Storage::disk('local')->put('exports/credentials.xlsx', 'xlsx');
        StudentImport::create([
            'user_id' => $teacher->id, 'original_name' => 'sheet.xlsx', 'stored_path' => 'imports/sheet.xlsx',
            'credentials_path' => 'exports/credentials.xlsx', 'mode' => 'skip', 'status' => 'done',
        ]);

        $this->actingAs($this->admin)
            ->post(route('users.bulk-destroy'), ['ids' => [$teacher->id]])
            ->assertRedirect();

        $this->assertDatabaseMissing('users', ['id' => $teacher->id]);
        $this->assertDatabaseMissing('enrollments', ['user_id' => $teacher->id]);
        $this->assertDatabaseMissing('model_has_roles', ['model_id' => $teacher->id, 'model_type' => User::class]);
        $this->assertDatabaseMissing('student_imports', ['user_id' => $teacher->id]);
        Storage::disk('local')->assertMissing(['imports/sheet.xlsx', 'exports/credentials.xlsx']);

        // Their work stays, without their name.
        $this->assertNull($material->fresh()->uploaded_by_user_id);
        $this->assertSame('A', $submission->fresh()->grade);
        $this->assertNull($submission->fresh()->graded_by_user_id);
        $this->assertNull($feedback->fresh()->uploaded_by_user_id);
        $this->assertNotNull($announcement->fresh());

        // The course still opens for the admin.
        $this->actingAs($this->admin)->get("/courses/{$course->slug}/edit?tab=teachers")->assertOk();
    }

    public function test_a_deleted_teacher_cannot_log_in_and_their_username_is_free_again(): void
    {
        $teacher = $this->makeTeacher(['username' => 'gone_teacher', 'password' => 'secret-pw']);

        $this->post('/login', ['username' => 'gone_teacher', 'password' => 'secret-pw'])->assertRedirect('/');
        $this->post('/logout');

        $this->actingAs($this->admin)->post(route('users.bulk-destroy'), ['ids' => [$teacher->id]]);
        $this->app['auth']->forgetGuards();

        $this->post('/login', ['username' => 'gone_teacher', 'password' => 'secret-pw'])->assertSessionHasErrors();
        $this->assertGuest();

        $again = $this->makeTeacher(['username' => 'gone_teacher']);
        $this->assertDatabaseHas('users', ['id' => $again->id, 'username' => 'gone_teacher']);
    }

    /**
     * The generator still steps over a name taken ahead of its counter (an
     * admin hand-creating "student3"): it must never hand out a name in use.
     */
    public function test_username_generator_skips_names_already_taken(): void
    {
        User::factory()->create(['username' => 'student3']);
        $generator = app(UsernameGenerator::class);

        $issued = [$generator->generateForStudent(), $generator->generateForStudent(), $generator->generateForStudent()];

        $this->assertNotContains('student3', $issued);
    }

    public function test_admins_and_self_are_still_skipped(): void
    {
        $otherAdmin = User::factory()->create();
        $otherAdmin->assignRole('admin');

        $this->actingAs($this->admin)
            ->post(route('users.bulk-destroy'), ['ids' => [$otherAdmin->id, $this->admin->id]]);

        $this->assertNotNull(User::find($otherAdmin->id));
        $this->assertNotNull(User::find($this->admin->id));
    }
}

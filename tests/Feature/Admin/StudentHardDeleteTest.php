<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\FeedbackFile;
use App\Models\Material;
use App\Models\Section;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\User;
use App\Support\PrivateFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Deleting a student removes them for good, with everything they uploaded. */
class StudentHardDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Material $assignment;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(PrivateFile::disk());

        foreach (['admin', 'teacher', 'student'] as $r) {
            Role::firstOrCreate(['name' => $r, 'guard_name' => 'web']);
        }

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $course = Course::factory()->create();
        $section = Section::factory()->create(['course_id' => $course->id]);
        $this->assignment = Material::factory()->create([
            'section_id' => $section->id, 'type' => Material::TYPE_ASSIGNMENT,
        ]);
    }

    /** A student enrolled in the course, with a submitted file and a marked-up feedback file. */
    private function studentWithWork(string $username, ?string $email = null): array
    {
        $student = User::factory()->create(['username' => $username, 'email' => $email]);
        $student->assignRole('student');

        Enrollment::create([
            'course_id' => $this->assignment->section->course_id, 'user_id' => $student->id,
            'role_on_course' => Enrollment::ROLE_STUDENT, 'is_active' => true, 'enrolled_at' => now(),
        ]);

        $submission = Submission::create([
            'material_id' => $this->assignment->id, 'user_id' => $student->id, 'submitted_at' => now(),
        ]);

        $work = "submissions/{$this->assignment->id}/{$student->id}/hw.pdf";
        $marked = "feedback/{$this->assignment->id}/{$student->id}/marked.pdf";
        Storage::disk(PrivateFile::disk())->put($work, 'homework');
        Storage::disk(PrivateFile::disk())->put($marked, 'marked');

        SubmissionFile::create([
            'submission_id' => $submission->id, 'file_path' => $work, 'original_name' => 'hw.pdf',
            'size_bytes' => 8, 'mime_type' => 'application/pdf', 'uploaded_at' => now(),
        ]);
        FeedbackFile::create([
            'submission_id' => $submission->id, 'file_path' => $marked, 'original_name' => 'marked.pdf',
            'size_bytes' => 6, 'mime_type' => 'application/pdf', 'uploaded_at' => now(),
            'uploaded_by_user_id' => $this->admin->id,
        ]);

        $student->notify(new class extends \Illuminate\Notifications\Notification
        {
            public function via($notifiable)
            {
                return ['database'];
            }

            public function toArray($notifiable)
            {
                return ['hello' => true];
            }
        });

        return compact('student', 'submission', 'work', 'marked');
    }

    public function test_deleting_a_student_removes_the_account_their_records_and_their_files(): void
    {
        ['student' => $gone, 'submission' => $submission, 'work' => $work, 'marked' => $marked] = $this->studentWithWork('gone_stu');
        ['student' => $kept, 'work' => $keptWork, 'marked' => $keptMarked] = $this->studentWithWork('kept_stu');

        $this->actingAs($this->admin)
            ->post(route('users.bulk-destroy'), ['ids' => [$gone->id]])
            ->assertRedirect();

        $this->assertNull(User::withTrashed()->find($gone->id));
        foreach (['enrollments', 'submissions'] as $table) {
            $this->assertDatabaseMissing($table, ['user_id' => $gone->id]);
        }
        $this->assertDatabaseMissing('submission_files', ['submission_id' => $submission->id]);
        $this->assertDatabaseMissing('feedback_files', ['submission_id' => $submission->id]);
        $this->assertDatabaseMissing('notifications', ['notifiable_id' => $gone->id]);
        $this->assertDatabaseMissing('model_has_roles', ['model_id' => $gone->id]);

        Storage::disk(PrivateFile::disk())->assertMissing([$work, $marked]);

        // The other student is untouched.
        $this->assertNotNull(User::find($kept->id));
        Storage::disk(PrivateFile::disk())->assertExists([$keptWork, $keptMarked]);
    }

    public function test_the_username_and_email_are_free_again(): void
    {
        ['student' => $gone] = $this->studentWithWork('returning_stu', 'back@example.test');

        $this->actingAs($this->admin)->post(route('users.bulk-destroy'), ['ids' => [$gone->id]]);

        $again = User::factory()->create(['username' => 'returning_stu', 'email' => 'back@example.test']);
        $this->assertDatabaseHas('users', ['id' => $again->id, 'email' => 'back@example.test']);
    }

    public function test_teachers_in_the_same_batch_are_only_soft_deleted(): void
    {
        ['student' => $student] = $this->studentWithWork('batch_stu');
        $teacher = User::factory()->create();
        $teacher->assignRole('teacher');

        $this->actingAs($this->admin)
            ->post(route('users.bulk-destroy'), ['ids' => [$student->id, $teacher->id]]);

        $this->assertNull(User::withTrashed()->find($student->id));
        $this->assertSoftDeleted('users', ['id' => $teacher->id]);
    }

    /** Logged in when deleted: thrown out on the next click. */
    public function test_a_signed_in_student_is_logged_out_on_the_next_request(): void
    {
        ['student' => $student] = $this->studentWithWork('session_stu');
        $this->actingAs($student)->get('/')->assertOk();

        $student->deleteForGood();
        $this->app['auth']->forgetGuards();

        $this->get('/courses')->assertRedirect('/login');
    }

    public function test_students_deleted_the_old_way_are_purged_and_staff_kept(): void
    {
        ['student' => $old, 'work' => $work] = $this->studentWithWork('old_stu');
        $old->delete();
        $teacher = User::factory()->create();
        $teacher->assignRole('teacher');
        $teacher->delete();

        $this->artisan('users:purge-deleted-students --dry-run')
            ->expectsOutputToContain('1 deleted student(s), with 1 submission(s)')
            ->assertSuccessful();
        $this->assertNotNull(User::withTrashed()->find($old->id));

        $this->artisan('users:purge-deleted-students')->assertSuccessful();

        $this->assertNull(User::withTrashed()->find($old->id));
        Storage::disk(PrivateFile::disk())->assertMissing($work);
        $this->assertSoftDeleted('users', ['id' => $teacher->id]);
    }
}

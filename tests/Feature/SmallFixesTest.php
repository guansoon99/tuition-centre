<?php

namespace Tests\Feature;

use App\Exports\UsersExport;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\FeedbackFile;
use App\Models\Material;
use App\Models\Section;
use App\Models\Submission;
use App\Models\SubmissionFile;
use App\Models\User;
use App\Support\PrivateFile;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * The December 2026 batch of small fixes: long links, permanent material
 * deletes, re-enrolling a removed student, course codes that make the same
 * address, far-future dates, download names and formulas in exports.
 */
class SmallFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Course $course;

    private Section $section;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->course = Course::factory()->create(['code' => 'FIX-1']);
        $this->section = Section::factory()->create(['course_id' => $this->course->id, 'is_published' => true]);
    }

    private function student(): User
    {
        $student = User::factory()->create();
        $student->assignRole('student');

        return $student;
    }

    // 1. Long links

    public function test_a_long_share_link_saves_and_a_huge_one_is_refused_politely(): void
    {
        $long = 'https://drive.google.com/file/d/abc/view?'.str_repeat('usp=sharing&x=1&', 25);
        $this->assertGreaterThan(255, strlen($long));

        $this->actingAs($this->admin)->post(route('materials.store', $this->section), [
            'type' => Material::TYPE_EXTERNAL_LINK, 'title' => 'Drive', 'external_url' => $long,
        ])->assertSessionHasNoErrors();
        $this->assertSame($long, Material::where('title', 'Drive')->value('external_url'));

        $this->actingAs($this->admin)->post(route('materials.store', $this->section), [
            'type' => Material::TYPE_EXTERNAL_LINK, 'title' => 'Huge',
            'external_url' => 'https://example.com/?'.str_repeat('a', 2100),
        ])->assertSessionHasErrors('external_url');
    }

    // 2. Deleting a material is permanent, with its files

    public function test_deleting_an_assignment_removes_it_and_its_students_work_for_good(): void
    {
        Storage::fake(PrivateFile::disk());
        $assignment = Material::factory()->create([
            'section_id' => $this->section->id, 'type' => Material::TYPE_ASSIGNMENT, 'file_path' => null,
        ]);
        $submission = Submission::create([
            'material_id' => $assignment->id, 'user_id' => $this->student()->id, 'submitted_at' => now(),
        ]);
        Storage::disk(PrivateFile::disk())->put('work/essay.pdf', 'pdf');
        Storage::disk(PrivateFile::disk())->put('work/feedback.pdf', 'pdf');
        $submission->files()->create([
            'file_path' => 'work/essay.pdf', 'original_name' => 'essay.pdf',
            'size_bytes' => 3, 'mime_type' => 'application/pdf', 'uploaded_at' => now(),
        ]);
        FeedbackFile::create([
            'submission_id' => $submission->id, 'file_path' => 'work/feedback.pdf',
            'original_name' => 'feedback.pdf', 'size_bytes' => 3, 'mime_type' => 'application/pdf',
            'uploaded_by_user_id' => $this->admin->id, 'uploaded_at' => now(),
        ]);

        $this->actingAs($this->admin)->delete(route('materials.destroy', $assignment))->assertRedirect();

        $this->assertNull(Material::withTrashed()->find($assignment->id));
        $this->assertSame(0, Submission::count());
        $this->assertSame(0, SubmissionFile::count());
        Storage::disk(PrivateFile::disk())->assertMissing('work/essay.pdf');
        Storage::disk(PrivateFile::disk())->assertMissing('work/feedback.pdf');
    }

    public function test_materials_deleted_the_old_way_can_be_removed_for_good(): void
    {
        Storage::fake(PrivateFile::disk());
        Storage::disk(PrivateFile::disk())->put('old/notes.pdf', 'pdf');
        $old = Material::factory()->create(['section_id' => $this->section->id, 'file_path' => 'old/notes.pdf']);
        $old->delete(); // soft, as it used to be
        $kept = Material::factory()->create(['section_id' => $this->section->id]);

        $this->artisan('materials:purge-deleted --dry-run')->assertSuccessful();
        $this->assertNotNull(Material::withTrashed()->find($old->id));

        $this->artisan('materials:purge-deleted')->assertSuccessful();
        $this->assertNull(Material::withTrashed()->find($old->id));
        Storage::disk(PrivateFile::disk())->assertMissing('old/notes.pdf');
        $this->assertNotNull(Material::find($kept->id));
    }

    // 3. Re-enrolling a student whose row was soft-deleted

    public function test_re_enrolling_a_removed_student_really_brings_them_back(): void
    {
        $student = $this->student();
        $row = Enrollment::create([
            'course_id' => $this->course->id, 'user_id' => $student->id,
            'role_on_course' => Enrollment::ROLE_STUDENT, 'is_active' => true, 'enrolled_at' => now(),
        ]);
        $row->delete();

        $this->actingAs($this->admin)->post(route('courses.enrollments.store', $this->course), [
            'user_id' => $student->id,
        ])->assertSessionHasNoErrors();

        $this->assertNull($row->fresh()->deleted_at);
        $this->assertTrue($student->fresh()->isEnrolledIn($this->course));
    }

    // 4. Course codes that make the same address

    public function test_a_code_that_makes_an_address_already_in_use_is_refused_with_a_message(): void
    {
        Course::factory()->create(['code' => 'BIO 1', 'slug' => 'bio-1']);

        $this->actingAs($this->admin)->post(route('courses.store'), [
            'code' => 'BIO-1', 'name' => 'Biology again',
        ])->assertSessionHasErrors(['code' => 'Another course already uses the web address "bio-1". Choose a different code.']);

        // Saving a course with its own code is fine.
        $this->actingAs($this->admin)->patch(route('courses.update', $this->course), [
            'code' => 'FIX-1', 'name' => 'Renamed',
        ])->assertSessionHasNoErrors();
    }

    // 6. Far-future dates

    public function test_an_expiry_far_in_the_future_is_accepted(): void
    {
        $student = $this->student();

        $this->actingAs($this->admin)->post(route('courses.enrollments.store', $this->course), [
            'user_id' => $student->id, 'expires_at' => '2099-12-31',
        ])->assertSessionHasNoErrors();

        $this->assertSame('2099-12-31', Enrollment::where('user_id', $student->id)->first()->expires_at->toDateString());
    }

    // 7. Download names

    public function test_a_title_with_chinese_quotes_or_a_slash_makes_a_valid_download_header(): void
    {
        $header = PrivateFile::dispositionHeader('attachment', '第一课 "Bab 1/2".pdf');

        $this->assertStringStartsWith('attachment; filename=', $header);
        $this->assertStringContainsString("filename*=utf-8''", $header);
        $this->assertStringNotContainsString('/', str_replace("utf-8''", '', $header));
    }

    // 8. Formulas in exports

    public function test_a_name_that_looks_like_a_formula_is_exported_as_text(): void
    {
        $student = $this->student();
        $student->update(['name' => '=HYPERLINK("http://evil.test","Click")']);

        Excel::store(new UsersExport(User::query()->whereKey($student->id)), 'users.xlsx', 'local');
        $path = Storage::disk('local')->path('users.xlsx');

        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet();
        $found = false;
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if ($cell->getValue() === '=HYPERLINK("http://evil.test","Click")') {
                    $found = true;
                    $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $cell->getDataType());
                }
            }
        }
        @unlink($path);

        $this->assertTrue($found, 'The name should be in the export, as text.');
    }

    // 13. Students tab still offers only students not yet enrolled

    public function test_the_enrol_dropdown_leaves_out_students_already_in_the_course(): void
    {
        $in = $this->student();
        $in->update(['username' => 'already_in']);
        Enrollment::create([
            'course_id' => $this->course->id, 'user_id' => $in->id,
            'role_on_course' => Enrollment::ROLE_STUDENT, 'is_active' => true, 'enrolled_at' => now(),
        ]);
        $out = $this->student();
        $out->update(['username' => 'not_yet_in']);

        $this->actingAs($this->admin)->get(route('courses.edit', [$this->course, 'tab' => 'students']))
            ->assertOk()
            ->assertSee('value="'.$out->id.'"', false)
            ->assertDontSee('value="'.$in->id.'"', false);
    }
}

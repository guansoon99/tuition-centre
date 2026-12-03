<?php

namespace Tests\Feature\Student;

use App\Models\Course;
use App\Models\Material;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StudentSurfaceTest extends TestCase
{
    use RefreshDatabase;

    private User $student;
    private Course $enrolled;
    private Course $unrelated;
    private Section $section;
    private Material $pdf;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'teacher', 'student'] as $r) {
            Role::firstOrCreate(['name' => $r, 'guard_name' => 'web']);
        }

        $this->student = User::factory()->create(['username' => 'STU001', 'password' => 'secret']);
        $this->student->assignRole('student');

        $this->enrolled = Course::factory()->create(['code' => 'PA-1', 'name' => 'Pengajian Am 1']);
        $this->unrelated = Course::factory()->create(['code' => 'OTHER', 'name' => 'Other Course']);

        $this->student->enrolledCourses()->attach($this->enrolled, ['enrolled_at' => now(), 'is_active' => true]);

        $this->section = Section::factory()->create(['course_id' => $this->enrolled->id, 'is_published' => true]);
        $this->pdf = Material::factory()->create([
            'section_id' => $this->section->id,
            'is_published' => true,
        ]);
    }

    public function test_home_lists_only_enrolled_courses_for_student(): void
    {
        $response = $this->actingAs($this->student)->get('/');

        $response->assertOk()
            ->assertSee('Pengajian Am 1')
            ->assertDontSee('Other Course');
    }

    public function test_student_can_view_enrolled_course_detail(): void
    {
        $response = $this->actingAs($this->student)->get('/courses/'.$this->enrolled->slug);

        $response->assertOk()
            ->assertSee($this->section->title)
            ->assertSee($this->pdf->title);
    }

    public function test_student_cannot_view_unrelated_course(): void
    {
        $this->actingAs($this->student)
            ->get('/courses/'.$this->unrelated->slug)
            ->assertForbidden();
    }

    public function test_unpublished_sections_are_hidden_from_students(): void
    {
        $hidden = Section::factory()->create([
            'course_id' => $this->enrolled->id,
            'title' => 'HIDDEN_SECTION_X',
            'is_published' => false,
        ]);

        $this->actingAs($this->student)
            ->get('/courses/'.$this->enrolled->slug)
            ->assertOk()
            ->assertDontSee('HIDDEN_SECTION_X');
    }

    public function test_visiting_course_updates_last_accessed_at_for_recently_accessed(): void
    {
        $this->assertNull(
            $this->student->enrollments()->where('course_id', $this->enrolled->id)->value('last_accessed_at')
        );

        $this->actingAs($this->student)->get('/courses/'.$this->enrolled->slug);

        $this->assertNotNull(
            $this->student->enrollments()->where('course_id', $this->enrolled->id)->value('last_accessed_at')
        );
    }

    public function test_pdf_download_redirects_to_a_signed_url(): void
    {
        $this->actingAs($this->student)
            ->get('/materials/'.$this->pdf->id.'/download')
            ->assertStatus(302);
    }

    public function test_student_cannot_download_material_from_unrelated_course(): void
    {
        $otherSection = Section::factory()->create(['course_id' => $this->unrelated->id]);
        $otherPdf = Material::factory()->create(['section_id' => $otherSection->id]);

        $this->actingAs($this->student)
            ->get('/materials/'.$otherPdf->id.'/download')
            ->assertForbidden();
    }

    public function test_external_link_redirects_to_the_external_url(): void
    {
        $link = Material::factory()->externalLink()->create(['section_id' => $this->section->id]);

        $this->actingAs($this->student)
            ->get('/materials/'.$link->id.'/download')
            ->assertStatus(302)
            ->assertRedirect($link->external_url);
    }

    /**
     * The "Recently accessed" strip is staff-only — see the guard in
     * student/home.blade.php, added deliberately in beb15bb. Students get the
     * full course list instead, so the strip would just be noise for them.
     */
    public function test_recently_accessed_strip_is_hidden_from_students(): void
    {
        $this->actingAs($this->student)->get('/')->assertDontSee('Recently accessed');

        // Visiting a course records the view...
        $this->actingAs($this->student)->get('/courses/'.$this->enrolled->slug);

        // ...but the strip still doesn't render for a student.
        $this->actingAs($this->student)->get('/')->assertDontSee('Recently accessed');
    }

    public function test_recently_accessed_strip_appears_for_staff_after_visiting_a_course(): void
    {
        $staff = User::factory()->create(['is_active' => true]);
        $staff->assignRole('admin');

        // Nothing visited yet.
        $this->actingAs($staff)->get('/')->assertDontSee('Recently accessed');

        $this->actingAs($staff)->get('/courses/'.$this->enrolled->slug);

        $this->actingAs($staff)->get('/')->assertSee('Recently accessed');
    }

    /**
     * The visit is recorded regardless of who made it — only the rendering
     * is role-gated. Guards against "fix" the display by dropping the write.
     */
    public function test_a_students_visit_is_still_recorded(): void
    {
        $this->actingAs($this->student)->get('/courses/'.$this->enrolled->slug);

        $this->assertDatabaseHas('course_views', [
            'user_id' => $this->student->id,
            'course_id' => $this->enrolled->id,
        ]);
    }

    /** Clicking around a course writes "last opened" once per five minutes, not per click. */
    public function test_the_visit_is_written_at_most_every_five_minutes(): void
    {
        $url = '/courses/'.$this->enrolled->slug;
        $accessedAt = fn () => \DB::table('course_views')
            ->where('user_id', $this->student->id)->value('accessed_at');

        $this->travelTo(now()->startOfMinute());
        $this->actingAs($this->student)->get($url)->assertOk();
        $first = $accessedAt();

        $this->travel(2)->minutes();
        $this->actingAs($this->student)->get($url)->assertOk();
        $this->assertSame($first, $accessedAt(), 'A second click inside five minutes wrote again.');

        $this->travel(4)->minutes();
        $this->actingAs($this->student)->get($url)->assertOk();
        $this->assertNotSame($first, $accessedAt());
    }
}
